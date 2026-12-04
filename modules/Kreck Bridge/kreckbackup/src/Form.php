<?php
namespace Kreck\Backup;

class Form
{
    public static function scheduleFromPost(array $p, string $defaultTz): array
    {
        $t = (string) ($p['sch_type'] ?? 'manual'); $tz = (string) ($p['sch_tz'] ?? $defaultTz) ?: $defaultTz; $s = ['type' => $t, 'tz' => $tz];
        if ($t === 'interval') { $s['every'] = max(1, (int) ($p['sch_every'] ?? 1)); $s['unit'] = (string) ($p['sch_unit'] ?? 'hours'); }
        if (in_array($t, ['daily', 'weekly', 'monthly'], true)) $s['time'] = (string) ($p['sch_time'] ?? '02:00');
        if ($t === 'weekly') $s['dow'] = array_values(array_unique(array_map('intval', (array) ($p['sch_dow'] ?? []))));
        if ($t === 'monthly') $s['dom'] = ($p['sch_dom'] ?? '1') === 'last' ? 'last' : (int) ($p['sch_dom'] ?? 1);
        if ($t === 'cron') $s['cron'] = trim((string) ($p['sch_cron'] ?? ''));
        return $s;
    }

    public static function retentionFromPost(array $p): array
    {
        $r = []; foreach (['ret_last' => 'keepLast', 'ret_days' => 'keepDays', 'ret_weekly' => 'keepWeekly', 'ret_monthly' => 'keepMonthly'] as $k => $n) if ((int) ($p[$k] ?? 0) > 0) $r[$n] = (int) $p[$k];
        return $r;
    }

    /** @return array{0:array,1:array} config, errors. A blank secret keeps the stored one. */
    public static function destConfigFromPost(string $type, array $post, array $existing = []): array
    {
        $meta = Registry::cls($type)::meta(); $cfg = [];
        foreach ($meta['fields'] as $f) {
            $n = $f['name']; $key = 'cfg_' . $type . '__' . $n; $v = $post[$key] ?? '';
            if (($f['type'] ?? '') === 'bool') { $cfg[$n] = !empty($post[$key]) ? '1' : '0'; continue; }
            if (!empty($f['secret']) && trim((string) $v) === '' && !empty($existing[$n])) { $cfg[$n] = $existing[$n]; continue; }
            $cfg[$n] = is_string($v) ? (($f['type'] ?? '') === 'textarea' || !empty($f['secret']) ? str_replace("\r\n", "\n", trim($v)) : trim($v)) : '';
        }
        return [$cfg, Registry::validate($type, $cfg)];
    }
}
