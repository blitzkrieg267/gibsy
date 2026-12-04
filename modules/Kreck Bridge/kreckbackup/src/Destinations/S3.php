<?php
namespace Kreck\Backup\Destinations;

use Kreck\Backup\{Destination, Http, Util};

/** Any S3-compatible object store (AWS S3, Backblaze B2, Wasabi, DigitalOcean Spaces, Cloudflare R2, MinIO/Ceph, Synology C2/MinIO, Scaleway, Hetzner…). SigV4, multipart. */
class S3 extends Destination
{
    public static function presets(): array
    {
        return [
            ['id' => 'aws', 'label' => 'Amazon S3', 'endpoint' => '', 'region' => 'af-south-1', 'path_style' => false, 'note' => 'Leave the endpoint empty. Use the region of your bucket (af-south-1 = Cape Town).'],
            ['id' => 'b2', 'label' => 'Backblaze B2', 'endpoint' => 'https://s3.eu-central-003.backblazeb2.com', 'region' => 'eu-central-003', 'path_style' => true, 'note' => 'Endpoint is shown on the bucket page (s3.<region>.backblazeb2.com).'],
            ['id' => 'wasabi', 'label' => 'Wasabi', 'endpoint' => 'https://s3.eu-central-1.wasabisys.com', 'region' => 'eu-central-1', 'path_style' => true, 'note' => 'Use the endpoint of your bucket’s region.'],
            ['id' => 'do', 'label' => 'DigitalOcean Spaces', 'endpoint' => 'https://fra1.digitaloceanspaces.com', 'region' => 'fra1', 'path_style' => false, 'note' => 'Region = the datacentre slug (fra1, ams3, nyc3…).'],
            ['id' => 'r2', 'label' => 'Cloudflare R2', 'endpoint' => 'https://ACCOUNT_ID.r2.cloudflarestorage.com', 'region' => 'auto', 'path_style' => true, 'note' => 'Replace ACCOUNT_ID with your Cloudflare account id; region is “auto”.'],
            ['id' => 'minio', 'label' => 'MinIO / Ceph / Synology / NAS object storage', 'endpoint' => 'https://nas.local:9000', 'region' => 'us-east-1', 'path_style' => true, 'note' => 'Your own server. Private addresses may use http, or add a CA certificate.'],
            ['id' => 'scaleway', 'label' => 'Scaleway', 'endpoint' => 'https://s3.fr-par.scw.cloud', 'region' => 'fr-par', 'path_style' => true, 'note' => ''],
            ['id' => 'hetzner', 'label' => 'Hetzner Object Storage', 'endpoint' => 'https://fsn1.your-objectstorage.com', 'region' => 'fsn1', 'path_style' => true, 'note' => ''],
            ['id' => 'custom', 'label' => 'Other S3-compatible', 'endpoint' => '', 'region' => 'us-east-1', 'path_style' => true, 'note' => 'Enter the endpoint URL from your provider.'],
        ];
    }

    public static function meta(): array
    {
        return ['label' => 'S3-compatible bucket', 'group' => 'Cloud storage', 'desc' => 'Amazon S3, Backblaze B2, Wasabi, DigitalOcean Spaces, Cloudflare R2, MinIO/Ceph, Synology C2 and most NAS/object stores.',
            'fields' => [
                ['name' => 'preset', 'label' => 'Provider', 'type' => 'select', 'options' => array_column(self::presets(), 'label', 'id'), 'default' => 'aws', '_ui' => 'preset', 'help' => 'Fills the endpoint and addressing style; you can edit them.'],
                ['name' => 'endpoint', 'label' => 'Endpoint URL', 'type' => 'text', 'help' => 'Empty for Amazon S3.'],
                ['name' => 'region', 'label' => 'Region', 'type' => 'text', 'default' => 'us-east-1'],
                ['name' => 'bucket', 'label' => 'Bucket', 'type' => 'text', 'required' => true],
                ['name' => 'prefix', 'label' => 'Folder inside the bucket (optional)', 'type' => 'text', 'help' => 'e.g. kreck/sms'],
                ['name' => 'access_key', 'label' => 'Access key ID', 'type' => 'text', 'required' => true],
                ['name' => 'secret_key', 'label' => 'Secret access key', 'type' => 'password', 'required' => true, 'secret' => true],
                ['name' => 'path_style', 'label' => 'Path-style addressing (bucket in the URL path)', 'type' => 'bool', 'default' => '0'],
                ['name' => 'storage_class', 'label' => 'Storage class (optional)', 'type' => 'text', 'help' => 'e.g. STANDARD_IA, GLACIER_IR'],
                ['name' => 'sse', 'label' => 'Ask the provider to encrypt at rest (AES256)', 'type' => 'bool', 'default' => '0'],
                ['name' => 'allow_insecure', 'label' => 'Allow plain http (private networks only)', 'type' => 'bool', 'default' => '0'],
                ['name' => 'ca_bundle', 'label' => 'Custom CA certificate file path (optional)', 'type' => 'text', 'help' => 'For a NAS with a self-signed certificate. TLS checking is never switched off.'],
            ]];
    }

