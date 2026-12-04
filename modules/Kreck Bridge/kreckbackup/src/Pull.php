<?php
namespace Kreck\Backup;

class Pull
{
    public static function newToken(): array { $t = 'kbk_' . bin2hex(random_bytes(24)); return ['token' => $t, 'hash' => hash('sha256', $t)]; }
    public static function verify(string $token, string $hash): bool { return $hash !== '' && hash_equals($hash, hash('sha256', $token)); }

    /** $list: comma/space separated IPs or IPv4 CIDRs; empty = any. */
    public static function ipAllowed(string $ip, string $list): bool
    {
        $items = array_filter(preg_split('~[,\s]+~', trim($list))); if (!$items) return true;
        foreach ($items as $it) {
            if (strpos($it, '/') === false) { if ($it === $ip) return true; continue; }
            [$net, $bits] = explode('/', $it); $a = ip2long($ip); $b = ip2long($net); $bits = (int) $bits;
            if ($a === false || $b === false || $bits < 0 || $bits > 32) continue; $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));
            if (($a & $mask) === ($b & $mask)) return true;
        }
        return false;
    }

    /** Stream a file with Range support and an X-Checksum-SHA256 header, then exit. */
    public static function send(string $path, string $downloadName, bool $headOnly = false): void
    {
        if (!is_file($path)) { http_response_code(404); echo 'Not found'; exit; }
        $size = filesize($path); $start = 0; $end = $size - 1; $code = 200;
        if (!empty($_SERVER['HTTP_RANGE']) && preg_match('~bytes=(\d*)-(\d*)~', $_SERVER['HTTP_RANGE'], $m)) {
            if ($m[1] !== '') { $start = (int) $m[1]; if ($m[2] !== '') $end = min((int) $m[2], $size - 1); } elseif ($m[2] !== '') { $start = max(0, $size - (int) $m[2]); }
            if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
            $code = 206;
        }
        while (ob_get_level()) @ob_end_clean();
        http_response_code($code); header('Content-Type: application/octet-stream'); header('Accept-Ranges: bytes'); header('Content-Length: ' . ($end - $start + 1));
        header('Content-Disposition: attachment; filename="' . preg_replace('~[^A-Za-z0-9._\-]~', '_', $downloadName) . '"'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: no-store');
        header('X-Checksum-SHA256: ' . Util::sha256File($path)); if ($code === 206) header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        if ($headOnly) exit;
        $fh = fopen($path, 'rb'); fseek($fh, $start); $left = $end - $start + 1;
        while ($left > 0 && !feof($fh) && !connection_aborted()) { $b = fread($fh, min(1048576, $left)); echo $b; $left -= strlen($b); flush(); }
        fclose($fh); exit;
    }

    /** Zip a snapshot folder (stored, no recompression) into a temp file in $tmpDir. */
    public static function zipSnapshot(string $dir, string $stem, string $tmpDir): string
    {
        $tmp = Util::tmpFile($tmpDir, 'zip'); $z = new \ZipArchive(); $z->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach (scandir($dir) ?: [] as $f) if ($f[0] !== '.' && is_file($dir . '/' . $f)) { $z->addFile($dir . '/' . $f, $stem . '/' . $f); $z->setCompressionName($stem . '/' . $f, \ZipArchive::CM_STORE); }
        $z->close(); return $tmp;
    }
}
