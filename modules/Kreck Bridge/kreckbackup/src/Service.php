<?php
namespace Kreck\Backup;

/**
 * Job/run orchestration shared by both hosts.
 *
 * job:  id,name,enabled(0/1),scope(db|db_files|files),schedule(array),retention(array),encrypt(0/1),dest_ids(int[]),keep_local(int),notify(0/1),next_run,last_run,last_status
 * dest: id,name,type,enabled(0/1),config(array, decrypted),jurisdiction(BW|ZA|EU|US|AS|OTHER|UNKNOWN),no_delete(0/1),last_test,last_test_ok,last_test_msg
 * run:  id,job_id,trigger(manual|schedule|cli|quick|queued),status(queued|running|ok|partial|failed),started,finished,progress,message,stem,bytes,parts(array),results(array),log
 */
class Service
{
    public static function jobForEngine(Store $s, array $job): array
    {
        $job['encrypt'] = !empty($job['encrypt']); $job['pubkey'] = (string) $s->setting('pubkey', ''); return $job;
    }

    public static function destsForJob(Store $s, array $job): array
    {
        $ids = array_map('intval', (array) ($job['dest_ids'] ?? [])); $out = [];
        foreach ($s->dests() as $d) if (in_array((int) $d['id'], $ids, true) && !empty($d['enabled'])) $out[] = ['id' => $d['id'], 'name' => $d['name'], 'type' => $d['type'], 'config' => $d['config'], 'no_delete' => !empty($d['no_delete'])];
        return $out;
    }

    public static function queue(Store $s, array $job, string $trigger): int
    {
        return $s->createRun(['job_id' => (int) ($job['id'] ?? 0), 'trigger' => $trigger, 'status' => 'queued', 'started' => time(), 'finished' => 0, 'progress' => 0, 'message' => 'Waiting to start', 'stem' => '', 'bytes' => 0, 'parts' => [], 'results' => [], 'log' => '']);
    }

    /** Execute (blocking). Returns the Engine result plus run_id and status. */
    public static function execute(Host $h, Store $s, int $jobId, string $trigger = 'manual', ?int $runId = null): array
    {
        $job = $s->job($jobId); if (!$job) throw new \RuntimeException('Unknown job.');
        $runId = $runId ?: self::queue($s, $job, $trigger);
        try { $lockFile = Util::ensureStaging($h) . '/.lock-job-' . $jobId; } catch (\Throwable $e) { $lockFile = sys_get_temp_dir() . '/kbk-lock-' . md5($h->id() . $jobId); }
        $lock = fopen($lockFile, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { $s->updateRun($runId, ['status' => 'failed', 'finished' => time(), 'message' => 'Another run of this job is already in progress.']); return ['ok' => false, 'error' => 'locked', 'status' => 'failed']; }
        $logBuf = '';
        $logHost = new class($h, $logBuf) implements Host {
            private $h; public $buf;
            public function __construct(Host $h, &$buf) { $this->h = $h; $this->buf = &$buf; }
            public function id(): string { return $this->h->id(); } public function siteName(): string { return $this->h->siteName(); } public function stagingDir(): string { return $this->h->stagingDir(); }
            public function webRoots(): array { return $this->h->webRoots(); } public function dbInfo(): array { return $this->h->dbInfo(); } public function dbPdo(): \PDO { return $this->h->dbPdo(); }
            public function fileRoots(): array { return $this->h->fileRoots(); } public function versions(): array { return $this->h->versions(); } public function timezone(): string { return $this->h->timezone(); }
            public function log(string $level, string $message, array $context = []): void { $this->buf .= gmdate('H:i:s') . ' ' . strtoupper($level) . ' ' . Util::redact($message) . "\n"; $this->h->log($level, $message, $context); }
            public function mail(array $to, string $subject, string $body): void { $this->h->mail($to, $subject, $body); }
            public function commandHooks(): array { return $this->h->commandHooks(); } public function secretEncrypt(string $p): string { return $this->h->secretEncrypt($p); } public function secretDecrypt(string $p): string { return $this->h->secretDecrypt($p); }
        };
        $sink = new class($s, $runId) implements RunSink {
            private $s; private $id; private $parts = []; private $res = [];
            public function __construct($s, $id) { $this->s = $s; $this->id = $id; }
            public function progress(int $p, string $m): void { $this->s->updateRun($this->id, ['status' => 'running', 'progress' => $p, 'message' => $m]); }
            public function part(array $i): void { $this->parts[] = $i; $this->s->updateRun($this->id, ['parts' => $this->parts]); }
            public function destination(array $i): void { $this->res[] = $i; $this->s->updateRun($this->id, ['results' => $this->res]); }
        };
        $s->updateRun($runId, ['status' => 'running', 'started' => time(), 'message' => 'Starting']);
        $res = Engine::run($logHost, self::jobForEngine($s, $job), self::destsForJob($s, $job), $sink);
        $status = $res['error'] !== '' ? 'failed' : ($res['ok'] ? 'ok' : ($res['ok_any'] ? 'partial' : 'failed'));
        if (!$res['destinations'] && $res['error'] === '') $status = 'ok';
        $msg = $res['error'] !== '' ? $res['error'] : ($status === 'ok' ? 'Finished' : 'Some destinations failed');
        $s->updateRun($runId, ['status' => $status, 'finished' => time(), 'progress' => 100, 'message' => $msg, 'stem' => $res['stem'], 'bytes' => $res['bytes'], 'parts' => array_map(function ($n) { return ['name' => $n]; }, $res['parts']), 'results' => $res['destinations'], 'log' => substr($logBuf, -20000)]);
        $tz = $job['schedule']['tz'] ?? $h->timezone();
        $s->saveJob(['id' => $job['id'], 'last_run' => time(), 'last_status' => $status, 'next_run' => Schedule::next($job['schedule'] ?? ['type' => 'manual'], time(), $tz)] + $job);
        if ($status !== 'ok' && !empty($job['notify'])) self::notifyFailure($h, $s, $job, $status, $msg, $res);
        flock($lock, LOCK_UN); fclose($lock);
        return $res + ['run_id' => $runId, 'status' => $status];
    }

    public static function notifyFailure(Host $h, Store $s, array $job, string $status, string $msg, array $res): void
    {
        $to = array_values(array_filter(array_map('trim', preg_split('~[,;\s]+~', (string) $s->setting('notify_emails', ''))))); if (!$to) return;
        $lines = ["Backup job “{$job['name']}” finished with status: " . strtoupper($status), $msg, ''];
        foreach ($res['destinations'] ?? [] as $d) $lines[] = (!empty($d['ok']) ? '[ok]   ' : '[FAIL] ') . $d['name'] . ': ' . $d['message'];
        $lines[] = ''; $lines[] = 'Site: ' . $h->siteName() . ' (' . $h->id() . ')';
        try { $h->mail($to, '[KRECK backup] ' . strtoupper($status) . ' — ' . $job['name'], implode("\n", $lines)); } catch (\Throwable $e) { $h->log('warning', 'Could not send the failure e-mail: ' . $e->getMessage()); }
    }

    /** Cron entry: run queued runs, then every due job. */
    public static function runDue(Host $h, Store $s, int $maxJobs = 10): array
    {
        $out = []; $now = time();
        foreach ($s->runs(200) as $r) if ($r['status'] === 'queued' && $r['job_id']) { $res = self::execute($h, $s, (int) $r['job_id'], $r['trigger'], (int) $r['id']); $out[] = ['job' => $r['job_id'], 'status' => $res['status'] ?? 'failed', 'trigger' => 'queued']; if (count($out) >= $maxJobs) return $out; }
        foreach ($s->jobs() as $j) {
            if (empty($j['enabled']) || ($j['schedule']['type'] ?? 'manual') === 'manual') continue;
            if (empty($j['next_run'])) { $s->saveJob(['id' => $j['id'], 'next_run' => Schedule::next($j['schedule'], $now, $j['schedule']['tz'] ?? $h->timezone())] + $j); continue; }
            if ((int) $j['next_run'] <= $now) { $res = self::execute($h, $s, (int) $j['id'], 'schedule'); $out[] = ['job' => $j['id'], 'status' => $res['status'] ?? 'failed', 'trigger' => 'schedule']; if (count($out) >= $maxJobs) break; }
        }
        return $out;
    }

    /** Start a CLI process detached from this request. */
    public static function spawn(string $cliScript, array $args): bool
    {
        $php = Util::phpCli(); if (!$php || !Util::execAllowed() || !is_file($cliScript)) return false;
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($cliScript); foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
        $cmd .= ' > /dev/null 2>&1 &'; if (Util::which('setsid')) $cmd = 'setsid ' . $cmd;
        $p = @proc_open(['/bin/sh', '-c', $cmd], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p)) return false; proc_close($p); return true;
    }

