<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);
/* Kreck Bridge — Data & Backups: direct download of a kept snapshot file, a whole snapshot (.zip) or the Restore Kit. Administrators only. */
require_once __DIR__ . '/../../gibbon.php';
require_once __DIR__ . '/src/BackupHost.php';

use Kreck\Backup\Controller;
use Kreck\Backup\Pull;
use Kreck\Backup\Util;

if (!$session->exists('gibbonPersonID') || isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_data.php') == false) { http_response_code(403); echo 'Not allowed.'; exit; }
[$host, $store] = kreckBackupBoot($connection2, $session, $container, (string) $version);
$kind = (string) ($_GET['kind'] ?? '');
if ($kind === 'kit') { $f = Controller::kitZip($host, $store); Pull::send($f, 'kreck-restore-kit.zip'); @unlink($f); exit; }
$stem = (string) ($_GET['stem'] ?? '');
if ($kind === 'file') { $r = Controller::stagedFile($host, $stem, (string) ($_GET['file'] ?? '')); if (!$r) { http_response_code(404); echo 'Not found.'; exit; } Pull::send($r[0], $r[1]); exit; }
if ($kind === 'zip') { if (!Controller::stagedFile($host, $stem, $stem . '-manifest.json')) { http_response_code(404); echo 'Not found.'; exit; } $z = Pull::zipSnapshot(rtrim($host->stagingDir(), '/') . '/' . $stem, $stem, Util::ensureStaging($host)); Pull::send($z, $stem . '.zip'); @unlink($z); exit; }
http_response_code(400); echo 'Bad request.';
