<?php
use Kreck\Backup\{Schedule, Retention, Crypto, DbDump, Engine, Http, Util, Registry, Service, Controller, Page, Pull, Stats, Form, Destinations};
$kp = Crypto::generateKeypair(2048); $T->ok(strpos($kp['public'], 'BEGIN PUBLIC KEY') !== false && strpos($kp['private'], 'PRIVATE KEY') !== false, 'keypair generated');
[$ok] = Crypto::checkPublicKey($kp['public']); $T->ok($ok, 'public key accepted'); [$ok] = Crypto::checkPublicKey($kp['private']); $T->ok(!$ok, 'a private key is refused as the public key');
[$ok] = Crypto::checkPublicKey('garbage'); $T->ok(!$ok, 'garbage refused');
$d = tmpdir(); $sizes = ['empty' => 0, 'one' => 1, 'block' => 16, 'odd' => 99999, 'big' => 5 * 1048576 + 7];
foreach ($sizes as $label => $n) {
    $in = "$d/$label.bin"; file_put_contents($in, $n ? random_bytes($n) : ''); $e = Crypto::encryptFile($in, "$in.kbk", $kp['public']);
    $T->eq($e['plain_sha256'], hash_file('sha256', $in), "$label: plaintext hash reported");
    $r = Crypto::decryptFile("$in.kbk", "$in.out", $kp['private']); $T->ok(hash_file('sha256', "$in.out") === hash_file('sha256', $in), "$label: round trip identical");
}
// tamper
$in = "$d/odd.bin.kbk"; $raw = file_get_contents($in); $bad = $raw; $bad[strlen($bad) - 40] = chr(ord($bad[strlen($bad) - 40]) ^ 1); file_put_contents("$d/bad.kbk", $bad);
$T->throws(function () use ($d, $kp) { Crypto::decryptFile("$d/bad.kbk", "$d/bad.out", $kp['private']); }, 'tampered ciphertext refused', '');
$T->ok(!is_file("$d/bad.out") || filesize("$d/bad.out") === 0, 'no plaintext written for a tampered file');
$kp2 = Crypto::generateKeypair(2048); $T->throws(function () use ($d, $kp2) { Crypto::decryptFile("$d/odd.bin.kbk", "$d/w.out", $kp2['private']); }, 'wrong key refused', 'key');
// the Restore Kit's standalone PHP CLI
$cli = dirname(__DIR__) . '/restorekit/kreck-decrypt.php'; file_put_contents("$d/k.pem", $kp['private']);
$r = Util::run([PHP_BINARY, $cli, "$d/odd.bin.kbk", "$d/k.pem", "$d/cli.out"]); $T->ok($r['code'] === 0 && hash_file('sha256', "$d/cli.out") === hash_file('sha256', "$d/odd.bin"), 'restore kit PHP CLI decrypts');
$r = Util::run([PHP_BINARY, $cli, "$d/bad.kbk", "$d/k.pem", "$d/cli2.out"]); $T->ok($r['code'] !== 0 && !is_file("$d/cli2.out"), 'restore kit CLI refuses tampered file and writes nothing');
// plain OpenSSL path from README.txt
$F = "$d/odd.bin.kbk"; $sh = <<<SH
set -e; cd $d; F=odd.bin.kbk; openssl pkey -in k.pem -out /dev/null
L=\$(od -An -tu1 -j8 -N2 "\$F" | awk '{print \$1*256+\$2}')
dd if="\$F" of=wrapped.bin bs=1 skip=10 count=\$L 2>/dev/null; dd if="\$F" of=iv.bin bs=1 skip=\$((10+L)) count=16 2>/dev/null
openssl pkeyutl -decrypt -inkey k.pem -pkeyopt rsa_padding_mode:oaep -pkeyopt rsa_oaep_md:sha1 -in wrapped.bin -out keys.bin
ENC=\$(head -c32 keys.bin | od -An -tx1 | tr -d ' \\n'); MAC=\$(tail -c32 keys.bin | od -An -tx1 | tr -d ' \\n'); SZ=\$(wc -c < "\$F"); HL=\$((10+L+16))
A=\$(head -c \$((SZ-32)) "\$F" | openssl dgst -sha256 -mac HMAC -macopt hexkey:\$MAC | awk '{print \$NF}'); B=\$(tail -c32 "\$F" | od -An -tx1 | tr -d ' \\n'); [ "\$A" = "\$B" ]
tail -c +\$((HL+1)) "\$F" | head -c \$((SZ-HL-32)) | openssl enc -d -aes-256-cbc -K \$ENC -iv \$(od -An -tx1 iv.bin | tr -d ' \\n') -out ossl.out
SH;
$r = Util::run(['/bin/bash', '-c', $sh]); $T->ok($r['code'] === 0 && is_file("$d/ossl.out") && hash_file('sha256', "$d/ossl.out") === hash_file('sha256', "$d/odd.bin"), 'README plain-OpenSSL recipe works' . ($r['code'] ? ' ' . substr($r['err'] ?? '', 0, 200) : ''));
// browser-side: WebCrypto parity is checked in the Playwright run (private key generated in the browser)
$T->eq(strlen(Crypto::fingerprint($kp['public'])) > 20, true, 'fingerprint produced');
