<?php
/**
 * Assistant API for an external AI client: per-user tokens, role resolution, and — above all — that each caller
 * can only ever read their own data (a student), or their own linked children (a parent).
 */

require_once __DIR__ . '/../src/AssistantApi.php';

const KT_API_TABLES = [
    'kreckApiToken' => 'kreckApiTokenID',
    'kreckApiLog' => 'kreckApiLogID',
    'gibbonFinanceInvoiceFee' => 'gibbonFinanceInvoiceFeeID',
    'gibbonFinanceInvoice' => 'gibbonFinanceInvoiceID',
    'gibbonFinanceInvoicee' => 'gibbonFinanceInvoiceeID',
    'gibbonAttendanceLogPerson' => 'gibbonAttendanceLogPersonID',
];

function kt_api(): KreckAssistantApi {
    return new KreckAssistantApi(kt_pdo());
}

function kt_api_setting(string $name, string $value): void {
    $old = kt_pdo()->query("SELECT value FROM gibbonSetting WHERE scope='Kreck Bridge' AND name=" . kt_pdo()->quote($name))->fetchColumn();
    kt_pdo()->prepare("UPDATE gibbonSetting SET value=:v WHERE scope='Kreck Bridge' AND name=:n")->execute(['v' => $value, 'n' => $name]);
    kt_cleanup(function () use ($name, $old) {
        kt_pdo()->prepare("UPDATE gibbonSetting SET value=:v WHERE scope='Kreck Bridge' AND name=:n")->execute(['v' => $old === false ? '' : $old, 'n' => $name]);
    });
}

/** Two unrelated parent/child pairs (parent has childDataAccess='Y', child is enrolled this year). */
function kt_api_pairs(): array {
    $rows = kt_pdo()->query(
        "SELECT fa.gibbonPersonID AS parent, fc.gibbonPersonID AS child
         FROM gibbonFamilyAdult fa JOIN gibbonFamilyChild fc ON fc.gibbonFamilyID=fa.gibbonFamilyID
         JOIN gibbonStudentEnrolment se ON se.gibbonPersonID=fc.gibbonPersonID
         JOIN gibbonSchoolYear sy ON sy.gibbonSchoolYearID=se.gibbonSchoolYearID AND sy.status='Current'
         JOIN gibbonPerson pp ON pp.gibbonPersonID=fa.gibbonPersonID AND pp.status='Full' AND pp.canLogin='Y'
         JOIN gibbonPerson cp ON cp.gibbonPersonID=fc.gibbonPersonID AND cp.status='Full' AND cp.canLogin='Y'
         WHERE fa.childDataAccess='Y'
           AND (SELECT COUNT(*) FROM gibbonFamilyChild x WHERE x.gibbonFamilyID=fa.gibbonFamilyID)=1
         ORDER BY fa.gibbonFamilyID LIMIT 60"
    )->fetchAll(\PDO::FETCH_ASSOC);
    $a = $rows[0] ?? null;
    $b = null;
    foreach ($rows as $r) {
        if ($a && $r['child'] != $a['child'] && $r['parent'] != $a['parent']) {
            $b = $r;
            break;
        }
    }
    if (!$a || !$b) {
        kt_skip('need two unrelated linked parent/child pairs');
    }
    return [$a, $b];
}

function kt_api_person(string $roleID): int {
    $id = kt_pdo()->prepare("SELECT gibbonPersonID FROM gibbonPerson WHERE gibbonRoleIDPrimary=:r AND status='Full' AND canLogin='Y' ORDER BY gibbonPersonID LIMIT 1");
    $id->execute(['r' => $roleID]);
    $v = $id->fetchColumn();
    if (!$v) {
        kt_skip("no active person with role $roleID");
    }
    return (int) $v;
}

kt_test('assistantApi.refuses everything until the site switches it on', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'N');
    [$a] = kt_api_pairs();
    $api = kt_api();
    kt_eq('disabled', $api->listTools((int) $a['child'])['error'], 'tools refused');
    kt_eq('disabled', $api->runTool((int) $a['child'], 'my_profile', '{}')['error'], 'run refused');
});

