<?php
/*
Kreck Bridge — read-only, per-user "assistant" API for an external AI client.

An AI client (for example Ollama on a laptop) holds only the user's OWN token. This class turns the token into that
person, works out what they are allowed to see from Gibbon's own data (role category, the Gibbon permission for the
"Kreck Settings" action, and family links with childDataAccess), and runs a small allow-list of read-only lookups.
No database access, SMS secrets or raw queries are given to the client, and the caller can never choose the person:
every lookup is for the token's user (or, for a parent, for one of their own linked children).
*/

class KreckAssistantApi
{
    public const ROLE_STUDENT = 'student';
    public const ROLE_PARENT = 'parent';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_UNSERVED = 'unserved';
    public const ROLE_NONE = 'none';

    public const MAXRESULT = 20000;
    public const MAXARGS = 2000;
    public const TOKENPREFIX = 'kat_';

    /** @var \PDO */
    private $db;

    public function __construct(\PDO $connection2)
    {
        $this->db = $connection2;
    }

    // ---- Settings ---------------------------------------------------------

    private function setting(string $name, string $default = ''): string
    {
        $stmt = $this->db->prepare("SELECT value FROM gibbonSetting WHERE scope='Kreck Bridge' AND name=:n");
        $stmt->execute(['n' => $name]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? $default : (string) $v;
    }

    public function enabled(): bool
    {
        return $this->setting('assistantApiEnabled', 'N') === 'Y';
    }

    // ---- Tokens -------------------------------------------------------------

    /** Create a token for a person. The plain token is returned once and only its hash is stored. */
    public function createToken(int $personID, string $label = '', int $days = 90): string
    {
        $token = self::TOKENPREFIX . bin2hex(random_bytes(24));
        $days = max(1, min(365, $days));
        $stmt = $this->db->prepare(
            "INSERT INTO kreckApiToken (gibbonPersonID, tokenHash, label, created, expires)
             VALUES (:p, :h, :l, NOW(), DATE_ADD(NOW(), INTERVAL $days DAY))"
        );
        $stmt->execute(['p' => $personID, 'h' => hash('sha256', $token), 'l' => substr($label, 0, 60)]);
        return $token;
    }

    public function revokeTokens(int $personID): int
    {
        $stmt = $this->db->prepare("UPDATE kreckApiToken SET revoked='Y' WHERE gibbonPersonID=:p AND revoked='N'");
        $stmt->execute(['p' => $personID]);
        return $stmt->rowCount();
    }

    /** The person id a valid, unexpired, unrevoked token belongs to, or 0. */
    public function personForToken(string $token): int
    {
        if (strpos($token, self::TOKENPREFIX) !== 0 || strlen($token) > 80) {
            return 0;
        }
        $stmt = $this->db->prepare(
            "SELECT kreckApiTokenID, gibbonPersonID FROM kreckApiToken
             WHERE tokenHash=:h AND revoked='N' AND expires > NOW()"
        );
        $stmt->execute(['h' => hash('sha256', $token)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return 0;
        }
        $this->db->prepare("UPDATE kreckApiToken SET lastUsed=NOW() WHERE kreckApiTokenID=:i")
            ->execute(['i' => $row['kreckApiTokenID']]);
        return (int) $row['gibbonPersonID'];
    }

    // ---- Who is asking ------------------------------------------------------

    /** @return array ['role' => string, 'person' => array|null] */
    public function resolve(int $personID): array
    {
        $stmt = $this->db->prepare(
            "SELECT gibbonPersonID, surname, preferredName, status, canLogin, gibbonRoleIDPrimary, gibbonRoleIDAll
             FROM gibbonPerson WHERE gibbonPersonID=:p"
        );
        $stmt->execute(['p' => $personID]);
        $p = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$p || $p['status'] !== 'Full' || $p['canLogin'] !== 'Y') {
            return ['role' => self::ROLE_NONE, 'person' => null];
        }
        $roleIDs = array_filter(array_unique(array_merge(
            [(string) $p['gibbonRoleIDPrimary']],
            array_map('trim', explode(',', (string) $p['gibbonRoleIDAll']))
        )), 'strlen');
        if (!$roleIDs) {
            return ['role' => self::ROLE_NONE, 'person' => $p];
        }
        $in = implode(',', array_fill(0, count($roleIDs), '?'));
        $cats = $this->db->prepare("SELECT DISTINCT category FROM gibbonRole WHERE gibbonRoleID IN ($in)");
        $cats->execute(array_values($roleIDs));
        $categories = $cats->fetchAll(\PDO::FETCH_COLUMN) ?: [];

        // Institution admin = a Staff role that Gibbon itself allows to use "Kreck Settings".
        if (in_array('Staff', $categories, true)) {
            $perm = $this->db->prepare(
                "SELECT 1 FROM gibbonPermission pm
                 JOIN gibbonAction a ON a.gibbonActionID = pm.gibbonActionID
                 JOIN gibbonModule m ON m.gibbonModuleID = a.gibbonModuleID
                 WHERE m.name='Kreck Bridge' AND a.name='Kreck Settings' AND pm.gibbonRoleID IN ($in) LIMIT 1"
            );
            $perm->execute(array_values($roleIDs));
            return ['role' => $perm->fetchColumn() ? self::ROLE_ADMIN : self::ROLE_UNSERVED, 'person' => $p];
        }
        if (in_array('Parent', $categories, true)) {
            return ['role' => self::ROLE_PARENT, 'person' => $p];
        }
        if (in_array('Student', $categories, true)) {
            return ['role' => self::ROLE_STUDENT, 'person' => $p];
        }
        return ['role' => self::ROLE_UNSERVED, 'person' => $p];
    }

    // ---- Tool catalogue -----------------------------------------------------

    /** name => [description, roles, args, method]. */
    private function catalogue(): array
    {
        $child = ['type' => 'string', 'required' => false, 'maxlen' => 60,
            'description' => 'Which child, by first name or surname (parents only; optional if there is one child)'];
        $both = [self::ROLE_STUDENT, self::ROLE_PARENT];
        return [
            'my_children' => ['The children linked to this parent (name and form group).', [self::ROLE_PARENT], [], 'toolMyChildren'],
            'my_profile' => ['Name, year group and form group of the student.', $both, ['child' => $child], 'toolProfile'],
            'my_classes' => ['The classes the student is in this school year (course and class).', $both, ['child' => $child], 'toolClasses'],
            'my_attendance' => ['Attendance counts for the last days (present, late, absent) and the latest absences.', $both, [
                'child' => $child,
                'days' => ['type' => 'integer', 'required' => false, 'default' => 30, 'min' => 1, 'max' => 90,
                    'description' => 'How many days back'],
            ], 'toolAttendance'],
            'my_invoices' => ['Fee invoices this school year: status, due date, total and paid.', $both, ['child' => $child], 'toolInvoices'],
            'school_overview' => ['School-wide counts: active students, students without a parent, attendance today, invoices by status.', [self::ROLE_ADMIN], [], 'toolOverview'],
            'find_student' => ['Find students by name (up to 10): name, form group and year group.', [self::ROLE_ADMIN], [
                'name' => ['type' => 'string', 'required' => true, 'maxlen' => 60, 'description' => 'Part of the first name or surname'],
            ], 'toolFindStudent'],
        ];
    }

    public function listTools(int $personID): array
    {
        if (!$this->enabled()) {
            return ['success' => false, 'error' => 'disabled', 'role' => self::ROLE_NONE, 'tools' => []];
        }
        $who = $this->resolve($personID);
        if ($who['role'] === self::ROLE_NONE) {
            return ['success' => false, 'error' => 'nocapability', 'role' => $who['role'], 'tools' => []];
        }
        if ($who['role'] === self::ROLE_UNSERVED) {
            return ['success' => false, 'error' => 'role', 'role' => $who['role'], 'tools' => []];
        }
        $tools = [];
        foreach ($this->catalogue() as $name => [$desc, $roles, $args]) {
            if (in_array($who['role'], $roles, true)) {
                $tools[] = ['name' => $name, 'description' => $desc, 'args' => (object) $args];
            }
        }
        return ['success' => true, 'error' => '', 'role' => $who['role'], 'tools' => $tools];
    }

    /** @return array ['success' => bool, 'error' => string, 'result' => array|null] */
    public function runTool(int $personID, string $name, string $argsJson): array
    {
        $fail = fn(string $code) => ['success' => false, 'error' => $code, 'result' => null];
        if (!$this->enabled()) {
            return $fail('disabled');
        }
        $who = $this->resolve($personID);
        if ($who['role'] === self::ROLE_NONE) {
            return $fail('nocapability');
        }
        if ($who['role'] === self::ROLE_UNSERVED) {
            return $fail('role');
        }
        $catalogue = $this->catalogue();
        if (!isset($catalogue[$name]) || !in_array($who['role'], $catalogue[$name][1], true)) {
            return $fail('unknowntool');
        }
        if (strlen($argsJson) > self::MAXARGS) {
            return $fail('badargs');
        }
        $given = $argsJson === '' ? [] : json_decode($argsJson, true);
        if (!is_array($given)) {
            return $fail('badargs');
        }
        $args = $this->validateArgs($catalogue[$name][2], $given);
        if ($args === null) {
            return $fail('badargs');
        }
        if (!$this->withinLimit($personID)) {
            return $fail('throttled');
        }

        $ok = true;
        $err = '';
        try {
            $data = $this->{$catalogue[$name][3]}($who, $args);
            if (isset($data['error'])) {
                $ok = false;
                $err = (string) $data['error'];
            }
        } catch (\Throwable $e) {
            $ok = false;
            $err = 'unavailable';
            $data = ['error' => 'unavailable'];
        }
        $this->audit($personID, $name, $ok);

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (strlen((string) $json) > self::MAXRESULT) {
            return $fail('toolarge');
        }
        return ['success' => $ok, 'error' => $err, 'result' => $data];
    }

    /** Keep only declared arguments, in range; null if a required one is missing or invalid. */
    private function validateArgs(array $schema, array $given): ?array
    {
        $clean = [];
        foreach ($schema as $key => $spec) {
            $has = array_key_exists($key, $given) && $given[$key] !== null && $given[$key] !== '' && is_scalar($given[$key]);
            if (!$has) {
                if (!empty($spec['required'])) {
                    return null;
                }
                if (array_key_exists('default', $spec)) {
                    $clean[$key] = $spec['default'];
                }
                continue;
            }
            if ($spec['type'] === 'integer') {
                if (!is_numeric($given[$key]) || (float) $given[$key] !== (float) (int) $given[$key]) {
                    return null;
                }
                $v = (int) $given[$key];
                $v = max((int) ($spec['min'] ?? PHP_INT_MIN), min((int) ($spec['max'] ?? PHP_INT_MAX), $v));
                $clean[$key] = $v;
            } else {
                $text = trim(strip_tags((string) $given[$key]));
                $text = function_exists('mb_substr') ? mb_substr($text, 0, (int) ($spec['maxlen'] ?? 100)) : substr($text, 0, (int) ($spec['maxlen'] ?? 100));
                if ($text === '') {
                    if (!empty($spec['required'])) {
                        return null;
                    }
                    continue;
                }
                $clean[$key] = $text;
            }
        }
        return $clean;
    }

    private function withinLimit(int $personID): bool
    {
        $limit = (int) $this->setting('assistantApiLimit', '300');
        if ($limit <= 0) {
            return true;
        }
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM kreckApiLog WHERE gibbonPersonID=:p AND calledAt > DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
        $stmt->execute(['p' => $personID]);
        return (int) $stmt->fetchColumn() < $limit;
    }

    /** Audit row: who ran which tool and whether it worked. Never the arguments or the data. */
    private function audit(int $personID, string $tool, bool $ok): void
    {
        $this->db->prepare("INSERT INTO kreckApiLog (gibbonPersonID, tool, ok, calledAt) VALUES (:p,:t,:o,NOW())")
            ->execute(['p' => $personID, 't' => $tool, 'o' => $ok ? 'Y' : 'N']);
        $this->db->exec("DELETE FROM kreckApiLog WHERE calledAt < DATE_SUB(NOW(), INTERVAL 14 DAY)");
    }

    // ---- Subject resolution (student for themselves, parent for a linked child) -----------------

    private function currentYearID(): string
    {
        return (string) ($this->db->query("SELECT gibbonSchoolYearID FROM gibbonSchoolYear WHERE status='Current' LIMIT 1")->fetchColumn() ?: '');
    }

    /** Children a parent may see: linked through a family with childDataAccess='Y', active students only. */
    private function childrenOf(int $parentID): array
    {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT c.gibbonPersonID, c.preferredName, c.surname
             FROM gibbonFamilyAdult fa
             JOIN gibbonFamilyChild fc ON fc.gibbonFamilyID = fa.gibbonFamilyID
             JOIN gibbonPerson c ON c.gibbonPersonID = fc.gibbonPersonID
             WHERE fa.gibbonPersonID=:p AND fa.childDataAccess='Y' AND c.status='Full'
             ORDER BY c.preferredName, c.surname"
        );
        $stmt->execute(['p' => $parentID]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array [studentID|null, error|null, children[]|null] */
    private function subject(array $who, array $args): array
    {
        $me = (int) $who['person']['gibbonPersonID'];
        if ($who['role'] === self::ROLE_STUDENT) {
            return [$me, null, null];
        }
        $children = $this->childrenOf($me);
        if (!$children) {
            return [null, 'no_children', null];
        }
        $term = strtolower(trim((string) ($args['child'] ?? '')));
        if ($term === '') {
            return count($children) === 1
                ? [(int) $children[0]['gibbonPersonID'], null, null]
                : [null, 'choose_child', array_map(fn($c) => $c['preferredName'] . ' ' . $c['surname'], $children)];
        }
        $match = array_values(array_filter($children, fn($c) =>
            strpos(strtolower($c['preferredName']), $term) !== false || strpos(strtolower($c['surname']), $term) !== false));
        if (count($match) === 1) {
            return [(int) $match[0]['gibbonPersonID'], null, null];
        }
        return [null, $match ? 'choose_child' : 'unknown_child', array_map(fn($c) => $c['preferredName'] . ' ' . $c['surname'], $match ?: $children)];
    }

    private function subjectError(?string $error, ?array $names): array
    {
        $out = ['error' => $error];
        if ($names) {
            $out['children'] = $names;
        }
        return $out;
    }

    // ---- Tools ----------------------------------------------------------------

    private function toolMyChildren(array $who, array $args): array
    {
        $out = [];
        foreach ($this->childrenOf((int) $who['person']['gibbonPersonID']) as $c) {
            $fg = $this->db->prepare(
                "SELECT fg.name FROM gibbonStudentEnrolment se JOIN gibbonFormGroup fg ON fg.gibbonFormGroupID=se.gibbonFormGroupID
                 WHERE se.gibbonPersonID=:p AND se.gibbonSchoolYearID=:y"
            );
            $fg->execute(['p' => $c['gibbonPersonID'], 'y' => $this->currentYearID()]);
            $out[] = ['name' => $c['preferredName'] . ' ' . $c['surname'], 'form_group' => (string) ($fg->fetchColumn() ?: '')];
        }
        return ['children' => $out];
    }

    private function toolProfile(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $stmt = $this->db->prepare(
            "SELECT p.preferredName, p.surname, yg.name AS yearGroup, fg.name AS formGroup
             FROM gibbonPerson p
             LEFT JOIN gibbonStudentEnrolment se ON se.gibbonPersonID=p.gibbonPersonID AND se.gibbonSchoolYearID=:y
             LEFT JOIN gibbonYearGroup yg ON yg.gibbonYearGroupID=se.gibbonYearGroupID
             LEFT JOIN gibbonFormGroup fg ON fg.gibbonFormGroupID=se.gibbonFormGroupID
             WHERE p.gibbonPersonID=:p"
        );
        $stmt->execute(['p' => $sid, 'y' => $this->currentYearID()]);
        $r = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return ['name' => trim(($r['preferredName'] ?? '') . ' ' . ($r['surname'] ?? '')),
            'year_group' => (string) ($r['yearGroup'] ?? ''), 'form_group' => (string) ($r['formGroup'] ?? '')];
    }

    private function toolClasses(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $stmt = $this->db->prepare(
            "SELECT c.name AS course, c.nameShort AS courseShort, cc.nameShort AS class
             FROM gibbonCourseClassPerson ccp
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=ccp.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             WHERE ccp.gibbonPersonID=:p AND ccp.role='Student' AND c.gibbonSchoolYearID=:y
             ORDER BY c.name LIMIT 40"
        );
        $stmt->execute(['p' => $sid, 'y' => $this->currentYearID()]);
        return ['classes' => $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []];
    }

    private function toolAttendance(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $days = (int) ($args['days'] ?? 30);
        // One status per day: the most recent log for that date.
        $stmt = $this->db->prepare(
            "SELECT l.date, l.type FROM gibbonAttendanceLogPerson l
             WHERE l.gibbonPersonID=:p AND l.date >= DATE_SUB(CURDATE(), INTERVAL $days DAY)
               AND l.gibbonAttendanceLogPersonID = (
                    SELECT MAX(l2.gibbonAttendanceLogPersonID) FROM gibbonAttendanceLogPerson l2
                    WHERE l2.gibbonPersonID=l.gibbonPersonID AND l2.date=l.date)
             ORDER BY l.date DESC"
        );
        $stmt->execute(['p' => $sid]);
        $present = $late = $absent = 0;
        $absences = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $type = (string) $row['type'];
            if (stripos($type, 'Absent') === 0 || stripos($type, 'Left') === 0) {
                $absent++;
                if (count($absences) < 10) {
                    $absences[] = $row['date'];
                }
            } elseif (stripos($type, 'Present - Late') === 0) {
                $late++;
                $present++;
            } else {
                $present++;
            }
        }
        $sessions = $present + $absent;
        return [
            'window_days' => $days,
            'days_recorded' => $sessions,
            'present' => $present,
            'late' => $late,
            'absent' => $absent,
            'attendance_rate_percent' => $sessions > 0 ? (int) round(100 * $present / $sessions) : null,
            'latest_absence_dates' => $absences,
        ];
    }

    private function toolInvoices(array $who, array $args): array
    {
        if ($who['role'] === self::ROLE_STUDENT && $this->setting('assistantStudentsSeeFees', 'N') !== 'Y') {
            return ['error' => 'not_permitted'];
        }
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $stmt = $this->db->prepare(
            "SELECT i.gibbonFinanceInvoiceID, i.status, i.invoiceIssueDate, i.invoiceDueDate, i.paidAmount,
                    (SELECT COALESCE(SUM(f.fee),0) FROM gibbonFinanceInvoiceFee f WHERE f.gibbonFinanceInvoiceID=i.gibbonFinanceInvoiceID) AS total
             FROM gibbonFinanceInvoice i
             JOIN gibbonFinanceInvoicee ie ON ie.gibbonFinanceInvoiceeID=i.gibbonFinanceInvoiceeID
             WHERE ie.gibbonPersonID=:p AND i.gibbonSchoolYearID=:y AND i.status IN ('Issued','Paid','Paid - Partial','Refunded')
             ORDER BY i.invoiceDueDate DESC LIMIT 20"
        );
        $stmt->execute(['p' => $sid, 'y' => $this->currentYearID()]);
        $rows = [];
        $outstanding = 0.0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $balance = max(0.0, (float) $r['total'] - (float) ($r['paidAmount'] ?? 0));
            if (in_array($r['status'], ['Issued', 'Paid - Partial'], true)) {
                $outstanding += $balance;
            }
            $rows[] = ['status' => $r['status'], 'issued' => $r['invoiceIssueDate'], 'due' => $r['invoiceDueDate'],
                'total' => number_format((float) $r['total'], 2, '.', ''), 'paid' => number_format((float) ($r['paidAmount'] ?? 0), 2, '.', ''),
                'balance' => number_format($balance, 2, '.', '')];
        }
        return ['invoices' => $rows, 'invoice_count' => count($rows), 'outstanding_total' => number_format($outstanding, 2, '.', '')];
    }

