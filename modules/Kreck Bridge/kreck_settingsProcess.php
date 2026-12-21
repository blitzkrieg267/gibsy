<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);

/*
Kreck Bridge — Settings (process).

Saves the module's own settings via SMS's SettingGateway (no raw SQL), then
redirects back with the standard success/error banner.
*/

use Gibbon\Data\Validator;
use Gibbon\Domain\System\SettingGateway;

require_once __DIR__ . '/../../gibbon.php';

// Capture the credential fields from the RAW request BEFORE Gibbon's input
// sanitizer runs. A long random token / webhook secret can contain characters
// the sanitizer strips, which would otherwise silently blank the saved value
// (the skip-if-empty guard below then leaves the stored secret untouched, so the
// admin thinks they saved it but the row stays empty). We store these verbatim.
$rawCredentials = [
    'moodleToken'   => array_key_exists('moodleToken', $_POST) ? (string) $_POST['moodleToken'] : null,
    'webhookSecret' => array_key_exists('webhookSecret', $_POST) ? (string) $_POST['webhookSecret'] : null,
    'assistantChatSecret' => array_key_exists('assistantChatSecret', $_POST) ? (string) $_POST['assistantChatSecret'] : null,
];

$_POST = $container->get(Validator::class)->sanitize($_POST);

$URL = $session->get('absoluteURL') . '/index.php?q=/modules/Kreck Bridge/kreck_settings.php';

if (isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_settings.php') == false) {
    $URL .= '&return=error0';
    header("Location: {$URL}");
    exit;
}

$settingGateway = $container->get(SettingGateway::class);

$names = ['moodleEndpoint', 'moodleToken', 'webhookSecret', 'defaultPassword', 'forcePasswordChange', 'schoolDomain', 'payrollOfficer',
    'assistantChatEnabled', 'assistantChatButton', 'assistantChatProvider', 'assistantChatEndpoint', 'assistantChatModel', 'assistantChatUser',
    'assistantChatSecret', 'assistantChatLimit', 'assistantChatFormat', 'assistantChatGuidance', 'assistantStudentsSeeFees', 'assistantApiEnabled'];
$settingDefinitions = [
    'moodleEndpoint' => ['LMS Endpoint URL', 'Base URL of the Kreck LMS.'],
    'moodleToken' => ['LMS Web Service Token', 'Restricted token for local_kreck_sync_manifest and local_kreck_ping.'],
    'webhookSecret' => ['Shared Webhook Secret', 'Shared HMAC secret for LMS-to-SMS webhook authentication.'],
    'defaultPassword' => ['Default Password', 'Starter password for accounts created by the manifest.'],
    'forcePasswordChange' => ['Force Password Change', 'Require imported accounts to change their password.'],
    'schoolDomain' => ['School Email Domain', 'Domain used when creating placeholder email addresses.'],
    'payrollOfficer' => ['Payroll Officer', 'Optional SMS person ID for payroll reminders.'],
    'assistantChatEnabled' => ['AI Assistant Enabled', 'Y turns on the AI Assistant chat inside this site.'],
    'assistantChatButton' => ['AI Assistant Button on Every Page', 'Y shows the chat button on every page.'],
    'assistantChatProvider' => ['AI Assistant Provider', 'ollama or openai.'],
    'assistantChatEndpoint' => ['AI Assistant Endpoint', 'Base URL of the model server.'],
    'assistantChatModel' => ['AI Assistant Model', 'Model name.'],
    'assistantChatUser' => ['AI Assistant Basic-Auth User', 'Optional.'],
    'assistantChatSecret' => ['AI Assistant Password or Key', 'Kept secret; blank keeps the saved value.'],
    'assistantChatLimit' => ['AI Assistant Messages per Hour', 'Most questions one person may ask per hour.'],
    'assistantChatFormat' => ['AI Assistant Planner JSON Mode', 'auto or off.'],
    'assistantChatGuidance' => ['AI Assistant Extra Guidance', 'Optional short text added to every answer prompt.'],
    'assistantStudentsSeeFees' => ['Students May Ask About Fees', 'Y lets a student ask about their own invoices.'],
    'assistantApiEnabled' => ['AI Client API Enabled', 'Y lets an external AI client use kreck_api.php with a user-owned token.'],
];

$partialFail = false;
$saveError = '';
foreach (['moodleToken', 'webhookSecret'] as $credentialName) {
    if ($rawCredentials[$credentialName] === null) {
        $partialFail = true;
        $saveError = 'fields_not_submitted';
    }
}

$credentialNames = ['moodleToken', 'webhookSecret', 'assistantChatSecret'];
require_once __DIR__ . '/src/AssistantLlm.php';

