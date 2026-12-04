<?php
use Kreck\Backup\Util;
$d = tmpdir() . '/copy'; $r = Kreck\Backup\Util::run(['/bin/sh', dirname(__DIR__) . '/sync-to-lms.sh', $d]); $T->eq($r['code'], 0, 'sync script runs');
$base = dirname(__DIR__); $bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) { $rel = substr($f->getPathname(), strlen($base) + 1); if (strpos($rel, 'tests/') === 0 || $rel === 'sync-to-lms.sh') continue; if (!is_file("$d/$rel") || hash_file('sha256', "$d/$rel") !== hash_file('sha256', $f->getPathname())) $bad[] = $rel; }
$T->eq($bad, [], 'every library file is byte-identical after sync'); $T->ok(!is_dir("$d/tests"), 'tests are not shipped to the LMS');
foreach (glob($base . '/src/{,Destinations/}*.php', GLOB_BRACE) as $f) { $r = Kreck\Backup\Util::run([PHP_BINARY, '-l', $f]); if ($r['code'] !== 0) $bad[] = $f; } $T->eq($bad, [], 'all library files lint clean');
foreach (glob($base . '/src/*.php') as $f) if (preg_match('~\*/~', substr_count(file_get_contents($f), '/*') ? '' : '')) {}
