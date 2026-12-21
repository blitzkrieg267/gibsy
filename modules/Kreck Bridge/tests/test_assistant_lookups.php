<?php
/**
 * The richer assistant lookups (timetable, lessons, homework, lesson search, marks, calendar, admin summaries) and the
 * in-site "chat" channel. Above all: nobody sees another student's data, hidden/unfinished/teacher-only content stays hidden.
 */

require_once __DIR__ . '/../src/AssistantApi.php';

const KT_LK_TABLES = [
    'kreckApiLog' => 'kreckApiLogID',
    'gibbonPlannerEntry' => 'gibbonPlannerEntryID',
    'gibbonPlannerEntryHomework' => 'gibbonPlannerEntryHomeworkID',
    'gibbonMarkbookColumn' => 'gibbonMarkbookColumnID',
    'gibbonMarkbookEntry' => 'gibbonMarkbookEntryID',
    'gibbonTTDayDate' => 'gibbonTTDayDateID',
    'gibbonSchoolYearSpecialDay' => 'gibbonSchoolYearSpecialDayID',
    'gibbonAttendanceLogPerson' => 'gibbonAttendanceLogPersonID',
    'gibbonFinanceInvoiceFee' => 'gibbonFinanceInvoiceFeeID',
    'gibbonFinanceInvoice' => 'gibbonFinanceInvoiceID',
    'gibbonFinanceInvoicee' => 'gibbonFinanceInvoiceeID',
];

/** Two unrelated pairs plus a class only A is in and a class only B is in (current year). */
function kt_lk_world(): array {
    [$a, $b] = kt_api_pairs();
    $cls = function (int $in, int $notIn) {
        $s = kt_pdo()->prepare(
            "SELECT cc.gibbonCourseClassID FROM gibbonCourseClassPerson ccp
             JOIN gibbonCourseClass cc ON cc.gibbonCourseClassID=ccp.gibbonCourseClassID
             JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID
             JOIN gibbonSchoolYear sy ON sy.gibbonSchoolYearID=c.gibbonSchoolYearID AND sy.status='Current'
             WHERE ccp.gibbonPersonID=:i AND ccp.role='Student'
               AND NOT EXISTS (SELECT 1 FROM gibbonCourseClassPerson x WHERE x.gibbonCourseClassID=cc.gibbonCourseClassID AND x.gibbonPersonID=:n)
             ORDER BY cc.gibbonCourseClassID LIMIT 1"
        );
        $s->execute(['i' => $in, 'n' => $notIn]);
        $v = $s->fetchColumn();
        if (!$v) {
            kt_skip('need a class only one of the two students is in');
        }
        return (int) $v;
    };
    return [$a, $b, $cls((int) $a['child'], (int) $b['child']), $cls((int) $b['child'], (int) $a['child'])];
}

function kt_lk_lesson(int $class, string $name, string $desc, string $notes, string $vs, string $vp, int $dayOffset = 1, array $hw = []): int {
    kt_pdo()->prepare(
        "INSERT INTO gibbonPlannerEntry (gibbonCourseClassID, date, timeStart, timeEnd, name, summary, description, teachersNotes,
            homework, homeworkDueDateTime, homeworkDetails, homeworkSubmission, homeworkSubmissionType, homeworkCrowdAssess,
            homeworkCrowdAssessOtherTeachersRead, homeworkCrowdAssessOtherParentsRead, homeworkCrowdAssessClassmatesParentsRead,
            homeworkCrowdAssessSubmitterParentsRead, homeworkCrowdAssessOtherStudentsRead, homeworkCrowdAssessClassmatesRead,
            viewableStudents, viewableParents, gibbonPersonIDCreator, gibbonPersonIDLastEdit)
         VALUES (:c, DATE_ADD(CURDATE(), INTERVAL :d DAY), '09:00:00', '10:00:00', :n, :s, :desc, :notes,
            :hw, :due, :hwd, 'N', '', 'N', 'N', 'N', 'N', 'N', 'N', 'N', :vs, :vp, 1, 1)"
    )->execute([
        'c' => $class, 'd' => $dayOffset, 'n' => $name, 's' => 'Summary of ' . $name, 'desc' => $desc, 'notes' => $notes,
        'hw' => $hw ? 'Y' : 'N', 'due' => $hw['due'] ?? null, 'hwd' => $hw['details'] ?? '', 'vs' => $vs, 'vp' => $vp,
    ]);
    return (int) kt_pdo()->lastInsertId();
}