kt_test('assistantApi.tokens: only the hash is stored, and revoked / expired / junk tokens are rejected', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    [$a] = kt_api_pairs();
    $api = kt_api();
    $token = $api->createToken((int) $a['child'], 'test', 30);
    kt_assert(strpos($token, 'kat_') === 0, 'token has prefix');
    kt_eq((int) $a['child'], $api->personForToken($token), 'valid token resolves to its owner');
    $stored = kt_pdo()->query("SELECT GROUP_CONCAT(tokenHash) FROM kreckApiToken")->fetchColumn();
    kt_assert(strpos((string) $stored, $token) === false, 'plain token is not stored');
    kt_eq(0, $api->personForToken('kat_' . str_repeat('0', 48)), 'unknown token');
    kt_eq(0, $api->personForToken('not-a-token'), 'wrong prefix');
    kt_eq(0, $api->personForToken(str_repeat('a', 200)), 'oversize junk');
    kt_pdo()->exec("UPDATE kreckApiToken SET expires = DATE_SUB(NOW(), INTERVAL 1 DAY)");
    kt_eq(0, $api->personForToken($token), 'expired token');
    kt_pdo()->exec("UPDATE kreckApiToken SET expires = DATE_ADD(NOW(), INTERVAL 1 DAY)");
    kt_eq((int) $a['child'], $api->personForToken($token), 'valid again');
    $api->revokeTokens((int) $a['child']);
    kt_eq(0, $api->personForToken($token), 'revoked token');
});

kt_test('assistantApi.roles come from Gibbon: student, parent, admin; teachers are not served', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    [$a] = kt_api_pairs();
    $api = kt_api();
    kt_eq('student', $api->resolve((int) $a['child'])['role'], 'student');
    kt_eq('parent', $api->resolve((int) $a['parent'])['role'], 'parent');
    kt_eq('admin', $api->resolve(kt_api_person('001'))['role'], 'administrator');
    kt_eq('unserved', $api->resolve(kt_api_person('002'))['role'], 'teacher');
    kt_eq('none', $api->resolve(999999999)['role'], 'unknown person');
});

kt_test('assistantApi.each role is offered only its own tools', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a] = kt_api_pairs();
    $api = kt_api();
    $names = fn($id) => array_column($api->listTools($id)['tools'], 'name');
    $student = $names((int) $a['child']);
    kt_assert(in_array('my_profile', $student, true) && !in_array('school_overview', $student, true), 'student tools');
    kt_assert(!in_array('find_student', $student, true) && !in_array('my_children', $student, true), 'student has no admin/parent tools');
    $parent = $names((int) $a['parent']);
    kt_assert(in_array('my_children', $parent, true) && !in_array('school_overview', $parent, true), 'parent tools');
    $admin = $names(kt_api_person('001'));
    kt_assert(in_array('school_overview', $admin, true) && in_array('find_student', $admin, true), 'admin tools');
    kt_eq('role', $api->listTools(kt_api_person('002'))['error'], 'teacher not served');
    kt_eq('unknowntool', $api->runTool((int) $a['child'], 'school_overview', '{}')['error'], 'student cannot call admin tool');
    kt_eq('unknowntool', $api->runTool((int) $a['parent'], 'find_student', '{"name":"a"}')['error'], 'parent cannot call admin tool');
});

kt_test('assistantApi.a student only ever gets their own record, whatever arguments they send', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b] = kt_api_pairs();
    $api = kt_api();
    $mine = $api->runTool((int) $a['child'], 'my_profile', '{}');
    kt_assert($mine['success'], 'own profile works');
    $bName = kt_pdo()->query("SELECT preferredName FROM gibbonPerson WHERE gibbonPersonID=" . (int) $b['child'])->fetchColumn();
    $sneaky = $api->runTool((int) $a['child'], 'my_profile', json_encode(['child' => $bName, 'gibbonPersonID' => (int) $b['child']]));
    kt_eq($mine['result'], $sneaky['result'], 'extra arguments change nothing for a student');
});

