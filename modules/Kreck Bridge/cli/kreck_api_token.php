<?php
/*
Kreck Bridge — manage the AI client API (command line only).

  php "modules/Kreck Bridge/cli/kreck_api_token.php" status
  php "modules/Kreck Bridge/cli/kreck_api_token.php" enable | disable
  php "modules/Kreck Bridge/cli/kreck_api_token.php" create <username> [days=90] [label]
  php "modules/Kreck Bridge/cli/kreck_api_token.php" revoke <username>
  php "modules/Kreck Bridge/cli/kreck_api_token.php" list

A token is shown once when created; only its hash is stored. Treat it like a password.
*/

require __DIR__ . '/../../../gibbon.php';
require_once __DIR__ . '/../src/AssistantApi.php';

if (!isCommandLineInterface()) {
    print __('This script cannot be run from a browser, only via CLI.');
    return;
}

$api = new KreckAssistantApi($connection2);
$cmd = $argv[1] ?? 'status';

$person = function (string $username) use ($connection2) {
    $s = $connection2->prepare("SELECT gibbonPersonID FROM gibbonPerson WHERE username=:u");
    $s->execute(['u' => $username]);
    $id = $s->fetchColumn();
    if (!$id) {
        fwrite(STDERR, "No such username: $username\n");
        exit(1);
    }
    return (int) $id;
};

switch ($cmd) {
    case 'enable':
    case 'disable':
        $connection2->prepare("UPDATE gibbonSetting SET value=:v WHERE scope='Kreck Bridge' AND name='assistantApiEnabled'")
            ->execute(['v' => $cmd === 'enable' ? 'Y' : 'N']);
        echo "AI client API " . ($cmd === 'enable' ? 'enabled' : 'disabled') . ".\n";
        break;
    case 'create':
        $username = $argv[2] ?? '';
        if ($username === '') {
            fwrite(STDERR, "Usage: create <username> [days] [label]\n");
            exit(1);
        }
        $id = $person($username);
        $who = $api->resolve($id);
        echo "Role resolved for $username: {$who['role']}\n";
        if (in_array($who['role'], [KreckAssistantApi::ROLE_NONE, KreckAssistantApi::ROLE_UNSERVED], true)) {
            fwrite(STDERR, "This user would not be served (role {$who['role']}); no token created.\n");
            exit(1);
        }
        echo "Token (shown once): " . $api->createToken($id, $argv[4] ?? 'cli', (int) ($argv[3] ?? 90)) . "\n";
        break;
    case 'revoke':
        $n = $api->revokeTokens($person($argv[2] ?? ''));
        echo "Revoked $n token(s).\n";
        break;
    case 'list':
        $rows = $connection2->query(
            "SELECT p.username, t.label, t.created, t.expires, t.lastUsed, t.revoked
             FROM kreckApiToken t JOIN gibbonPerson p ON p.gibbonPersonID=t.gibbonPersonID ORDER BY t.created DESC LIMIT 50"
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            echo implode("\t", [$r['username'], $r['label'], $r['created'], $r['expires'], $r['lastUsed'] ?: '-', $r['revoked']]) . "\n";
        }
        if (!$rows) {
            echo "No tokens.\n";
        }
        break;
    default:
        echo "API enabled: " . ($api->enabled() ? 'yes' : 'no') . "\n";
}
