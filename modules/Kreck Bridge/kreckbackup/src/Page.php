<?php
namespace Kreck\Backup;

/**
 * The Data & Backups hub, rendered identically in both hosts.
 * $ctx: tab, flash(array|null), csrf(string html), url(callable(array):string page), dl(callable(array):string download),
 *       ajax(string), pull(string), webcron(string|null), cli(string|null), canRunBg(bool)
 */
class Page
{
    const TABS = ['overview' => 'Overview', 'jobs' => 'Backup jobs', 'destinations' => 'Destinations', 'history' => 'History & downloads', 'encryption' => 'Encryption & restore', 'settings' => 'Settings'];

    private static function e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    private static function when($t, string $tz): string { if (!$t) return '—'; try { $d = new \DateTime('@' . (int) $t); $d->setTimezone(new \DateTimeZone($tz)); return $d->format('D j M Y, H:i'); } catch (\Throwable $e) { return gmdate('Y-m-d H:i', (int) $t) . ' UTC'; } }
    private static function ago($t): string { if (!$t) return 'never'; $d = time() - (int) $t; if ($d < 90) return 'just now'; if ($d < 5400) return round($d / 60) . ' min ago'; if ($d < 129600) return round($d / 3600) . ' h ago'; return round($d / 86400) . ' days ago'; }

    public static function render(Host $h, Store $s, array $c): string
    {
        $tab = isset(self::TABS[$c["tab"] ?? ""]) ? $c["tab"] : "overview"; $c["tab"] = $tab; $tz = $h->timezone(); $out = self::css();
        $out .= '<div class="kbk" id="kbk" data-ajax="' . self::e($c['ajax']) . '">';
        $out .= '<h2 class="kbk-h">Data &amp; Backups</h2><p class="kbk-sub">Off-site copies of this ' . ($h->id() === 'sms' ? 'school management system' : 'learning platform') . ' — on a schedule, to the places you choose, or downloaded right now. Administrators only.</p>';
        if (!empty($c['flash'])) { $f = $c['flash']; $out .= '<div class="kbk-flash ' . ($f['type'] === 'ok' ? 'ok' : 'err') . '" role="alert">' . self::e($f['msg']) . '</div>'; if (!empty($f['once'])) $out .= self::once($f['once']); }
        $out .= '<nav class="kbk-tabs" role="tablist">'; foreach (self::TABS as $k => $l) $out .= '<a role="tab" href="' . self::e($c['url'](['tab' => $k])) . '"' . ($k === $tab ? ' class="on" aria-selected="true"' : '') . '>' . self::e($l) . '</a>'; $out .= '</nav><div class="kbk-body">';
        $out .= self::{'tab_' . $tab}($h, $s, $c, $tz);
        return $out . '</div></div>' . self::js();
    }

    private static function once(array $o): string
    {
        $x = '<div class="kbk-card warn"><b>Shown only once — save it now.</b>';
        if (isset($o['token'])) $x .= '<p>Pull token (give this to your NAS or backup tool):</p><pre class="kbk-pre">' . self::e($o['token']) . '</pre>';
        if (isset($o['private'])) $x .= '<p>Recovery key (fingerprint ' . self::e($o['fp']) . '). Download it and store it somewhere safe and OFFLINE, away from this server:</p><textarea class="kbk-pre" readonly rows="8" id="kbk-once-key">' . self::e($o['private']) . '</textarea><p><button type="button" class="kbk-btn" data-dl-text="kbk-once-key" data-name="kreck-recovery-key.pem">Download key file</button></p>';
        return $x . '</div>';
    }

    private static function btn(array $c, string $action, array $f, string $label, string $cls = '', string $confirm = ''): string
    {
        $x = '<form method="post" action="' . self::e($c['url'](['tab' => $c['tab'] ?? 'overview'])) . '" class="kbk-inl"' . ($confirm ? ' onsubmit="return confirm(' . self::e(json_encode($confirm)) . ')"' : '') . '>' . $c['csrf'] . '<input type="hidden" name="kbk_action" value="' . self::e($action) . '">';
        foreach ($f as $k => $v) $x .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '">';
        return $x . '<button class="kbk-btn ' . $cls . '">' . self::e($label) . '</button></form>';
    }

