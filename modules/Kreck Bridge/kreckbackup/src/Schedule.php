<?php
namespace Kreck\Backup;

/**
 * Schedule specs: manual | interval(every,unit minutes|hours|days) | daily(time) | weekly(time,dow[0=Sun]) | monthly(time,dom 1-28|last) | cron(cron)
 * All wall-clock types are evaluated in $spec['tz'] (DST safe).
 */
class Schedule
{
    public static function validate(array $s): array
    {
        $t = $s['type'] ?? 'manual';
        if (!in_array($t, ['manual', 'interval', 'daily', 'weekly', 'monthly', 'cron'], true)) return [false, 'Unknown schedule type.'];
        if (!empty($s['tz']) && !in_array($s['tz'], \DateTimeZone::listIdentifiers(), true)) return [false, 'Unknown time zone.'];
        if ($t === 'interval') {
            $e = (int) ($s['every'] ?? 0); $u = $s['unit'] ?? '';
            if ($e < 1 || !in_array($u, ['minutes', 'hours', 'days'], true)) return [false, 'Choose how many minutes, hours or days.'];
            if ($u === 'minutes' && $e < 15) return [false, 'The shortest interval is 15 minutes.'];
        }
        if (in_array($t, ['daily', 'weekly', 'monthly'], true) && !preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', (string) ($s['time'] ?? ''))) return [false, 'Enter the time as HH:MM (24-hour).'];
        if ($t === 'weekly' && !array_filter((array) ($s['dow'] ?? []), function ($d) { return is_numeric($d) && $d >= 0 && $d <= 6; })) return [false, 'Choose at least one day of the week.'];
        if ($t === 'monthly' && !(($s['dom'] ?? '') === 'last' || ((int) ($s['dom'] ?? 0) >= 1 && (int) $s['dom'] <= 28))) return [false, 'Choose a day from 1 to 28, or the last day.'];
        if ($t === 'cron') { try { self::parseCron((string) ($s['cron'] ?? '')); } catch (\InvalidArgumentException $e) { return [false, $e->getMessage()]; } }
        return [true, ''];
    }

    public static function describe(array $s): string
    {
        $d = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        switch ($s['type'] ?? 'manual') {
            case 'interval': return 'Every ' . (int) $s['every'] . ' ' . ((int) $s['every'] === 1 ? rtrim($s['unit'], 's') : $s['unit']);
            case 'daily': return 'Daily at ' . $s['time'];
            case 'weekly': $x = array_map('intval', (array) $s['dow']); sort($x); return count($x) === 7 ? 'Daily at ' . $s['time'] : implode(', ', array_map(function ($i) use ($d) { return $d[$i]; }, $x)) . ' at ' . $s['time'];
            case 'monthly': return 'Monthly on the ' . (($s['dom'] ?? 1) === 'last' ? 'last day' : self::ord((int) $s['dom'])) . ' at ' . $s['time'];
            case 'cron': return 'Cron: ' . $s['cron'];
            default: return 'Manual only';
        }
    }
    private static function ord(int $n): string { $x = $n % 100; return $n . (($x >= 11 && $x <= 13) ? 'th' : [1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th'); }

    /** Next run strictly after $from (unix). 0 for manual. */
    public static function next(array $s, int $from, string $defaultTz = 'UTC'): int
    {
        $t = $s['type'] ?? 'manual'; $tz = new \DateTimeZone($s['tz'] ?? $defaultTz ?: 'UTC');
        if ($t === 'manual') return 0;
        if ($t === 'interval') { $m = ['minutes' => 60, 'hours' => 3600, 'days' => 86400][$s['unit']]; return $from + (int) $s['every'] * $m; }
        if ($t === 'cron') return self::nextCron(self::parseCron($s['cron']), $from, $tz);
        [$hh, $mm] = array_map('intval', explode(':', $s['time']));
        $day = (new \DateTime('@' . $from))->setTimezone($tz)->setTime(0, 0);
        for ($i = 0; $i < 400; $i++, $day->modify('+1 day')) {
            $dow = (int) $day->format('w'); $dom = (int) $day->format('j'); $last = (int) $day->format('t');
            $ok = $t === 'daily' || ($t === 'weekly' && in_array($dow, array_map('intval', (array) $s['dow']), true)) || ($t === 'monthly' && (($s['dom'] ?? 1) === 'last' ? $dom === $last : $dom === (int) $s['dom']));
            if (!$ok) continue;
            $c = (clone $day)->setTime($hh, $mm); if ($c->getTimestamp() > $from) return $c->getTimestamp();
        }
        return 0;
    }

    /** @return array{0:int[],1:int[],2:int[],3:int[],4:int[],5:bool,6:bool} minutes,hours,dom,month,dow,domStar,dowStar */
    public static function parseCron(string $expr): array
    {
        $p = preg_split('~\s+~', trim($expr)); if (count($p) !== 5) throw new \InvalidArgumentException('A cron expression has 5 fields: minute hour day month weekday.');
        $r = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]]; $out = [];
        foreach ($p as $i => $f) {
            $set = [];
            foreach (explode(',', $f) as $part) {
                if (!preg_match('~^(\*|\d+(?:-\d+)?)(?:/(\d+))?$~', $part, $m)) throw new \InvalidArgumentException('Invalid cron field: ' . $f);
                $step = isset($m[2]) ? max(1, (int) $m[2]) : 1;
                if ($m[1] === '*') { $a = $r[$i][0]; $b = $r[$i][1]; } elseif (strpos($m[1], '-') !== false) { [$a, $b] = array_map('intval', explode('-', $m[1])); } else { $a = (int) $m[1]; $b = isset($m[2]) ? $r[$i][1] : $a; }
                if ($a < $r[$i][0] || $b > $r[$i][1] || $a > $b) throw new \InvalidArgumentException('Cron value out of range: ' . $f);
                for ($v = $a; $v <= $b; $v += $step) $set[$v] = true;
            }
            $out[] = array_keys($set);
        }
        $out[4] = array_values(array_unique(array_map(function ($d) { return $d % 7; }, $out[4]))); sort($out[4]);
        $out[] = $p[2] === '*'; $out[] = $p[4] === '*';
        return $out;
    }

    private static function nextCron(array $c, int $from, \DateTimeZone $tz): int
    {
        [$mins, $hrs, $doms, $mons, $dows, $domStar, $dowStar] = $c;
        $day = (new \DateTime('@' . $from))->setTimezone($tz)->setTime(0, 0);
        for ($i = 0; $i < 366 * 5; $i++, $day->modify('+1 day')) {
            if (!in_array((int) $day->format('n'), $mons, true)) continue;
            $dm = in_array((int) $day->format('j'), $doms, true); $dw = in_array((int) $day->format('w'), $dows, true);
            $ok = ($domStar || $dowStar) ? ($dm && $dw) : ($dm || $dw);
            if (!$ok) continue;
            foreach ($hrs as $h) foreach ($mins as $m) { $x = (clone $day)->setTime($h, $m); if ($x->getTimestamp() > $from) return $x->getTimestamp(); }
        }
        return 0;
    }
}