    public static function health(Store $s): array
    {
        $last = 0; $lastOk = 0; $next = 0; $overdue = false; $active = 0; $jobs = array_values(array_filter($s->jobs(), function ($j) { return empty($j['system']); }));
        foreach ($jobs as $j) {
            if (empty($j['enabled'])) continue; $active++;
            if (!empty($j['last_run'])) $last = max($last, (int) $j['last_run']);
            if (in_array($j['last_status'] ?? '', ['ok', 'partial'], true)) $lastOk = max($lastOk, (int) $j['last_run']);
            if (!empty($j['next_run']) && (!$next || $j['next_run'] < $next)) $next = (int) $j['next_run'];
            if (!empty($j['next_run']) && $j['next_run'] < time() - 3 * 3600) $overdue = true;
        }
        $lr = $s->runs(1); $failing = $lr && $lr[0]['status'] === 'failed';
        $level = !$active ? 'none' : ($overdue || $failing ? 'bad' : ($lastOk ? 'ok' : 'new'));
        return ['level' => $level, 'last_ok' => $lastOk, 'last_run' => $last, 'next_run' => $next, 'jobs' => count($jobs), 'active' => $active, 'overdue' => $overdue, 'failing' => (bool) $failing];
    }

    /** Latest good copy time per jurisdiction (for the “copy held in Botswana” flag). */
    public static function jurisdictions(Store $s): array
    {
        $dj = []; foreach ($s->dests() as $d) $dj[(int) $d['id']] = $d; $seen = [];
        foreach ($s->runs(60) as $r) if (in_array($r['status'], ['ok', 'partial'], true)) foreach ($r['results'] ?? [] as $x) {
            if (empty($x['ok']) || !isset($dj[(int) $x['dest_id']])) continue; $j = $dj[(int) $x['dest_id']]['jurisdiction'] ?? 'UNKNOWN'; $seen[$j] = max($seen[$j] ?? 0, (int) $r['finished']);
        }
        return $seen;
    }
}