    // ───────── Overview
    private static function tab_overview(Host $h, Store $s, array $c, string $tz): string
    {
        $hl = Service::health($s); $dbs = Stats::db($h); $files = Stats::files($h); $fb = array_sum(array_column($files, 'bytes')); $jur = Service::jurisdictions($s);
        $lbl = ['ok' => ['good', 'Backups are healthy'], 'new' => ['warn', 'Waiting for the first successful backup'], 'bad' => ['bad', 'Attention needed — a backup is overdue or failing'], 'none' => ['warn', 'No backup is scheduled yet']][$hl['level']];
        $o = '<div class="kbk-card ' . $lbl[0] . '"><b>' . $lbl[1] . '</b><br>Last successful backup: ' . self::ago($hl['last_ok']) . ($hl['next_run'] ? ' · next scheduled: ' . self::when($hl['next_run'], $tz) : '') . '</div>';
        $o .= '<div class="kbk-grid"><div class="kbk-card"><h3>Database</h3><p class="big">' . ($dbs['bytes'] === null ? 'unknown' : Util::human($dbs['bytes'])) . '</p>';
        foreach ($dbs['tables'] as $t) $o .= '<div class="kbk-row"><span>' . self::e($t['name']) . '</span><span>' . Util::human($t['bytes']) . '</span></div>';
        $o .= '</div><div class="kbk-card"><h3>Files</h3><p class="big">' . Util::human($fb) . '</p>';
        foreach ($files as $f) $o .= '<div class="kbk-row"><span>' . self::e($f['label']) . (!empty($f['missing']) ? ' (not found)' : '') . '</span><span>' . number_format($f['files']) . ' files · ' . Util::human($f['bytes']) . (!empty($f['partial']) ? '+' : '') . '</span></div>';
        $o .= '</div></div>';
        $o .= '<div class="kbk-card"><h3>Quick actions</h3><div class="kbk-acts">' . self::btn($c, 'quick_dump', [], 'Dump the database now', 'pri') . '<a class="kbk-btn" href="' . self::e($c['url'](['tab' => 'jobs', 'new' => 1])) . '">Schedule a backup</a><a class="kbk-btn" href="' . self::e($c['url'](['tab' => 'history'])) . '">Download a copy</a></div><p class="kbk-note">“Dump the database now” creates a one-off database file you can download from History &amp; downloads' . ($s->setting('pubkey') ? ' (it is encrypted with your recovery key).' : ' (encryption is OFF — set a key on the Encryption tab first if the file will leave your control).') . '</p></div>';
        $o .= '<div class="kbk-card"><h3>Where your copies are held</h3>';
        if (!$jur) $o .= '<p>No copy has been delivered to a destination yet.</p>'; else foreach ($jur as $j => $t) $o .= '<div class="kbk-row"><span>' . self::e(Controller::JURIS[$j] ?? $j) . '</span><span>' . self::ago($t) . '</span></div>';
        $o .= '<p class="kbk-note">' . (isset($jur['BW']) ? '✔ A recent copy is held inside Botswana.' : 'No recent copy is tagged as held inside Botswana. Under the Data Protection Act 2024 (ss. 74–78) transfers abroad need safeguards — tag each destination with where it physically is, and keep a copy at home if you can.') . '</p></div>';
        return $o . '<p class="kbk-note">Library ' . self::e(Util::version()) . ' · ' . self::e(implode(' · ', array_map(function ($k, $v) { return $k . ' ' . $v; }, array_keys($h->versions()), $h->versions()))) . '</p>';
    }

    // ───────── Jobs
    private static function tab_jobs(Host $h, Store $s, array $c, string $tz): string
    {
        $dests = $s->dests(); $jobs = array_values(array_filter($s->jobs(), function ($j) { return empty($j['system']); })); $edit = null; $eid = (int) ($c['edit'] ?? 0);
        if ($eid) $edit = $s->job($eid); $showForm = $edit || !empty($c['new']);
        $o = '<p><a class="kbk-btn pri" href="' . self::e($c['url'](['tab' => 'jobs', 'new' => 1])) . '">+ New backup job</a></p>';
        if ($showForm) $o .= self::jobForm($h, $s, $c, $tz, $edit ?: [], $dests);
        if (!$jobs) return $o . '<div class="kbk-card"><p>No backup jobs yet. A job says <i>what</i> to back up, <i>how often</i>, <i>where</i> to send it and <i>how long</i> to keep it.</p></div>';
        $names = []; foreach ($dests as $d) $names[(int) $d['id']] = $d['name'];
        $o .= '<div class="kbk-tablewrap"><table class="kbk-t"><thead><tr><th>Job</th><th>Schedule</th><th>Sends to</th><th>Last run</th><th>Next run</th><th></th></tr></thead><tbody>';
        foreach ($jobs as $j) {
            $dn = array_map(function ($i) use ($names) { return $names[(int) $i] ?? '(deleted)'; }, (array) ($j['dest_ids'] ?? []));
            $o .= '<tr><td><b>' . self::e($j['name']) . '</b><br><small>' . ['db' => 'Database', 'db_files' => 'Database + files', 'files' => 'Files only'][$j['scope']] . (!empty($j['encrypt']) ? ' · encrypted' : ' · not encrypted') . '</small></td><td>' . self::e(Schedule::describe($j['schedule'])) . (empty($j['enabled']) ? '<br><small class="bad">paused</small>' : '') . '</td><td>' . ($dn ? self::e(implode(', ', $dn)) : '<small>this server only</small>') . '</td><td class="nw">' . self::ago($j['last_run'] ?? 0) . (!empty($j['last_status']) ? '<br><small class="st-' . self::e($j['last_status']) . '">' . self::e($j['last_status']) . '</small>' : '') . '</td><td class="nw">' . (!empty($j['enabled']) && !empty($j['next_run']) ? self::e(self::when($j['next_run'], $tz)) : '—') . '</td><td class="nw acts">'
                . self::btn($c, 'run_job', ['id' => $j['id']], 'Run now', 'pri') . '<a class="kbk-btn" href="' . self::e($c['url'](['tab' => 'jobs', 'edit' => $j['id']])) . '">Edit</a>' . self::btn($c, 'toggle_job', ['id' => $j['id']], !empty($j['enabled']) ? 'Pause' : 'Resume') . self::btn($c, 'delete_job', ['id' => $j['id']], 'Delete', 'danger', 'Delete this job? Backups already made are kept.') . '</td></tr>';
        }
        return $o . '</tbody></table></div>';
    }

