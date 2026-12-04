<?php
namespace Kreck\Backup;

/** curl wrapper with the KRECK network policy: HTTPS required (except private/loopback or explicit opt-in), no link-local/metadata targets, TLS verify always on. */
class Http
{
    public static function blockedIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        if (preg_match('~^(169\.254\.|0\.|fe80:|::$)~i', $ip)) return true;
        return false;
    }

    public static function isPrivate(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** @return array{0:bool,1:string} */
    public static function policy(string $url, bool $allowInsecure = false): array
    {
        $p = parse_url($url); if (!$p || empty($p['host']) || empty($p['scheme'])) return [false, 'Invalid URL.'];
        if (!in_array(strtolower($p['scheme']), ['http', 'https'], true)) return [false, 'Only http(s) URLs are allowed.'];
        $host = trim($p['host'], '[]'); $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (gethostbyname($host) ?: $host);
        if (strtolower($p['scheme']) === 'http' && !$allowInsecure && !filter_var($ip, FILTER_VALIDATE_IP)) return [false, 'Could not look up that address, and plain http needs a known private address. Use https.'];
        if (self::blockedIp($ip)) return [false, 'That address is not allowed (link-local / metadata range).'];
        if (strtolower($p['scheme']) === 'http' && !$allowInsecure && !self::isPrivate($ip)) return [false, 'Plain http is only allowed for private network or localhost addresses. Use https, or tick “allow insecure”.'];
        return [true, ''];
    }

    /**
     * @param array $o method, headers[], body(string) | file(path)+offset+length, timeout, allow_insecure, ca_bundle, pin, userpwd, auth(any|basic)
     * @return array{code:int,headers:array,body:string,error:string}
     */
    public static function request(string $url, array $o = []): array
    {
        [$ok, $why] = self::policy($url, !empty($o['allow_insecure'])); if (!$ok) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => $why];
        if (!function_exists('curl_init')) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'The PHP curl extension is required.'];
        $ch = curl_init($url); $hdrs = [];
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => (int) ($o['timeout'] ?? 3600), CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CUSTOMREQUEST => $o['method'] ?? 'GET', CURLOPT_HTTPHEADER => $o['headers'] ?? [], CURLOPT_USERAGENT => 'KRECK-Backup/' . Util::version(),
            CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdrs) { $p = explode(':', $l, 2); if (count($p) === 2) $hdrs[strtolower(trim($p[0]))] = trim($p[1]); return strlen($l); }];
        if (!empty($o['ca_bundle'])) $opt[CURLOPT_CAINFO] = $o['ca_bundle'];
        if (!empty($o['pin'])) $opt[CURLOPT_PINNEDPUBLICKEY] = $o['pin'];
        if (!empty($o['userpwd'])) { $opt[CURLOPT_USERPWD] = $o['userpwd']; $opt[CURLOPT_HTTPAUTH] = ($o['auth'] ?? 'any') === 'basic' ? CURLAUTH_BASIC : CURLAUTH_ANY; }
        $fh = null;
        if (isset($o['file'])) {
            $fh = fopen($o['file'], 'rb'); if (isset($o['offset'])) fseek($fh, (int) $o['offset']); $len = (int) ($o['length'] ?? (filesize($o['file']) - (int) ($o['offset'] ?? 0)));
            $opt[CURLOPT_UPLOAD] = true; $opt[CURLOPT_INFILE] = $fh; $opt[CURLOPT_INFILESIZE] = $len; $opt[CURLOPT_HTTPHEADER][] = 'Expect:';
        } elseif (isset($o['body'])) { $opt[CURLOPT_POSTFIELDS] = $o['body']; }
        if (($o['method'] ?? 'GET') === 'HEAD') $opt[CURLOPT_NOBODY] = true;
        curl_setopt_array($ch, $opt); $body = curl_exec($ch); $err = curl_error($ch); $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); if ($fh) fclose($fh);
        return ['code' => $code, 'headers' => $hdrs, 'body' => is_string($body) ? $body : '', 'error' => $err];
    }

    public static function ok(array $r): bool { return $r['code'] >= 200 && $r['code'] < 300; }

    public static function why(array $r): string
    {
        if ($r['error'] !== '') return Util::redact($r['error']);
        $m = ''; if (preg_match('~<Message>(.*?)</Message>~s', $r['body'], $x)) $m = ' — ' . trim($x[1]); elseif (preg_match('~<Code>(.*?)</Code>~s', $r['body'], $x)) $m = ' — ' . trim($x[1]);
        return 'HTTP ' . $r['code'] . $m;
    }
}