    private function toolOverview(array $who, array $args): array
    {
        $y = $this->currentYearID();
        $one = function (string $sql, array $params = []) {
            $s = $this->db->prepare($sql);
            $s->execute($params);
            return $s->fetchColumn();
        };
        $students = (int) $one(
            "SELECT COUNT(*) FROM gibbonStudentEnrolment se JOIN gibbonPerson p ON p.gibbonPersonID=se.gibbonPersonID
             WHERE se.gibbonSchoolYearID=:y AND p.status='Full'",
            ['y' => $y]
        );
        $withoutParent = (int) $one(
            "SELECT COUNT(*) FROM gibbonStudentEnrolment se JOIN gibbonPerson p ON p.gibbonPersonID=se.gibbonPersonID
             WHERE se.gibbonSchoolYearID=:y AND p.status='Full' AND NOT EXISTS (
                 SELECT 1 FROM gibbonFamilyChild fc JOIN gibbonFamilyAdult fa ON fa.gibbonFamilyID=fc.gibbonFamilyID
                 WHERE fc.gibbonPersonID=p.gibbonPersonID)",
            ['y' => $y]
        );
        $att = $this->db->query(
            "SELECT l.type FROM gibbonAttendanceLogPerson l WHERE l.date=CURDATE() AND l.gibbonAttendanceLogPersonID=(
                SELECT MAX(l2.gibbonAttendanceLogPersonID) FROM gibbonAttendanceLogPerson l2 WHERE l2.gibbonPersonID=l.gibbonPersonID AND l2.date=l.date)"
        )->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        $absent = count(array_filter($att, fn($t) => stripos((string) $t, 'Absent') === 0 || stripos((string) $t, 'Left') === 0));
        $inv = $this->db->prepare(
            "SELECT i.status, COUNT(*) n FROM gibbonFinanceInvoice i WHERE i.gibbonSchoolYearID=:y GROUP BY i.status"
        );
        $inv->execute(['y' => $y]);
        $byStatus = [];
        foreach ($inv->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }
        return [
            'scope' => 'whole school, current year',
            'active_students' => $students,
            'students_without_parent' => $withoutParent,
            'attendance_today' => ['recorded' => count($att), 'absent' => $absent],
            'invoices_by_status' => $byStatus,
        ];
    }

    private function toolFindStudent(array $who, array $args): array
    {
        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $args['name']);
        $stmt = $this->db->prepare(
            "SELECT p.preferredName, p.surname, yg.name AS yearGroup, fg.name AS formGroup
             FROM gibbonPerson p
             JOIN gibbonStudentEnrolment se ON se.gibbonPersonID=p.gibbonPersonID AND se.gibbonSchoolYearID=:y
             LEFT JOIN gibbonYearGroup yg ON yg.gibbonYearGroupID=se.gibbonYearGroupID
             LEFT JOIN gibbonFormGroup fg ON fg.gibbonFormGroupID=se.gibbonFormGroupID
             WHERE p.status='Full' AND (p.preferredName LIKE :t1 OR p.surname LIKE :t2 OR p.firstName LIKE :t3)
             ORDER BY p.surname, p.preferredName LIMIT 11"
        );
        $like = '%' . $term . '%';
        $stmt->execute(['y' => $this->currentYearID(), 't1' => $like, 't2' => $like, 't3' => $like]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $more = count($rows) > 10;
        $rows = array_slice($rows, 0, 10);
        return ['matches' => array_map(fn($r) => [
            'name' => $r['preferredName'] . ' ' . $r['surname'], 'year_group' => (string) $r['yearGroup'], 'form_group' => (string) $r['formGroup'],
        ], $rows), 'more_not_shown' => $more];
    }
}
