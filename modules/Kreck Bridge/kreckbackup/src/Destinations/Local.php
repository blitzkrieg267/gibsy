<?php
namespace Kreck\Backup\Destinations;

use Kreck\Backup\{Destination, Util};

/** A folder on this server: also covers a NAS or SAN LUN mounted by the OS (NFS/SMB/iSCSI/FC), a USB disk, or an Acronis/Synology drop folder. */
class Local extends Destination
{
    public static function meta(): array
    {
        return ['label' => 'Folder / mounted NAS or SAN', 'group' => 'On-premises', 'desc' => 'A folder on this server — including a NAS share (NFS/SMB) or SAN volume (iSCSI/Fibre Channel) that the operating system has mounted, a USB disk, or an Acronis/Synology “drop” folder.',
            'fields' => [
                ['name' => 'path', 'label' => 'Folder path', 'type' => 'text', 'required' => true, 'help' => 'Absolute path, e.g. /mnt/nas/kreck-backups. The web server user must be able to write here. Must not be inside the website folder.'],
                ['name' => 'min_free_gb', 'label' => 'Refuse to write if less than this many GB are free', 'type' => 'number', 'default' => '1'],
            ]];
    }

    const DENY = ['/', '/etc', '/proc', '/sys', '/dev', '/boot', '/bin', '/sbin', '/usr', '/lib', '/lib64', '/var', '/root', '/run'];

    public static function validate(array $cfg): array
    {
        $p = rtrim((string) ($cfg['path'] ?? ''), '/') ?: '/';
        if (($cfg['path'] ?? '') !== '' && $p[0] !== '/') return ['path' => 'Use an absolute path starting with /.'];
        if (in_array(Util::realpathLoose($p), self::DENY, true)) return ['path' => 'That system folder cannot be used.'];
        return [];
    }

    private function dir(): string
    {
        $p = Util::realpathLoose((string) $this->cfg('path'));
        if (in_array($p, self::DENY, true) || strpos($p, '/proc') === 0 || strpos($p, '/sys') === 0 || strpos($p, '/dev') === 0) throw new \RuntimeException('That folder cannot be used.');
        foreach ($this->h->webRoots() as $w) if ($w !== '' && Util::isInside($p, $w)) throw new \RuntimeException('The destination folder is inside the website folder — anyone could download the backups. Choose a folder outside it.');
        if (!is_dir($p) && !@mkdir($p, 0750, true) && !is_dir($p)) throw new \RuntimeException('Cannot create the folder ' . $p . '. Check the path and permissions.');
        if (!is_writable($p)) throw new \RuntimeException('The folder is not writable by the web server: ' . $p);
        return $p;
    }

    public function test(): array
    {
        try { $d = $this->dir(); } catch (\Throwable $e) { return [false, $e->getMessage()]; }
        $free = Util::freeSpace($d); [$ok, $m] = $this->roundTrip('Connected.'); return [$ok, $m . ($free !== null ? ' Free space: ' . Util::human($free) . '.' : '')];
    }

    public function put(string $local, string $name, ?callable $progress = null): string
    {
        $d = $this->dir(); $need = filesize($local); $free = Util::freeSpace($d); $min = (float) $this->cfg('min_free_gb', 1) * 1073741824;
        if ($free !== null && $free - $need < $min) throw new \RuntimeException('Not enough free space at the destination (' . Util::human($free) . ' free, need ' . Util::human($need) . ' plus the reserve).');
        $tmp = $d . '/.' . $name . '.part'; if (!@copy($local, $tmp)) throw new \RuntimeException('Copy to the destination failed.');
        if (filesize($tmp) !== $need) { @unlink($tmp); throw new \RuntimeException('The copy is incomplete (size mismatch).'); }
        if (!@rename($tmp, $d . '/' . $name)) { @unlink($tmp); throw new \RuntimeException('Could not finalize the file at the destination.'); }
        @chmod($d . '/' . $name, 0640); return $d . '/' . $name;
    }

    public function ls(): array
    {
        $o = []; foreach (scandir($this->dir()) ?: [] as $f) { $p = $this->dir() . '/' . $f; if ($f[0] !== '.' && is_file($p)) $o[] = ['name' => $f, 'size' => filesize($p), 'time' => filemtime($p)]; } return $o;
    }

    public function rm(string $name): void
    {
        if (!preg_match('~^[A-Za-z0-9._\-]+$~', $name)) throw new \RuntimeException('Refusing to delete an odd file name.');
        $p = $this->dir() . '/' . $name; if (is_file($p) && !@unlink($p)) throw new \RuntimeException('Could not delete ' . $name);
    }
}
