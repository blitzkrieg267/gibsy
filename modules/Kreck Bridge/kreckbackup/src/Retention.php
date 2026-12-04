<?php
namespace Kreck\Backup;

class Retention
{
    const STEM = '~^(kreck-[a-z0-9\-]+-(\d{8})-(\d{6})-j\d+)(?:-|$)~';

    /** Group file names by snapshot stem: [stem => ['time'=>unix,'files'=>[names]]] */
    public static function group(array $names): array
    {
        $g = [];
        foreach ($names as $n) if (preg_match(self::STEM, $n, $m)) {
            $t = \DateTime::createFromFormat('YmdHis', $m[2] . $m[3], new \DateTimeZone('UTC'));
            $g[$m[1]]['time'] = $t ? $t->getTimestamp() : 0; $g[$m[1]]['files'][] = $n;
        }
        return $g;
    }

    /**
     * Which stems to delete. $snaps: [['stem','time','protected'?]]; $p: keepLast,keepDays,keepWeekly,keepMonthly (0/absent = unused).
     * Nothing is deleted when no rule is set; the newest snapshot is never deleted.
     */
    public static function decide(array $snaps, array $p, ?int $now = null): array
    {
        $now = $now ?? time(); $kl = (int) ($p['keepLast'] ?? 0); $kd = (int) ($p['keepDays'] ?? 0); $kw = (int) ($p['keepWeekly'] ?? 0); $km = (int) ($p['keepMonthly'] ?? 0);
        if (!$snaps || ($kl + $kd + $kw + $km) === 0) return [];
        usort($snaps, function ($a, $b) { return $b['time'] <=> $a['time']; });
        $keep = [$snaps[0]['stem'] => true];
        foreach ($snaps as $i => $s) {
            if (!empty($s['protected'])) $keep[$s['stem']] = true;
            if ($kl && $i < $kl) $keep[$s['stem']] = true;
            if ($kd && $s['time'] >= $now - $kd * 86400) $keep[$s['stem']] = true;
        }
        foreach (['W' => $kw, 'M' => $km] as $fmt => $n) {
            if (!$n) continue; $seen = [];
            foreach ($snaps as $s) { // newest first: first one seen in a period is the newest of that period
                $k = $fmt === 'W' ? gmdate('o-W', $s['time']) : gmdate('Y-m', $s['time']);
                if (isset($seen[$k])) continue; $seen[$k] = true;
                if (count($seen) <= $n) $keep[$s['stem']] = true;
            }
        }
        $del = []; foreach ($snaps as $s) if (empty($keep[$s['stem']])) $del[] = $s['stem'];
        return $del;
    }
}
