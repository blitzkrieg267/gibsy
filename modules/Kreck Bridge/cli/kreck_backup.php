<?php
/*
Kreck Bridge — Data & Backups cron entry (module-contained).

Runs every backup job that is due (and any queued "Run now" requests). Safe to run often — it does nothing when nothing is due.

Server shell (classic cron, every 5 minutes):
    0,5,10,15,20,25,30,35,40,45,50,55 * * * * php "/path/to/gibbon/modules/Kreck Bridge/cli/kreck_backup.php" --due
Options:  --due        run due jobs (default)       --run=ID   run one run-row queued by the page
          --job=ID     run a job now                --list     show jobs and next run times
Web-cron (shared hosting), using the System Admin remote CLI key:
    https://your-gibbon/modules/Kreck%20Bridge/cli/kreck_backup.php?remoteCLIKey=KEY&due=1
*/

require __DIR__ . '/../../../gibbon.php';
require_once __DIR__ . '/../src/BackupHost.php';

use Gibbon\Domain\System\SettingGateway;
use Kreck\Backup\Service;
use Kreck\Backup\Schedule;

$remoteCLIKey = $container->get(SettingGateway::class)->getSettingByScope('System Admin', 'remoteCLIKey');
$input = $_GET['remoteCLIKey'] ?? null;
if (!(isCommandLineInterface() || ($remoteCLIKey != '' && is_string($input) && hash_equals((string) $remoteCLIKey, $input)))) {
    http_response_code(403); print __('This script cannot be run from a browser, only via CLI.'); return;
}
ignore_user_abort(true); if (function_exists('set_time_limit')) @set_time_limit(0);
[$host, $store] = kreckBackupBoot($connection2, $session, $container, (string) $version);
$args = $argv ?? []; $opt = [];
foreach ($args as $a) if (preg_match('~^--([a-z]+)(?:=(.*))?$~', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
if (!isCommandLineInterface()) $opt = ['due' => true];
$out = [];
if (isset($opt['list'])) { foreach ($store->jobs() as $j) $out[] = $j['id'] . ' ' . $j['name'] . ' next=' . ($j['next_run'] ? gmdate('c', $j['next_run']) : '-') . ' last=' . ($j['last_status'] ?? '-'); }
elseif (isset($opt['run'])) { $r = $store->run((int) $opt['run']); if ($r && $r['job_id']) { $x = Service::execute($host, $store, (int) $r['job_id'], $r['trigger'], (int) $r['id']); $out[] = 'run ' . $r['id'] . ': ' . $x['status']; } else $out[] = 'unknown run'; }
elseif (isset($opt['job'])) { $x = Service::execute($host, $store, (int) $opt['job'], 'cli'); $out[] = 'job ' . $opt['job'] . ': ' . $x['status'] . ' ' . ($x['error'] ?? ''); }
else { foreach (Service::runDue($host, $store) as $x) $out[] = 'job ' . $x['job'] . ' (' . $x['trigger'] . '): ' . $x['status']; if (!$out) $out[] = 'nothing due'; }
echo implode("\n", $out) . "\n";
