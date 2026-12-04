<?php
// Run: php tests/run.php   (needs MariaDB with the kbk_test / kbk_restore databases and user kbk/kbkpass)
error_reporting(E_ALL); set_error_handler(function ($n, $s, $f, $l) { if (!(error_reporting() & $n)) return false; throw new ErrorException($s, 0, $n, $f, $l); });
require dirname(__DIR__) . '/autoload.php'; require __DIR__ . '/support.php';
use Kreck\Backup\{Schedule, Retention, Crypto, DbDump, Engine, Http, Util, Registry, Service, Controller, Page, Pull, Stats};
$T = new T();
foreach (glob(__DIR__ . '/t_*.php') as $f) { $T->group(basename($f, '.php')); require $f; }
exit($T->report());
