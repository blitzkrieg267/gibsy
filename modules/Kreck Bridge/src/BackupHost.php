<?php
/*
Kreck Bridge — Data & Backups: SMS host adapter + store for the shared Kreck\Backup library.
Database credentials are read from the server's config.php (Gibbon removes them from memory after start-up).
Server-only options may be set in config.php:  $kreckBackupStaging = '/path/outside/web/root';  $kreckBackupHooks = [...];
*/

require_once __DIR__ . '/../kreckbackup/autoload.php';

use Kreck\Backup\Host;
use Kreck\Backup\Store;
use Kreck\Backup\Registry;

class KreckBackupHost implements Host
{
    private $root; private $pdo; private $cfg; private $session; private $container; private $version;

    public function __construct(\PDO $pdo, string $root, $session, $container, string $gibbonVersion = '')
    {
        $this->pdo = $pdo; $this->root = rtrim($root, '/'); $this->session = $session; $this->container = $container; $this->version = $gibbonVersion;
    }

    private function cfg(): array
    {
        if ($this->cfg === null) {
            $f = $this->root . '/config.php'; $c = [];
            if (is_file($f)) {
                $c = (static function ($file) { include $file; return get_defined_vars(); })($f);
            }
            $this->cfg = ['type' => 'mysql', 'host' => (string) ($c['databaseServer'] ?? 'localhost'), 'port' => (int) ($c['databasePort'] ?? 3306) ?: 3306, 'socket' => '', 'name' => (string) ($c['databaseName'] ?? ''), 'user' => (string) ($c['databaseUsername'] ?? ''), 'pass' => (string) ($c['databasePassword'] ?? ''),
                '_guid' => (string) ($c['guid'] ?? ''), '_staging' => (string) ($c['kreckBackupStaging'] ?? ''), '_hooks' => is_array($c['kreckBackupHooks'] ?? null) ? $c['kreckBackupHooks'] : []];
        }
        return $this->cfg;
    }

    public function id(): string { return 'sms'; }
    public function siteName(): string { $n = trim((string) $this->session->get('organisationName')); return $n !== '' ? $n : 'school'; }
    public function stagingDir(): string
    {
        $c = $this->cfg(); if ($c['_staging'] !== '') return rtrim($c['_staging'], '/');
        $sib = dirname($this->root) . '/kreck-backups-' . substr(md5($this->root), 0, 8);
        if (is_dir($sib) ? is_writable($sib) : is_writable(dirname($this->root))) return $sib;
        return sys_get_temp_dir() . '/kreck-backups-' . substr(md5($this->root), 0, 8);
    }
    public function webRoots(): array { return [$this->root]; }
    public function dbInfo(): array { $c = $this->cfg(); return array_diff_key($c, array_flip(['_guid', '_staging', '_hooks'])); }
    public function dbPdo(): \PDO
    {
        $d = $this->dbInfo(); $dsn = 'mysql:host=' . $d['host'] . ($d['port'] ? ';port=' . $d['port'] : '') . ';dbname=' . $d['name'] . ';charset=utf8mb4';
        return new \PDO($dsn, $d['user'], $d['pass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
    }
    public function fileRoots(): array { return [['label' => 'uploads', 'path' => $this->root . '/uploads', 'exclude' => ['tmp']]]; }
    public function versions(): array
    {
        $m = '0'; $f = __DIR__ . '/../version.php'; if (is_file($f)) { $moduleVersion = ''; include $f; $m = $moduleVersion; }
        return ['Gibbon' => $this->version ?: '?', 'Kreck Bridge' => $m, 'PHP' => PHP_VERSION];
    }
    public function timezone(): string { $t = trim((string) $this->session->get('timezone')); return $t !== '' ? $t : (date_default_timezone_get() ?: 'UTC'); }
    public function log(string $level, string $message, array $context = []): void { error_log('[kreck-backup] ' . $level . ': ' . $message); }
    public function mail(array $to, string $subject, string $body): void
    {
        $mail = $this->container->get(\Gibbon\Comms\Mailer::class);
        $mail->SetFrom($this->session->get('organisationAdministratorEmail') ?: $this->session->get('organisationEmail'), $this->session->get('organisationName'));
        foreach ($to as $a) $mail->AddAddress($a);
        $mail->Subject = $subject; $mail->Body = $body; $mail->IsHTML(false);
        if (!$mail->Send()) throw new \RuntimeException('Mail could not be sent.');
    }
    public function commandHooks(): array { return $this->cfg()['_hooks']; }

    private function key(): string { $c = $this->cfg(); return hash('sha256', 'kreck-backup|' . $c['_guid'] . '|' . $c['pass'] . '|' . $c['name'], true); }
    public function secretEncrypt(string $plain): string
    {
        $iv = random_bytes(12); $ct = openssl_encrypt($plain, 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'enc1:' . base64_encode($iv . $tag . $ct);
    }
    public function secretDecrypt(string $stored): string
    {
        if (strpos($stored, 'enc1:') !== 0) return $stored; $b = base64_decode(substr($stored, 5)); if (strlen($b) < 29) return '';
        $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16)); return $p === false ? '' : $p;
    }

    public function webCronKey(): string { return substr(hash_hmac('sha256', 'webcron', $this->key()), 0, 32); }
}

class KreckBackupStore implements Store
{
    private $pdo; private $host;
    public function __construct(\PDO $pdo, KreckBackupHost $host) { $this->pdo = $pdo; $this->host = $host; }

    private function dec(?string $json): ?array { if ($json === null || $json === false) return null; $a = json_decode($json, true); return is_array($a) ? $a : null; }
    private function enc(array $a): string { return json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); }

