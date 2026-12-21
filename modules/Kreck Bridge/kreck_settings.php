<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);

/*
Kreck Bridge — Settings.

An in-app form for the module's own settings (scope 'Kreck Bridge'), so the
LMS Endpoint URL and the export/payroll defaults can be edited in the UI
instead of the database. Reuses SMS's Form builder + SettingGateway; no core
edits, no raw SQL.
*/

use Gibbon\Forms\Form;
use Gibbon\Forms\DatabaseFormFactory;
use Gibbon\Domain\System\SettingGateway;

require_once __DIR__ . '/src/AssistantWidget.php';
require_once __DIR__ . '/src/CorePatch.php';

if (isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_settings.php') == false) {
    $page->addError(__('You do not have access to this action.'));
    return;
}

$page->breadcrumbs->add(__('Kreck Settings'));

$saveError = $_GET['kreckSettingsError'] ?? '';
if ($saveError === 'fields_not_submitted') {
    $page->addError(__('The save handler did not receive the LMS token and shared secret fields. Reload Kreck Settings after updating the module, then submit again.'));
} else if ($saveError === 'bad_endpoint') {
    $page->addError(__('The AI model address must start with http:// or https:// and must not contain a user name or password. The other settings were saved.'));
} else if ($saveError === 'not_persisted') {
    $page->addError(__('SMS received a credential but could not confirm it in gibbonSetting. Check database write access and confirm this is the database used by this SMS site. The credential was not displayed.'));
}

$settingGateway = $container->get(SettingGateway::class);

// Fetch a Kreck Bridge setting row, tolerating a missing row (older installs).
$get = function (string $name) use ($settingGateway) {
    $row = $settingGateway->getSettingByScope('Kreck Bridge', $name, true);
    $exists = is_array($row) && !empty($row['name']);
    if (!$exists) {
        $row = ['scope' => 'Kreck Bridge', 'name' => $name, 'nameDisplay' => $name, 'description' => '', 'value' => ''];
    }
    $row['_kreckRowExists'] = $exists;
    return $row;
};

$form = Form::create('kreckSettings', $session->get('absoluteURL') . '/modules/Kreck Bridge/kreck_settingsProcess.php');
$form->setFactory(DatabaseFormFactory::create($pdo));
$form->addHiddenValue('address', $session->get('address'));

// --- LMS (Kreck LMS) connection -----------------------------------------
$form->addRow()->addHeading('Kreck LMS Connection', __('Kreck LMS Connection'));

$s = $get('moodleEndpoint');
$row = $form->addRow();
    $row->addLabel($s['name'], __('LMS Endpoint URL'))
        ->description(__('Base URL of your Kreck LMS, e.g. https://lms.yourschool.edu — no trailing slash. Used for web-service sync and LMS links.'));
    $row->addURL($s['name'])->setValue($s['value'])->maxLength(255);

$s = $get('moodleToken');
$tokenStatus = trim((string) ($s['value'] ?? '')) === ''
    ? __('Not configured. Enter the token and save.')
    : __('Configured. Saved value is hidden; leave blank to keep it.');
$row = $form->addRow();
    $row->addLabel($s['name'], __('LMS Web Service Token'))
        ->description(__('Restricted LMS token with access to local_kreck_sync_manifest and local_kreck_ping.') . ' ' . $tokenStatus);
    $row->addTextField($s['name'])->setValue('')->maxLength(255);

$s = $get('webhookSecret');
$secretStatus = trim((string) ($s['value'] ?? '')) === ''
    ? __('Not configured. Enter the shared secret and save.')
    : __('Configured. Saved value is hidden; leave blank to keep it.');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Shared Webhook Secret'))
        ->description(__('Long random secret shared with LMS for HMAC-signed change notifications and LMS-to-SMS connection checks.') . ' ' . $secretStatus);
    $row->addTextField($s['name'])->setValue('')->maxLength(255);


// --- AI Assistant (chat inside this site) ------------------------------------
$form->addRow()->addHeading('AI Assistant', __('AI Assistant'));
$row = $form->addRow();
    $row->addContent('<p style="margin:0;color:#475569">' . __('A chat for students, parents and administrators that answers from this site\'s own data (timetable, lessons, homework, marks, attendance, calendar) using a language model you run or rent. Each person only ever gets what they are already allowed to see. Nothing is sent anywhere until you turn it on and enter a model address.') . '</p>');

$s = $get('assistantChatEnabled');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Enable AI Assistant'))->description(__('One switch for this site: the menu page and the button on every page.'));
    $row->addYesNo($s['name'])->selected($s['value'] ?: 'N');

