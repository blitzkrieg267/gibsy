<?php
namespace Kreck\Backup\Destinations;

use Kreck\Backup\Util;

/** SFTP through libcurl (libssh2). The server's host-key fingerprint is REQUIRED (no trust-on-first-use, no "ignore errors"). */
class Sftp extends CurlXfer
{
    public static function meta(): array
    {
        return ['label' => 'SFTP (SSH)', 'group' => 'Servers', 'desc' => 'Any server or NAS with SSH/SFTP (Synology, QNAP, Linux, many hosting accounts). Encrypted in transit and the safest of the classic server options.',
            'fields' => [
                ['name' => 'host', 'label' => 'Server', 'type' => 'text', 'required' => true],
                ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => '22'],
                ['name' => 'fingerprint', 'label' => 'Server host-key fingerprint (SHA-256)', 'type' => 'text', 'required' => true, 'help' => 'Get it on the server: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256 — paste the “SHA256:…” text. This protects you from a fake server.'],
                ['name' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true],
                ['name' => 'password', 'label' => 'Password (or leave empty and use a key)', 'type' => 'password', 'secret' => true],
                ['name' => 'private_key', 'label' => 'Private key (PEM/OpenSSH, optional)', 'type' => 'textarea', 'secret' => true, 'help' => 'Paste the whole key. Stored encrypted.'],
                ['name' => 'path', 'label' => 'Folder on the server', 'type' => 'text', 'default' => '/', 'help' => 'Created if missing.'],
            ]];
    }

    public static function available(): array
    {
        $p = function_exists('curl_version') ? (curl_version()['protocols'] ?? []) : []; return in_array('sftp', $p, true) ? [true, ''] : [false, 'This server’s curl was built without SFTP support. Use FTPS, WebDAV, S3 or a mounted folder instead.'];
    }

    public static function validate(array $cfg): array
    {
        $e = []; $f = trim((string) ($cfg['fingerprint'] ?? ''));
        if ($f !== '' && !preg_match('~^(SHA256:)?[A-Za-z0-9+/]{43}=?$~', $f)) $e['fingerprint'] = 'Paste the fingerprint exactly as ssh-keygen prints it, e.g. SHA256:AbC…';
        if (empty($cfg['password']) && empty($cfg['private_key'])) $e['password'] = 'Enter a password or a private key.';
        return $e;
    }

    protected function scheme(): string { return 'sftp'; }
    protected function delCmd(string $name): string { return 'rm ' . $name; }
    private $keyFile;

    protected function extra(array &$opt): void
    {
        $fp = preg_replace('~^SHA256:~', '', trim((string) $this->cfg('fingerprint'))); $fp = rtrim($fp, '=');
        $opt[defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256') ? CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256 : 311] = $fp;
        $opt[CURLOPT_SSH_AUTH_TYPES] = $this->cfg('private_key') !== '' ? CURLSSH_AUTH_PUBLICKEY | CURLSSH_AUTH_PASSWORD : CURLSSH_AUTH_PASSWORD;
        if ($this->cfg('private_key') !== '') {
            $this->keyFile = Util::tmpFile(Util::ensureStaging($this->h), 'key'); file_put_contents($this->keyFile, rtrim($this->cfg('private_key')) . "\n"); chmod($this->keyFile, 0600);
            $opt[CURLOPT_SSH_PRIVATE_KEYFILE] = $this->keyFile; if ($this->cfg('password') !== '') $opt[CURLOPT_KEYPASSWD] = $this->cfg('password');
        }
    }

    public function __destruct() { if ($this->keyFile) @unlink($this->keyFile); }
}