    private function all(string $table): array
    {
        $o = []; foreach ($this->pdo->query("SELECT id, data FROM `$table` ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC) as $r) { $d = $this->dec($r['data']); if ($d) { $d['id'] = (int) $r['id']; $o[] = $d; } } return $o;
    }
    private function save(string $table, array $x, array $cols = []): int
    {
        $id = (int) ($x['id'] ?? 0); $cur = []; if ($id) { $s = $this->pdo->prepare("SELECT data FROM `$table` WHERE id=?"); $s->execute([$id]); $cur = $this->dec((string) $s->fetchColumn()) ?: []; }
        $d = array_merge($cur, $x); unset($d['id']); $extra = []; foreach ($cols as $c => $f) $extra[$c] = $f($d);
        if ($id && $cur) { $set = 'data=?'; $args = [$this->enc($d)]; foreach ($extra as $c => $v) { $set .= ",`$c`=?"; $args[] = $v; } $args[] = $id; $this->pdo->prepare("UPDATE `$table` SET $set WHERE id=?")->execute($args); return $id; }
        $names = 'data'; $q = '?'; $args = [$this->enc($d)]; foreach ($extra as $c => $v) { $names .= ",`$c`"; $q .= ',?'; $args[] = $v; }
        $this->pdo->prepare("INSERT INTO `$table` ($names) VALUES ($q)")->execute($args); return (int) $this->pdo->lastInsertId();
    }

    public function jobs(): array { return $this->all('kreckBackupJob'); }
    public function job(int $id): ?array { foreach ($this->jobs() as $j) if ((int) $j['id'] === $id) return $j; return null; }
    public function saveJob(array $job): int { return $this->save('kreckBackupJob', $job); }
    public function deleteJob(int $id): void { $this->pdo->prepare('DELETE FROM kreckBackupJob WHERE id=?')->execute([$id]); }

    private function openDest(array $d): array
    {
        foreach (Registry::secretFields($d['type'] ?? '') as $f) if (!empty($d['config'][$f])) $d['config'][$f] = $this->host->secretDecrypt($d['config'][$f]);
        return $d;
    }
    private function sealDest(array $d): array
    {
        foreach (Registry::secretFields($d['type'] ?? '') as $f) if (!empty($d['config'][$f]) && strpos($d['config'][$f], 'enc1:') !== 0) $d['config'][$f] = $this->host->secretEncrypt($d['config'][$f]);
        return $d;
    }
    public function dests(): array { return array_map([$this, 'openDest'], $this->all('kreckBackupDest')); }
    public function dest(int $id): ?array { foreach ($this->dests() as $d) if ((int) $d['id'] === $id) return $d; return null; }
    public function saveDest(array $d): int
    {
        $id = (int) ($d['id'] ?? 0); if ($id) { $cur = $this->dest($id); if ($cur) $d = array_merge($cur, $d); $d['id'] = $id; }
        return $this->save('kreckBackupDest', $this->sealDest($d));
    }
    public function deleteDest(int $id): void { $this->pdo->prepare('DELETE FROM kreckBackupDest WHERE id=?')->execute([$id]); }

    public function runs(int $limit = 40, ?int $jobId = null): array
    {
        $sql = 'SELECT id, data FROM kreckBackupRun' . ($jobId ? ' WHERE jobID=' . (int) $jobId : '') . ' ORDER BY id DESC LIMIT ' . max(1, (int) $limit); $o = [];
        foreach ($this->pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC) as $r) { $d = $this->dec($r['data']); if ($d) { $d['id'] = (int) $r['id']; $o[] = $d; } } return $o;
    }
    public function run(int $id): ?array { $s = $this->pdo->prepare('SELECT data FROM kreckBackupRun WHERE id=?'); $s->execute([$id]); $d = $this->dec((string) $s->fetchColumn()); if ($d) $d['id'] = $id; return $d; }
    public function createRun(array $run): int
    {
        $id = $this->save('kreckBackupRun', $run, ['jobID' => function ($d) { return (int) ($d['job_id'] ?? 0); }]);
        $max = (int) $this->pdo->query('SELECT MAX(id) FROM kreckBackupRun')->fetchColumn(); if ($max > 400) $this->pdo->exec('DELETE FROM kreckBackupRun WHERE id < ' . ($max - 400));
        return $id;
    }
    public function updateRun(int $id, array $f): void { $cur = $this->run($id); if (!$cur) return; $cur = array_merge($cur, $f); unset($cur['id']); $this->pdo->prepare('UPDATE kreckBackupRun SET data=? WHERE id=?')->execute([$this->enc($cur), $id]); }

    public function setting(string $key, $default = null)
    {
        $s = $this->pdo->prepare('SELECT value FROM kreckBackupSetting WHERE name=?'); $s->execute([$key]); $v = $s->fetchColumn(); if ($v === false) return $default;
        $d = json_decode((string) $v, true); return json_last_error() === JSON_ERROR_NONE ? $d : $default;
    }
    public function setSetting(string $key, $value): void
    {
        $this->pdo->prepare('REPLACE INTO kreckBackupSetting (name, value) VALUES (?, ?)')->execute([$key, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }
}

/** Shared bootstrap for the pages/CLI. Returns [host, store]. */
function kreckBackupBoot(\PDO $pdo, $session, $container, string $gibbonVersion): array
{
    $host = new KreckBackupHost($pdo, realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3), $session, $container, $gibbonVersion);
    return [$host, new KreckBackupStore($pdo, $host)];
}