    private static function jobForm(Host $h, Store $s, array $c, string $tz, array $j, array $dests): string
    {
        $sc = $j['schedule'] ?? ['type' => 'daily', 'time' => '02:00', 'tz' => $tz]; $t = $sc['type'] ?? 'daily'; $r = $j['retention'] ?? ['keepLast' => 7, 'keepWeekly' => 4, 'keepMonthly' => 6]; $hasKey = (bool) $s->setting('pubkey');
        $enc = isset($j['encrypt']) ? !empty($j['encrypt']) : $hasKey; $sel = array_map('intval', (array) ($j['dest_ids'] ?? [])); $dow = (array) ($sc['dow'] ?? [1]);
        $o = '<form method="post" class="kbk-card kbk-form" action="' . self::e($c['url'](['tab' => 'jobs'])) . '">' . $c['csrf'] . '<input type="hidden" name="kbk_action" value="save_job"><input type="hidden" name="id" value="' . (int) ($j['id'] ?? 0) . '"><h3>' . (empty($j['id']) ? 'New backup job' : 'Edit job') . '</h3>';
        $o .= '<label>Name<input name="name" required maxlength="80" value="' . self::e($j['name'] ?? 'Nightly backup') . '"></label>';
        $o .= '<label>What to back up<select name="scope">';
        foreach (['db_files' => 'Database + uploaded files (full snapshot)', 'db' => 'Database only', 'files' => 'Files only'] as $k => $l) $o .= '<option value="' . $k . '"' . (($j['scope'] ?? 'db_files') === $k ? ' selected' : '') . '>' . $l . '</option>'; $o .= '</select></label>';
        $o .= '<fieldset><legend>How often</legend><label>Schedule<select name="sch_type" id="kbk-sch">'; foreach (['manual' => 'Only when I press Run now', 'interval' => 'Every N minutes / hours / days', 'daily' => 'Every day', 'weekly' => 'Certain days of the week', 'monthly' => 'Once a month', 'cron' => 'Advanced: cron expression'] as $k => $l) $o .= '<option value="' . $k . '"' . ($t === $k ? ' selected' : '') . '>' . $l . '</option>'; $o .= '</select></label>';
        $o .= '<div data-sch="interval"><label>Every<input type="number" min="1" name="sch_every" value="' . (int) ($sc['every'] ?? 6) . '"></label><label>Unit<select name="sch_unit">'; foreach (['minutes', 'hours', 'days'] as $u) $o .= '<option' . (($sc['unit'] ?? 'hours') === $u ? ' selected' : '') . '>' . $u . '</option>'; $o .= '</select></label></div>';
        $o .= '<div data-sch="daily weekly monthly"><label>At (24-hour time)<input type="time" name="sch_time" value="' . self::e($sc['time'] ?? '02:00') . '"></label></div>';
        $o .= '<div data-sch="weekly"><span class="kbk-lab">On</span> '; foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'] as $k => $l) $o .= '<label class="kbk-chk"><input type="checkbox" name="sch_dow[]" value="' . $k . '"' . (in_array($k, $dow) ? ' checked' : '') . '>' . $l . '</label>'; $o .= '</div>';
        $o .= '<div data-sch="monthly"><label>Day of month<select name="sch_dom">'; for ($i = 1; $i <= 28; $i++) $o .= '<option value="' . $i . '"' . (($sc['dom'] ?? 1) == $i ? ' selected' : '') . '>' . $i . '</option>'; $o .= '<option value="last"' . (($sc['dom'] ?? '') === 'last' ? ' selected' : '') . '>last day</option></select></label></div>';
        $o .= '<div data-sch="cron"><label>Cron (minute hour day month weekday)<input name="sch_cron" placeholder="30 1 * * 1,4" value="' . self::e($sc['cron'] ?? '') . '"></label></div>';
        $o .= '<label>Time zone<input name="sch_tz" value="' . self::e($sc['tz'] ?? $tz) . '"></label></fieldset>';
        $o .= '<fieldset><legend>Where to send it</legend>';
        if (!$dests) $o .= '<p class="kbk-note">No destinations yet — the copy will stay on this server. <a href="' . self::e($c['url'](['tab' => 'destinations'])) . '">Add one</a> (cloud bucket, NAS, FTP/SFTP…).</p>';
        foreach ($dests as $d) $o .= '<label class="kbk-chk"><input type="checkbox" name="dest_ids[]" value="' . (int) $d['id'] . '"' . (in_array((int) $d['id'], $sel, true) ? ' checked' : '') . '> ' . self::e($d['name']) . ' <small>(' . self::e((Registry::TYPES[$d['type']])::meta()['label']) . (empty($d['enabled']) ? ', disabled' : '') . ')</small></label>';
        $o .= '<label>Keep this many recent copies on this server<input type="number" min="0" max="20" name="keep_local" value="' . (int) ($j['keep_local'] ?? 2) . '"></label><small class="kbk-note">0 = delete the local copy once it has been sent successfully (recommended when sending off-site).</small></fieldset>';
        $o .= '<fieldset><legend>How long to keep copies at the destinations</legend><div class="kbk-ret"><label>Newest N<input type="number" min="0" name="ret_last" value="' . (int) ($r['keepLast'] ?? 0) . '"></label><label>Last N days<input type="number" min="0" name="ret_days" value="' . (int) ($r['keepDays'] ?? 0) . '"></label><label>1 per week for N weeks<input type="number" min="0" name="ret_weekly" value="' . (int) ($r['keepWeekly'] ?? 0) . '"></label><label>1 per month for N months<input type="number" min="0" name="ret_monthly" value="' . (int) ($r['keepMonthly'] ?? 0) . '"></label></div><small class="kbk-note">All rules are combined — a copy is kept if any rule keeps it. The newest copy is never deleted. 0 = rule off; all zero = keep everything.</small></fieldset>';
        $o .= '<label class="kbk-chk"><input type="checkbox" name="encrypt" value="1"' . ($enc ? ' checked' : '') . '> Encrypt before leaving this server' . ($hasKey ? '' : ' <small class="bad">(set a recovery key on the Encryption tab first)</small>') . '</label>';
        $o .= '<label class="kbk-chk"><input type="checkbox" name="notify" value="1"' . (($j['notify'] ?? 1) ? ' checked' : '') . '> E-mail the addresses in Settings if this job fails</label><label class="kbk-chk"><input type="checkbox" name="enabled" value="1"' . (($j['enabled'] ?? 1) ? ' checked' : '') . '> Job is active</label>';
        return $o . '<p><button class="kbk-btn pri">Save job</button> <a class="kbk-btn" href="' . self::e($c['url'](['tab' => 'jobs'])) . '">Cancel</a></p></form>';
    }

