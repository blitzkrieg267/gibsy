<?php
/**
 * KRECK restore kit — decrypt a .kbk backup on the command line. Standalone: needs only PHP 7.2+ with the openssl extension.
 *   php kreck-decrypt.php backup.sql.gz.kbk recovery-key.pem [output-file]
 * The recovery key file is the PEM you downloaded when encryption was switched on. Nothing is sent anywhere.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc < 3) { fwrite(STDERR, "Usage: php kreck-decrypt.php <file.kbk> <recovery-key.pem> [output]\n"); exit(2); }
[$in, $keyFile] = [$argv[1], $argv[2]]; $out = $argv[3] ?? preg_replace('~\.kbk$~', '', $in);
if ($out === $in) $out .= '.decrypted';
if (!is_file($in) || !is_file($keyFile)) { fwrite(STDERR, "File not found.\n"); exit(2); }
$priv = openssl_pkey_get_private((string) file_get_contents($keyFile)); if (!$priv) { fwrite(STDERR, "That key file could not be read (is it the PEM you downloaded?).\n"); exit(1); }
$fi = fopen($in, 'rb'); $size = filesize($in);
if (fread($fi, 8) !== 'KRECKBK1') { fwrite(STDERR, "This is not a KRECK encrypted backup.\n"); exit(1); }
$wl = unpack('n', fread($fi, 2))[1]; $wrapped = fread($fi, $wl); $iv = fread($fi, 16); $hl = 8 + 2 + $wl + 16;
if (!openssl_private_decrypt($wrapped, $keys, $priv, OPENSSL_PKCS1_OAEP_PADDING) || strlen($keys) !== 64) { fwrite(STDERR, "Wrong recovery key for this backup.\n"); exit(1); }
$enc = substr($keys, 0, 32); $mac = substr($keys, 32, 32); $ctLen = $size - $hl - 32;
if ($ctLen < 16 || $ctLen % 16) { fwrite(STDERR, "The file is damaged or incomplete.\n"); exit(1); }
// 1) verify the HMAC over everything before the last 32 bytes
rewind($fi); $h = hash_init('sha256', HASH_HMAC, $mac); $left = $size - 32; while ($left > 0) { $b = fread($fi, min(1048576, $left)); hash_update($h, $b); $left -= strlen($b); }
$tag = fread($fi, 32); if (!hash_equals(hash_final($h, true), $tag)) { fwrite(STDERR, "INTEGRITY CHECK FAILED: the file was changed or damaged. Not decrypting.\n"); exit(1); }
// 2) decrypt
fseek($fi, $hl); $fo = fopen($out, 'wb'); $cur = $iv; $left = $ctLen; $held = ''; $plain = hash_init('sha256');
while ($left > 0) {
    $n = min(1048576, $left); $ct = fread($fi, $n); $left -= strlen($ct); $last = $left === 0;
    $pt = openssl_decrypt($ct, 'aes-256-cbc', $enc, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $cur); $cur = substr($ct, -16);
    if ($last) { $pad = ord(substr($pt, -1)); if ($pad < 1 || $pad > 16) { fwrite(STDERR, "Bad padding.\n"); exit(1); } $pt = substr($pt, 0, -$pad); }
    hash_update($plain, $pt); fwrite($fo, $pt);
}
fclose($fo); echo "Decrypted to: $out\nSHA-256 of the result: " . hash_final($plain) . "\nCompare it with manifest.json (the \"parts\" list) to be sure the copy is exact.\n";