kt_test('assistantLookups.lessons: only own classes, only what the teacher published to that audience, never teacher notes', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b, $ca, $cb] = kt_lk_world();
    kt_lk_lesson($ca, 'Photosynthesis intro', '<p>Plants turn light into sugar using chlorophyll.</p>', 'SECRETNOTE do not share', 'Y', 'Y');
    kt_lk_lesson($ca, 'Students only lesson', 'Visible to students', 'SECRETNOTE', 'Y', 'N');
    kt_lk_lesson($ca, 'Hidden from students', 'Hidden', 'SECRETNOTE', 'N', 'Y');
    kt_lk_lesson($cb, 'Other class lesson', 'Belongs to student B only', 'SECRETNOTE', 'Y', 'Y');
    $api = kt_api();

    $st = $api->runTool((int) $a['child'], 'my_lessons', '{}');
    $names = array_column($st['result']['lessons'], 'lesson');
    kt_assert(in_array('Photosynthesis intro', $names, true) && in_array('Students only lesson', $names, true), 'student sees published lessons');
    kt_assert(!in_array('Hidden from students', $names, true), 'viewableStudents=N stays hidden');
    kt_assert(!in_array('Other class lesson', $names, true), 'another class is never shown');
    kt_assert(strpos(json_encode($st), 'SECRETNOTE') === false, 'teacher notes never returned');

    $pa = $api->runTool((int) $a['parent'], 'my_lessons', '{}');
    $pn = array_column($pa['result']['lessons'], 'lesson');
    kt_assert(in_array('Hidden from students', $pn, true) && !in_array('Students only lesson', $pn, true), 'parent follows viewableParents');
    kt_assert(strpos(json_encode($pa), 'SECRETNOTE') === false, 'no teacher notes for parents');

    // The arguments cannot widen it.
    $sneaky = $api->runTool((int) $a['child'], 'my_lessons', json_encode(['child' => 'x', 'gibbonPersonID' => (int) $b['child'], 'days_ahead' => 99999]));
    kt_assert(!in_array('Other class lesson', array_column($sneaky['result']['lessons'], 'lesson'), true), 'extra arguments change nothing');
});

kt_test('assistantLookups.search_lessons finds topics in own visible lessons only and returns short cited excerpts', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b, $ca, $cb] = kt_lk_world();
    kt_lk_lesson($ca, 'Plant energy', '<p>' . str_repeat('Intro words. ', 40) . 'Chlorophyll captures light for photosynthesis.</p>', 'SECRETNOTE chlorophyll', 'Y', 'Y');
    kt_lk_lesson($ca, 'Hidden chlorophyll', 'chlorophyll secret plan', '', 'N', 'N');
    kt_lk_lesson($cb, 'Chlorophyll elsewhere', 'chlorophyll in the other class', '', 'Y', 'Y');
    $api = kt_api();
    $r = $api->runTool((int) $a['child'], 'search_lessons', '{"query":"what is chlorophyll?"}');
    kt_assert($r['success'], 'search works');
    $titles = array_column($r['result']['results'], 'lesson');
    kt_eq(['Plant energy'], $titles, 'only the visible lesson in my own class');
    kt_assert(mb_strlen($r['result']['results'][0]['excerpt']) <= 600 && stripos($r['result']['results'][0]['excerpt'], 'chlorophyll') !== false, 'excerpt is short and about the topic');
    kt_assert(strpos(json_encode($r), 'SECRETNOTE') === false && strpos(json_encode($r), '<p>') === false, 'no teacher notes, no markup');
    kt_eq('no_search_words', $api->runTool((int) $a['child'], 'search_lessons', '{"query":"what is the"}')['result']['note'], 'only filler words');
    kt_eq('badargs', $api->runTool((int) $a['child'], 'search_lessons', '{}')['error'], 'query is required');
    $inj = $api->runTool((int) $a['child'], 'search_lessons', json_encode(['query' => "x' OR '1'='1 -- chlorophyll"]));
    kt_assert($inj['success'], 'SQL-looking input is only text');
    $admin = $api->runTool(kt_api_person('001'), 'search_lessons', '{"query":"chlorophyll"}');
    kt_assert(count($admin['result']['results']) >= 2 && strpos(json_encode($admin), 'SECRETNOTE') === false, 'admin searches all classes, still no teacher notes');
});