    // ───────── Destinations
    private static function tab_destinations(Host $h, Store $s, array $c, string $tz): string
    {
        $cat = Registry::catalogue($h); $dests = $s->dests(); $eid = (int) ($c['edit'] ?? 0); $edit = $eid ? $s->dest($eid) : null; $newType = $edit['type'] ?? ($c['newtype'] ?? '');
        $o = '<p class="kbk-note">A destination is somewhere a copy can be sent. Add as many as you like — the best protection is one copy on your own network and one off-site.</p>';
        if ($dests) {
            $o .= '<div class="kbk-tablewrap"><table class="kbk-t"><thead><tr><th>Name</th><th>Type</th><th>Located</th><th>Last test</th><th></th></tr></thead><tbody>';
            foreach ($dests as $d) { $m = (Registry::TYPES[$d['type']])::meta();
                $o .= '<tr><td><b>' . self::e($d['name']) . '</b>' . (empty($d['enabled']) ? '<br><small class="bad">disabled</small>' : '') . '</td><td>' . self::e($m['label']) . '</td><td>' . self::e(Controller::JURIS[$d['jurisdiction'] ?? 'UNKNOWN'] ?? '') . '</td><td class="nw">' . (!empty($d['last_test']) ? '<span class="st-' . (!empty($d['last_test_ok']) ? 'ok' : 'failed') . '">' . (!empty($d['last_test_ok']) ? 'passed' : 'failed') . '</span> ' . self::ago($d['last_test']) . (empty($d['last_test_ok']) ? '<br><small>' . self::e($d['last_test_msg'] ?? '') . '</small>' : '') : 'not tested') . '</td><td class="nw acts">'
                    . self::btn($c, 'test_dest', ['id' => $d['id']], 'Test', 'pri') . '<a class="kbk-btn" href="' . self::e($c['url'](['tab' => 'destinations', 'edit' => $d['id']])) . '">Edit</a>' . self::btn($c, 'delete_dest', ['id' => $d['id']], 'Delete', 'danger', 'Delete this destination? Files already sent there are not removed.') . '</td></tr>'; }
            $o .= '</tbody></table></div>';
        }
        if (!$newType) {
            $o .= '<h3>Add a destination</h3><div class="kbk-grid">'; $groups = [];
            foreach ($cat as $t => $m) $groups[$m['group']][$t] = $m;
            foreach ($groups as $g => $items) { $o .= '<div class="kbk-card"><h4>' . self::e($g) . '</h4>'; foreach ($items as $t => $m) $o .= '<p><a class="kbk-btn ' . ($m['available'] ? '' : 'dis') . '" href="' . self::e($c['url'](['tab' => 'destinations', 'newtype' => $t])) . '">' . self::e($m['label']) . '</a><br><small>' . self::e($m['desc']) . ($m['available'] ? '' : ' <b class="bad">Unavailable: ' . self::e($m['note']) . '</b>') . '</small></p>'; $o .= '</div>'; }
            $o .= '</div><p class="kbk-note">Coming in a later release: Azure Blob Storage, Google Cloud Storage, rsync and rclone. Many NAS and appliances (Synology, QNAP, Acronis) are already covered by SFTP, WebDAV, S3-compatible or a mounted folder — see the guide on the Encryption &amp; restore tab.</p>';
        } else $o .= self::destForm($h, $c, $cat[$newType] ?? null, $newType, $edit ?: []);
        $o .= '<h3>Let a NAS or backup tool pull the latest copy</h3><div class="kbk-card"><p>Instead of this server pushing, your NAS (e.g. Synology Hyper Backup / Cloud Sync, Acronis, rclone, a cron <code>curl</code>) can fetch the newest snapshot over HTTPS using a secret token.</p>';
        $tokens = (array) $s->setting('pull_tokens', []); foreach ($tokens as $t) $o .= '<div class="kbk-row"><span>' . self::e($t['label']) . ' <small>(' . ($t['ips'] ? 'only ' . self::e($t['ips']) : 'any address') . '; last used ' . self::ago($t['last_used']) . ')</small></span><span>' . self::btn($c, 'revoke_pull', ['id' => $t['id']], 'Revoke', 'danger') . '</span></div>';
        $o .= '<form method="post" class="kbk-inl" action="' . self::e($c['url'](['tab' => 'destinations'])) . '">' . $c['csrf'] . '<input type="hidden" name="kbk_action" value="create_pull"><input name="label" placeholder="Label, e.g. Office NAS" maxlength="60"> <input name="ips" placeholder="Allowed IPs/CIDR (optional)"> <button class="kbk-btn">Create token</button></form>';
        return $o . '<p class="kbk-note">Endpoint: <code>' . self::e($c['pull']) . '</code> — send <code>Authorization: Bearer &lt;token&gt;</code>. <code>?get=list</code> lists snapshots; <code>?get=&lt;file name&gt;</code> downloads a file from the latest one (resumable).</p></div>';
    }

