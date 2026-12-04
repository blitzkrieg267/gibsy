<?php
namespace Kreck\Backup\Destinations;

use Kreck\Backup\{Destination, Http, Util};

/** WebDAV: Synology WebDAV Server, Nextcloud/ownCloud, Apache/nginx dav, many NAS boxes. */
class Webdav extends Destination
{
    public static function meta(): array
    {
        return ['label' => 'WebDAV (Nextcloud, Synology, NAS)', 'group' => 'Network storage', 'desc' => 'Synology WebDAV Server, Nextcloud / ownCloud, and any server that speaks WebDAV.',
            'fields' => [
                ['name' => 'url', 'label' => 'Folder URL', 'type' => 'text', 'required' => true, 'help' => 'e.g. https://cloud.school.org/remote.php/dav/files/backup/kreck'],
                ['name' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true],
                ['name' => 'password', 'label' => 'Password / app password', 'type' => 'password', 'required' => true, 'secret' => true],
                ['name' => 'allow_insecure', 'label' => 'Allow plain http (private networks only)', 'type' => 'bool', 'default' => '0'],
                ['name' => 'ca_bundle', 'label' => 'Custom CA certificate file path (optional)', 'type' => 'text'],
            ]];
    }

    public static function validate(array $cfg): array { return !empty($cfg['url']) && !preg_match('~^https?://~i', $cfg['url']) ? ['url' => 'Start with https://'] : []; }

    private function req(string $method, string $name, array $o = []): array
    {
        $url = rtrim((string) $this->cfg('url'), '/') . ($name !== '' ? '/' . rawurlencode($name) : '/');
        return Http::request($url, ['method' => $method, 'userpwd' => $this->cfg('username') . ':' . $this->cfg('password'), 'auth' => 'basic', 'allow_insecure' => $this->cfg('allow_insecure') === '1', 'ca_bundle' => $this->cfg('ca_bundle')] + $o);
    }

    private function mkcols(): void
    {
        $p = parse_url($this->cfg('url')); $segs = array_values(array_filter(explode('/', $p['path'] ?? ''), 'strlen')); $base = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $r = $this->req('PROPFIND', '', ['headers' => ['Depth: 0']]); if ($r['code'] === 207 || $r['code'] === 200) return;
        $acc = ''; foreach ($segs as $s) { $acc .= '/' . $s; $c = Http::request($base . $acc . '/', ['method' => 'MKCOL', 'userpwd' => $this->cfg('username') . ':' . $this->cfg('password'), 'auth' => 'basic', 'allow_insecure' => $this->cfg('allow_insecure') === '1', 'ca_bundle' => $this->cfg('ca_bundle')]); }
    }

    public function test(): array { try { $this->mkcols(); } catch (\Throwable $e) { return [false, Util::redact($e->getMessage())]; } return $this->roundTrip('Connected.'); }

    public function put(string $local, string $name, ?callable $progress = null): string
    {
        $r = $this->req('PUT', $name, ['file' => $local]);
        if ($r['code'] === 409 || $r['code'] === 404) { $this->mkcols(); $r = $this->req('PUT', $name, ['file' => $local]); }
        if (!Http::ok($r)) throw new \RuntimeException('WebDAV upload failed: ' . Http::why($r));
        return rtrim($this->cfg('url'), '/') . '/' . $name;
    }

    public function ls(): array
    {
        $r = $this->req('PROPFIND', '', ['headers' => ['Depth: 1', 'Content-Type: application/xml'], 'body' => '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getcontentlength/><d:getlastmodified/><d:resourcetype/></d:prop></d:propfind>']);
        if ($r['code'] !== 207) throw new \RuntimeException('Could not list the folder: ' . Http::why($r));
        $o = []; $x = @simplexml_load_string(preg_replace('~(</?)[a-zA-Z0-9]+:~', '$1', $r['body'])); if (!$x) return [];
        foreach ($x->response as $rs) { $href = rawurldecode((string) $rs->href); $name = basename(rtrim($href, '/')); $pr = $rs->propstat->prop; if (isset($pr->resourcetype->collection) || $name === '' ) continue; $o[] = ['name' => $name, 'size' => (int) $pr->getcontentlength, 'time' => strtotime((string) $pr->getlastmodified) ?: 0]; }
        return array_values(array_filter($o, function ($f) { return $f['name'] !== basename(rtrim($this->cfg('url'), '/')); }));
    }

    public function rm(string $name): void { $r = $this->req('DELETE', $name); if (!Http::ok($r) && $r['code'] !== 404) throw new \RuntimeException('Delete failed: ' . Http::why($r)); }
}