kt_test('assistantLookups.homework: due and overdue, handed-in, visibility', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b, $ca, $cb] = kt_lk_world();
    $due = date('Y-m-d H:i:s', strtotime('+3 days'));
    $late = date('Y-m-d H:i:s', strtotime('-2 days'));
    kt_lk_lesson($ca, 'HW coming', 'd', '', 'Y', 'Y', 0, ['due' => $due, 'details' => 'Read chapter 4']);
    $overdue = kt_lk_lesson($ca, 'HW overdue', 'd', '', 'Y', 'Y', -3, ['due' => $late, 'details' => 'Worksheet']);
    kt_lk_lesson($ca, 'HW hidden', 'd', '', 'N', 'N', 0, ['due' => $due, 'details' => 'Hidden work']);
    kt_lk_lesson($cb, 'HW other', 'd', '', 'Y', 'Y', 0, ['due' => $due, 'details' => 'Other class work']);
    $api = kt_api();
    $r = $api->runTool((int) $a['child'], 'my_homework', '{}')['result']['homework'];
    $by = array_column($r, null, 'lesson');
    kt_assert(isset($by['HW coming']) && $by['HW coming']['overdue'] === false && $by['HW coming']['details'] === 'Read chapter 4', 'upcoming homework');
    kt_assert(isset($by['HW overdue']) && $by['HW overdue']['overdue'] === true, 'overdue flagged');
    kt_assert(!isset($by['HW hidden']) && !isset($by['HW other']), 'hidden and other-class homework not shown');
    kt_pdo()->prepare("INSERT INTO gibbonPlannerEntryHomework (gibbonPlannerEntryID, gibbonPersonID, type, version, status, location, count, timestamp) VALUES (:e,:p,'Link','Final','On Time','http://x',1,NOW())")
        ->execute(['e' => $overdue, 'p' => $a['child']]);
    $r2 = array_column($api->runTool((int) $a['child'], 'my_homework', '{}')['result']['homework'], null, 'lesson');
    kt_assert($r2['HW overdue']['handed_in'] === true && $r2['HW overdue']['overdue'] === false, 'handed in is not overdue');
});

kt_test('assistantLookups.marks: only finished, published columns, only the student\'s own entries', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b, $ca, $cb] = kt_lk_world();
    $col = function (int $class, string $name, string $complete, string $vs, string $vp) {
        kt_pdo()->prepare(
            "INSERT INTO gibbonMarkbookColumn (gibbonCourseClassID, type, name, description, date, attainment, effort, comment, complete, completeDate, viewableStudents, viewableParents, gibbonPersonIDCreator, gibbonPersonIDLastEdit)
             VALUES (:c, 'Test', :n, '', CURDATE(), 'Y', 'Y', 'Y', :cp, CURDATE(), :vs, :vp, 1, 1)"
        )->execute(['c' => $class, 'n' => $name, 'cp' => $complete, 'vs' => $vs, 'vp' => $vp]);
        return (int) kt_pdo()->lastInsertId();
    };
    $entry = function (int $col, int $student, string $val, string $comment) {
        kt_pdo()->prepare(
            "INSERT INTO gibbonMarkbookEntry (gibbonMarkbookColumnID, gibbonPersonIDStudent, attainmentValue, attainmentDescriptor, effortValue, effortDescriptor, comment, gibbonPersonIDLastEdit)
             VALUES (:c,:s,:v,'Good','A','High',:cm,1)"
        )->execute(['c' => $col, 's' => $student, 'v' => $val, 'cm' => $comment]);
    };
    $ok = $col($ca, 'Unit test 1', 'Y', 'Y', 'N');
    $notDone = $col($ca, 'Unfinished test', 'N', 'Y', 'Y');
    $hidden = $col($ca, 'Hidden test', 'Y', 'N', 'N');
    $other = $col($cb, 'Other class test', 'Y', 'Y', 'Y');
    foreach ([$ok, $notDone, $hidden] as $c) {
        $entry($c, (int) $a['child'], '88', 'Nice work for A');
    }
    $entry($ok, (int) $b['child'], '42', 'Comment for B only');
    $entry($other, (int) $b['child'], '55', 'B other');
    $api = kt_api();
    $st = $api->runTool((int) $a['child'], 'my_marks', '{}');
    kt_eq(['Unit test 1'], array_column($st['result']['marks'], 'assessment'), 'student: finished and published only');
    kt_assert(strpos($st['result']['marks'][0]['attainment'], '88') === 0 && $st['result']['marks'][0]['teacher_comment'] === 'Nice work for A', 'own values and comment');
    kt_assert(strpos(json_encode($st), 'Comment for B only') === false && strpos(json_encode($st), '"42"') === false, 'no other student\'s marks');
    kt_eq(0, $api->runTool((int) $a['parent'], 'my_marks', '{}')['result']['count'], 'parent flag is N for the only finished column');
    kt_eq(0, $api->runTool((int) $a['child'], 'my_marks', '{"course":"zzzzqqq"}')['result']['count'], 'course filter');
    $adm = $api->runTool(kt_api_person('001'), 'student_marks', json_encode(['student' => trim(kt_pdo()->query("SELECT CONCAT(preferredName,' ',surname) FROM gibbonPerson WHERE gibbonPersonID=" . (int) $a['child'])->fetchColumn())]));
    kt_assert(($adm['success'] ?? false) || ($adm['error'] ?? '') === 'choose_student', 'admin can ask for a named student (or is asked to pick)');
});