kt_test('assistantApi.a parent sees linked children only', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b] = kt_api_pairs();
    $api = kt_api();
    $kids = $api->runTool((int) $a['parent'], 'my_children', '{}');
    kt_eq(1, count($kids['result']['children']), 'one linked child');
    kt_assert($api->runTool((int) $a['parent'], 'my_profile', '{}')['success'], 'single child is implied');
    $other = kt_pdo()->query("SELECT preferredName FROM gibbonPerson WHERE gibbonPersonID=" . (int) $b['child'])->fetchColumn();
    $out = $api->runTool((int) $a['parent'], 'my_profile', json_encode(['child' => $other]));
    kt_assert(!$out['success'], 'asking for someone else\'s child fails');
    kt_eq('unknown_child', $out['error'], 'unknown child');
    kt_assert(strpos(json_encode($out['result']), (string) $other . ' ') === false || count($out['result']['children'] ?? []) <= 1, 'no other child is revealed');
    // childDataAccess='N' removes the link for the API.
    kt_pdo()->prepare("UPDATE gibbonFamilyAdult SET childDataAccess='N' WHERE gibbonPersonID=:p")->execute(['p' => $a['parent']]);
    kt_cleanup(function () use ($a) {
        kt_pdo()->prepare("UPDATE gibbonFamilyAdult SET childDataAccess='Y' WHERE gibbonPersonID=:p")->execute(['p' => $a['parent']]);
    });
    kt_eq('no_children', $api->runTool((int) $a['parent'], 'my_profile', '{}')['error'], 'no data access, no children');
});

kt_test('assistantApi.attendance counts the latest status per day and nothing of other students', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b] = kt_api_pairs();
    $ins = kt_pdo()->prepare(
        "INSERT INTO gibbonAttendanceLogPerson (gibbonAttendanceCodeID, gibbonPersonID, direction, type, reason, context, comment, date, gibbonPersonIDTaker, timestampTaken)
         VALUES ((SELECT gibbonAttendanceCodeID FROM gibbonAttendanceCode WHERE name=:code), :p, :dir, :type, '', 'Person', '', :d, :p, NOW())"
    );
    $ins->execute(['code' => 'Present', 'p' => $a['child'], 'dir' => 'In', 'type' => 'Present', 'd' => date('Y-m-d', strtotime('-1 day'))]);
    $ins->execute(['code' => 'Absent', 'p' => $a['child'], 'dir' => 'Out', 'type' => 'Absent', 'd' => date('Y-m-d', strtotime('-2 day'))]);
    $ins->execute(['code' => 'Absent', 'p' => $b['child'], 'dir' => 'Out', 'type' => 'Absent', 'd' => date('Y-m-d', strtotime('-1 day'))]);
    $api = kt_api();
    $r = $api->runTool((int) $a['child'], 'my_attendance', '{"days":10}')['result'];
    kt_eq(1, $r['present'], 'one present day');
    kt_eq(1, $r['absent'], 'one absent day (the other child\'s absence is not counted)');
    kt_eq(50, $r['attendance_rate_percent'], 'rate');
    $viaParent = $api->runTool((int) $a['parent'], 'my_attendance', '{"days":10}')['result'];
    kt_eq($r, $viaParent, 'parent sees the same child record');
    kt_eq(1, $api->runTool((int) $a['child'], 'my_attendance', '{"days":99999}')['result']['window_days'] > 0 ? 1 : 0, 'days is clamped');
    kt_eq(90, $api->runTool((int) $a['child'], 'my_attendance', '{"days":99999}')['result']['window_days'], 'days capped at 90');
});

