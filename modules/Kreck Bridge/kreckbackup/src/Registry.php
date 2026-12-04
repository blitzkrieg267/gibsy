<?php
namespace Kreck\Backup;

class Registry
{
    const TYPES = ['local' => Destinations\Local::class, 's3' => Destinations\S3::class, 'webdav' => Destinations\Webdav::class, 'sftp' => Destinations\Sftp::class, 'ftp' => Destinations\Ftp::class];

    public static function cls(string $type): string { if (!isset(self::TYPES[$type])) throw new \InvalidArgumentException('Unknown destination type: ' . $type); return self::TYPES[$type]; }
    public static function make(string $type, array $cfg, Host $h): Destination { $c = self::cls($type); return new $c($cfg, $h); }

    public static function catalogue(Host $h): array
    {
        $o = [];
        foreach (self::TYPES as $t => $c) { $m = $c::meta(); [$av, $note] = $c::available(); $o[$t] = $m + ['available' => $av, 'note' => $note]; }
        return $o;
    }

    public static function secretFields(string $type): array
    {
        if (!isset(self::TYPES[$type])) return [];
        $o = []; foreach ((self::TYPES[$type])::meta()['fields'] as $f) if (!empty($f['secret'])) $o[] = $f['name']; return $o;
    }

    /** @return array<string,string> field => message */
    public static function validate(string $type, array $cfg): array
    {
        $c = self::cls($type); $err = [];
        foreach ($c::meta()['fields'] as $f) if (!empty($f['required']) && (!isset($cfg[$f['name']]) || trim((string) $cfg[$f['name']]) === '')) $err[$f['name']] = $f['label'] . ' is required.';
        return $err + $c::validate($cfg);
    }
}