    private static function destForm(Host $h, array $c, ?array $m, string $type, array $d): string
    {
        if (!$m) return '<p>Unknown type.</p>';
        $cfg = $d['config'] ?? []; $o = '<form method="post" class="kbk-card kbk-form" action="' . self::e($c['url'](['tab' => 'destinations'])) . '">' . $c['csrf'] . '<input type="hidden" name="kbk_action" value="save_dest"><input type="hidden" name="id" value="' . (int) ($d['id'] ?? 0) . '"><input type="hidden" name="type" value="' . self::e($type) . '"><h3>' . self::e($m['label']) . '</h3><p class="kbk-note">' . self::e($m['desc']) . '</p>';
        $o .= '<label>Name<input name="name" required maxlength="80" value="' . self::e($d['name'] ?? '') . '" placeholder="e.g. Office NAS"></label>';
        foreach ($m['fields'] as $f) {
            $n = 'cfg_' . $type . '__' . $f['name']; $v = $cfg[$f['name']] ?? ($f['default'] ?? ''); $ft = $f['type'] ?? 'text'; $help = !empty($f['help']) ? '<small class="kbk-note">' . self::e($f['help']) . '</small>' : '';
            if ($ft === 'bool') { $o .= '<label class="kbk-chk"><input type="checkbox" name="' . $n . '" value="1"' . ($v === '1' || $v === 1 || $v === true ? ' checked' : '') . '> ' . self::e($f['label']) . '</label>' . $help; continue; }
            if ($ft === 'select') { $o .= '<label>' . self::e($f['label']) . '<select name="' . $n . '"' . (($f['_ui'] ?? '') === 'preset' ? ' id="kbk-preset"' : '') . '>'; foreach ($f['options'] as $k => $l) $o .= '<option value="' . self::e($k) . '"' . ((string) $v === (string) $k ? ' selected' : '') . '>' . self::e($l) . '</option>'; $o .= '</select>' . $help . '</label>'; continue; }
            if ($ft === 'textarea') { $o .= '<label>' . self::e($f['label']) . '<textarea name="' . $n . '" rows="4" autocomplete="off" placeholder="' . (!empty($f['secret']) && !empty($cfg[$f['name']]) ? 'Saved — leave empty to keep' : '') . '"></textarea>' . $help . '</label>'; continue; }
            $sec = !empty($f['secret']); $o .= '<label>' . self::e($f['label']) . '<input name="' . $n . '" type="' . ($sec ? 'password' : ($ft === 'number' ? 'number' : 'text')) . '" autocomplete="off" ' . (!empty($f['required']) && !($sec && !empty($cfg[$f['name']])) ? 'required ' : '') . 'value="' . ($sec ? '' : self::e($v)) . '"' . ($sec && !empty($cfg[$f['name']]) ? ' placeholder="Saved — leave empty to keep"' : '') . '>' . $help . '</label>';
        }
        $o .= '<label>Where is this storage physically located?<select name="jurisdiction">'; foreach (Controller::JURIS as $k => $l) $o .= '<option value="' . $k . '"' . (($d['jurisdiction'] ?? 'UNKNOWN') === $k ? ' selected' : '') . '>' . self::e($l) . '</option>'; $o .= '</select><small class="kbk-note">Used for the data-protection overview — it does not change how the copy is sent.</small></label>';
        $o .= '<label class="kbk-chk"><input type="checkbox" name="no_delete" value="1"' . (!empty($d['no_delete']) ? ' checked' : '') . '> Never delete old copies here (this server will not apply retention to this destination)</label><label class="kbk-chk"><input type="checkbox" name="enabled" value="1"' . (($d['enabled'] ?? 1) ? ' checked' : '') . '> Destination is active</label>';
        if ($type === 's3') $o .= '<script>window.KBK_S3=' . json_encode(Destinations\S3::presets(), JSON_UNESCAPED_SLASHES) . ';</script>';
        return $o . '<p><button class="kbk-btn pri">Save destination</button> <a class="kbk-btn" href="' . self::e($c['url'](['tab' => 'destinations'])) . '">Cancel</a></p></form>';
    }

