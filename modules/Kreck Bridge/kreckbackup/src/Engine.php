<?php
namespace Kreck\Backup;

class Engine
{
    /**
     * @param array $job   id,name,scope(db|db_files|files),encrypt(bool),pubkey,retention,keep_local
     * @param array $dests [['id','name','type','config','no_delete']]
     * @return array{ok:bool,ok_any:bool,error:string,stem:string,bytes:int,parts:array,destinations:array}
     */
    public static function run(Host $h, array $job, array $dests, ?RunSink $sink = null): array
    {
        $sink = $sink ?: new NullSink(); $res = ['ok' => false, 'ok_any' => false, 'error' => '', 'stem' => '', 'bytes' => 0, 'parts' => [], 'destinations' => []];
        $dir = null;
        try {
            $root = Util::ensureStaging($h); $scope = $job['scope'] ?? 'db';
            if (!in_array($scope, ['db', 'db_files', 'files'], true)) throw new \RuntimeException('Nothing selected to back up.');
            if (!empty($job['encrypt'])) { [$ok, $msg] = Crypto::checkPublicKey((string) ($job['pubkey'] ?? '')); if (!$ok) throw new \RuntimeException('Encryption is on but no valid recovery (public) key is set: ' . $msg); }
            $stem = 'kreck-' . $h->id() . '-' . Util::safeName($h->siteName()) . '-' . gmdate('Ymd-His') . '-j' . (int) ($job['id'] ?? 0); $res['stem'] = $stem;
            $dir = $root . '/' . $stem; if (!@mkdir($dir, 0700) && !is_dir($dir)) throw new \RuntimeException('Cannot create the snapshot folder.');
            $free = Util::freeSpace($root); $est = (int) ((Stats::db($h)['bytes'] ?? 0) + array_sum(array_column(Stats::files($h, 1.0), 'bytes'))) ;
            if ($free !== null && $est > 0 && $free < $est * 1.2) throw new \RuntimeException('Not enough free disk space for the snapshot (' . Util::human($free) . ' free, about ' . Util::human($est * 1.2) . ' needed). Free some space or move the staging folder.');
            $manifest = ['format' => 1, 'library' => Util::version(), 'created' => gmdate('c'), 'host' => $h->id(), 'site' => $h->siteName(), 'job' => ['id' => $job['id'] ?? 0, 'name' => $job['name'] ?? ''], 'scope' => $scope, 'versions' => $h->versions(), 'encrypted' => !empty($job['encrypt']), 'key_fingerprint' => !empty($job['encrypt']) ? Crypto::fingerprint($job['pubkey']) : null, 'parts' => []];
            $parts = [];
            if ($scope !== 'files') { $sink->progress(8, 'Dumping the database'); $p = $dir . '/' . $stem . '-db.sql.gz'; $h->log('info', 'Dumping with ' . DbDump::available($h->dbInfo())['method']); DbDump::dump($h, $p); $parts[] = [$p, 'db.sql.gz']; }
            if ($scope !== 'db') { $sink->progress(30, 'Archiving files'); [$p, $suffix] = Archive::make($h, $dir . '/' . $stem . '-files'); $np = $dir . '/' . $stem . '-' . $suffix; if ($p !== $np) rename($p, $np); $parts[] = [$np, $suffix]; }
            $final = [];
            foreach ($parts as [$p, $kind]) {
                $name = basename($p); $info = ['name' => $name, 'kind' => $kind, 'plain_bytes' => filesize($p), 'plain_sha256' => Util::sha256File($p)];
                if (!empty($job['encrypt'])) { $sink->progress(62, 'Encrypting ' . $name); $enc = $p . '.kbk'; Crypto::encryptFile($p, $enc, $job['pubkey']); @unlink($p); $p = $enc; $name .= '.kbk'; $info['name'] = $name; $info['encrypted'] = true; }
                $info['bytes'] = filesize($p); $info['sha256'] = Util::sha256File($p); $manifest['parts'][] = $info; $final[] = $p; $sink->part($info);
            }
            $mp = $dir . '/' . $stem . '-manifest.json'; file_put_contents($mp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); $final[] = $mp;
            $res['parts'] = array_map('basename', $final); $res['bytes'] = array_sum(array_map('filesize', $final));
            $n = max(1, count($dests)); $i = 0; $anyOk = false; $allOk = true;
            foreach ($dests as $d) {
                $sink->progress(70 + (int) (25 * $i++ / $n), 'Sending to ' . $d['name']); $t0 = microtime(true);
                $r = self::deliver($h, $d, $final, $stem, $job); $r['seconds'] = (int) round(microtime(true) - $t0); $res['destinations'][] = $r; $sink->destination($r);
                $anyOk = $anyOk || $r['ok']; $allOk = $allOk && $r['ok'];
            }
            $res['ok'] = $allOk; $res['ok_any'] = $anyOk || !$dests;
            self::pruneStaged($h, $stem, (int) ($job['keep_local'] ?? 0), $dests ? $anyOk : true);
        } catch (\Throwable $e) {
            $res['error'] = Util::redact($e->getMessage()); $h->log('error', $e->getMessage());
            if ($dir && is_dir($dir) && !is_file($dir . '/' . $res['stem'] . '-manifest.json')) Util::rrmdir($dir);
        }
        return $res;
    }

