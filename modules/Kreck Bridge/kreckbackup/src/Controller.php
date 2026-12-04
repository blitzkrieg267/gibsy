<?php
namespace Kreck\Backup;

/** Handles every POST action of the hub, plus the download/poll/pull helpers. Hosts call handle() with their CSRF check in $ctx['csrfOk']. */
class Controller
{
    const JURIS = ['BW' => 'Botswana', 'ZA' => 'South Africa', 'EU' => 'Europe (EU)', 'US' => 'United States', 'AS' => 'Asia', 'OTHER' => 'Other country', 'UNKNOWN' => 'Not sure'];

    private static function ok(string $m, string $tab, array $x = []): array { return ['type' => 'ok', 'msg' => $m, 'tab' => $tab] + $x; }
    private static function err(string $m, string $tab): array { return ['type' => 'err', 'msg' => $m, 'tab' => $tab]; }

    /** @return array{type:string,msg:string,tab:string,once?:array,run?:int} */
    public static function handle(Host $h, Store $s, array $post, array $ctx): array
    {
        if (empty($ctx['csrfOk']($post))) return self::err('Your session expired. Please try again.', '');
        $a = (string) ($post['kbk_action'] ?? '');
        switch ($a) {
            case 'save_job': return self::saveJob($h, $s, $post);
            case 'delete_job': $s->deleteJob((int) $post['id']); return self::ok('Job deleted. Backups already made were not deleted.', 'jobs');
            case 'toggle_job': $j = $s->job((int) $post['id']); if (!$j) return self::err('Unknown job.', 'jobs'); $en = empty($j['enabled']) ? 1 : 0;
                $s->saveJob(['id' => $j['id'], 'enabled' => $en, 'next_run' => $en ? Schedule::next($j['schedule'], time(), $j['schedule']['tz'] ?? $h->timezone()) : 0] + $j); return self::ok($en ? 'Job resumed.' : 'Job paused.', 'jobs');
            case 'run_job': return self::runJob($h, $s, (int) $post['id'], 'manual', $ctx);
            case 'quick_dump': return self::quick($h, $s, $ctx);
            case 'save_dest': return self::saveDest($h, $s, $post);
            case 'test_dest': return self::testDest($h, $s, (int) $post['id']);
            case 'delete_dest':
                $id = (int) $post['id']; $s->deleteDest($id);
                foreach ($s->jobs() as $j) if (in_array($id, array_map('intval', (array) ($j['dest_ids'] ?? [])), true)) $s->saveJob(['id' => $j['id'], 'dest_ids' => array_values(array_diff(array_map('intval', $j['dest_ids']), [$id]))] + $j);
                return self::ok('Destination deleted. Files already sent there were not removed.', 'destinations');
            case 'delete_staged':
                $stem = (string) ($post['stem'] ?? ''); if (!preg_match('~^kreck-[a-z0-9\-]+-\d{8}-\d{6}-j\d+$~', $stem)) return self::err('Invalid snapshot.', 'history');
                Util::rrmdir(rtrim($h->stagingDir(), '/') . '/' . $stem); return self::ok('Removed from this server.', 'history');
            case 'save_key': return self::saveKey($s, $post);
            case 'server_keygen': return self::serverKey($s);
            case 'remove_key': $s->setSetting('pubkey', ''); $s->setSetting('key_fp', ''); return self::ok('Encryption is now off. New backups will NOT be encrypted until you set a key again. Existing encrypted backups still need the old recovery key.', 'encryption');
            case 'save_settings':
                $list = array_filter(array_map('trim', preg_split('~[,;\s]+~', (string) ($post['notify_emails'] ?? '')))); foreach ($list as $e) if (!filter_var($e, FILTER_VALIDATE_EMAIL)) return self::err('“' . $e . '” is not a valid e-mail address.', 'settings');
                $s->setSetting('notify_emails', implode(', ', $list)); return self::ok('Settings saved.', 'settings');
            case 'create_pull':
                $t = Pull::newToken(); $list = (array) $s->setting('pull_tokens', []);
                $list[] = ['id' => bin2hex(random_bytes(4)), 'label' => substr(trim((string) ($post['label'] ?? '')) ?: 'NAS', 0, 60), 'hash' => $t['hash'], 'ips' => trim((string) ($post['ips'] ?? '')), 'created' => time(), 'last_used' => 0];
                $s->setSetting('pull_tokens', $list); return self::ok('Pull token created. Copy it now — it is shown only once.', 'destinations', ['once' => ['token' => $t['token']]]);
            case 'revoke_pull':
                $t = array_values(array_filter((array) $s->setting('pull_tokens', []), function ($x) use ($post) { return $x['id'] !== ($post['id'] ?? ''); })); $s->setSetting('pull_tokens', $t); return self::ok('Pull access revoked.', 'destinations');
        }
        return self::err('Unknown action.', '');
    }

