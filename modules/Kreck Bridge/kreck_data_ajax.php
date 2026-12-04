<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);
/* Kreck Bridge — Data & Backups: live progress of a run (JSON). Administrators only. */
require_once __DIR__ . '/../../gibbon.php';
require_once __DIR__ . '/src/BackupHost.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
if (!$session->exists('gibbonPersonID') || isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_data.php') == false) { http_response_code(403); echo '{"error":"not allowed"}'; exit; }
[$host, $store] = kreckBackupBoot($connection2, $session, $container, (string) $version);
echo json_encode(\Kreck\Backup\Controller::poll($store, (int) ($_GET['poll'] ?? 0)));
