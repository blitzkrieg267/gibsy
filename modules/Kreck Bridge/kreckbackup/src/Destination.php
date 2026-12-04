<?php
namespace Kreck\Backup;

/** A place a snapshot part can be sent. Drivers implement meta/available/test/put/ls/rm. */
abstract class Destination
{
    protected $c; protected $h;
    public function __construct(array $config, Host $host) { $this->c = $config; $this->h = $host; }

    /** ['label','group','desc','fields'=>[['name','label','type'=>text|password|number|select|bool|textarea,'required','secret','help','default','options']]] */
    abstract public static function meta(): array;
    /** @return array{0:bool,1:string} */
    public static function available(): array { return [true, '']; }
    /** Extra validation: returns [field => message]. */
    public static function validate(array $cfg): array { return []; }
    /** @return array{0:bool,1:string} */
    abstract public function test(): array;
    /** Upload a local file under $name. Returns a reference string. Throws on failure. */
    abstract public function put(string $local, string $name, ?callable $progress = null): string;
    /** @return array<int,array{name:string,size:int,time:int}> */
    abstract public function ls(): array;
    abstract public function rm(string $name): void;

    protected function cfg(string $k, $d = '') { return isset($this->c[$k]) && $this->c[$k] !== '' ? $this->c[$k] : $d; }

    /** Write a tiny probe, find it (when listing works), delete it. */
    protected function roundTrip(string $okMsg): array
    {
        $dir = Util::ensureStaging($this->h); $f = Util::tmpFile($dir, 'probe'); $name = 'kreck-probe-' . bin2hex(random_bytes(4)) . '.txt'; file_put_contents($f, 'KRECK connection test ' . gmdate('c'));
        try {
            $this->put($f, $name); $found = null;
            try { foreach ($this->ls() as $x) if ($x['name'] === $name) $found = $x; } catch (\Throwable $e) { $found = null; }
            try { $this->rm($name); } catch (\Throwable $e) { return [true, $okMsg . ' Wrote a test file but could not delete it (' . Util::redact($e->getMessage()) . ') — the account may lack delete permission, so retention cannot clean up.']; }
            return [true, $okMsg . ($found ? ' Wrote, listed and removed a test file.' : ' Wrote a test file (listing not confirmed) and removed it.')];
        } catch (\Throwable $e) { return [false, Util::redact($e->getMessage())]; }
        finally { @unlink($f); }
    }
}