kt_test('assistantLookups.timetable shows own classes only; calendar shows special days', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a, $b, $ca, $cb] = kt_lk_world();
    // A timetable day that has both classes, scheduled for today.
    $q = kt_pdo()->prepare("SELECT gibbonTTDayID FROM gibbonTTDayRowClass WHERE gibbonCourseClassID IN (:a) LIMIT 1");
    $q->execute(['a' => $ca]);
    $day = $q->fetchColumn();
    if (!$day) {
        kt_skip('class has no timetable slot in the dev data');
    }
    kt_pdo()->prepare("INSERT INTO gibbonTTDayDate (gibbonTTDayID, date) VALUES (:d, CURDATE())")->execute(['d' => $day]);
    $api = kt_api();
    $r = $api->runTool((int) $a['child'], 'my_timetable', '{"days":1}')['result'];
    kt_assert(count($r['days']) === 1 && count($r['days'][0]['periods']) >= 1, 'a timetable day for today');
    $myClassShorts = kt_pdo()->prepare("SELECT c.name FROM gibbonCourseClass cc JOIN gibbonCourse c ON c.gibbonCourseID=cc.gibbonCourseID WHERE cc.gibbonCourseClassID IN (SELECT gibbonCourseClassID FROM gibbonCourseClassPerson WHERE gibbonPersonID=:p AND role='Student')");
    $myClassShorts->execute(['p' => $a['child']]);
    $mine = $myClassShorts->fetchAll(\PDO::FETCH_COLUMN);
    foreach ($r['days'][0]['periods'] as $p) {
        kt_assert(in_array($p['course'], $mine, true), 'only courses the student is in: ' . $p['course']);
    }

    $term = kt_pdo()->query("SELECT t.gibbonSchoolYearTermID FROM gibbonSchoolYearTerm t JOIN gibbonSchoolYear y ON y.gibbonSchoolYearID=t.gibbonSchoolYearID AND y.status='Current' ORDER BY t.sequenceNumber LIMIT 1")->fetchColumn();
    kt_pdo()->prepare(
        "INSERT INTO gibbonSchoolYearSpecialDay (gibbonSchoolYearTermID, type, name, description, date, schoolOpen, schoolStart, schoolEnd, schoolClose, context, gibbonYearGroupIDList, gibbonFormGroupIDList, cancelActivities, cancelDuty, cancelBookings, cancelClasses)
         VALUES (:t, 'School Closure', 'Sports Day', 'No classes', DATE_ADD(CURDATE(), INTERVAL 5 DAY), NULL, NULL, NULL, NULL, 'Year', '', '', 'N','N','N','N')"
    )->execute(['t' => $term]);
    $cal = $api->runTool((int) $a['parent'], 'school_calendar', '{"days":10}')['result'];
    kt_assert(in_array('Sports Day', array_column($cal['special_days'], 'name'), true) && count($cal['terms']) >= 1, 'special day and terms');
    kt_eq('unknowntool', $api->runTool((int) $a['child'], 'student_summary', '{"student":"x"}')['error'], 'student cannot call admin summary');
});

