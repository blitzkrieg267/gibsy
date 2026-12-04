<?php
namespace Kreck\Backup\Destinations;

class Ftp extends CurlXfer
{
    public static function meta(): array
    {
        return ['label' => 'FTP / FTPS', 'group' => 'Servers', 'desc' => 'A classic FTP server. Use FTPS (TLS) whenever the server supports it — plain FTP sends the password unprotected.',
            'fields' => [
                ['name' => 'host', 'label' => 'Server', 'type' => 'text', 'required' => true, 'help' => 'Host name or IP address'],
                ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => '21'],
                ['name' => 'security', 'label' => 'Security', 'type' => 'select', 'options' => ['explicit' => 'FTPS — explicit TLS (recommended)', 'implicit' => 'FTPS — implicit TLS (port 990)', 'none' => 'None (plain FTP, not recommended)'], 'default' => 'explicit'],
                ['name' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true],
                ['name' => 'password', 'label' => 'Password', 'type' => 'password', 'required' => true, 'secret' => true],
                ['name' => 'path', 'label' => 'Folder on the server', 'type' => 'text', 'default' => '/', 'help' => 'Created if missing.'],
                ['name' => 'ca_bundle', 'label' => 'Custom CA certificate file path (optional)', 'type' => 'text'],
            ]];
    }

    public static function available(): array
    {
        $p = function_exists('curl_version') ? (curl_version()['protocols'] ?? []) : []; return in_array('ftp', $p, true) ? [true, ''] : [false, 'The PHP curl extension with FTP support is required.'];
    }

    protected function scheme(): string { return $this->cfg('security', 'explicit') === 'implicit' ? 'ftps' : 'ftp'; }

    protected function extra(array &$opt): void
    {
        $s = $this->cfg('security', 'explicit');
        if ($s === 'explicit') { $opt[CURLOPT_USE_SSL] = CURLUSESSL_ALL; }
        if ($s !== 'none') { $opt[CURLOPT_SSL_VERIFYPEER] = true; $opt[CURLOPT_SSL_VERIFYHOST] = 2; if ($this->cfg('ca_bundle') !== '') $opt[CURLOPT_CAINFO] = $this->cfg('ca_bundle'); }
        $opt[CURLOPT_FTP_USE_EPSV] = true;
    }
}
