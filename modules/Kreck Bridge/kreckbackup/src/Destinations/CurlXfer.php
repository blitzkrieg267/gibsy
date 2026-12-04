<?php
namespace Kreck\Backup\Destinations;

use Kreck\Backup\{Destination, Util};

/** Shared plumbing for FTP/FTPS/SFTP through libcurl. */
abstract class CurlXfer extends Destination
{
    abstract protected function scheme(): string;
    abstract protected function extra(array &$opt): void;
    protected function delCmd(string $name): string { return 'DELE ' . $name; }

    protected function base(): string
    {
        $path = '/' . trim((string) $this->cfg('path', ''), '/'); $port = (int) $this->cfg('port', 0);
        return $this->scheme() . '://' . $this->cfg('host') . ($port ? ':' . $port : '') . ($path === '/' ? '/' : $path . '/');
    }

    protected function handle(string $url, array $more = [])
    {
        $ch = curl_init($url);
        $opt = [CURLOPT_USERPWD => $this->cfg('username') . ':' . $this->cfg('password'), CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 7200, CURLOPT_RETURNTRANSFER => true, CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY] + $more;
        $this->extra($opt); curl_setopt_array($ch, $opt); return $ch;
    }

    protected function exec($ch): string
    {
        $out = curl_exec($ch); $err = curl_error($ch); $no = curl_errno($ch); curl_close($ch);
        if ($no !== 0) throw new \RuntimeException(Util::redact($err !== '' ? $err : 'curl error ' . $no));
        return (string) $out;
    }

    public function test(): array { return $this->roundTrip('Connected.'); }

    public function put(string $local, string $name, ?callable $progress = null): string
    {
        $fh = fopen($local, 'rb'); $ch = $this->handle($this->base() . rawurlencode($name), [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $fh, CURLOPT_INFILESIZE => filesize($local)]);
        try { $this->exec($ch); } finally { fclose($fh); }
        return $this->base() . $name;
    }

    public function ls(): array
    {
        $out = $this->exec($this->handle($this->base(), [CURLOPT_DIRLISTONLY => true])); $o = [];
        foreach (preg_split('~\r?\n~', $out) as $l) { $n = basename(trim($l)); if ($n !== '' && $n[0] !== '.') $o[] = ['name' => $n, 'size' => 0, 'time' => 0]; } return $o;
    }

    public function rm(string $name): void
    {
        if (!preg_match('~^[A-Za-z0-9._\-]+$~', $name)) throw new \RuntimeException('Refusing to delete an odd file name.');
        $this->exec($this->handle($this->base(), [CURLOPT_NOBODY => true, CURLOPT_QUOTE => [$this->delCmd($name)]]));
    }
}
