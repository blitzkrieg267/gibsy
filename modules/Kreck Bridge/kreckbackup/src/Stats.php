<?php
namespace Kreck\Backup;

class Stats
{
    /** @return array{bytes:?int,tables:array} */
    public static function db(Host $h): array
    {
        $i = $h->dbInfo(); if ($i['type'] !== 'mysql') return ['bytes' => null, 'tables' => []];
        try {
            $p = $h->dbPdo(); $s = $p->prepare('SELECT TABLE_NAME n, DATA_LENGTH + INDEX_LENGTH b, TABLE_ROWS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = "BASE TABLE" ORDER BY b DESC'); $s->execute([$i['name']]); $rows = $s->fetchAll(\PDO::FETCH_ASSOC);
            $tot = 0; foreach ($rows as $r) $tot += (int) $r['b'];
            return ['bytes' => $tot, 'tables' => array_map(function ($r) { return ['name' => $r['n'], 'bytes' => (int) $r['b'], 'rows' => (int) $r['r']]; }, array_slice($rows, 0, 8))];
        } catch (\Throwable $e) { return ['bytes' => null, 'tables' => []]; }
    }

    public static function files(Host $h, float $budget = 2.0): array
    {
        $out = []; $t0 = microtime(true);
        foreach ($h->fileRoots() as $r) {
            $bytes = 0; $n = 0; $partial = false; $ex = array_map(function ($e) { return trim($e, '/'); }, (array) ($r['exclude'] ?? []));
            if (!is_dir($r['path'])) { $out[] = ['label' => $r['label'] ?? basename($r['path']), 'bytes' => 0, 'files' => 0, 'partial' => false, 'missing' => true]; continue; }
            $base = rtrim($r['path'], '/');
            $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), function ($f) use ($base, $ex) {
                $rel = substr($f->getPathname(), strlen($base) + 1); foreach ($ex as $e) if ($rel === $e) return false; return !$f->isLink(); }));
            foreach ($it as $f) { if ($f->isFile()) { $bytes += $f->getSize(); $n++; } if (($n & 255) === 0 && microtime(true) - $t0 > $budget) { $partial = true; break; } }
            $out[] = ['label' => $r['label'] ?? basename($r['path']), 'bytes' => $bytes, 'files' => $n, 'partial' => $partial, 'exclude' => $ex];
        }
        return $out;
    }
}
