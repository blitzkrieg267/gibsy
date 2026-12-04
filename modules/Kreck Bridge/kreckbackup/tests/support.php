<?php
use Kreck\Backup\{Host, Store};
class T {
    public $pass = 0; public $fail = []; private $g = '';
    function group($n) { $this->g = $n; echo "\n== $n\n"; }
    function ok($c, $msg) { if ($c) { $this->pass++; echo "  ok   $msg\n"; } else { $this->fail[] = $this->g . ': ' . $msg; echo "  FAIL $msg\n"; } }
    function eq($a, $b, $msg) { $this->ok($a === $b, $msg . ($a === $b ? '' : ' (got ' . var_export($a, true) . ', expected ' . var_export($b, true) . ')')); }
    function throws(callable $f, $msg, $needle = '') { try { $f(); $this->ok(false, $msg . ' (no exception)'); } catch (\Throwable $e) { $this->ok($needle === '' || stripos($e->getMessage(), $needle) !== false, $msg . ' [' . $e->getMessage() . ']'); } }
    function report() { echo "\n" . $this->pass . " passed, " . count($this->fail) . " failed\n"; foreach ($this->fail as $f) echo "  - $f\n"; return $this->fail ? 1 : 0; }
}
function tmpdir($p = 'kbk') { $d = sys_get_temp_dir() . '/' . $p . '-' . bin2hex(random_bytes(4)); mkdir($d, 0700, true); return $d; }

class TestHost implements Host {
    public $dir; public $logs = []; public $mails = []; public $hooks = []; public $db = ['type' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'socket' => '', 'name' => 'kbk_test', 'user' => 'kbk', 'pass' => 'kbkpass'];
    public $files = [];
    function __construct() { $this->dir = tmpdir('kbk-host'); mkdir($this->dir . '/web', 0755); mkdir($this->dir . '/staging', 0700); mkdir($this->dir . '/up', 0755); file_put_contents($this->dir . '/up/a.txt', "hello\n"); mkdir($this->dir . '/up/sub'); file_put_contents($this->dir . '/up/sub/b.bin', random_bytes(5000)); mkdir($this->dir . '/up/cache'); file_put_contents($this->dir . '/up/cache/skip.txt', 'x'); }
    function id(): string { return 'sms'; } function siteName(): string { return 'Test School'; } function stagingDir(): string { return $this->dir . '/staging'; }
    function webRoots(): array { return [$this->dir . '/web']; } function dbInfo(): array { return $this->db; }
    function dbPdo(): \PDO { $d = $this->db; return new \PDO('mysql:host=' . $d['host'] . ';port=' . $d['port'] . ';dbname=' . $d['name'] . ';charset=utf8mb4', $d['user'], $d['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]); }
    function fileRoots(): array { return [['label' => 'uploads', 'path' => $this->dir . '/up', 'exclude' => ['cache']]]; }
    function versions(): array { return ['TestApp' => '1.0']; } function timezone(): string { return 'Africa/Gaborone'; }
    function log(string $l, string $m, array $c = []): void { $this->logs[] = "$l $m"; } function mail(array $to, string $s, string $b): void { $this->mails[] = [$to, $s, $b]; }
    function commandHooks(): array { return $this->hooks; }
    function secretEncrypt(string $p): string { return 'enc:' . base64_encode($p); } function secretDecrypt(string $s): string { return base64_decode(substr($s, 4)); }
}

class MemStore implements Store {
    public $j = []; public $d = []; public $r = []; public $s = []; private $n = 0;
    private function id() { return ++$this->n; }
    function jobs(): array { return array_values($this->j); } function job(int $id): ?array { return $this->j[$id] ?? null; }
    function saveJob(array $x): int { $id = (int) ($x['id'] ?? 0) ?: $this->id(); $this->j[$id] = ['id' => $id] + $x + ($this->j[$id] ?? []); $this->j[$id]['id'] = $id; return $id; }
    function deleteJob(int $id): void { unset($this->j[$id]); }
    function dests(): array { return array_values($this->d); } function dest(int $id): ?array { return $this->d[$id] ?? null; }
    function saveDest(array $x): int { $id = (int) ($x['id'] ?? 0) ?: $this->id(); $this->d[$id] = $x + ($this->d[$id] ?? []); $this->d[$id]['id'] = $id; return $id; }
    function deleteDest(int $id): void { unset($this->d[$id]); }
    function runs(int $limit = 40, ?int $jobId = null): array { $o = array_reverse(array_values($this->r)); if ($jobId) $o = array_values(array_filter($o, function ($r) use ($jobId) { return $r['job_id'] == $jobId; })); return array_slice($o, 0, $limit); }
    function run(int $id): ?array { return $this->r[$id] ?? null; }
    function createRun(array $x): int { $id = $this->id(); $this->r[$id] = ['id' => $id] + $x; return $id; }
    function updateRun(int $id, array $f): void { $this->r[$id] = $f + $this->r[$id]; }
    function setting(string $k, $d = null) { return $this->s[$k] ?? $d; } function setSetting(string $k, $v): void { $this->s[$k] = $v; }
}

/** start `php -S` fake server; returns [port, root, proc] */
function fake_server() { $root = tmpdir('kbk-fake'); $port = 18700 + random_int(0, 200); $p = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/fakeserver.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FAKE_ROOT' => $root] + getenv());
    for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', $port, $e, $s, 0.2); if ($c) { fclose($c); break; } usleep(100000); } return [$port, $root, $p]; }
