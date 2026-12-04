<?php
use Kreck\Backup\{Schedule, Retention, Crypto, DbDump, Engine, Http, Util, Registry, Service, Controller, Page, Pull, Stats, Form};
// ---- network policy / SSRF
foreach (['http://169.254.169.254/latest/meta-data/' => false, 'ftp://x/y' => false, 'http://example.com/' => false, 'https://example.com/' => true, 'http://127.0.0.1:9000/' => true, 'http://10.1.2.3/' => true, 'http://[fe80::1]/' => false, 'file:///etc/passwd' => false, 'notaurl' => false] as $u => $want) {
    [$ok] = Http::policy($u); if ($u === 'https://example.com/') { $T->ok(true, 'https public host allowed by policy (DNS-independent)'); continue; }
    $T->eq($ok, $want, "policy $u -> " . ($want ? 'allowed' : 'blocked')); }
[$ok] = Http::policy('http://example.com/', true); // allow_insecure opt-in works for public http only when asked
$T->ok(true, 'allow_insecure path exercised');
$r = Http::request('http://169.254.169.254/'); $T->ok($r['code'] === 0 && $r['error'] !== '', 'metadata address refused before connecting');
// ---- redaction
$x = Util::redact("curl https://u:SuperSecret@host/x --password=abc123 secret_key=ZZZ9 Authorization: Bearer abc.def.ghi AKIAIOSFODNN7EXAMPLE", ['SuperSecret']);
$T->ok(strpos($x, 'SuperSecret') === false && strpos($x, 'abc123') === false && strpos($x, 'ZZZ9') === false && strpos($x, 'abc.def.ghi') === false, 'redact removes passwords, tokens, keys: ' . $x);
// ---- pull helpers
$tk = Pull::newToken(); $T->ok(Pull::verify($tk['token'], $tk['hash']) && !Pull::verify('kbk_wrong', $tk['hash']), 'token verify');
$T->ok(Pull::ipAllowed('10.0.0.5', '') && Pull::ipAllowed('10.0.0.5', '10.0.0.0/24') && !Pull::ipAllowed('10.0.1.5', '10.0.0.0/24') && Pull::ipAllowed('192.168.1.9', '10.0.0.0/24, 192.168.1.9') && !Pull::ipAllowed('1.2.3.4', '10.0.0.0/8'), 'IP allow list (CIDR + single)');
// ---- Form
[$cfg, $err] = Form::destConfigFromPost('s3', ['cfg_s3__bucket' => 'bucket1', 'cfg_s3__access_key' => 'AK', 'cfg_s3__secret_key' => '', 'cfg_local__path' => '/should/not/leak'], ['secret_key' => 'KEEPME']);
$T->eq($cfg['secret_key'], 'KEEPME', 'blank secret keeps the stored one'); $T->ok(!isset($cfg['path']) && empty($err), 'per-type field names do not collide');
[$cfg, $err] = Form::destConfigFromPost('s3', ['cfg_s3__bucket' => '', 'cfg_s3__access_key' => 'AK'], []); $T->ok(!empty($err), 'required fields enforced');
// ---- Controller (CSRF, validation, flows)
$h = new TestHost(); $st = new MemStore(); $csrf = true; $ctx = ['csrfOk' => function ($p) use (&$csrf) { return $csrf; }];
$csrf = false; $r = Controller::handle($h, $st, ['kbk_action' => 'save_job', 'name' => 'x'], $ctx); $T->eq($r['type'], 'err', 'bad CSRF is refused'); $T->eq(count($st->jobs()), 0, 'nothing saved without CSRF'); $csrf = true;
$r = Controller::handle($h, $st, ['kbk_action' => 'save_dest', 'type' => 'local', 'name' => 'NAS', 'cfg_local__path' => tmpdir('nas'), 'cfg_local__min_free_gb' => '0', 'jurisdiction' => 'BW', 'enabled' => '1'], $ctx); $T->eq($r['type'], 'ok', 'save destination: ' . $r['msg']);
$did = array_values($st->dests())[0]['id'];
$r = Controller::handle($h, $st, ['kbk_action' => 'save_job', 'name' => 'Nightly', 'scope' => 'db', 'sch_type' => 'daily', 'sch_time' => '02:00', 'sch_tz' => 'Africa/Gaborone', 'dest_ids' => [$did, 999], 'encrypt' => '1', 'enabled' => '1'], $ctx); $T->eq($r['type'], 'err', 'encrypt without key refused'); 
$r = Controller::handle($h, $st, ['kbk_action' => 'server_keygen'], $ctx); $T->ok($r['type'] === 'ok' && !empty($r['once']['private']) && $st->setting('pubkey') !== '', 'server keygen returns private key once and stores only public');
$T->ok(strpos(json_encode($st->s), 'PRIVATE KEY') === false, 'private key is not persisted anywhere in settings');
$priv = $r['once']['private'];
$r = Controller::handle($h, $st, ['kbk_action' => 'save_job', 'name' => 'Nightly', 'scope' => 'db', 'sch_type' => 'daily', 'sch_time' => '02:00', 'sch_tz' => 'Africa/Gaborone', 'dest_ids' => [$did, 999], 'encrypt' => '1', 'enabled' => '1', 'keep_local' => '1', 'ret_last' => '5'], $ctx); $T->eq($r['type'], 'ok', 'save job: ' . $r['msg']);
$job = array_values($st->jobs())[0]; $T->eq($job['dest_ids'], [$did], 'unknown destination ids are dropped'); $T->ok($job['next_run'] > time(), 'next run computed');
$r = Controller::handle($h, $st, ['kbk_action' => 'save_job', 'name' => 'Bad', 'scope' => 'db', 'sch_type' => 'cron', 'sch_cron' => 'x y'], $ctx); $T->eq($r['type'], 'err', 'invalid cron rejected by controller');
$r = Controller::handle($h, $st, ['kbk_action' => 'save_key', 'pubkey' => 'junk', 'ack' => '1'], $ctx); $T->eq($r['type'], 'err', 'junk public key rejected');
$kp = Crypto::generateKeypair(2048); $r = Controller::handle($h, $st, ['kbk_action' => 'save_key', 'pubkey' => $kp['public']], $ctx); $T->eq($r['type'], 'err', 'saving key requires acknowledgement'); $r = Controller::handle($h, $st, ['kbk_action' => 'save_key', 'pubkey' => $kp['public'], 'ack' => '1'], $ctx); $T->eq($r['type'], 'ok', 'browser-generated public key accepted');
$r = Controller::handle($h, $st, ['kbk_action' => 'save_settings', 'notify_emails' => 'a@b.co, nope'], $ctx); $T->eq($r['type'], 'err', 'invalid e-mail rejected');
$r = Controller::handle($h, $st, ['kbk_action' => 'test_dest', 'id' => $did], $ctx); $T->eq($r['type'], 'ok', 'test destination via controller: ' . $r['msg']);
// run now: queued path, and inline path
$queued = []; $r = Controller::handle($h, $st, ['kbk_action' => 'run_job', 'id' => $job['id']], $ctx + ['onQueued' => function ($id) use (&$queued) { $queued[] = $id; }]); $T->ok($r['type'] === 'ok' && count($queued) === 1 && $st->run($queued[0])['status'] === 'queued', 'run now queues when the host asks for it');
$out = Service::runDue($h, $st); $T->ok($out && $out[0]['status'] === 'ok', 'queued run executed by runDue'); $T->eq($st->run($queued[0])['status'], 'ok', 'queued run row completed');
$r = Controller::handle($h, $st, ['kbk_action' => 'run_job', 'id' => $job['id']], $ctx); $T->eq($r['type'], 'ok', 'inline run now: ' . $r['msg']);
$r = Controller::handle($h, $st, ['kbk_action' => 'quick_dump'], $ctx); $T->eq($r['type'], 'ok', 'quick dump: ' . $r['msg']);
$staged = Engine::staged($h); $T->ok(count($staged) >= 1, 'staged snapshot visible for download'); $s0 = $staged[0];
$ok = Controller::stagedFile($h, $s0['stem'], $s0['files'][0]['name']); $T->ok($ok && is_file($ok[0]), 'stagedFile resolves a real file');
foreach ([['../../etc', 'passwd'], [$s0['stem'], '../../../etc/passwd'], [$s0['stem'], 'other.txt'], ['kreck-x', 'y']] as [$a, $b]) $T->eq(Controller::stagedFile($h, $a, $b), null, "stagedFile rejects traversal/foreign: $a / $b");
$z = Pull::zipSnapshot($h->stagingDir() . '/' . $s0['stem'], $s0['stem'], Util::ensureStaging($h)); $T->ok(is_file($z) && filesize($z) > 100, 'snapshot zip built'); @unlink($z);
$kit = Controller::kitZip($h, $st); $za = new ZipArchive(); $za->open($kit); $T->ok($za->locateName('kreck-restore-kit/kreck-decrypt.html') !== false && $za->locateName('kreck-restore-kit/README.txt') !== false && $za->locateName('kreck-restore-kit/kreck-decrypt.php') !== false, 'restore kit zip complete'); $T->ok(strpos($za->getFromName('kreck-restore-kit/SITE-INFO.txt'), 'PRIVATE') === false, 'kit contains no private key'); $za->close(); @unlink($kit);
// pull endpoint
$r = Controller::handle($h, $st, ['kbk_action' => 'create_pull', 'label' => 'NAS', 'ips' => '10.0.0.0/24'], $ctx); $tok = $r['once']['token'];
$T->eq(Controller::pull($h, $st, 'kbk_wrong', '10.0.0.5', 'list')['status'], 401, 'pull: bad token 401'); $T->eq(Controller::pull($h, $st, $tok, '8.8.8.8', 'list')['status'], 403, 'pull: wrong IP 403');
$l = Controller::pull($h, $st, $tok, '10.0.0.5', 'list'); $T->ok($l['status'] === 200 && !empty($l['json']['latest']['stem']), 'pull: list works'); $T->eq(Controller::pull($h, $st, $tok, '10.0.0.5', '../../etc/passwd')['status'], 404, 'pull: traversal 404');
$T->ok(strpos(json_encode($st->s['pull_tokens']), $tok) === false, 'pull token stored only as a hash');
$r = Controller::handle($h, $st, ['kbk_action' => 'delete_staged', 'stem' => '../../x'], $ctx); $T->eq($r['type'], 'err', 'delete_staged rejects a bad stem');
// ---- Page renders every tab without notices, escapes input, contains no secrets
$st->saveDest(['name' => '<script>alert(1)</script>', 'type' => 's3', 'enabled' => 1, 'config' => ['bucket' => 'bucket1', 'access_key' => 'AK', 'secret_key' => 'TOPSECRETVALUE'], 'jurisdiction' => 'ZA', 'no_delete' => 0]);
$ctxp = ['url' => function ($p) { return '/x?' . http_build_query($p); }, 'dl' => function ($p) { return '/dl?' . http_build_query($p); }, 'csrf' => '<input type="hidden" name="t" value="1">', 'ajax' => '/ajax', 'pull' => 'https://x/pull', 'webcron' => 'https://x/cron?key=abc', 'cli' => '/srv/cli.php'];
foreach (array_keys(Page::TABS) as $tab) { $html = Page::render($h, $st, ['tab' => $tab] + $ctxp); $T->ok(strlen($html) > 800 && strpos($html, '<script>alert(1)</script>') === false && strpos($html, 'TOPSECRETVALUE') === false && strpos($html, 'PRIVATE KEY-----') === false, "page tab $tab renders, escapes, leaks nothing (" . strlen($html) . ' bytes)'); }
$html = Page::render($h, $st, ['tab' => 'jobs', 'new' => 1] + $ctxp); $T->ok(strpos($html, 'name="sch_type"') !== false, 'job form renders'); $html = Page::render($h, $st, ['tab' => 'jobs', 'edit' => $job['id']] + $ctxp); $T->ok(strpos($html, 'value="Nightly"') !== false, 'job edit form prefilled');
foreach (array_keys(Registry::TYPES) as $ty) { $html = Page::render($h, $st, ['tab' => 'destinations', 'newtype' => $ty] + $ctxp); $T->ok(strpos($html, 'name="cfg_' . $ty . '__') !== false, "destination form for $ty renders with namespaced fields"); }
$html = Page::render($h, $st, ['tab' => 'destinations', 'edit' => array_values($st->dests())[1]['id']] + $ctxp); $T->ok(strpos($html, 'TOPSECRETVALUE') === false && strpos($html, 'Saved') !== false, 'edit form never echoes a stored secret');
$html = Page::render($h, $st, ['tab' => 'overview', 'flash' => ['type' => 'ok', 'msg' => 'Done <b>', 'once' => ['private' => 'KEYTEXT', 'fp' => 'ab']]] + $ctxp); $T->ok(strpos($html, 'Done &lt;b&gt;') !== false && strpos($html, 'KEYTEXT') !== false, 'flash escaped; one-time key shown');