    private static function saveJob(Host $h, Store $s, array $p): array
    {
        $name = trim((string) ($p['name'] ?? '')); if ($name === '') return self::err('Give the job a name.', 'jobs');
        $scope = (string) ($p['scope'] ?? 'db'); if (!in_array($scope, ['db', 'db_files', 'files'], true)) return self::err('Choose what to back up.', 'jobs');
        $sched = Form::scheduleFromPost($p, $h->timezone()); [$ok, $why] = Schedule::validate($sched); if (!$ok) return self::err($why, 'jobs');
        $enc = !empty($p['encrypt']) ? 1 : 0; if ($enc && !$s->setting('pubkey')) return self::err('Encryption needs a recovery key. Set it up on the Encryption tab first, or untick encryption.', 'jobs');
        $valid = array_map(function ($d) { return (int) $d['id']; }, $s->dests()); $ids = array_values(array_intersect(array_map('intval', (array) ($p['dest_ids'] ?? [])), $valid));
        $en = !empty($p['enabled']) ? 1 : 0; $id = (int) ($p['id'] ?? 0);
        $job = ['name' => substr($name, 0, 80), 'enabled' => $en, 'scope' => $scope, 'schedule' => $sched, 'retention' => Form::retentionFromPost($p), 'encrypt' => $enc, 'dest_ids' => $ids, 'keep_local' => max(0, min(20, (int) ($p['keep_local'] ?? 0))), 'notify' => !empty($p['notify']) ? 1 : 0, 'next_run' => $en ? Schedule::next($sched, time(), $sched['tz']) : 0];
        if ($id) $job['id'] = $id; $s->saveJob($job);
        return self::ok('Job saved. ' . Schedule::describe($sched) . ($job['next_run'] ? '; next run ' . gmdate('Y-m-d H:i', $job['next_run']) . ' UTC.' : '.'), 'jobs');
    }

    private static function saveDest(Host $h, Store $s, array $p): array
    {
        $type = (string) ($p['type'] ?? ''); if (!isset(Registry::TYPES[$type])) return self::err('Choose a destination type.', 'destinations');
        [$av, $note] = (Registry::TYPES[$type])::available(); if (!$av) return self::err($note, 'destinations');
        $name = trim((string) ($p['name'] ?? '')); if ($name === '') return self::err('Give the destination a name.', 'destinations');
        $id = (int) ($p['id'] ?? 0); $old = $id ? $s->dest($id) : null;
        [$cfg, $errs] = Form::destConfigFromPost($type, $p, $old['config'] ?? []); if ($errs) return self::err(implode(' ', $errs), 'destinations');
        $j = isset(self::JURIS[$p['jurisdiction'] ?? '']) ? $p['jurisdiction'] : 'UNKNOWN';
        $d = ['name' => substr($name, 0, 80), 'type' => $type, 'enabled' => !empty($p['enabled']) ? 1 : 0, 'config' => $cfg, 'jurisdiction' => $j, 'no_delete' => !empty($p['no_delete']) ? 1 : 0]; if ($id) $d['id'] = $id;
        $s->saveDest($d); return self::ok('Destination saved. Use “Test” to confirm it works.', 'destinations');
    }

    private static function testDest(Host $h, Store $s, int $id): array
    {
        $d = $s->dest($id); if (!$d) return self::err('Unknown destination.', 'destinations'); $t0 = microtime(true);
        try { [$ok, $m] = Registry::make($d['type'], $d['config'], $h)->test(); } catch (\Throwable $e) { $ok = false; $m = $e->getMessage(); }
        $s->saveDest(['id' => $id, 'last_test' => time(), 'last_test_ok' => $ok ? 1 : 0, 'last_test_msg' => Util::redact($m)] + $d);
        return $ok ? self::ok('“' . $d['name'] . '”: ' . $m . ' (' . round(microtime(true) - $t0, 1) . ' s)', 'destinations') : self::err('“' . $d['name'] . '” failed: ' . Util::redact($m), 'destinations');
    }

    private static function runJob(Host $h, Store $s, int $id, string $trigger, array $ctx): array
    {
        $job = $s->job($id); if (!$job) return self::err('Unknown job.', 'jobs'); $run = Service::queue($s, $job, $trigger);
        if (!empty($ctx['cli']) && Service::spawn($ctx['cli'], ['--run=' . $run])) return self::ok('Started in the background. Progress appears under History.', 'history', ['run' => $run]);
        if (!empty($ctx['onQueued'])) { $ctx['onQueued']($run); return self::ok('Queued. It starts within a minute or so — progress appears under History.', 'history', ['run' => $run]); }
        ignore_user_abort(true); if (function_exists('set_time_limit')) @set_time_limit(0);
        $r = Service::execute($h, $s, $id, $trigger, $run);
        return ($r['status'] ?? '') === 'ok' ? self::ok('Backup finished.', 'history', ['run' => $run]) : self::err('Backup ' . ($r['status'] ?? 'failed') . ': ' . (($r['error'] ?? '') ?: 'see History for details'), 'history');
    }

