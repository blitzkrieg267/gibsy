<?php
// Router for `php -S`: a tiny S3-compatible store (path style, SigV4 verified) and a WebDAV share. Test use only.
require dirname(__DIR__) . '/autoload.php';
use Kreck\Backup\Destinations\S3;
$root = getenv('FAKE_ROOT') ?: sys_get_temp_dir() . '/kbk-fake'; @mkdir($root, 0777, true);
$AK = 'AKIATESTKEY'; $SK = 'testsecret/KEY'; $DU = 'dav'; $DP = 'davpass';
$m = $_SERVER['REQUEST_METHOD']; $uri = parse_url($_SERVER['REQUEST_URI']); $path = $uri['path']; $raw = (string) ($uri['query'] ?? ''); parse_str($raw, $q);
function out(int $c, string $b = '', array $h = []) { http_response_code($c); foreach ($h as $k => $v) header("$k: $v"); echo $b; exit; }
function body() { return (string) file_get_contents('php://input'); }

if (strpos($path, '/dav') === 0) {
    if (($_SERVER['PHP_AUTH_USER'] ?? '') !== $DU || ($_SERVER['PHP_AUTH_PW'] ?? '') !== $DP) out(401, '', ['WWW-Authenticate' => 'Basic realm="x"']);
    $rel = rawurldecode(substr($path, 4)); $fs = $root . '/dav' . rtrim($rel, '/'); @mkdir($root . '/dav', 0777, true);
    if (strpos($rel, '..') !== false) out(400);
    switch ($m) {
        case 'MKCOL': if (is_dir($fs)) out(405); out(@mkdir($fs, 0777, true) ? 201 : 409);
        case 'PUT': if (!is_dir(dirname($fs))) out(409); file_put_contents($fs, body()); out(201);
        case 'DELETE': if (!file_exists($fs)) out(404); is_dir($fs) ? @rmdir($fs) : unlink($fs); out(204);
        case 'PROPFIND':
            if (!file_exists($fs)) out(404); $x = '<?xml version="1.0"?><d:multistatus xmlns:d="DAV:">';
            $items = [[$rel, $fs]]; if (is_dir($fs) && ($_SERVER['HTTP_DEPTH'] ?? '1') !== '0') foreach (scandir($fs) as $f) if ($f[0] !== '.') $items[] = [rtrim($rel, '/') . '/' . $f, $fs . '/' . $f];
            foreach ($items as [$h, $p]) $x .= '<d:response><d:href>/dav' . htmlspecialchars(implode('/', array_map('rawurlencode', explode('/', $h)))) . '</d:href><d:propstat><d:prop>' . (is_dir($p) ? '<d:resourcetype><d:collection/></d:resourcetype>' : '<d:resourcetype/><d:getcontentlength>' . filesize($p) . '</d:getcontentlength><d:getlastmodified>' . gmdate('D, d M Y H:i:s', filemtime($p)) . ' GMT</d:getlastmodified>') . '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';
            out(207, $x . '</d:multistatus>', ['Content-Type' => 'application/xml']);
    }
    out(405);
}

// ---- S3 (path style: /bucket/key)
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ''; if (!preg_match('~Credential=([^/]+)/(\d{8})/([^/]+)/s3/aws4_request, SignedHeaders=([^,]+), Signature=([0-9a-f]{64})~', $auth, $a)) out(403, '<Error><Code>AccessDenied</Code><Message>no auth</Message></Error>');
if ($a[1] !== $AK) out(403, '<Error><Code>InvalidAccessKeyId</Code><Message>bad key</Message></Error>');
$hs = []; foreach (explode(';', $a[4]) as $n) { $k = 'HTTP_' . strtoupper(str_replace('-', '_', $n)); $hs[$n] = $n === 'host' ? $_SERVER['HTTP_HOST'] : ($_SERVER[$k] ?? ''); }
$pairs = $raw === '' ? [] : explode('&', $raw); sort($pairs); $body = ($m === 'PUT' || $m === 'POST') ? body() : ''; $ph = $_SERVER['HTTP_X_AMZ_CONTENT_SHA256'] ?? '';
if ($ph !== 'UNSIGNED-PAYLOAD' && $ph !== hash('sha256', $body)) out(400, '<Error><Code>XAmzContentSHA256Mismatch</Code><Message>payload hash</Message></Error>');
$sig = S3::sign($m, $path, implode('&', array_map(function ($p) { return strpos($p, '=') === false ? $p . '=' : $p; }, $pairs)), $hs, $ph, $_SERVER['HTTP_X_AMZ_DATE'], $a[3], $AK, $SK);
if (!hash_equals($sig['signature'], $a[5])) out(403, '<Error><Code>SignatureDoesNotMatch</Code><Message>bad signature</Message></Error>');
$segs = explode('/', ltrim(rawurldecode($path), '/'), 2); $bucket = $segs[0]; $key = $segs[1] ?? ''; $bd = $root . '/s3/' . $bucket; @mkdir($bd, 0777, true);
if ($key === '' && $m === 'GET') {
    $pfx = $q['prefix'] ?? ''; $x = '<?xml version="1.0"?><ListBucketResult><IsTruncated>false</IsTruncated>';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bd, FilesystemIterator::SKIP_DOTS)); foreach ($it as $f) { $k = substr($f->getPathname(), strlen($bd) + 1); if (strpos($k, '.mp/') === 0 || strpos($k, $pfx) !== 0) continue; $x .= '<Contents><Key>' . htmlspecialchars($k) . '</Key><Size>' . $f->getSize() . '</Size><LastModified>' . gmdate('c', $f->getMTime()) . '</LastModified></Contents>'; }
    out(200, $x . '</ListBucketResult>', ['Content-Type' => 'application/xml']);
}
if (strpos($key, '..') !== false) out(400);
if ($m === 'POST' && isset($q['uploads'])) { $id = bin2hex(random_bytes(6)); @mkdir("$bd/.mp/$id", 0777, true); file_put_contents("$bd/.mp/$id/key", $key); out(200, "<InitiateMultipartUploadResult><UploadId>$id</UploadId></InitiateMultipartUploadResult>"); }
if ($m === 'PUT' && isset($q['uploadId'])) { file_put_contents("$bd/.mp/{$q['uploadId']}/" . (int) $q['partNumber'], $body); out(200, '', ['ETag' => '"' . md5($body) . '"']); }
if ($m === 'POST' && isset($q['uploadId'])) { $d = "$bd/.mp/{$q['uploadId']}"; preg_match_all('~<PartNumber>(\d+)</PartNumber>~', $body, $pn); $t = "$bd/$key"; @mkdir(dirname($t), 0777, true); $o = fopen($t, 'wb'); foreach ($pn[1] as $n) fwrite($o, file_get_contents("$d/$n")); fclose($o); out(200, '<CompleteMultipartUploadResult><Key>' . htmlspecialchars($key) . '</Key></CompleteMultipartUploadResult>'); }
if ($m === 'DELETE' && isset($q['uploadId'])) out(204);
if ($m === 'PUT') { $t = "$bd/$key"; @mkdir(dirname($t), 0777, true); file_put_contents($t, $body); out(200, '', ['ETag' => '"' . md5($body) . '"']); }
if ($m === 'DELETE') { @unlink("$bd/$key"); out(204); }
out(405);
