<?php
namespace Kreck\Backup;

class Archive
{
    /** Archive all file roots. Returns [path, name-suffix] using tar.gz when tar exists, else zip. */
    public static function make(Host $h, string $base): array
    {
        $roots = array_values(array_filter($h->fileRoots(), function ($r) { return is_dir($r['path']); }));
        if (!$roots) throw new \RuntimeException('None of the folders to back up exist.');
        $tar = Util::which('tar');
        if ($tar) {
            $out = $base . '.tar.gz'; $cmd = [$tar, '-czf', $out];
            foreach ($roots as $r) { $lab = $r['label'] ?? basename($r['path']); foreach ((array) ($r['exclude'] ?? []) as $e) $cmd[] = '--exclude=' . $lab . '/' . trim($e, '/'); }
            foreach ($roots as $r) { $cmd[] = '-C'; $cmd[] = dirname($r['path']); $cmd[] = basename($r['path']); }
            $res = Util::run($cmd, [], null, 3600);
            if ($res['code'] === 0 || ($res['code'] === 1 && is_file($out))) return [$out, 'files.tar.gz'];   // 1 = files changed while reading
            @unlink($out);
        }
        if (!class_exists(\ZipArchive::class)) throw new \RuntimeException('Neither tar nor PHP zip is available to archive files.');
        $out = $base . '.zip'; $z = new \ZipArchive(); if ($z->open($out, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('Cannot create the zip file.');
        foreach ($roots as $r) {
            $rootBase = rtrim($r['path'], '/'); $lab = basename($rootBase); $ex = array_map(function ($e) { return trim($e, '/'); }, (array) ($r['exclude'] ?? []));
            $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($rootBase, \FilesystemIterator::SKIP_DOTS), function ($f) use ($rootBase, $ex) {
                $rel = substr($f->getPathname(), strlen($rootBase) + 1); foreach ($ex as $e) if ($rel === $e) return false; return !$f->isLink(); }));
            foreach ($it as $f) if ($f->isFile() && is_readable($f->getPathname())) $z->addFile($f->getPathname(), $lab . '/' . substr($f->getPathname(), strlen($rootBase) + 1));
        }
        $z->close(); return [$out, 'files.zip'];
    }
}
