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

    /** 'api' = external client with a token; 'chat' = the in-site assistant (own switch, own message limit). */
    private $channel;

    public function __construct(\PDO $connection2, string $channel = 'api')
    {
        $this->db = $connection2;
        $this->channel = $channel === 'chat' ? 'chat' : 'api';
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
        return $this->setting($this->channel === 'chat' ? 'assistantChatEnabled' : 'assistantApiEnabled', 'N') === 'Y';
    }

    public function setting_public(string $name, string $default = ''): string
    {
        return $this->setting($name, $default);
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
        $named = ['type' => 'string', 'required' => true, 'maxlen' => 60, 'description' => 'The student, by first name and/or surname'];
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
            'my_timetable' => ['The lessons coming up on the timetable: day, period, time, course, class and room.', $both, [
                'child' => $child,
                'days' => ['type' => 'integer', 'required' => false, 'default' => 5, 'min' => 1, 'max' => 14, 'description' => 'How many days ahead, starting today'],
            ], 'toolTimetable'],
            'my_lessons' => ['Lesson plans around today: date, class, lesson name and summary (what is taught).', $both, [
                'child' => $child,
                'days_back' => ['type' => 'integer', 'required' => false, 'default' => 7, 'min' => 0, 'max' => 30, 'description' => 'Days in the past'],
                'days_ahead' => ['type' => 'integer', 'required' => false, 'default' => 7, 'min' => 0, 'max' => 30, 'description' => 'Days ahead'],
            ], 'toolLessons'],
            'my_homework' => ['Homework set in lessons: class, lesson, due date, details and whether it is overdue.', $both, [
                'child' => $child,
                'days' => ['type' => 'integer', 'required' => false, 'default' => 14, 'min' => 1, 'max' => 60, 'description' => 'How many days ahead to look (recent overdue work is included)'],
            ], 'toolHomework'],
            'search_lessons' => ['Search the text of lesson plans (name, summary, description) for a topic or word and return short excerpts with the class and lesson name.', [self::ROLE_STUDENT, self::ROLE_PARENT, self::ROLE_ADMIN], [
                'child' => $child,
                'query' => ['type' => 'string', 'required' => true, 'maxlen' => 100, 'description' => 'The topic or words to look for'],
            ], 'toolSearchLessons'],
            'my_marks' => ['Published marks from the markbook: class, assessment, attainment, effort and teacher comment.', $both, [
                'child' => $child,
                'course' => ['type' => 'string', 'required' => false, 'maxlen' => 60, 'description' => 'Only this course, by part of its name'],
            ], 'toolMarks'],
            'school_calendar' => ['School terms and special days (closures, timing changes) in the coming days.', [self::ROLE_STUDENT, self::ROLE_PARENT, self::ROLE_ADMIN], [
                'days' => ['type' => 'integer', 'required' => false, 'default' => 60, 'min' => 1, 'max' => 180, 'description' => 'How many days ahead'],
            ], 'toolCalendar'],
            'student_summary' => ['One named student: form group, classes, attendance, fees outstanding and how many marks are published.', [self::ROLE_ADMIN], [
                'student' => $named,
            ], 'toolStudentSummary'],
            'student_marks' => ['Published marks of one named student.', [self::ROLE_ADMIN], [
                'student' => $named,
                'course' => ['type' => 'string', 'required' => false, 'maxlen' => 60, 'description' => 'Only this course, by part of its name'],
            ], 'toolMarks'],
            'students_needing_attention' => ['Students with low attendance or overdue fees (up to 15), with the numbers.', [self::ROLE_ADMIN], [
                'days' => ['type' => 'integer', 'required' => false, 'default' => 30, 'min' => 7, 'max' => 90, 'description' => 'Attendance window in days'],
            ], 'toolAttention'],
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
        if ($this->channel === 'api' && !$this->withinLimit($personID)) {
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

    /** Chat messages this person has sent in the last hour (audit rows with tool 'chat'). */
    public function chatMessagesLastHour(int $personID): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM kreckApiLog WHERE gibbonPersonID=:p AND tool='chat' AND calledAt > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $stmt->execute(['p' => $personID]);
        return (int) $stmt->fetchColumn();
    }

    /** One content-free audit row per chat message. */
    public function logChat(int $personID, bool $ok): void
    {
        $this->audit($personID, 'chat', $ok);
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
        if ($who['role'] === self::ROLE_ADMIN) {
            return $this->namedStudent((string) ($args['student'] ?? ''));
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
            $out[in_array($error, ['choose_student', 'unknown_student'], true) ? 'matches' : 'children'] = $names;
        }
        return $out;
    }

    /** Admin: one active student from words of their name. @return array [studentID|null, error|null, names[]|null] */
    private function namedStudent(string $text): array
    {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}\'-]+/u', mb_strtolower($text)), fn($w) => mb_strlen($w) >= 2));
        if (!$words) {
            return [null, 'unknown_student', null];
        }
        $where = [];
        $params = ['y' => $this->currentYearID()];
        foreach (array_slice($words, 0, 4) as $i => $w) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
            $where[] = "(LOWER(p.preferredName) LIKE :a$i OR LOWER(p.surname) LIKE :b$i OR LOWER(p.firstName) LIKE :c$i)";
            $params["a$i"] = $params["b$i"] = $params["c$i"] = $like;
        }
        $stmt = $this->db->prepare(
            "SELECT p.gibbonPersonID, p.preferredName, p.surname, fg.name AS formGroup
             FROM gibbonPerson p
             JOIN gibbonStudentEnrolment se ON se.gibbonPersonID=p.gibbonPersonID AND se.gibbonSchoolYearID=:y
             LEFT JOIN gibbonFormGroup fg ON fg.gibbonFormGroupID=se.gibbonFormGroupID
             WHERE p.status='Full' AND " . implode(' AND ', $where) . "
             ORDER BY p.surname, p.preferredName LIMIT 6"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        if (count($rows) === 1) {
            return [(int) $rows[0]['gibbonPersonID'], null, null];
        }
        if (!$rows) {
            return [null, 'unknown_student', null];
        }
        return [null, 'choose_student', array_map(fn($r) => trim($r['preferredName'] . ' ' . $r['surname'] . ($r['formGroup'] ? ' (' . $r['formGroup'] . ')' : '')), array_slice($rows, 0, 5))];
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

    // ---- Lessons, timetable, homework, marks, calendar ------------------------------------------

    /** Which "viewable" flag applies to this asker (students and parents only see what teachers published to them). */
    private function viewFlag(array $who): ?string
    {
        if ($who['role'] === self::ROLE_STUDENT) {
            return 'viewableStudents';
        }
        if ($who['role'] === self::ROLE_PARENT) {
            return 'viewableParents';
        }
        return null; // admin: no audience flag, but teacher notes are still never returned
    }

    /** Class ids of the student in the current school year. */
    private function classIdsOf(int $studentID): array
    {
        $stmt = $this->db->prepare(
            "SELECT cc.gibbonCourseClassID
             FROM gibbonCourseClassPerson ccp
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=ccp.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             WHERE ccp.gibbonPersonID=:p AND ccp.role='Student' AND c.gibbonSchoolYearID=:y"
        );
        $stmt->execute(['p' => $studentID, 'y' => $this->currentYearID()]);
        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    private function inList(array $ids): string
    {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }

    private function clip(?string $text, int $max): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : $t;
    }

    private function toolTimetable(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $classes = $this->classIdsOf($sid);
        if (!$classes) {
            return ['days' => [], 'note' => 'not_in_any_class'];
        }
        $days = (int) ($args['days'] ?? 5);
        $stmt = $this->db->prepare(
            "SELECT dd.date, d.name AS dayName, cr.name AS period, cr.timeStart, cr.timeEnd,
                    c.name AS course, cc.nameShort AS class, sp.name AS room
             FROM gibbonTTDayDate dd
             JOIN gibbonTTDay d ON d.gibbonTTDayID=dd.gibbonTTDayID
             JOIN gibbonTTDayRowClass rc ON rc.gibbonTTDayID=dd.gibbonTTDayID
             JOIN gibbonTTColumnRow cr ON cr.gibbonTTColumnRowID=rc.gibbonTTColumnRowID
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=rc.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             LEFT JOIN gibbonSpace sp ON sp.gibbonSpaceID=rc.gibbonSpaceID
             WHERE rc.gibbonCourseClassID IN (" . $this->inList($classes) . ")
               AND dd.date >= CURDATE() AND dd.date < DATE_ADD(CURDATE(), INTERVAL $days DAY)
             ORDER BY dd.date, cr.timeStart LIMIT 80"
        );
        $stmt->execute();
        $byDay = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $byDay[$r['date']]['date'] = $r['date'];
            $byDay[$r['date']]['weekday'] = date('l', strtotime($r['date']));
            $byDay[$r['date']]['periods'][] = [
                'period' => $r['period'], 'start' => substr($r['timeStart'], 0, 5), 'end' => substr($r['timeEnd'], 0, 5),
                'course' => $r['course'], 'class' => $r['class'], 'room' => (string) $r['room'],
            ];
        }
        return ['from' => date('Y-m-d'), 'days' => array_values($byDay)];
    }

    private function toolLessons(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $classes = $this->classIdsOf($sid);
        if (!$classes) {
            return ['lessons' => [], 'note' => 'not_in_any_class'];
        }
        $back = (int) ($args['days_back'] ?? 7);
        $ahead = (int) ($args['days_ahead'] ?? 7);
        $flag = $this->viewFlag($who);
        $stmt = $this->db->prepare(
            "SELECT pe.date, pe.timeStart, pe.name, pe.summary, c.name AS course, cc.nameShort AS class,
                    (LENGTH(TRIM(COALESCE(pe.description,''))) > 0) AS hasDetails
             FROM gibbonPlannerEntry pe
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=pe.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             WHERE pe.gibbonCourseClassID IN (" . $this->inList($classes) . ")
               AND pe.date BETWEEN DATE_SUB(CURDATE(), INTERVAL $back DAY) AND DATE_ADD(CURDATE(), INTERVAL $ahead DAY)" .
            ($flag ? " AND pe.$flag='Y'" : '') . "
             ORDER BY pe.date, pe.timeStart LIMIT 25"
        );
        $stmt->execute();
        return ['lessons' => array_map(fn($r) => [
            'date' => $r['date'], 'time' => substr((string) $r['timeStart'], 0, 5), 'course' => $r['course'], 'class' => $r['class'],
            'lesson' => $r['name'], 'summary' => $this->clip($r['summary'], 300), 'has_more_detail' => (bool) $r['hasDetails'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC))];
    }

    private function toolHomework(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $classes = $this->classIdsOf($sid);
        if (!$classes) {
            return ['homework' => [], 'note' => 'not_in_any_class'];
        }
        $days = (int) ($args['days'] ?? 14);
        $flag = $this->viewFlag($who);
        $stmt = $this->db->prepare(
            "SELECT pe.gibbonPlannerEntryID, pe.name, pe.homeworkDueDateTime, pe.homeworkDetails, c.name AS course, cc.nameShort AS class,
                    (SELECT COUNT(*) FROM gibbonPlannerEntryHomework h WHERE h.gibbonPlannerEntryID=pe.gibbonPlannerEntryID AND h.gibbonPersonID=:s) AS handedIn
             FROM gibbonPlannerEntry pe
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=pe.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             WHERE pe.gibbonCourseClassID IN (" . $this->inList($classes) . ") AND pe.homework='Y'
               AND pe.homeworkDueDateTime BETWEEN DATE_SUB(NOW(), INTERVAL 7 DAY) AND DATE_ADD(NOW(), INTERVAL $days DAY)" .
            ($flag ? " AND pe.$flag='Y'" : '') . "
             ORDER BY pe.homeworkDueDateTime LIMIT 25"
        );
        $stmt->execute(['s' => $sid]);
        $now = date('Y-m-d H:i:s');
        return ['homework' => array_map(fn($r) => [
            'course' => $r['course'], 'class' => $r['class'], 'lesson' => $r['name'], 'due' => $r['homeworkDueDateTime'],
            'details' => $this->clip($r['homeworkDetails'], 400),
            'overdue' => $r['homeworkDueDateTime'] < $now && !(int) $r['handedIn'], 'handed_in' => (int) $r['handedIn'] > 0,
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC))];
    }

    private const STOPWORDS = ['the', 'and', 'for', 'what', 'was', 'were', 'are', 'about', 'with', 'that', 'this', 'from', 'have', 'has',
        'how', 'does', 'did', 'can', 'you', 'tell', 'explain', 'lesson', 'lessons', 'class', 'learn', 'learned', 'learnt', 'taught', 'teach',
        'please', 'me', 'my', 'our', 'any', 'into', 'who', 'when', 'where', 'why', 'which', 'some', 'there', 'their'];

    private function toolSearchLessons(array $who, array $args): array
    {
        $flag = $this->viewFlag($who);
        $classFilter = '';
        if ($who['role'] !== self::ROLE_ADMIN) {
            [$sid, $err, $names] = $this->subject($who, $args);
            if ($sid === null) {
                return $this->subjectError($err, $names);
            }
            $classes = $this->classIdsOf($sid);
            if (!$classes) {
                return ['results' => [], 'note' => 'not_in_any_class'];
            }
            $classFilter = ' AND pe.gibbonCourseClassID IN (' . $this->inList($classes) . ')';
        }
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $args['query'])) as $w) {
            if (mb_strlen($w) >= 3 && !in_array($w, self::STOPWORDS, true)) {
                $words[$w] = true;
            }
        }
        $words = array_slice(array_keys($words), 0, 6);
        if (!$words) {
            return ['results' => [], 'note' => 'no_search_words'];
        }
        $or = [];
        $params = ['y' => $this->currentYearID()];
        foreach ($words as $i => $w) {
            $or[] = "(LOWER(pe.name) LIKE :w$i OR LOWER(pe.summary) LIKE :w$i OR LOWER(pe.description) LIKE :w$i)";
            $params["w$i"] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $w) . '%';
        }
        // teachersNotes is deliberately never selected.
        $stmt = $this->db->prepare(
            "SELECT pe.date, pe.name, pe.summary, pe.description, c.name AS course, cc.nameShort AS class
             FROM gibbonPlannerEntry pe
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=pe.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID AND c.gibbonSchoolYearID=:y
             WHERE (" . implode(' OR ', $or) . ")$classFilter" . ($flag ? " AND pe.$flag='Y'" : '') . "
             ORDER BY pe.date DESC LIMIT 150"
        );
        $stmt->execute($params);
        $scored = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $name = mb_strtolower($r['name']);
            $sum = mb_strtolower((string) $r['summary']);
            $body = mb_strtolower($this->clip($r['description'], 20000));
            $score = 0;
            $first = null;
            foreach ($words as $w) {
                $score += 3 * substr_count($name, $w) + 2 * substr_count($sum, $w) + min(5, substr_count($body, $w));
                if ($first === null && ($p = mb_strpos($body, $w)) !== false) {
                    $first = $p;
                }
            }
            if ($score > 0) {
                $bodyText = $this->clip($r['description'], 20000);
                $start = $first === null ? 0 : max(0, $first - 150);
                $snippet = $first === null ? $this->clip($r['summary'], 600) : $this->clip(mb_substr($bodyText, $start, 700), 600);
                $scored[] = [$score, ['course' => $r['course'], 'class' => $r['class'], 'lesson' => $r['name'], 'date' => $r['date'], 'excerpt' => $snippet]];
            }
        }
        usort($scored, fn($a, $b) => $b[0] <=> $a[0]);
        return ['results' => array_map(fn($x) => $x[1], array_slice($scored, 0, 5)), 'searched_for' => $words];
    }

    private function toolMarks(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $flag = $this->viewFlag($who);
        $params = ['s' => $sid, 'y' => $this->currentYearID()];
        $course = '';
        if (!empty($args['course'])) {
            $course = ' AND c.name LIKE :c';
            $params['c'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $args['course']) . '%';
        }
        // Only finished columns the teacher has made visible to this audience (admins: finished columns).
        $stmt = $this->db->prepare(
            "SELECT mc.name, mc.type, mc.date, mc.attainment, mc.effort, mc.comment AS commentOn,
                    c.name AS course, cc.nameShort AS class,
                    me.attainmentValue, me.attainmentDescriptor, me.effortValue, me.effortDescriptor, me.comment
             FROM gibbonMarkbookEntry me
             JOIN gibbonMarkbookColumn mc ON mc.gibbonMarkbookColumnID=me.gibbonMarkbookColumnID
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=mc.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID AND c.gibbonSchoolYearID=:y
             WHERE me.gibbonPersonIDStudent=:s AND mc.complete='Y'" . ($flag ? " AND mc.$flag='Y'" : '') . "$course
             ORDER BY mc.completeDate DESC, mc.date DESC LIMIT 40"
        );
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $row = ['course' => $r['course'], 'class' => $r['class'], 'assessment' => $r['name'], 'type' => (string) $r['type'], 'date' => $r['date']];
            if ($r['attainment'] === 'Y' && ($r['attainmentValue'] ?? '') !== '') {
                $row['attainment'] = trim($r['attainmentValue'] . ' ' . ($r['attainmentDescriptor'] ?? ''));
            }
            if ($r['effort'] === 'Y' && ($r['effortValue'] ?? '') !== '') {
                $row['effort'] = trim($r['effortValue'] . ' ' . ($r['effortDescriptor'] ?? ''));
            }
            if ($r['commentOn'] === 'Y' && trim((string) $r['comment']) !== '') {
                $row['teacher_comment'] = $this->clip($r['comment'], 300);
            }
            if (count($row) > 5) {
                $rows[] = $row;
            }
        }
        return ['marks' => $rows, 'count' => count($rows)];
    }

    private function toolCalendar(array $who, array $args): array
    {
        $days = (int) ($args['days'] ?? 60);
        $y = $this->currentYearID();
        $t = $this->db->prepare("SELECT name, firstDay, lastDay FROM gibbonSchoolYearTerm WHERE gibbonSchoolYearID=:y ORDER BY sequenceNumber");
        $t->execute(['y' => $y]);
        $s = $this->db->prepare(
            "SELECT sd.date, sd.type, sd.name, sd.description, sd.schoolStart, sd.schoolEnd
             FROM gibbonSchoolYearSpecialDay sd
             JOIN gibbonSchoolYearTerm t ON t.gibbonSchoolYearTermID=sd.gibbonSchoolYearTermID
             WHERE t.gibbonSchoolYearID=:y AND sd.date >= CURDATE() AND sd.date < DATE_ADD(CURDATE(), INTERVAL $days DAY)
             ORDER BY sd.date LIMIT 30"
        );
        $s->execute(['y' => $y]);
        return [
            'terms' => $t->fetchAll(\PDO::FETCH_ASSOC),
            'special_days' => array_map(fn($r) => array_filter([
                'date' => $r['date'], 'type' => $r['type'], 'name' => $r['name'], 'description' => $this->clip($r['description'], 160),
                'school_start' => $r['type'] === 'Timing Change' ? substr((string) $r['schoolStart'], 0, 5) : null,
                'school_end' => $r['type'] === 'Timing Change' ? substr((string) $r['schoolEnd'], 0, 5) : null,
            ], fn($v) => $v !== null && $v !== ''), $s->fetchAll(\PDO::FETCH_ASSOC)),
            'today' => date('Y-m-d'),
        ];
    }

    private function toolStudentSummary(array $who, array $args): array
    {
        [$sid, $err, $names] = $this->subject($who, $args);
        if ($sid === null) {
            return $this->subjectError($err, $names);
        }
        $profile = $this->toolProfileFor($sid);
        $classes = $this->toolClassesFor($sid);
        $att = $this->attendanceFor($sid, 30);
        $marks = $this->toolMarks($who, $args);
        $fees = $this->outstandingFor($sid);
        return [
            'student' => $profile['name'], 'year_group' => $profile['year_group'], 'form_group' => $profile['form_group'],
            'classes' => array_map(fn($c) => $c['course'], $classes),
            'attendance_last_30_days' => ['present' => $att['present'], 'absent' => $att['absent'], 'rate_percent' => $att['rate']],
            'fees_outstanding' => $fees['outstanding'], 'overdue_invoices' => $fees['overdue'],
            'published_marks' => $marks['count'] ?? 0,
        ];
    }

    private function toolProfileFor(int $sid): array
    {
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

    private function toolClassesFor(int $sid): array
    {
        $stmt = $this->db->prepare(
            "SELECT c.name AS course, cc.nameShort AS class
             FROM gibbonCourseClassPerson ccp
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=ccp.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             WHERE ccp.gibbonPersonID=:p AND ccp.role='Student' AND c.gibbonSchoolYearID=:y ORDER BY c.name LIMIT 40"
        );
        $stmt->execute(['p' => $sid, 'y' => $this->currentYearID()]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array [present, absent, rate|null] over the window (latest status per day). */
    private function attendanceFor(int $sid, int $days): array
    {
        $stmt = $this->db->prepare(
            "SELECT l.type FROM gibbonAttendanceLogPerson l
             WHERE l.gibbonPersonID=:p AND l.date >= DATE_SUB(CURDATE(), INTERVAL $days DAY)
               AND l.gibbonAttendanceLogPersonID=(SELECT MAX(l2.gibbonAttendanceLogPersonID) FROM gibbonAttendanceLogPerson l2
                    WHERE l2.gibbonPersonID=l.gibbonPersonID AND l2.date=l.date)"
        );
        $stmt->execute(['p' => $sid]);
        $present = $absent = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $type) {
            if (stripos((string) $type, 'Absent') === 0 || stripos((string) $type, 'Left') === 0) {
                $absent++;
            } else {
                $present++;
            }
        }
        $n = $present + $absent;
        return ['present' => $present, 'absent' => $absent, 'rate' => $n > 0 ? (int) round(100 * $present / $n) : null];
    }

    /** @return array ['outstanding' => '0.00', 'overdue' => int] */
    private function outstandingFor(int $sid): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.status, i.invoiceDueDate, i.paidAmount,
                    (SELECT COALESCE(SUM(f.fee),0) FROM gibbonFinanceInvoiceFee f WHERE f.gibbonFinanceInvoiceID=i.gibbonFinanceInvoiceID) AS total
             FROM gibbonFinanceInvoice i
             JOIN gibbonFinanceInvoicee ie ON ie.gibbonFinanceInvoiceeID=i.gibbonFinanceInvoiceeID
             WHERE ie.gibbonPersonID=:p AND i.gibbonSchoolYearID=:y AND i.status IN ('Issued','Paid - Partial')"
        );
        $stmt->execute(['p' => $sid, 'y' => $this->currentYearID()]);
        $sum = 0.0;
        $overdue = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $bal = max(0.0, (float) $r['total'] - (float) ($r['paidAmount'] ?? 0));
            $sum += $bal;
            if ($bal > 0 && $r['invoiceDueDate'] < date('Y-m-d')) {
                $overdue++;
            }
        }
        return ['outstanding' => number_format($sum, 2, '.', ''), 'overdue' => $overdue];
    }

    private function toolAttention(array $who, array $args): array
    {
        $days = (int) ($args['days'] ?? 30);
        $y = $this->currentYearID();
        $stmt = $this->db->prepare(
            "SELECT p.gibbonPersonID, p.preferredName, p.surname, fg.name AS formGroup
             FROM gibbonStudentEnrolment se
             JOIN gibbonPerson p ON p.gibbonPersonID=se.gibbonPersonID AND p.status='Full'
             LEFT JOIN gibbonFormGroup fg ON fg.gibbonFormGroupID=se.gibbonFormGroupID
             WHERE se.gibbonSchoolYearID=:y"
        );
        $stmt->execute(['y' => $y]);
        $students = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $students[(int) $r['gibbonPersonID']] = $r;
        }
        $logs = $this->db->query(
            "SELECT l.gibbonPersonID, l.type FROM gibbonAttendanceLogPerson l
             WHERE l.date >= DATE_SUB(CURDATE(), INTERVAL $days DAY)
               AND l.gibbonAttendanceLogPersonID=(SELECT MAX(l2.gibbonAttendanceLogPersonID) FROM gibbonAttendanceLogPerson l2
                    WHERE l2.gibbonPersonID=l.gibbonPersonID AND l2.date=l.date)"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $att = [];
        foreach ($logs as $l) {
            $id = (int) $l['gibbonPersonID'];
            $att[$id]['n'] = ($att[$id]['n'] ?? 0) + 1;
            if (stripos((string) $l['type'], 'Absent') === 0 || stripos((string) $l['type'], 'Left') === 0) {
                $att[$id]['abs'] = ($att[$id]['abs'] ?? 0) + 1;
            }
        }
        $owed = [];
        $q = $this->db->prepare(
            "SELECT ie.gibbonPersonID, COUNT(*) AS n,
                    SUM(GREATEST(0, (SELECT COALESCE(SUM(f.fee),0) FROM gibbonFinanceInvoiceFee f WHERE f.gibbonFinanceInvoiceID=i.gibbonFinanceInvoiceID) - COALESCE(i.paidAmount,0))) AS owed
             FROM gibbonFinanceInvoice i
             JOIN gibbonFinanceInvoicee ie ON ie.gibbonFinanceInvoiceeID=i.gibbonFinanceInvoiceeID
             WHERE i.gibbonSchoolYearID=:y AND i.status IN ('Issued','Paid - Partial') AND i.invoiceDueDate < CURDATE()
             GROUP BY ie.gibbonPersonID"
        );
        $q->execute(['y' => $y]);
        foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $owed[(int) $r['gibbonPersonID']] = $r;
        }
        $flag = [];
        foreach ($students as $id => $s) {
            $a = $att[$id] ?? null;
            $rate = $a && $a['n'] >= 3 ? (int) round(100 * (($a['n'] - ($a['abs'] ?? 0)) / $a['n'])) : null;
            $low = $rate !== null && $rate < 85;
            $o = $owed[$id] ?? null;
            if ($low || ($o && (float) $o['owed'] > 0)) {
                $flag[] = [($low ? 100 - $rate : 0) + ($o ? 20 : 0), array_filter([
                    'name' => $s['preferredName'] . ' ' . $s['surname'], 'form_group' => (string) $s['formGroup'],
                    'attendance_rate_percent' => $low ? $rate : null,
                    'overdue_invoices' => $o ? (int) $o['n'] : null,
                    'overdue_amount' => $o ? number_format((float) $o['owed'], 2, '.', '') : null,
                ], fn($v) => $v !== null && $v !== '')];
            }
        }
        usort($flag, fn($a, $b) => $b[0] <=> $a[0]);
        return ['window_days' => $days, 'rule' => 'attendance below 85% (3+ days recorded) or overdue invoices',
            'total_flagged' => count($flag), 'students' => array_map(fn($x) => $x[1], array_slice($flag, 0, 15))];
    }
}