    private static function quick(Host $h, Store $s, array $ctx): array
    {
        $jid = 0; foreach ($s->jobs() as $j) if (!empty($j['system'])) $jid = (int) $j['id']; $enc = $s->setting('pubkey') ? 1 : 0;
        $job = ['name' => 'Quick database dump', 'system' => 1, 'enabled' => 0, 'scope' => 'db', 'schedule' => ['type' => 'manual'], 'retention' => [], 'encrypt' => $enc, 'dest_ids' => [], 'keep_local' => 3, 'notify' => 0]; if ($jid) $job['id'] = $jid;
        $jid = $s->saveJob($job); return self::runJob($h, $s, $jid, 'quick', $ctx);
    }

    private static function saveKey(Store $s, array $p): array
    {
        if (empty($p['ack'])) return self::err('Please confirm that you have saved the recovery key.', 'encryption');
        [$ok, $msg, $bits, $fp] = Crypto::checkPublicKey((string) ($p['pubkey'] ?? '')); if (!$ok) return self::err($msg, 'encryption');
        $s->setSetting('pubkey', trim($p['pubkey'])); $s->setSetting('key_fp', $fp); $s->setSetting('key_bits', $bits); $s->setSetting('key_created', time());
        return self::ok('Encryption is ON. New backups are encrypted before they leave this server. Keep your recovery key safe — without it encrypted backups cannot be opened.', 'encryption');
    }

    private static function serverKey(Store $s): array
    {
        $kp = Crypto::generateKeypair(3072); $fp = Crypto::fingerprint($kp['public']);
        $s->setSetting('pubkey', $kp['public']); $s->setSetting('key_fp', $fp); $s->setSetting('key_bits', 3072); $s->setSetting('key_created', time());
        return self::ok('Encryption is ON. The recovery key below was generated on the server and is shown ONLY NOW — save it before leaving this page.', 'encryption', ['once' => ['private' => $kp['private'], 'fp' => $fp]]);
    }

    /** Build the Restore Kit zip. Returns a temp file path. */
    public static function kitZip(Host $h, Store $s): string
    {
        $dir = dirname(__DIR__) . '/restorekit'; $tmp = Util::tmpFile(Util::ensureStaging($h), 'kit'); $z = new \ZipArchive(); $z->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (['README.txt', 'kreck-decrypt.html', 'kreck-decrypt.php'] as $f) $z->addFile($dir . '/' . $f, 'kreck-restore-kit/' . $f);
        $z->addFromString('kreck-restore-kit/SITE-INFO.txt', "KRECK restore kit for: " . $h->siteName() . " (" . $h->id() . ")\nGenerated: " . gmdate('c') . "\nRecovery key fingerprint (public half, safe to share): " . ($s->setting('key_fp') ?: 'none set') . "\nLibrary: " . Util::version() . "\n\nThe private recovery key is NOT in this kit. It was shown once when encryption was switched on.\n");
        $z->close(); return $tmp;
    }

    /** Resolve a staged download safely. Returns [path, name] or null. */
    public static function stagedFile(Host $h, string $stem, string $file): ?array
    {
        if (!preg_match('~^kreck-[a-z0-9\-]+-\d{8}-\d{6}-j\d+$~', $stem) || !preg_match('~^[A-Za-z0-9._\-]+$~', $file) || strpos($file, $stem) !== 0) return null;
        $p = rtrim($h->stagingDir(), '/') . '/' . $stem . '/' . $file; return is_file($p) ? [$p, $file] : null;
    }

    public static function poll(Store $s, int $runId): array
    {
        $r = $s->run($runId); if (!$r) return ['error' => 'unknown run'];
        return ['status' => $r['status'], 'progress' => (int) $r['progress'], 'message' => $r['message'], 'finished' => (int) $r['finished']];
    }

    /** Pull endpoint: ['status'=>int,'json'=>array] or ['status'=>200,'file'=>[path,name]] */
    public static function pull(Host $h, Store $s, string $token, string $ip, string $q): array
    {
        $found = null; $list = (array) $s->setting('pull_tokens', []);
        foreach ($list as $i => $t) if ($token !== '' && Pull::verify($token, $t['hash'])) { $found = $i; break; }
        if ($found === null) { usleep(300000); return ['status' => 401, 'json' => ['error' => 'invalid token']]; }
        if (!Pull::ipAllowed($ip, $list[$found]['ips'] ?? '')) return ['status' => 403, 'json' => ['error' => 'address not allowed']];
        $list[$found]['last_used'] = time(); $s->setSetting('pull_tokens', $list);
        $staged = Engine::staged($h); $latest = $staged[0] ?? null;
        if ($q === 'list') return ['status' => 200, 'json' => ['latest' => $latest ? ['stem' => $latest['stem'], 'time' => $latest['time'], 'files' => $latest['files']] : null, 'snapshots' => array_map(function ($x) { return ['stem' => $x['stem'], 'time' => $x['time'], 'bytes' => $x['bytes']]; }, $staged)]];
        $f = self::stagedFile($h, $latest['stem'] ?? '', $q); return $f ? ['status' => 200, 'file' => $f] : ['status' => 404, 'json' => ['error' => 'no such file in the latest snapshot']];
    }
}