$s = $get('assistantChatButton');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Button on every page'))->description(__('Show the "Ask KRECK" button at the bottom of every page for people who may use the assistant. Needs the page patch (see KRECK Home → Home page integration; it is applied automatically when you save with this on).'));
    $row->addYesNo($s['name'])->selected($s['value'] ?: 'Y');

$s = $get('assistantChatProvider');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Model provider'))->description(__('Ollama, or any OpenAI-compatible service (OpenCode, OpenAI, vLLM, LM Studio…).'));
    $row->addSelect($s['name'])->fromArray(['ollama' => 'Ollama', 'openai' => __('OpenAI-compatible')])->selected($s['value'] ?: 'ollama');

$s = $get('assistantChatEndpoint');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Model address'))->description(__('Ollama: https://your-host:11434 — OpenAI-compatible: the base URL, usually ending in /v1. Use https when the server is not on this machine.'));
    $row->addTextField($s['name'])->setValue($s['value'])->maxLength(255);

$s = $get('assistantChatModel');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Model name'))->description(__('For example llama3.1:8b or qwen2.5:7b-instruct. Use an instruct/chat model, not a coder model.'));
    $row->addTextField($s['name'])->setValue($s['value'])->maxLength(100);

$s = $get('assistantChatUser');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Basic-auth user (optional)'))->description(__('Only for an Ollama server behind a login.'));
    $row->addTextField($s['name'])->setValue($s['value'])->maxLength(100)->setAttribute('autocomplete', 'off');

$s = $get('assistantChatSecret');
$secretStatus = trim((string) ($s['value'] ?? '')) === '' ? __('Not set.') : __('Saved and hidden; leave blank to keep it.');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Password or API key'))->description(__('The basic-auth password, or the API key for an OpenAI-compatible service.') . ' ' . $secretStatus);
    $row->addTextField($s['name'])->setType('password')->setValue('')->maxLength(255)->setAttribute('autocomplete', 'new-password');

$s = $get('assistantChatLimit');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Questions per person per hour'))->description(__('0 means no limit. Each question uses one or two model calls.'));
    $row->addNumber($s['name'])->setValue($s['value'] === '' ? '30' : $s['value'])->minimum(0)->maximum(1000)->maxLength(4);

$s = $get('assistantChatFormat');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Strict JSON for the planning step'))->description(__('Auto asks Ollama for strict JSON so small models plan reliably (older servers fall back by themselves). Off sends nothing extra.'));
    $row->addSelect($s['name'])->fromArray(['auto' => __('Auto'), 'off' => __('Off')])->selected($s['value'] ?: 'auto');

$s = $get('assistantChatGuidance');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Extra guidance (optional)'))->description(__('A sentence or two added to every answer, for example the school name or tone. Maximum 600 characters.'));
    $row->addTextField($s['name'])->setValue($s['value'])->maxLength(600);

$s = $get('assistantStudentsSeeFees');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Students may ask about their fees'))->description(__('Parents always can for their linked children.'));
    $row->addYesNo($s['name'])->selected($s['value'] ?: 'N');

$s = $get('assistantApiEnabled');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Allow an outside AI client (token API)'))->description(__('Separate from the chat above: lets a person\'s own AI tool call kreck_api.php with a personal token. Off by default.'));
    $row->addYesNo($s['name'])->selected($s['value'] ?: 'N');

$kaiToken = kreck_assistant_token($session);
$kaiAjax = $session->get('absoluteURL') . '/modules/Kreck%20Bridge/kreck_assistant_ajax.php';
$row = $form->addRow();
    $row->addContent('<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><button type="button" id="kai-test" style="background:#52701f;color:#fff;border:0;border-radius:8px;padding:8px 16px;font-weight:700;cursor:pointer">' . __('Test connection') . '</button>'
        . '<span id="kai-test-out" role="status" style="font-size:13px"></span></div>'
        . '<script>(function(){var b=document.getElementById("kai-test"),o=document.getElementById("kai-test-out");if(!b)return;'
        . 'function v(n){var e=document.getElementsByName(n)[0];return e?e.value:"";}'
        . 'b.addEventListener("click",function(){o.style.color="#475569";o.textContent="Testing… this can take up to a minute.";b.disabled=true;'
        . 'fetch(' . json_encode($kaiAjax) . ',{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-Kreck-Token":' . json_encode($kaiToken) . '},'
        . 'body:JSON.stringify({op:"test",provider:v("assistantChatProvider"),endpoint:v("assistantChatEndpoint"),model:v("assistantChatModel"),user:v("assistantChatUser"),secret:v("assistantChatSecret")})})'
        . '.then(function(r){return r.json()}).then(function(d){if(d.success){o.style.color="#42571d";o.textContent="Connected: "+d.provider+" / "+d.model+" answered in "+d.ms+" ms.";}else{o.style.color="#9a3412";o.textContent=d.hint||d.message||"Not connected.";}})'
        . '.catch(function(){o.style.color="#9a3412";o.textContent="The test could not be run. Reload the page and try again.";}).then(function(){b.disabled=false;});});})();</script>');

