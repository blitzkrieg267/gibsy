<?php
namespace Kreck\Backup;

class Util
{
    public static function version(): string { return trim((string) @file_get_contents(dirname(__DIR__) . '/VERSION')) ?: '1.0.0'; }

    /** Mask credentials in any text before it is logged, mailed or shown. */
    public static function redact(string $text, array $secrets = []): string
    {
        foreach ($secrets as $s) if (is_string($s) && strlen($s) >= 4) $text = str_replace($s, '••••', $text);
        $text = preg_replace('~(://[^/\s:@]+:)[^@\s/]+@~', '$1••••@', $text);
        $text = preg_replace('~(?i)((?:pass(?:word)?|secret|token|signature|sig|key|credential)[a-z_\-]*["\']?\s*[=:]\s*["\']?)[^\s"\'&,;]+~', '$1••••', $text);
        $text = preg_replace('~(?i)(authorization:\s*(?:bearer|basic|digest|aws4-hmac-sha256)\s+)\S+~', '$1••••', $text);
        return (string) $text;
    }

    public static function human(float $bytes): string
    {
        $u = ['B', 'KB', 'MB', 'GB', 'TB']; $i = 0;
        while ($bytes >= 1024 && $i < 4) { $bytes /= 1024; $i++; }
        return ($i === 0 ? (string) (int) $bytes : number_format($bytes, $bytes >= 100 ? 0 : 1)) . ' ' . $u[$i];
    }

    public static function safeName(string $s, string $fallback = 'site'): string
    {
        $s = strtolower(preg_replace('~[^a-zA-Z0-9]+~', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s)); $s = trim($s, '-');
        return $s !== '' ? substr($s, 0, 30) : $fallback;
    }

    public static function sha256File(string $path): string { return (string) hash_file('sha256', $path); }

    /** realpath that also works for paths that do not exist yet (resolves the deepest existing parent). */
    public static function realpathLoose(string $p): string
    {
        $p = rtrim($p, '/'); if ($p === '') return '/';
        $rest = []; $cur = $p;
        while ($cur !== '' && $cur !== '/' && !file_exists($cur)) { array_unshift($rest, basename($cur)); $cur = dirname($cur); }
        $real = realpath($cur === '' ? '/' : $cur) ?: $cur;
        return rtrim($real . ($rest ? '/' . implode('/', $rest) : ''), '/') ?: '/';
    }

    public static function isInside(string $path, string $root): bool
    {
        $a = self::realpathLoose($path); $b = self::realpathLoose($root);
        return $a === $b || strpos($a . '/', $b . '/') === 0;
    }

    /** Create (0700) and protect the staging directory; refuse anything inside a web root. */
    public static function ensureStaging(Host $h): string
    {
        $dir = rtrim($h->stagingDir(), '/');
        foreach ($h->webRoots() as $w) if ($w !== '' && self::isInside($dir, $w)) throw new \RuntimeException('The backup staging folder must be OUTSIDE the web root (' . $dir . ' is inside ' . $w . ').');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new \RuntimeException('Cannot create the backup staging folder ' . $dir . '. Create it and make it writable, or set another path in the server config.');
        if (!is_writable($dir)) throw new \RuntimeException('The backup staging folder is not writable: ' . $dir);
        if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
        return $dir;
    }

    public static function freeSpace(string $dir): ?float { $f = @disk_free_space($dir); return $f === false ? null : (float) $f; }

    public static function tmpFile(string $dir, string $prefix = 'kbk'): string
    {
        $f = tempnam($dir, $prefix); if ($f === false) throw new \RuntimeException('Cannot create a temporary file in ' . $dir); @chmod($f, 0600); return $f;
    }

    public static function rrmdir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) { @unlink($dir); return; }
        if (!is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $f) if ($f !== '.' && $f !== '..') self::rrmdir($dir . '/' . $f);
        @rmdir($dir);
    }

    public static function execAllowed(): bool
    {
        if (!function_exists('proc_open')) return false;
        $d = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        return !in_array('proc_open', $d, true) && !in_array('proc_close', $d, true);
    }

    public static function which(string $bin): ?string
    {
        if (!self::execAllowed()) return null;
        foreach (explode(':', (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')) as $d) { $p = $d . '/' . $bin; if (is_file($p) && is_executable($p)) return $p; }
        return null;
    }

    public static function phpCli(): ?string
    {
        if (PHP_SAPI === 'cli' && PHP_BINARY && is_executable(PHP_BINARY)) return PHP_BINARY;
        if (defined('PHP_BINDIR') && is_executable(PHP_BINDIR . '/php')) return PHP_BINDIR . '/php';
        return self::which('php');
    }

    /** Run an argv (no shell). Returns ['code'=>int,'out'=>string,'err'=>string]. */
    public static function run(array $cmd, array $env = [], ?string $stdin = null, int $timeout = 600): array
    {
        if (!self::execAllowed()) return ['code' => 127, 'out' => '', 'err' => 'process execution is disabled'];
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + self::cleanEnv());
        if (!is_resource($p)) return ['code' => 127, 'out' => '', 'err' => 'could not start the program'];
        if ($stdin !== null) fwrite($pipes[0], $stdin); fclose($pipes[0]);
        stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        $out = $err = ''; $t0 = time();
        while (true) {
            $st = proc_get_status($p); $out .= (string) stream_get_contents($pipes[1]); $err .= (string) stream_get_contents($pipes[2]);
            if (!$st['running']) break;
            if (time() - $t0 > $timeout) { proc_terminate($p, 9); $err .= "\n[timed out after {$timeout}s]"; break; }
            usleep(50000);
        }
        $out .= (string) stream_get_contents($pipes[1]); $err .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($p);
        return ['code' => isset($st['exitcode']) && $st['exitcode'] >= 0 ? $st['exitcode'] : $code, 'out' => $out, 'err' => $err];
    }

    public static function cleanEnv(): array
    {
        $e = []; foreach (['PATH', 'HOME', 'LANG', 'TMPDIR'] as $k) if (getenv($k) !== false) $e[$k] = getenv($k);
        $e['PATH'] = $e['PATH'] ?? '/usr/local/bin:/usr/bin:/bin'; return $e;
    }

    public static function json($v): string { return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}'; }
}