kt_test('assistantApi.invoices: parents yes, students only when the school allows it', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    kt_api_setting('assistantStudentsSeeFees', 'N');
    [$a, $b] = kt_api_pairs();
    $year = kt_pdo()->query("SELECT gibbonSchoolYearID FROM gibbonSchoolYear WHERE status='Current'")->fetchColumn();
    $make = function ($child, $fee, $paid) use ($year, $a) {
        kt_pdo()->prepare("INSERT INTO gibbonFinanceInvoicee (gibbonPersonID, invoiceTo) VALUES (:p, 'Family')")->execute(['p' => $child]);
        $inv = (int) kt_pdo()->lastInsertId();
        kt_pdo()->prepare(
            "INSERT INTO gibbonFinanceInvoice (gibbonSchoolYearID, gibbonFinanceInvoiceeID, invoiceTo, status, invoiceIssueDate, invoiceDueDate, paidAmount, notes, `key`, gibbonPersonIDCreator, timestampCreator)
             VALUES (:y, :i, 'Family', 'Issued', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 7 DAY), :paid, '', 'kt', :c, NOW())"
        )->execute(['y' => $year, 'i' => $inv, 'paid' => $paid, 'c' => $a['parent']]);
        $iid = (int) kt_pdo()->lastInsertId();
        kt_pdo()->prepare("INSERT INTO gibbonFinanceInvoiceFee (gibbonFinanceInvoiceID, feeType, name, gibbonFinanceFeeCategoryID, fee, sequenceNumber) VALUES (:i, 'Ad Hoc', 'Tuition', 1, :f, 1)")
            ->execute(['i' => $iid, 'f' => $fee]);
    };
    $make($a['child'], 1000, 400);
    $make($b['child'], 5000, 0);
    $api = kt_api();
    kt_eq('not_permitted', $api->runTool((int) $a['child'], 'my_invoices', '{}')['error'], 'students blocked by default');
    $p = $api->runTool((int) $a['parent'], 'my_invoices', '{}');
    kt_assert($p['success'], 'parent allowed');
    kt_eq('600.00', $p['result']['outstanding_total'], 'outstanding is the balance of the child\'s own invoice only');
    kt_eq(1, $p['result']['invoice_count'], 'one invoice, not the other family\'s');
    kt_api_setting('assistantStudentsSeeFees', 'Y');
    kt_eq('600.00', $api->runTool((int) $a['child'], 'my_invoices', '{}')['result']['outstanding_total'], 'student sees own invoice once allowed');
});

kt_test('assistantApi.admin lookups work, with limits on arguments', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    $admin = kt_api_person('001');
    $api = kt_api();
    $o = $api->runTool($admin, 'school_overview', '{}');
    kt_assert($o['success'] && $o['result']['active_students'] > 0, 'overview has counts');
    kt_assert(!array_key_exists('students', $o['result']), 'aggregates only');
    $f = $api->runTool($admin, 'find_student', '{"name":"a"}');
    kt_assert($f['success'] && count($f['result']['matches']) <= 10, 'at most 10 matches');
    foreach ($f['result']['matches'] as $m) {
        kt_eq(['name', 'year_group', 'form_group'], array_keys($m), 'only minimal fields per match');
    }
    kt_eq('badargs', $api->runTool($admin, 'find_student', '{}')['error'], 'required argument');
    kt_eq('badargs', $api->runTool($admin, 'find_student', 'not json')['error'], 'bad json');
    kt_eq('badargs', $api->runTool($admin, 'find_student', str_repeat('x', KreckAssistantApi::MAXARGS + 1))['error'], 'oversize');
    $injection = $api->runTool($admin, 'find_student', json_encode(['name' => "x' OR '1'='1"]));
    kt_assert($injection['success'] && count($injection['result']['matches']) === 0, 'SQL-looking input is just text');
});

kt_test('assistantApi.hourly limit applies and the log never holds arguments or data', function () {
    kt_cleanup_new_rows(KT_API_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    kt_api_setting('assistantApiLimit', '2');
    [$a] = kt_api_pairs();
    $api = kt_api();
    kt_assert($api->runTool((int) $a['child'], 'my_profile', '{}')['success'], 'first');
    kt_assert($api->runTool((int) $a['child'], 'my_classes', '{}')['success'], 'second');
    kt_eq('throttled', $api->runTool((int) $a['child'], 'my_profile', '{}')['error'], 'third refused');
    $cols = kt_pdo()->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='kreckApiLog'")->fetchAll(\PDO::FETCH_COLUMN);
    kt_eq(['kreckApiLogID', 'gibbonPersonID', 'tool', 'ok', 'calledAt'], $cols, 'audit table has no content columns');
});
