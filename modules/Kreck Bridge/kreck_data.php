<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);

/*
Kreck Bridge — Data & Backups hub (administrators only).
Schedule off-site copies of the database + uploads, send them to a NAS / bucket / SFTP / FTP / WebDAV, or download directly.
All logic lives in the shared kreckbackup library; this file only wires it to SMS.
*/

require_once __DIR__ . '/src/BackupHost.php';

use Kreck\Backup\Controller;
use Kreck\Backup\Page;

if (isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_data.php') == false) {
    $page->addError(__('You do not have access to this action.'));
    return;
}

$page->breadcrumbs->add(__('Data & Backups'));

[$host, $store] = kreckBackupBoot($connection2, $session, $container, (string) ($version ?? ''));

$token = (string) $session->get('kreckBackupCsrf');
if (strlen($token) < 32) { $token = bin2hex(random_bytes(24)); $session->set('kreckBackupCsrf', $token); }

$base = $session->get('absoluteURL') . '/index.php?q=/modules/Kreck Bridge/kreck_data.php';
$mod = $session->get('absoluteURL') . '/modules/Kreck Bridge/';
$flash = null; $tab = (string) ($_GET['tab'] ?? 'overview');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['kbk_action'])) {
    $flash = Controller::handle($host, $store, $_POST, [
        'csrfOk' => function ($p) use ($token) { return isset($p['kbk_csrf']) && hash_equals($token, (string) $p['kbk_csrf']); },
        'cli' => __DIR__ . '/cli/kreck_backup.php',
    ]);
    if (!empty($flash['tab'])) $tab = $flash['tab'];
}

$webCron = $mod . 'cli/kreck_backup.php?remoteCLIKey=' . rawurlencode((string) $container->get(\Gibbon\Domain\System\SettingGateway::class)->getSettingByScope('System Admin', 'remoteCLIKey')) . '&due=1';

echo Page::render($host, $store, [
    'tab' => $tab, 'flash' => $flash, 'edit' => (int) ($_GET['edit'] ?? 0), 'new' => !empty($_GET['new']), 'newtype' => preg_replace('~[^a-z0-9]~', '', (string) ($_GET['newtype'] ?? '')),
    'csrf' => '<input type="hidden" name="kbk_csrf" value="' . htmlspecialchars($token, ENT_QUOTES) . '">',
    'url' => function (array $p) use ($base) { return $base . '&' . http_build_query($p); },
    'dl' => function (array $p) use ($mod) { return $mod . 'kreck_data_download.php?' . http_build_query($p); },
    'ajax' => $mod . 'kreck_data_ajax.php', 'pull' => $mod . 'kreck_data_pull.php',
    'cli' => __DIR__ . '/cli/kreck_backup.php', 'webcron' => $webCron,
    'note' => __('Scheduled backups are run by the server cron job above (or the web-cron address).'),
]);