kt_test('assistantLookups.admin: named student summary, ambiguity, unknown, and who needs attention', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'Y');
    [$a] = kt_api_pairs();
    $name = kt_pdo()->query("SELECT CONCAT(preferredName,' ',surname) FROM gibbonPerson WHERE gibbonPersonID=" . (int) $a['child'])->fetchColumn();
    $api = kt_api();
    $admin = kt_api_person('001');
    $r = $api->runTool($admin, 'student_summary', json_encode(['student' => $name]));
    if ($r['error'] === 'choose_student') {
        kt_assert(count($r['result']['matches']) >= 2 && count($r['result']['matches']) <= 5, 'ambiguous name returns a short pick-list');
    } else {
        kt_assert($r['success'] && $r['result']['student'] === trim($name), 'resolved one student');
        kt_assert(array_keys($r['result']) === ['student', 'year_group', 'form_group', 'classes', 'attendance_last_30_days', 'fees_outstanding', 'overdue_invoices', 'published_marks'], 'summary shape');
    }
    kt_eq('unknown_student', $api->runTool($admin, 'student_summary', '{"student":"Zzzzqqqx Nobody"}')['error'], 'unknown student');

    // Make A clearly low on attendance and overdue on fees.
    $ins = kt_pdo()->prepare(
        "INSERT INTO gibbonAttendanceLogPerson (gibbonAttendanceCodeID, gibbonPersonID, direction, type, reason, context, comment, date, gibbonPersonIDTaker, timestampTaken)
         VALUES ((SELECT gibbonAttendanceCodeID FROM gibbonAttendanceCode WHERE name='Absent'), :p, 'Out', 'Absent', '', 'Person', '', DATE_SUB(CURDATE(), INTERVAL :d DAY), :p, NOW())"
    );
    foreach ([1, 2, 3, 4] as $d) {
        $ins->execute(['p' => $a['child'], 'd' => $d]);
    }
    $year = kt_pdo()->query("SELECT gibbonSchoolYearID FROM gibbonSchoolYear WHERE status='Current'")->fetchColumn();
    kt_pdo()->prepare("INSERT INTO gibbonFinanceInvoicee (gibbonPersonID, invoiceTo) VALUES (:p, 'Family')")->execute(['p' => $a['child']]);
    $iee = (int) kt_pdo()->lastInsertId();
    kt_pdo()->prepare(
        "INSERT INTO gibbonFinanceInvoice (gibbonSchoolYearID, gibbonFinanceInvoiceeID, invoiceTo, status, invoiceIssueDate, invoiceDueDate, paidAmount, notes, `key`, gibbonPersonIDCreator, timestampCreator)
         VALUES (:y, :i, 'Family', 'Issued', DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_SUB(CURDATE(), INTERVAL 5 DAY), 100, '', 'kt', :c, NOW())"
    )->execute(['y' => $year, 'i' => $iee, 'c' => $a['parent']]);
    kt_pdo()->prepare("INSERT INTO gibbonFinanceInvoiceFee (gibbonFinanceInvoiceID, feeType, name, gibbonFinanceFeeCategoryID, fee, sequenceNumber) VALUES (:i, 'Ad Hoc', 'Tuition', 1, 400, 1)")
        ->execute(['i' => kt_pdo()->lastInsertId()]);
    $att = $api->runTool($admin, 'students_needing_attention', '{}')['result'];
    kt_assert($att['total_flagged'] >= 1 && count($att['students']) <= 15, 'flagged list is capped');
    $mine = array_values(array_filter($att['students'], fn($s) => $s['name'] === trim($name)));
    kt_assert($mine && $mine[0]['overdue_amount'] === '300.00', 'overdue amount = fee - paid for that student');
    kt_eq('unknowntool', $api->runTool((int) $a['parent'], 'students_needing_attention', '{}')['error'], 'parents cannot');
});

kt_test('assistantLookups.the in-site chat channel has its own switch and no token-API hourly limit', function () {
    kt_cleanup_new_rows(KT_LK_TABLES);
    kt_api_setting('assistantApiEnabled', 'N');
    kt_api_setting('assistantChatEnabled', 'N');
    kt_api_setting('assistantApiLimit', '1');
    [$a] = kt_api_pairs();
    $chat = new KreckAssistantApi(kt_pdo(), 'chat');
    kt_eq('disabled', $chat->runTool((int) $a['child'], 'my_profile', '{}')['error'], 'chat refused while its switch is off');
    kt_api_setting('assistantChatEnabled', 'Y');
    kt_assert($chat->runTool((int) $a['child'], 'my_profile', '{}')['success'], 'chat works with only its own switch on');
    kt_assert($chat->runTool((int) $a['child'], 'my_classes', '{}')['success'], 'chat is not limited by the API hourly limit');
    kt_eq('disabled', kt_api()->runTool((int) $a['child'], 'my_profile', '{}')['error'], 'the external API stays off');
    kt_api_setting('assistantApiEnabled', 'Y');
    kt_api_setting('assistantChatEnabled', 'N');
    kt_eq('disabled', $chat->runTool((int) $a['child'], 'my_profile', '{}')['error'], 'chat off even when the API is on');
});