// --- Export defaults (written into the LMS manifest) ---------------------
$form->addRow()->addHeading('Export Defaults', __('Export Defaults'));

$s = $get('defaultPassword');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Default Password'))
        ->description(__('Starter password written into the manifest for every created LMS account, so logins work on first import.'));
    $row->addTextField($s['name'])->setValue($s['value'])->maxLength(50);

$s = $get('forcePasswordChange');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Force Password Change'))
        ->description(__('If Yes, imported LMS users must change their password at first login.'));
    $row->addYesNo($s['name'])->selected($s['value'] ?: 'Y');

$s = $get('schoolDomain');
$row = $form->addRow();
    $row->addLabel($s['name'], __('School Email Domain'))
        ->description(__('Used to build placeholder emails (e.g. <studentID>@students.<domain>) when a person has no email, so the manifest still imports.'));
    $row->addTextField($s['name'])->setValue($s['value'])->maxLength(255);

// --- Payroll ----------------------------------------------------------------
$form->addRow()->addHeading('Payroll', __('Payroll'));

$s = $get('payrollOfficer');
$row = $form->addRow();
    $row->addLabel($s['name'], __('Payroll Officer'))
        ->description(__('Optional. The staff member nudged by the salary reminder about due and overdue payments. Open the list to browse, or type to search.'));
    $row->addSelectStaff($s['name'])->selected($s['value'])->placeholder(__('Choose a staff member…'));

$row = $form->addRow();
    $row->addFooter();
    $row->addSubmit();

echo $form->getOutput();

    $dbInfo = $connection2->query('SELECT DATABASE() AS databaseName, @@hostname AS databaseHost')->fetch(PDO::FETCH_ASSOC);
    $moduleVersionQuery = $connection2->prepare('SELECT version FROM gibbonModule WHERE name=:name');
    $moduleVersionQuery->execute(['name' => 'Kreck Bridge']);
    $moduleVersion = $moduleVersionQuery->fetchColumn();
    $tokenDiagnostic = $get('moodleToken');
    $secretDiagnostic = $get('webhookSecret');
    $settingState = static function (array $setting): string {
        if (empty($setting['_kreckRowExists'])) {
            return __('Missing row');
        }
        $value = trim((string) ($setting['value'] ?? ''));
        return $value === '' ? __('Row is empty') : sprintf(__('Set (%s characters)'), strlen($value));
    };
    $saveVerified = ($_GET['kreckSettingsSave'] ?? '') === 'verified';
    $escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

    echo '<section class="small emphasis" style="margin-top:16px;padding:12px" aria-labelledby="kreck-settings-debug">';
    echo '<h3 id="kreck-settings-debug">' . $escape(__('Connection and save diagnostics')) . '</h3>';
    echo '<dl>';
    echo '<dt>' . $escape(__('Active SMS database')) . '</dt><dd>' . $escape($dbInfo['databaseName'] ?? 'unknown') . '</dd>';
    echo '<dt>' . $escape(__('Database server')) . '</dt><dd>' . $escape($dbInfo['databaseHost'] ?? 'unknown') . '</dd>';
    echo '<dt>' . $escape(__('SMS site URL')) . '</dt><dd>' . $escape($session->get('absoluteURL')) . '</dd>';
    echo '<dt>' . $escape(__('Kreck Bridge module version')) . '</dt><dd>' . $escape($moduleVersion ?: 'not installed') . '</dd>';
    echo '<dt>' . $escape(__('LMS token setting row')) . '</dt><dd>' . $escape($settingState($tokenDiagnostic)) . '</dd>';
    echo '<dt>' . $escape(__('Shared webhook secret setting row')) . '</dt><dd>' . $escape($settingState($secretDiagnostic)) . '</dd>';
    echo '<dt>' . $escape(__('Webhook receiver URL on this installation')) . '</dt><dd>'
        . $escape(rtrim((string) $session->get('absoluteURL'), '/') . '/modules/Kreck%20Bridge/kreck_webhook.php') . '</dd>';
    if ($saveVerified) {
        echo '<dt>' . $escape(__('Last credential save')) . '</dt><dd>' . $escape(__('Save completed; current row state is shown above. Values are not displayed.')) . '</dd>';
    }
    echo '</dl></section>';
