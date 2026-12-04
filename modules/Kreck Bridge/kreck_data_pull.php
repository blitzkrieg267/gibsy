<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);
/*
Kreck Bridge — Data & Backups: pull endpoint for a NAS / backup tool. No login: authenticated by a revocable bearer token
(created on the Destinations tab, stored only as a hash) and an optional IP allow-list.
  GET ?get=list           -> JSON list of snapshots held on this server
  GET ?get=<file name>    -> a file from the latest snapshot (supports Range / resume; X-Checksum-SHA256 header)
*/
require_once __DIR__ . '/../../gibbon.php';
require_once __DIR__ . '/src/BackupHost.php';
use Kreck\Backup\Controller;
use Kreck\Backup\Pull;
[$host, $store] = kreckBackupBoot($connection2, $session, $container, (string) $version);
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
$token = preg_match('~^Bearer\s+(\S+)$~i', $auth, $m) ? $m[1] : '';
$r = Controller::pull($host, $store, $token, (string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) ($_GET['get'] ?? 'list'));
header('Cache-Control: no-store');
if (isset($r['file'])) { Pull::send($r['file'][0], $r['file'][1], ($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD'); exit; }
http_response_code($r['status']); header('Content-Type: application/json'); echo json_encode($r['json']);