    public static function validate(array $cfg): array
    {
        $e = []; if (!empty($cfg['endpoint']) && !preg_match('~^https?://~i', $cfg['endpoint'])) $e['endpoint'] = 'Start with https://';
        if (!empty($cfg['bucket']) && !preg_match('~^[A-Za-z0-9][A-Za-z0-9.\-_]{1,62}$~', $cfg['bucket'])) $e['bucket'] = 'Bucket names use letters, digits, dots and dashes.';
        return $e;
    }

    // ---- SigV4
    public static function sign(string $method, string $canonUri, string $canonQuery, array $headers, string $payloadHash, string $amzDate, string $region, string $access, string $secret, string $service = 's3'): array
    {
        ksort($headers); $ch = ''; $sh = [];
        foreach ($headers as $k => $v) { $k = strtolower($k); $ch .= $k . ':' . trim(preg_replace('~\s+~', ' ', $v)) . "\n"; $sh[] = $k; }
        $signed = implode(';', $sh); $canon = $method . "\n" . $canonUri . "\n" . $canonQuery . "\n" . $ch . "\n" . $signed . "\n" . $payloadHash;
        $day = substr($amzDate, 0, 8); $scope = $day . '/' . $region . '/' . $service . '/aws4_request';
        $sts = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canon);
        $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service, hash_hmac('sha256', $region, hash_hmac('sha256', $day, 'AWS4' . $secret, true), true), true), true);
        $sig = hash_hmac('sha256', $sts, $k);
        return ['authorization' => 'AWS4-HMAC-SHA256 Credential=' . $access . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $sig, 'signature' => $sig, 'canonical' => $canon];
    }

    private static function enc(string $s): string { return str_replace('%2F', '/', rawurlencode($s)); }
    private static function encq(string $s): string { return rawurlencode($s); }

    private function base(): array
    {
        $ep = trim((string) $this->cfg('endpoint')); $region = $this->cfg('region', 'us-east-1'); $bucket = $this->cfg('bucket'); $path = $this->cfg('path_style') === '1' || $this->cfg('path_style') === 1 || $this->cfg('path_style') === true;
        if ($ep === '') { $host = $path ? "s3.$region.amazonaws.com" : "$bucket.s3.$region.amazonaws.com"; $scheme = 'https'; $pre = ''; if ($region === 'us-east-1') $host = $path ? 's3.amazonaws.com' : "$bucket.s3.amazonaws.com"; }
        else { $p = parse_url($ep); $scheme = $p['scheme'] ?? 'https'; $pre = rtrim($p['path'] ?? '', '/'); $hh = $p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''); $host = $path ? $hh : $bucket . '.' . $hh; }
        return [$scheme, $host, $pre, $path];
    }

    private function key(string $name): string { $p = trim((string) $this->cfg('prefix'), '/'); return ($p !== '' ? $p . '/' : '') . $name; }

    /** @return array{code:int,headers:array,body:string,error:string} */
    private function call(string $method, string $key, array $query = [], array $o = []): array
    {
        [$scheme, $host, $pre, $path] = $this->base(); $uri = $pre . ($path ? '/' . $this->cfg('bucket') : '') . ($key !== '' ? '/' . $key : '/');
        $canonUri = implode('/', array_map('rawurlencode', explode('/', $uri))); ksort($query); $cq = [];
        foreach ($query as $k => $v) $cq[] = self::encq((string) $k) . '=' . self::encq((string) $v); $cq = implode('&', $cq);
        $amz = gmdate('Ymd\THis\Z'); $insecure = $scheme === 'http';
        $hash = $o['hash'] ?? ($insecure || !isset($o['file']) ? hash('sha256', (string) ($o['body'] ?? '')) : 'UNSIGNED-PAYLOAD');
        $h = ['host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $amz] + ($o['amz'] ?? []);
        $sig = self::sign($method, $canonUri, $cq, $h, $hash, $amz, $this->cfg('region', 'us-east-1'), $this->cfg('access_key'), $this->cfg('secret_key'));
        $hl = ['Authorization: ' . $sig['authorization']]; foreach ($h as $k => $v) if ($k !== 'host') $hl[] = $k . ': ' . $v;
        $url = $scheme . '://' . $host . $canonUri . ($cq !== '' ? '?' . $cq : '');
        return Http::request($url, ['method' => $method, 'headers' => array_merge($hl, $o['headers'] ?? []), 'allow_insecure' => $this->cfg('allow_insecure') === '1', 'ca_bundle' => $this->cfg('ca_bundle'), 'timeout' => $o['timeout'] ?? 3600] + array_intersect_key($o, array_flip(['body', 'file', 'offset', 'length'])));
    }

    public function test(): array { return $this->roundTrip('Connected.'); }

    public function put(string $local, string $name, ?callable $progress = null): string
    {
        $key = $this->key($name); $size = filesize($local); $amz = []; if ($this->cfg('sse') === '1') $amz['x-amz-server-side-encryption'] = 'AES256'; if ($this->cfg('storage_class') !== '') $amz['x-amz-storage-class'] = $this->cfg('storage_class');
        $part = 16 * 1048576;
        if ($size <= 64 * 1048576) {
            $r = $this->call('PUT', $key, [], ['file' => $local, 'amz' => $amz, 'hash' => $this->base()[0] === 'http' ? hash_file('sha256', $local) : 'UNSIGNED-PAYLOAD']);
            if (!Http::ok($r)) throw new \RuntimeException('Upload failed: ' . Http::why($r));
            return 's3://' . $this->cfg('bucket') . '/' . $key;
        }
        $r = $this->call('POST', $key, ['uploads' => ''], ['amz' => $amz]); if (!Http::ok($r) || !preg_match('~<UploadId>(.*?)</UploadId>~', $r['body'], $m)) throw new \RuntimeException('Could not start the multipart upload: ' . Http::why($r));
        $uid = html_entity_decode($m[1]); $etags = []; $n = 0;
        try {
            for ($off = 0; $off < $size; $off += $part) {
                $n++; $len = min($part, $size - $off); $chunk = (string) file_get_contents($local, false, null, $off, $len);
                $r = $this->call('PUT', $key, ['partNumber' => $n, 'uploadId' => $uid], ['body' => $chunk]);
                if (!Http::ok($r) || empty($r['headers']['etag'])) throw new \RuntimeException('Part ' . $n . ' failed: ' . Http::why($r));
                $etags[$n] = $r['headers']['etag']; if ($progress) $progress((int) (($off + $len) * 100 / $size));
            }
            $xml = '<CompleteMultipartUpload>'; foreach ($etags as $i => $e) $xml .= '<Part><PartNumber>' . $i . '</PartNumber><ETag>' . htmlspecialchars($e, ENT_XML1) . '</ETag></Part>'; $xml .= '</CompleteMultipartUpload>';
            $r = $this->call('POST', $key, ['uploadId' => $uid], ['body' => $xml]); if (!Http::ok($r) || stripos($r['body'], '<Error>') !== false) throw new \RuntimeException('Could not complete the upload: ' . Http::why($r));
        } catch (\Throwable $e) { $this->call('DELETE', $key, ['uploadId' => $uid]); throw $e; }
        return 's3://' . $this->cfg('bucket') . '/' . $key;
    }

    public function ls(): array
    {
        $o = []; $tok = null; $p = trim((string) $this->cfg('prefix'), '/'); $pfx = $p !== '' ? $p . '/' : '';
        do {
            $q = ['list-type' => 2, 'prefix' => $pfx]; if ($tok) $q['continuation-token'] = $tok;
            $r = $this->call('GET', '', $q); if (!Http::ok($r)) throw new \RuntimeException('Could not list the bucket: ' . Http::why($r));
            preg_match_all('~<Contents>(.*?)</Contents>~s', $r['body'], $mm);
            foreach ($mm[1] as $c) { preg_match('~<Key>(.*?)</Key>~', $c, $k); preg_match('~<Size>(\d+)</Size>~', $c, $s); preg_match('~<LastModified>(.*?)</LastModified>~', $c, $t); $name = html_entity_decode($k[1] ?? ''); $rel = substr($name, strlen($pfx)); if ($rel !== '' && strpos($rel, '/') === false) $o[] = ['name' => $rel, 'size' => (int) ($s[1] ?? 0), 'time' => strtotime($t[1] ?? '') ?: 0]; }
            $tok = preg_match('~<IsTruncated>true</IsTruncated>~', $r['body']) && preg_match('~<NextContinuationToken>(.*?)</NextContinuationToken>~', $r['body'], $nt) ? html_entity_decode($nt[1]) : null;
        } while ($tok);
        return $o;
    }

    public function rm(string $name): void
    {
        $r = $this->call('DELETE', $this->key($name)); if (!Http::ok($r) && $r['code'] !== 404) throw new \RuntimeException('Delete failed: ' . Http::why($r));
    }
}
