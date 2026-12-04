<?php
namespace Kreck\Backup;

/**
 * Hybrid file encryption. The server only ever holds the RSA PUBLIC key.
 * File = "KRECKBK1" | wrappedLen (2 bytes BE) | RSA-OAEP(SHA-1)-wrapped [encKey(32)||macKey(32)] | iv(16) | AES-256-CBC ciphertext (PKCS#7) | HMAC-SHA256(32)
 * The HMAC covers everything before it (encrypt-then-MAC). Decryptable with plain OpenSSL (see restorekit/README.txt).
 * OAEP uses SHA-1 because PHP's openssl_public_encrypt() cannot select another hash; WebCrypto's RSA-OAEP/SHA-1 matches it.
 */
class Crypto
{
    const MAGIC = 'KRECKBK1';
    const CHUNK = 1048576;

    public static function fingerprint(string $pubPem): string
    {
        $k = openssl_pkey_get_public($pubPem); if (!$k) return '';
        $d = openssl_pkey_get_details($k); $der = base64_decode(preg_replace('~-----[A-Z ]+-----|\s~', '', $d['key'])); 
        return implode(' ', str_split(strtoupper(substr(hash('sha256', $der), 0, 32)), 4));
    }

    /** @return array{0:bool,1:string,2:int,3:string} ok, message, bits, fingerprint */
    public static function checkPublicKey(string $pem): array
    {
        $k = @openssl_pkey_get_public(trim($pem)); if (!$k) return [false, 'That is not a valid public key.', 0, ''];
        $d = openssl_pkey_get_details($k);
        if (($d['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA) return [false, 'Only RSA keys are supported.', 0, ''];
        if (($d['bits'] ?? 0) < 2048) return [false, 'The key is too small (minimum 2048 bits).', (int) $d['bits'], ''];
        return [true, 'OK', (int) $d['bits'], self::fingerprint($pem)];
    }

    /** @return array{public:string,private:string} */
    public static function generateKeypair(int $bits = 3072): array
    {
        $r = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$r) throw new \RuntimeException('The server could not generate a key pair.');
        openssl_pkey_export($r, $priv); $d = openssl_pkey_get_details($r);
        return ['public' => $d['key'], 'private' => $priv];
    }

    public static function encryptFile(string $in, string $out, string $pubPem): array
    {
        $pub = openssl_pkey_get_public($pubPem); if (!$pub) throw new \RuntimeException('Invalid recovery (public) key.');
        $enc = random_bytes(32); $mac = random_bytes(32); $iv = random_bytes(16);
        if (!openssl_public_encrypt($enc . $mac, $wrapped, $pub, OPENSSL_PKCS1_OAEP_PADDING)) throw new \RuntimeException('Key wrapping failed.');
        $head = self::MAGIC . pack('n', strlen($wrapped)) . $wrapped . $iv;
        $fi = fopen($in, 'rb'); $fo = fopen($out, 'wb'); if (!$fi || !$fo) throw new \RuntimeException('Cannot open files for encryption.');
        $h = hash_init('sha256', HASH_HMAC, $mac); hash_update($h, $head); fwrite($fo, $head);
        $plain = hash_init('sha256'); $cur = $iv; $buf = ''; $n = 0;
        while (!feof($fi)) {
            $buf .= (string) fread($fi, self::CHUNK); $eof = feof($fi);
            $full = $eof ? 0 : intdiv(strlen($buf), 16) * 16;
            if (!$eof && $full === 0) continue;
            if ($eof) { $pad = 16 - (strlen($buf) % 16); $chunk = $buf . str_repeat(chr($pad), $pad); $buf = ''; }
            else { $chunk = substr($buf, 0, $full); $buf = (string) substr($buf, $full); }
            if ($chunk === '') continue;
            if ($eof) hash_update($plain, substr($chunk, 0, -$pad)); else hash_update($plain, $chunk);
            $ct = openssl_encrypt($chunk, 'aes-256-cbc', $enc, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $cur); if ($ct === false) throw new \RuntimeException('Encryption failed.');
            $cur = substr($ct, -16); hash_update($h, $ct); fwrite($fo, $ct); $n += strlen($ct);
            if ($eof) break;
        }
        if ($n === 0) { // empty input: one block of padding
            $ct = openssl_encrypt(str_repeat(chr(16), 16), 'aes-256-cbc', $enc, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv); hash_update($h, $ct); fwrite($fo, $ct);
        }
        fwrite($fo, hash_final($h, true)); fclose($fi); fclose($fo);
        return ['plain_sha256' => hash_final($plain), 'bytes' => filesize($out)];
    }

    public static function decryptFile(string $in, string $out, string $privPem, ?string $passphrase = null): array
    {
        $priv = openssl_pkey_get_private($privPem, $passphrase ?? ''); if (!$priv) throw new \RuntimeException('That recovery key could not be read.');
        $size = filesize($in); $fi = fopen($in, 'rb');
        if (fread($fi, 8) !== self::MAGIC) throw new \RuntimeException('Not a KRECK encrypted backup.');
        $wl = unpack('n', (string) fread($fi, 2))[1]; $wrapped = (string) fread($fi, $wl); $iv = (string) fread($fi, 16); $hl = 8 + 2 + $wl + 16;
        if (!openssl_private_decrypt($wrapped, $keys, $priv, OPENSSL_PKCS1_OAEP_PADDING) || strlen($keys) !== 64) throw new \RuntimeException('Wrong recovery key for this backup.');
        $enc = substr($keys, 0, 32); $mac = substr($keys, 32);
        fseek($fi, 0); $h = hash_init('sha256', HASH_HMAC, $mac); $left = $size - 32;
        while ($left > 0) { $b = fread($fi, min(self::CHUNK, $left)); hash_update($h, $b); $left -= strlen($b); }
        if (!hash_equals(hash_final($h, true), (string) fread($fi, 32))) throw new \RuntimeException('The backup is damaged or has been tampered with (integrity check failed).');
        $ctLen = $size - 32 - $hl; if ($ctLen < 16 || $ctLen % 16) throw new \RuntimeException('Corrupt backup.');
        fseek($fi, $hl); $fo = fopen($out, 'wb'); $cur = $iv; $left = $ctLen; $plain = hash_init('sha256'); $pend = '';
        while ($left > 0) {
            $take = min(self::CHUNK, $left); $ct = (string) fread($fi, $take); $left -= strlen($ct);
            $pt = openssl_decrypt($ct, 'aes-256-cbc', $enc, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $cur); $cur = substr($ct, -16);
            if ($left > 0) { hash_update($plain, $pt); fwrite($fo, $pt); } else { $pad = ord(substr($pt, -1)); if ($pad < 1 || $pad > 16) throw new \RuntimeException('Corrupt padding.'); $pt = substr($pt, 0, -$pad); hash_update($plain, $pt); fwrite($fo, $pt); }
        }
        fclose($fi); fclose($fo);
        return ['plain_sha256' => hash_final($plain)];
    }
}