    private static function deliver(Host $h, array $d, array $files, string $stem, array $job): array
    {
        $r = ['dest_id' => $d['id'], 'name' => $d['name'], 'type' => $d['type'], 'ok' => false, 'message' => '', 'ref' => '', 'bytes' => 0, 'deleted' => 0];
        try {
            $dest = Registry::make($d['type'], $d['config'], $h); $ref = '';
            foreach ($files as $f) {
                $err = null;
                for ($try = 1; $try <= 3; $try++) { try { $x = $dest->put($f, basename($f)); $ref = $ref ?: $x; $err = null; break; } catch (\Throwable $e) { $err = $e; if ($try < 3) sleep($try * 2); } }
                if ($err) throw $err; $r['bytes'] += filesize($f);
            }
            $r['ok'] = true; $r['ref'] = $ref; $r['message'] = 'Uploaded ' . count($files) . ' file(s).';
            if (empty($d['no_delete']) && array_filter((array) ($job['retention'] ?? []))) {
                try {
                    $groups = Retention::group(array_column($dest->ls(), 'name')); $snaps = [];
                    foreach ($groups as $sx => $g) $snaps[] = ['stem' => $sx, 'time' => $g['time']];
                    foreach (Retention::decide($snaps, $job['retention']) as $old) { if ($old === $stem) continue; foreach ($groups[$old]['files'] as $fn) $dest->rm($fn); $r['deleted']++; }
                } catch (\Throwable $e) { $r['message'] .= ' Retention cleanup skipped: ' . Util::redact($e->getMessage()); }
            }
        } catch (\Throwable $e) { $r['message'] = Util::redact($e->getMessage()); $h->log('warning', 'Destination "' . $d['name'] . '" failed: ' . $r['message']); }
        return $r;
    }

    /** Snapshots kept in the staging folder, newest first. */
    public static function staged(Host $h): array
    {
        $root = rtrim($h->stagingDir(), '/'); $o = [];
        foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $d) {
            if (!preg_match('~^(kreck-[a-z0-9\-]+-(\d{8})-(\d{6})-j\d+)$~', $d, $m) || !is_dir($root . '/' . $d)) continue;
            $files = []; $bytes = 0; foreach (scandir($root . '/' . $d) ?: [] as $f) if ($f[0] !== '.' && is_file($root . '/' . $d . '/' . $f)) { $sz = filesize($root . '/' . $d . '/' . $f); $files[] = ['name' => $f, 'size' => $sz]; $bytes += $sz; }
            if (!$files) continue; $t = \DateTime::createFromFormat('YmdHis', $m[2] . $m[3], new \DateTimeZone('UTC'));
            $o[] = ['stem' => $d, 'time' => $t ? $t->getTimestamp() : 0, 'bytes' => $bytes, 'files' => $files];
        }
        usort($o, function ($a, $b) { return $b['time'] <=> $a['time']; }); return $o;
    }

    private static function pruneStaged(Host $h, string $current, int $keep, bool $sentOk): void
    {
        $st = self::staged($h); $root = rtrim($h->stagingDir(), '/');
        if ($keep <= 0) { if ($sentOk) Util::rrmdir($root . '/' . $current); return; }
        foreach (array_slice($st, $keep) as $s) Util::rrmdir($root . '/' . $s['stem']);
    }
}