    // ───────── History
    private static function tab_history(Host $h, Store $s, array $c, string $tz): string
    {
        $o = ''; $staged = Engine::staged($h);
        $o .= '<h3>Copies held on this server</h3>';
        if (!$staged) $o .= '<div class="kbk-card"><p>None right now. Run a job (or “Dump the database now”) and its files appear here for download.</p></div>';
        foreach ($staged as $x) { $o .= '<div class="kbk-card"><div class="kbk-row"><b>' . self::e(self::when($x['time'], $tz)) . '</b><span>' . Util::human($x['bytes']) . '</span></div>'; foreach ($x['files'] as $f) $o .= '<div class="kbk-row"><span>' . self::e($f['name']) . '</span><span><a class="kbk-btn" href="' . self::e($c['dl'](['kind' => 'file', 'stem' => $x['stem'], 'file' => $f['name']])) . '">Download ' . Util::human($f['size']) . '</a></span></div>';
            $o .= '<div class="kbk-acts"><a class="kbk-btn pri" href="' . self::e($c['dl'](['kind' => 'zip', 'stem' => $x['stem']])) . '">Download everything (.zip)</a>' . self::btn($c, 'delete_staged', ['stem' => $x['stem']], 'Remove from this server', 'danger', 'Remove this copy from the server? Copies sent to destinations are not affected.') . '</div></div>'; }
        $o .= '<h3>Recent runs</h3>'; $runs = $s->runs(30); $jn = []; foreach ($s->jobs() as $j) $jn[(int) $j['id']] = $j['name'];
        if (!$runs) return $o . '<p>No runs yet.</p>';
        $o .= '<div class="kbk-tablewrap"><table class="kbk-t"><thead><tr><th>When</th><th>Job</th><th>Status</th><th>Size</th><th>Details</th></tr></thead><tbody>';
        foreach ($runs as $r) { $live = in_array($r['status'], ['queued', 'running'], true);
            $o .= '<tr' . ($live ? ' data-live="' . (int) $r['id'] . '"' : '') . '><td class="nw">' . self::e(self::when($r['started'], $tz)) . '</td><td>' . self::e($jn[(int) $r['job_id']] ?? '—') . '<br><small>' . self::e($r['trigger']) . '</small></td><td class="nw"><span class="st-' . self::e($r['status']) . '">' . self::e($r['status']) . '</span>' . ($live ? ' <span data-pct>' . (int) $r['progress'] . '%</span>' : '') . '</td><td class="nw">' . ($r['bytes'] ? Util::human($r['bytes']) : '—') . '</td><td><span data-msg>' . self::e($r['message']) . '</span>';
            foreach ($r['results'] ?? [] as $x) $o .= '<br><small class="' . (!empty($x['ok']) ? 'st-ok' : 'st-failed') . '">' . (!empty($x['ok']) ? '✔' : '✘') . ' ' . self::e($x['name'] ?? '') . ': ' . self::e($x['message'] ?? '') . '</small>';
            if (!empty($r['log'])) $o .= '<details><summary>Log</summary><pre class="kbk-pre">' . self::e($r['log']) . '</pre></details>'; $o .= '</td></tr>'; }
        return $o . '</tbody></table></div>';
    }

    // ───────── Encryption
    private static function tab_encryption(Host $h, Store $s, array $c, string $tz): string
    {
        $pk = $s->setting('pubkey'); $fp = $s->setting('key_fp');
        $o = '<div class="kbk-card ' . ($pk ? 'good' : 'warn') . '"><b>Encryption is ' . ($pk ? 'ON' : 'OFF') . '</b>' . ($pk ? '<br>Recovery key fingerprint: <code>' . self::e($fp) . '</code> · created ' . self::e(self::when($s->setting('key_created'), $tz)) . '<br>This server holds only the <i>public</i> half. Nobody — including this server and your cloud provider — can open the copies without your recovery key.' : '<br>Backups are sent as plain files. Switch it on before sending data to any storage you do not fully control.') . '</div>';
        $o .= '<div class="kbk-card"><h3>' . ($pk ? 'Replace the recovery key' : 'Create your recovery key') . '</h3><p>Your browser makes a key pair right now. The <b>private recovery key is shown once, on this page only</b>, and is never sent to this server. If you lose it, encrypted copies <b>cannot be recovered by anyone</b>.</p>'
            . '<form method="post" id="kbk-keyform" action="' . self::e($c['url'](['tab' => 'encryption'])) . '">' . $c['csrf'] . '<input type="hidden" name="kbk_action" value="save_key"><input type="hidden" name="pubkey" id="kbk-pub">'
            . '<p><button type="button" class="kbk-btn pri" id="kbk-gen">Generate key in this browser</button> <span id="kbk-gen-s" class="kbk-note"></span></p>'
            . '<div id="kbk-keyout" hidden><p><b>1.</b> Download the recovery key and put it somewhere safe and offline (password manager, USB stick in a safe, printed copy):</p><textarea class="kbk-pre" readonly rows="7" id="kbk-priv"></textarea><p>Fingerprint: <code id="kbk-fp"></code> <button type="button" class="kbk-btn" id="kbk-dlkey">Download key file</button> <button type="button" class="kbk-btn" id="kbk-cpkey">Copy</button></p>'
            . '<label class="kbk-chk"><input type="checkbox" name="ack" value="1" id="kbk-ack"> <b>2.</b> I have saved the recovery key. I understand it will not be shown again.</label><p><button class="kbk-btn pri" id="kbk-save" disabled>Switch encryption on</button></p></div></form>'
            . '<details><summary>My browser cannot do this / I prefer the server to make the key</summary><p>The server can generate the key instead. It is still shown only once, but it passes through the server&#39;s memory once.</p>' . self::btn($c, 'server_keygen', [], 'Generate on the server') . '</details>'
            . ($pk ? self::btn($c, 'remove_key', [], 'Turn encryption off', 'danger', 'Turn encryption OFF? New backups will be plain files.') : '') . '</div>';
        $o .= '<div class="kbk-card"><h3>How to open an encrypted backup (restore steps)</h3><ol><li>Download the <b>Restore Kit</b> below to a trusted computer — it works offline.</li><li>Download the <code>.kbk</code> file(s) from History &amp; downloads, or fetch them from your NAS / cloud.</li><li>Open <code>kreck-decrypt.html</code> in a browser, choose the <code>.kbk</code> file and your recovery key file, and press Decrypt. (Nothing is uploaded.) For very large files use <code>php kreck-decrypt.php</code> or the plain OpenSSL steps in <code>README.txt</code>.</li><li>You get the original <code>.sql</code> / <code>.tar.gz</code> / <code>manifest.json</code> — verify against the SHA-256 values in the manifest, then restore (README has the exact commands).</li></ol><p><a class="kbk-btn pri" href="' . self::e($c['dl'](['kind' => 'kit'])) . '">Download the Restore Kit</a></p></div>';
        return $o;
    }

