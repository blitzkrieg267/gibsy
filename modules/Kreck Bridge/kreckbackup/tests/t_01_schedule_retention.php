<?php
use Kreck\Backup\{Schedule, Retention, Crypto, DbDump, Engine, Http, Util, Registry, Service, Controller, Page, Pull, Stats, Form, Destinations};
$tz = 'Africa/Gaborone'; $at = function ($s, $t) { return gmdate('Y-m-d H:i', $t); };
$from = strtotime('2026-12-04 10:00:00 UTC'); // 12:00 in Gaborone (UTC+2)
$T->eq($at(0, Schedule::next(['type' => 'daily', 'time' => '02:00', 'tz' => $tz], $from, $tz)), '2026-12-05 00:00', 'daily 02:00 Gaborone = 00:00 UTC next day');
$T->eq($at(0, Schedule::next(['type' => 'daily', 'time' => '13:30', 'tz' => $tz], $from, $tz)), '2026-12-04 11:30', 'daily later today');
$T->eq($at(0, Schedule::next(['type' => 'interval', 'every' => 6, 'unit' => 'hours', 'tz' => $tz], $from, $tz)), '2026-12-04 16:00', 'interval 6h from now');
$T->eq($at(0, Schedule::next(['type' => 'weekly', 'time' => '01:00', 'dow' => [1], 'tz' => $tz], $from, $tz)), '2026-12-06 23:00', 'weekly Monday 01:00 (Fri 4 Dec -> Mon 7 Dec 01:00 local)');
$T->eq($at(0, Schedule::next(['type' => 'monthly', 'time' => '03:00', 'dom' => 1, 'tz' => $tz], $from, $tz)), '2027-01-01 01:00', 'monthly day 1');
$T->eq($at(0, Schedule::next(['type' => 'monthly', 'time' => '03:00', 'dom' => 'last', 'tz' => $tz], $from, $tz)), '2026-12-31 01:00', 'monthly last day');
$T->eq($at(0, Schedule::next(['type' => 'cron', 'cron' => '30 1 * * 1,4', 'tz' => $tz], $from, $tz)), '2026-12-06 23:30', 'cron 01:30 Mon/Thu: next is Mon 7 Dec 01:30 local');
$T->eq($at(0, Schedule::next(['type' => 'cron', 'cron' => '0,30 * * * *', 'tz' => 'UTC'], $from, 'UTC')), '2026-12-04 10:30', 'cron every half hour');
$T->eq(Schedule::next(['type' => 'manual'], $from, $tz), 0, 'manual has no next run');
// DST: New York 2026-03-08 spring forward; daily 02:30 does not exist that day -> must still produce a single run that day (or next), never loop
$n = Schedule::next(['type' => 'daily', 'time' => '02:30', 'tz' => 'America/New_York'], strtotime('2026-03-07 12:00 UTC'), 'America/New_York');
$T->ok($n > strtotime('2026-03-07 12:00 UTC') && $n < strtotime('2026-03-09 12:00 UTC'), 'DST gap day produces a sane next run: ' . gmdate('c', $n));
$n2 = Schedule::next(['type' => 'daily', 'time' => '02:30', 'tz' => 'America/New_York'], $n, 'America/New_York'); $T->ok($n2 > $n && $n2 - $n < 90000, 'run after the DST gap is about a day later');
[$ok] = Schedule::validate(['type' => 'cron', 'cron' => 'nonsense']); $T->ok(!$ok, 'invalid cron rejected');
[$ok] = Schedule::validate(['type' => 'interval', 'every' => 0, 'unit' => 'hours']); $T->ok(!$ok, 'interval 0 rejected');
[$ok] = Schedule::validate(['type' => 'daily', 'time' => '25:00', 'tz' => $tz]); $T->ok(!$ok, 'bad time rejected');
[$ok] = Schedule::validate(['type' => 'daily', 'time' => '02:00', 'tz' => 'Mars/Base']); $T->ok(!$ok, 'bad time zone rejected');
$T->ok(stripos(Schedule::describe(['type' => 'weekly', 'time' => '01:00', 'dow' => [1, 4]]), 'Mon') !== false, 'describe weekly mentions Mon');
// retention
$mk = function ($d) { return ['stem' => 'kreck-sms-x-' . date('Ymd-His', $d) . '-j1', 'time' => $d]; }; $now = strtotime('2026-12-04 12:00 UTC'); $snaps = [];
for ($i = 0; $i < 40; $i++) $snaps[] = $mk($now - $i * 86400);
$del = Retention::decide($snaps, ['keepLast' => 7], $now); $T->eq(count($del), 33, 'keepLast 7 deletes 33 of 40');
$T->ok(!in_array($snaps[0]['stem'], $del, true), 'newest never deleted');
$T->eq(Retention::decide($snaps, [], $now), [], 'no rules deletes nothing');
$T->eq(Retention::decide($snaps, ['keepDays' => 0, 'keepLast' => 0], $now), [], 'all zero deletes nothing');
$d2 = Retention::decide($snaps, ['keepLast' => 3, 'keepMonthly' => 2], $now); $keepers = array_values(array_diff(array_column($snaps, 'stem'), $d2)); $T->ok(count($keepers) >= 4 && count($keepers) <= 6, 'last 3 + 2 monthly = ' . count($keepers) . ' kept');
$only = Retention::decide([$snaps[5]], ['keepLast' => 1], $now); $T->eq($only, [], 'a single snapshot is never deleted');
$g = Retention::group(['kreck-sms-test-school-20261204-100000-j3-db.sql.gz.kbk', 'kreck-sms-test-school-20261204-100000-j3-manifest.json', 'other.txt']); $T->eq(count($g), 1, 'group by stem ignores foreign files'); $T->eq(count(reset($g)['files']), 2, 'group keeps both parts');
