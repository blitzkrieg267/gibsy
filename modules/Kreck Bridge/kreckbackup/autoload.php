<?php
// PSR-4 autoloader for the shared KRECK Backup library (namespace Kreck\Backup -> ./src). Identical copy in the SMS module and the LMS plugin.
spl_autoload_register(function ($c) {
    $p = 'Kreck\\Backup\\';
    if (strncmp($c, $p, strlen($p)) !== 0) return;
    $f = __DIR__ . '/src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php';
    if (is_file($f)) require $f;
});