    // ───────── Settings
    private static function tab_settings(Host $h, Store $s, array $c, string $tz): string
    {
        $o = '<form method="post" class="kbk-card kbk-form" action="' . self::e($c['url'](['tab' => 'settings'])) . '">' . $c['csrf'] . '<input type="hidden" name="kbk_action" value="save_settings"><h3>Failure alerts</h3><label>E-mail addresses (comma separated)<input name="notify_emails" value="' . self::e($s->setting('notify_emails', '')) . '" placeholder="it@school.example, head@school.example"></label><p><button class="kbk-btn pri">Save</button></p></form>';
        $o .= '<div class="kbk-card"><h3>Make scheduled backups run</h3>';
        if (!empty($c['cli']) && empty($c['hidecron'])) $o .= '<p>Add this line to the server&#39;s cron (every 5 minutes is plenty — it only works when a job is due):</p><pre class="kbk-pre">*/5 * * * * ' . self::e((Util::phpCli() ?: 'php') . ' ' . $c['cli'] . ' --due') . '</pre>';
        if (!empty($c['webcron'])) $o .= '<p>No shell cron? Point an external uptime/cron service at this address every 5 minutes:</p><pre class="kbk-pre">' . self::e($c['webcron']) . '</pre>';
        if (!empty($c['note'])) $o .= '<p class="kbk-note">' . self::e($c['note']) . '</p>';
        $o .= '</div><div class="kbk-card"><h3>This server</h3>';
        $tools = DbDump::tools(); $rows = ['Staging folder' => $h->stagingDir(), 'Database dump tool' => array_filter($tools) ? implode(', ', array_keys(array_filter($tools))) : 'built-in PHP dumper (slower, fully supported)', 'Archive format' => class_exists('PharData') ? 'tar.gz' : (class_exists('ZipArchive') ? 'zip' : 'none'), 'Free space (staging)' => (($f = Util::freeSpace(Util::ensureStaging($h))) === null ? 'unknown' : Util::human($f))];
        foreach ($rows as $k => $v) $o .= '<div class="kbk-row"><span>' . self::e($k) . '</span><span>' . self::e($v) . '</span></div>';
        return $o . '</div>';
    }

    private static function css(): string
    {
        return '<style>.kbk{--bg:var(--kbk-bg,#fff);--fg:var(--kbk-fg,#1f2937);--mut:#6b7280;--ln:rgba(127,127,127,.28);--ac:#2563eb;--ok:#15803d;--bad:#b91c1c;--wn:#b45309;color:var(--fg);font:15px/1.5 system-ui,sans-serif;max-width:1100px}.kbk *{box-sizing:border-box}@media(prefers-color-scheme:dark){.kbk{--mut:#9ca3af;--ac:#60a5fa;--ok:#4ade80;--bad:#f87171;--wn:#fbbf24}}
.kbk-h{margin:.2em 0}.kbk-sub,.kbk-note,.kbk small{color:var(--mut)}.kbk-tabs{display:flex;gap:.25rem;overflow-x:auto;border-bottom:1px solid var(--ln);margin:1rem 0}.kbk-tabs a{padding:.5rem .8rem;white-space:nowrap;text-decoration:none;color:inherit;border-bottom:2px solid transparent}.kbk-tabs a.on{border-color:var(--ac);color:var(--ac);font-weight:600}
.kbk-card{border:1px solid var(--ln);border-radius:10px;padding:1rem;margin:0 0 1rem}.kbk-card.good{border-color:var(--ok)}.kbk-card.bad{border-color:var(--bad)}.kbk-card.warn{border-color:var(--wn)}.kbk-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:1rem}.kbk .big{font-size:1.8rem;margin:.2rem 0;font-weight:600}
.kbk-row{display:flex;justify-content:space-between;gap:1rem;padding:.25rem 0;border-top:1px solid var(--ln)}.kbk-row>span:last-child{text-align:right;white-space:nowrap}.kbk-acts{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.6rem}.kbk-inl{display:inline}
.kbk-btn{display:inline-block;border:1px solid var(--ln);background:transparent;color:inherit;border-radius:8px;padding:.4rem .8rem;font:inherit;cursor:pointer;text-decoration:none;margin:.1rem}.kbk-btn.pri{background:var(--ac);border-color:var(--ac);color:#fff}.kbk-btn.danger{color:var(--bad);border-color:var(--bad)}.kbk-btn.dis{opacity:.55}.kbk-btn[disabled]{opacity:.45;cursor:not-allowed}
.kbk-flash{padding:.7rem 1rem;border-radius:8px;margin:1rem 0;border:1px solid}.kbk-flash.ok{border-color:var(--ok);color:var(--ok)}.kbk-flash.err{border-color:var(--bad);color:var(--bad)}
.kbk-tablewrap{overflow-x:auto;margin-bottom:1rem}.kbk-t{width:100%;border-collapse:collapse}.kbk-t th,.kbk-t td{padding:.5rem;border-bottom:1px solid var(--ln);text-align:left;vertical-align:top}.kbk-t td.nw{white-space:nowrap}.kbk-t td.acts{text-align:right;white-space:nowrap}.kbk .bad{color:var(--bad)}.st-ok{color:var(--ok)}.st-failed{color:var(--bad)}.st-partial,.st-queued,.st-running{color:var(--wn)}
.kbk-form label{display:block;margin:.6rem 0}.kbk-form input:not([type=checkbox]),.kbk-form select,.kbk-form textarea{display:block;width:100%;max-width:520px;padding:.4rem .5rem;font:inherit;border:1px solid var(--ln);border-radius:6px;background:transparent;color:inherit}.kbk-chk{display:inline-flex!important;gap:.4rem;align-items:center;margin-right:.8rem}.kbk-form fieldset{border:1px solid var(--ln);border-radius:8px;margin:1rem 0}.kbk-ret{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.6rem}
.kbk-pre{display:block;width:100%;font:13px/1.4 ui-monospace,monospace;background:rgba(127,127,127,.12);padding:.6rem;border-radius:6px;overflow:auto;white-space:pre-wrap;word-break:break-all;color:inherit;border:1px solid var(--ln)}[data-sch]{display:none}@media(max-width:600px){.kbk-row{flex-direction:column;gap:0}.kbk-row>span:last-child{text-align:left;white-space:normal}}</style>';
    }