foreach ($names as $name) {
    $isCredential = in_array($name, $credentialNames, true);
    if ($isCredential) {
        // Use the raw, un-sanitized value so the stored secret matches exactly.
        if ($rawCredentials[$name] === null) {
            continue;
        }
        $value = trim((string) $rawCredentials[$name]);
    } else {
        if (!isset($_POST[$name])) {
            continue;
        }
        $value = trim((string) $_POST[$name]);
    }
    if ($isCredential && $value === '') {
        continue;
    }
    // Normalise the endpoint: strip a trailing slash so stored links join cleanly.
    if ($name === 'moodleEndpoint') {
        $value = rtrim($value, '/');
    }
    // AI Assistant: keep only valid values; a bad address is refused loudly, never half-saved.
    if ($name === 'assistantChatEndpoint') {
        $value = rtrim($value, '/');
        if ($value !== '' && !KreckAssistantLlm::validEndpoint($value)) {
            $partialFail = true;
            $saveError = 'bad_endpoint';
            continue;
        }
    }
    if (in_array($name, ['assistantChatEnabled', 'assistantChatButton', 'assistantStudentsSeeFees', 'assistantApiEnabled'], true)) {
        $value = $value === 'Y' ? 'Y' : 'N';
    }
    if ($name === 'assistantChatProvider') {
        $value = $value === 'openai' ? 'openai' : 'ollama';
    }
    if ($name === 'assistantChatFormat') {
        $value = $value === 'off' ? 'off' : 'auto';
    }
    if ($name === 'assistantChatLimit') {
        $value = (string) max(0, min(1000, (int) $value));
    }
    if ($name === 'assistantChatGuidance' || $name === 'assistantChatModel' || $name === 'assistantChatUser') {
        $value = mb_substr($value, 0, $name === 'assistantChatGuidance' ? 600 : 100);
    }
    try {
        $existing = $settingGateway->getSettingByScope('Kreck Bridge', $name, true);
        if (is_array($existing) && isset($existing['name'])) {
            $updated = $settingGateway->updateSettingByScope('Kreck Bridge', $name, $value);
        } else {
            [$display, $description] = $settingDefinitions[$name];
            $insert = $connection2->prepare(
                'INSERT INTO gibbonSetting (scope, name, nameDisplay, description, value)
                 VALUES (:scope, :name, :nameDisplay, :description, :value)'
            );
            $updated = $insert->execute([
                'scope' => 'Kreck Bridge',
                'name' => $name,
                'nameDisplay' => $display,
                'description' => $description,
                'value' => $value,
            ]);
        }
        if ($updated === false) {
            $partialFail = true;
            $saveError = 'not_persisted';
        }
    } catch (PDOException $exception) {
        error_log('[KRECK-SETTINGS] Setting write failed; SQLSTATE=' . $exception->getCode());
        $partialFail = true;
        $saveError = 'not_persisted';
    }
}

foreach ($credentialNames as $credentialName) {
    if (($rawCredentials[$credentialName] ?? null) === null) {
        continue;
    }
    $submitted = trim((string) $rawCredentials[$credentialName]);
    if ($submitted === '') {
        continue;
    }
    try {
        $verify = $connection2->prepare(
            'SELECT value FROM gibbonSetting WHERE scope=:scope AND name=:name'
        );
        $verify->execute(['scope' => 'Kreck Bridge', 'name' => $credentialName]);
        $stored = $verify->fetchColumn();
        $matches = is_string($stored) && hash_equals($submitted, $stored);
    } catch (PDOException $exception) {
        error_log('[KRECK-SETTINGS] Credential read-back failed; SQLSTATE=' . $exception->getCode());
        $matches = false;
    }
    if (!$matches) {
        $partialFail = true;
        $saveError = 'not_persisted';
    }
}

// Turning the button on applies the one-line page patch that shows it (safe, reversible, marked); a failure never blocks the save.
if (!$partialFail && ($_POST['assistantChatEnabled'] ?? '') === 'Y' && ($_POST['assistantChatButton'] ?? '') === 'Y') {
    require_once __DIR__ . '/src/CorePatch.php';
    try { KreckCorePatch::apply('assistant-button'); } catch (\Throwable $e) { error_log('[KRECK-SETTINGS] assistant-button patch failed: ' . get_class($e)); }
}

$URL .= $partialFail
    ? '&return=' . ($saveError === 'bad_endpoint' ? 'error1' : 'error2') . '&kreckSettingsError=' . $saveError
    : '&return=success0&kreckSettingsSave=verified';
header("Location: {$URL}");
