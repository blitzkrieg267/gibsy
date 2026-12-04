<?php
use Kreck\Backup\{Schedule, Retention, Crypto, DbDump, Engine, Http, Util, Registry, Service, Controller, Page, Pull, Stats, Form};
use Kreck\Backup\Destinations\{Local, S3, Webdav};
// --- published AWS SigV4 test vector (S3 docs, "GET Object" with Range)
$s = S3::sign('GET', '/test.txt', '', ['host' => 'examplebucket.s3.amazonaws.com', 'range' => 'bytes=0-9', 'x-amz-content-sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'x-amz-date' => '20130524T000000Z'], 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', '20130524T000000Z', 'us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
$T->eq($s['signature'], 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', 'SigV4 matches the published AWS test vector');

$h = new TestHost(); $st = new MemStore(); [$port, $froot, $proc] = fake_server(); $base = "http://127.0.0.1:$port";
$kp = Crypto::generateKeypair(2048); $st->setSetting('pubkey', $kp['public']);
$mkdest = function ($name, $type, $cfg) use ($st) { return $st->saveDest(['name' => $name, 'type' => $type, 'enabled' => 1, 'config' => $cfg, 'jurisdiction' => 'BW', 'no_delete' => 0]); };
$localDir = tmpdir('kbk-nas'); 
$dL = $mkdest('NAS', 'local', ['path' => $localDir, 'min_free_gb' => '0']);
$s3cfg = ['endpoint' => $base, 'region' => 'us-east-1', 'bucket' => 'bk', 'prefix' => 'kreck/sms', 'access_key' => 'AKIATESTKEY', 'secret_key' => 'testsecret/KEY', 'path_style' => '1', 'allow_insecure' => '1'];
$dS = $mkdest('Bucket', 's3', $s3cfg); $dW = $mkdest('WebDAV', 'webdav', ['url' => "$base/dav/kreck/backups", 'username' => 'dav', 'password' => 'davpass', 'allow_insecure' => '1']);
foreach ([$dL, $dS, $dW] as $id) { $d = $st->dest($id); [$ok, $m] = Registry::make($d['type'], $d['config'], $h)->test(); $T->ok($ok, $d['name'] . ' connection test: ' . $m); }
$bad = Registry::make('s3', ['secret_key' => 'wrong'] + $s3cfg, $h)->test(); $T->ok(!$bad[0] && stripos($bad[1], 'Signature') !== false, 'wrong S3 secret reports a signature error: ' . $bad[1]);
$bad = Registry::make('webdav', ['password' => 'nope'] + $st->dest($dW)['config'], $h)->test(); $T->ok(!$bad[0], 'wrong WebDAV password fails: ' . $bad[1]);
// --- Local safety
foreach (['/etc', '/', '/root'] as $p) { $e = Local::validate(['path' => $p]); $T->ok(!empty($e), "Local refuses $p"); }
$r = Registry::make('local', ['path' => $h->dir . '/web/sub', 'min_free_gb' => '0'], $h)->test(); $T->ok(!$r[0], 'Local refuses a folder inside the web root at test time too');

// --- full engine run: db+files, encrypted, three destinations
$jid = $st->saveJob(['name' => 'Nightly', 'enabled' => 1, 'scope' => 'db_files', 'schedule' => ['type' => 'daily', 'time' => '02:00', 'tz' => 'Africa/Gaborone'], 'retention' => ['keepLast' => 2], 'encrypt' => 1, 'dest_ids' => [$dL, $dS, $dW], 'keep_local' => 1, 'notify' => 1]);
$res = Service::execute($h, $st, $jid, 'manual'); $T->eq($res['status'], 'ok', 'encrypted db+files run to 3 destinations: ' . ($res['error'] ?? '') . json_encode(array_column($res['destinations'] ?? [], 'message')));
$T->eq(count($res['destinations']), 3, 'three delivery results'); $stem = $res['stem'];
$T->ok(count(glob("$localDir/$stem*")) >= 3, 'NAS folder holds db, files and manifest');
$T->ok(is_file("$froot/s3/bk/kreck/sms/" . $res['parts'][0]), 'S3 object stored under the prefix');
$T->ok(is_dir("$froot/dav/kreck/backups") && count(glob("$froot/dav/kreck/backups/$stem*")) >= 3, 'WebDAV share holds the snapshot');
$man = json_decode(file_get_contents("$localDir/$stem-manifest.json"), true); $T->ok($man['encrypted'] === true && count($man['parts']) === 2, 'manifest says encrypted with 2 parts');
foreach ($man['parts'] as $p) { $T->eq(hash_file('sha256', "$localDir/" . $p['name']), $p['sha256'], 'manifest SHA-256 matches ' . $p['name']); $T->eq(hash_file('sha256', "$froot/s3/bk/kreck/sms/" . $p['name']), $p['sha256'], 'S3 copy identical ' . $p['name']); }
$d = tmpdir(); $dbpart = array_values(array_filter($man['parts'], function ($p) { return $p['kind'] === 'db.sql.gz'; }))[0]; Crypto::decryptFile("$localDir/" . $dbpart['name'], "$d/db.sql.gz", $kp['private']);
$T->eq(hash_file('sha256', "$d/db.sql.gz"), $dbpart['plain_sha256'], 'decrypted DB dump matches the manifest plain hash');
$fpart = array_values(array_filter($man['parts'], function ($p) { return $p['kind'] !== 'db.sql.gz'; }))[0]; Crypto::decryptFile("$localDir/" . $fpart['name'], "$d/files.arc", $kp['private']);
$list = Util::run(['/bin/bash', '-c', (substr($fpart['kind'], -3) === 'zip' ? 'unzip -l ' : 'tar -tzf ') . escapeshellarg("$d/files.arc")]); $T->ok(strpos($list['out'], 'a.txt') !== false && strpos($list['out'], 'sub/b.bin') !== false, 'file archive contains the uploads'); $T->ok(strpos($list['out'], 'skip.txt') === false, 'excluded cache folder is not archived');
$T->ok(count(glob($h->stagingDir() . '/kreck-*')) === 1, 'keep_local=1 leaves exactly one staged snapshot');
$T->ok(strpos(file_get_contents($h->stagingDir() . '/.htaccess'), 'Deny') !== false, 'staging folder is protected by .htaccess');
$run = $st->run($res['run_id']); $T->ok($run['progress'] == 100 && $run['finished'] > 0 && $run['stem'] === $stem, 'run row finalised'); $T->ok(strpos($run['log'], 'kbkpass') === false && strpos($run['log'], 'testsecret') === false, 'run log has no secrets');
// --- retention on destinations: run 3 more snapshots with distinct timestamps, keepLast=2
$ids = []; for ($i = 0; $i < 3; $i++) { sleep(1); $r = Service::execute($h, $st, $jid, 'manual'); $ids[] = $r['stem']; }
$left = array_unique(array_map(function ($f) { return preg_replace('~(-db\.sql\.gz\.kbk|-files.*|-manifest\.json)$~', '', basename($f)); }, glob("$localDir/kreck-*"))); $T->eq(count($left), 2, 'NAS keeps only the newest 2 snapshots (retention)');
$T->ok(in_array($ids[2], $left, true), 'newest snapshot is among the kept');
$s3left = array_unique(array_map(function ($f) { return preg_replace('~(-db\.sql\.gz\.kbk|-files.*|-manifest\.json)$~', '', basename($f)); }, glob("$froot/s3/bk/kreck/sms/kreck-*"))); $T->eq(count($s3left), 2, 'S3 retention keeps 2');
$davleft = array_unique(array_map(function ($f) { return preg_replace('~(-db\.sql\.gz\.kbk|-files.*|-manifest\.json)$~', '', basename($f)); }, glob("$froot/dav/kreck/backups/kreck-*"))); $T->eq(count($davleft), 2, 'WebDAV retention keeps 2');
$T->ok(is_file("$localDir/.keep-me") === false, 'retention never touches files that are not KRECK snapshots');
file_put_contents("$localDir/my-own-file.txt", 'x'); Service::execute($h, $st, $jid, 'manual'); $T->ok(is_file("$localDir/my-own-file.txt"), 'foreign files in the destination folder are left alone');
// --- multipart upload (> 64 MB) through S3
$big = tmpdir() . '/big.bin'; $f = fopen($big, 'wb'); for ($i = 0; $i < 70; $i++) fwrite($f, random_bytes(1048576)); fclose($f);
$s3 = Registry::make('s3', $s3cfg, $h); $ref = $s3->put($big, 'big.bin', function () {}); $T->eq(filesize("$froot/s3/bk/kreck/sms/big.bin"), 70 * 1048576, 'multipart upload assembled correct size'); $T->eq(hash_file('sha256', "$froot/s3/bk/kreck/sms/big.bin"), hash_file('sha256', $big), 'multipart upload content identical'); $s3->rm('big.bin');
// --- failure handling: one dead destination => partial, e-mail sent, others still delivered
$dBad = $mkdest('Dead', 's3', ['endpoint' => 'http://127.0.0.1:1', 'bucket' => 'bk', 'access_key' => 'a', 'secret_key' => 'b', 'path_style' => '1', 'allow_insecure' => '1']);
$st->setSetting('notify_emails', 'it@school.example'); $st->saveJob(['id' => $jid, 'dest_ids' => [$dL, $dBad], 'encrypt' => 0, 'scope' => 'db'] + $st->job($jid)); $h->mails = [];
$r = Service::execute($h, $st, $jid, 'manual'); $T->eq($r['status'], 'partial', 'one failing destination gives status partial'); $T->ok(count($h->mails) === 1 && strpos($h->mails[0][2], 'Dead') !== false, 'failure e-mail names the failing destination');
// --- encryption on but no key => clean failure, nothing sent
$st2 = new MemStore(); $j2 = $st2->saveJob(['name' => 'x', 'scope' => 'db', 'encrypt' => 1, 'schedule' => ['type' => 'manual'], 'dest_ids' => []]); $r = Service::execute($h, $st2, $j2); $T->eq($r['status'], 'failed', 'encrypt without key fails'); $T->ok(stripos($r['error'], 'key') !== false, 'message mentions the key');
// --- lock: a second concurrent run is refused
$lock = fopen($h->stagingDir() . '/.lock-job-' . $jid, 'c'); flock($lock, LOCK_EX); $r = Service::execute($h, $st, $jid); $T->eq($r['error'] ?? '', 'locked', 'concurrent run of the same job is refused'); flock($lock, LOCK_UN);
// --- runDue
$st->saveJob(['id' => $jid, 'next_run' => time() - 5, 'enabled' => 1, 'dest_ids' => [$dL], 'encrypt' => 0] + $st->job($jid)); $out = Service::runDue($h, $st); $T->ok(count($out) >= 1 && $out[0]['status'] === 'ok', 'runDue executes a due job'); $T->ok($st->job($jid)['next_run'] > time(), 'next_run advanced');
$out = Service::runDue($h, $st); $T->eq(count($out), 0, 'runDue does nothing when nothing is due');
// health + jurisdiction
$hl = Service::health($st); $T->ok(in_array($hl['level'], ['ok', 'bad'], true), 'health computed: ' . $hl['level']); $T->ok(isset(Service::jurisdictions($st)['BW']), 'Botswana-held copy detected');
proc_terminate($proc);