    private static function js(): string
    {
        return <<<'JS'
<script>(function(){var R=document.getElementById('kbk');if(!R)return;
var sch=document.getElementById('kbk-sch');function fit(){if(!sch)return;R.querySelectorAll('[data-sch]').forEach(function(d){d.style.display=d.getAttribute('data-sch').split(' ').indexOf(sch.value)>=0?'block':'none'})}if(sch){sch.addEventListener('change',fit);fit()}
var pre=document.getElementById('kbk-preset');if(pre&&window.KBK_S3){pre.addEventListener('change',function(){var p=window.KBK_S3.filter(function(x){return x.id===pre.value})[0];if(!p)return;var f=function(n){return R.querySelector('[name="cfg_s3__'+n+'"]')};if(f('endpoint'))f('endpoint').value=p.endpoint||'';if(f('region')&&p.region)f('region').value=p.region;if(f('path_style'))f('path_style').checked=!!p.path_style})}
function b64(buf){var s='',b=new Uint8Array(buf);for(var i=0;i<b.length;i++)s+=String.fromCharCode(b[i]);return btoa(s)}
function pem(buf,t){var b=b64(buf).replace(/(.{64})/g,'$1\n');return '-----BEGIN '+t+'-----\n'+b+'\n-----END '+t+'-----\n'}
function save(name,text){var a=document.createElement('a');a.href=URL.createObjectURL(new Blob([text],{type:'application/x-pem-file'}));a.download=name;document.body.appendChild(a);a.click();setTimeout(function(){URL.revokeObjectURL(a.href);a.remove()},500)}
R.querySelectorAll('[data-dl-text]').forEach(function(b){b.addEventListener('click',function(){save(b.getAttribute('data-name'),document.getElementById(b.getAttribute('data-dl-text')).value)})});
var g=document.getElementById('kbk-gen');if(g){var st=document.getElementById('kbk-gen-s');g.addEventListener('click',function(){
if(!window.crypto||!crypto.subtle){st.textContent='This browser (or a non-HTTPS page) cannot make keys. Use the server option below.';return}
g.disabled=true;st.textContent='Generating… (a few seconds)';
crypto.subtle.generateKey({name:'RSA-OAEP',modulusLength:3072,publicExponent:new Uint8Array([1,0,1]),hash:'SHA-1'},true,['encrypt','decrypt']).then(function(k){return Promise.all([crypto.subtle.exportKey('spki',k.publicKey),crypto.subtle.exportKey('pkcs8',k.privateKey)])}).then(function(x){
var pub=pem(x[0],'PUBLIC KEY'),prv=pem(x[1],'PRIVATE KEY');document.getElementById('kbk-pub').value=pub;document.getElementById('kbk-priv').value=prv;
return crypto.subtle.digest('SHA-256',x[0]).then(function(d){var h=Array.prototype.map.call(new Uint8Array(d),function(v){return('0'+v.toString(16)).slice(-2)}).join('');document.getElementById('kbk-fp').textContent=h.match(/.{1,4}/g).slice(0,8).join(' ')})}).then(function(){
document.getElementById('kbk-keyout').hidden=false;st.textContent='Key created in your browser. It has not been sent anywhere.'}).catch(function(e){g.disabled=false;st.textContent='Could not generate: '+e})});
var ack=document.getElementById('kbk-ack'),sv=document.getElementById('kbk-save'),dk=document.getElementById('kbk-dlkey'),dl=false;
document.getElementById('kbk-dlkey').addEventListener('click',function(){save('kreck-recovery-key.pem',document.getElementById('kbk-priv').value);dl=true;sv.disabled=!ack.checked});
document.getElementById('kbk-cpkey').addEventListener('click',function(){var t=document.getElementById('kbk-priv');t.select();try{document.execCommand('copy');dl=true}catch(e){}sv.disabled=!ack.checked});
ack.addEventListener('change',function(){sv.disabled=!(ack.checked&&dl)});
document.getElementById('kbk-keyform').addEventListener('submit',function(){/* the private key lives only in the unnamed textarea: it is never posted */})}
var live=R.querySelectorAll('tr[data-live]');if(live.length){var url=R.getAttribute('data-ajax');(function tick(){var n=0;live.forEach(function(tr){var id=tr.getAttribute('data-live');fetch(url+(url.indexOf('?')<0?'?':'&')+'poll='+id,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){if(j.error)return;tr.querySelector('[data-pct]')&&(tr.querySelector('[data-pct]').textContent=j.progress+'%');tr.querySelector('[data-msg]').textContent=j.message;if(j.finished){location.reload()}else n++}).catch(function(){})});setTimeout(tick,2500)})()}
})();</script>
JS;
    }
}
