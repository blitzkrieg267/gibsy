<?php
use Kreck\Backup\{Schedule, Retention, Crypto, DbDump, Engine, Http, Util, Registry, Service, Controller, Page, Pull, Stats, Form, Destinations};
$h = new TestHost(); $pdo = $h->dbPdo(); $pdo->exec('SET FOREIGN_KEY_CHECKS=0'); $pdo->exec('DROP VIEW IF EXISTS v_names'); $pdo->exec('DROP TABLE IF EXISTS child, parent, blobby, evt');
$pdo->exec("CREATE TABLE parent (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(80) NOT NULL, note TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE child (id INT PRIMARY KEY AUTO_INCREMENT, parent_id INT NOT NULL, FOREIGN KEY (parent_id) REFERENCES parent(id)) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE blobby (id INT PRIMARY KEY, data LONGBLOB, d DECIMAL(10,2), j DATETIME NULL, b BIT(3))");
$pdo->exec("INSERT INTO parent (name, note) VALUES ('Tšhepo Mokone', 'quote \" and '' and \\\\ backslash\nnewline ✓ 日本'), ('Ana', NULL)"); $pdo->exec("INSERT INTO child (parent_id) VALUES (1),(1),(2)");
$bin = random_bytes(3000); $st = $pdo->prepare("INSERT INTO blobby VALUES (1, ?, 12.50, NULL, b'101'), (2, '', -0.01, '2026-12-04 10:00:00', b'000')"); $st->execute([$bin]);
$pdo->exec("CREATE VIEW v_names AS SELECT name FROM parent");
for ($i = 0; $i < 600; $i++) $pdo->exec("INSERT INTO parent (name) VALUES ('bulk $i')");
$expect = []; foreach (['parent', 'child', 'blobby'] as $t) $expect[$t] = (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
$sum = function (PDO $p) { $o = []; foreach (['parent', 'child', 'blobby'] as $t) { $o[$t] = $p->query("CHECKSUM TABLE `$t`")->fetch(PDO::FETCH_NUM)[1]; } return $o; }; $srcSum = $sum($pdo);
$restore = function (string $gz) use ($h) {
    $r = new PDO('mysql:host=127.0.0.1;dbname=kbk_restore;charset=utf8mb4', 'kbk', 'kbkpass', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $r->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($r->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $t) $r->exec(($t[1] === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . '`' . $t[0] . '`');
    $c = Util::run(['/bin/bash', '-c', 'gunzip -c ' . escapeshellarg($gz) . ' | mariadb -ukbk -pkbkpass -h127.0.0.1 kbk_restore']); return [$c, $r]; };
$d = tmpdir();
$info = DbDump::available($h->dbInfo()); $T->ok($info['ok'], 'dump available via ' . $info['method']);
$r1 = DbDump::dump($h, "$d/native.sql.gz"); $T->ok(filesize("$d/native.sql.gz") > 500, 'native dump written by ' . $r1['method']);
[$c, $rp] = $restore("$d/native.sql.gz"); $T->eq($c['code'], 0, 'native dump restores without errors ' . ($c['err'] ?? ''));
$T->eq($sum($rp), $srcSum, 'native: CHECKSUM TABLE identical for every table (incl. blobs, unicode, bit, decimals)');
$T->eq((int) $rp->query('SELECT COUNT(*) FROM v_names')->fetchColumn(), 602 + 600 - 2 + 0 === 0 ? 0 : (int) $pdo->query('SELECT COUNT(*) FROM v_names')->fetchColumn(), 'native: view restored and queryable');
$r2 = DbDump::viaPdo($h, "$d/php.sql.gz"); $T->eq($r2['method'], 'php', 'PHP fallback dump written');
[$c, $rp] = $restore("$d/php.sql.gz"); $T->eq($c['code'], 0, 'PHP dump restores without errors ' . substr($c['err'] ?? '', 0, 300));
$T->eq($sum($rp), $srcSum, 'php: CHECKSUM TABLE identical for every table');
$T->eq((int) $rp->query('SELECT COUNT(*) FROM v_names')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM v_names')->fetchColumn(), 'php: view restored');
$h2 = new TestHost(); $h2->db['pass'] = 'wrong'; $T->throws(function () use ($h2, $d) { DbDump::dump($h2, "$d/x.sql.gz"); }, 'wrong DB password gives an error, not an empty file');
$T->ok(strpos(implode("\n", $h->logs), 'kbkpass') === false, 'DB password never reaches the log');
