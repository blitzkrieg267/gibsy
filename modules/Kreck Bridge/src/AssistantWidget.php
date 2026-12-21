<?php
/*
Kreck Bridge — front-end glue for the in-site AI Assistant.

 kreck_assistant_widget()  the floating button, as a footer snippet (used by the managed index.php patch)
 kreck_assistant_page()    the same chat, embedded in the menu page
 kreck_assistant_token()   per-session token the AJAX endpoint requires on every call (CSRF defence)

The CSS and JS are inlined (the module folder name contains a space, so static URLs are fragile), once per request.
Nothing here can throw into a page: callers wrap it in try/catch and it returns '' whenever the assistant is not for this person.
*/

require_once __DIR__ . '/AssistantChat.php';

function kreck_assistant_token($session): string
{
    $t = (string) $session->get('kreckAssistantToken');
    if (strlen($t) < 32) {
        $t = bin2hex(random_bytes(24));
        $session->set('kreckAssistantToken', $t);
    }
    return $t;
}

function kreck_assistant_assets(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    $base = dirname(__DIR__);
    $css = @file_get_contents($base . '/css/kreck-assistant.css') ?: '';
    $js = str_ireplace('</script', '<\/script', @file_get_contents($base . '/js/kreck-assistant.js') ?: '');
    return "<style id=\"kreck-assistant-css\">\n" . $css . "\n</style>\n<script id=\"kreck-assistant-js\">\n" . $js . "\n</script>\n";
}

function kreck_assistant_examples(string $role): array
{
    if ($role === KreckAssistantApi::ROLE_ADMIN) {
        return ['School overview', 'Who needs attention?', 'When are the school holidays?'];
    }
    if ($role === KreckAssistantApi::ROLE_PARENT) {
        return ['What homework is due?', 'How is attendance this month?', 'What are the latest marks?'];
    }
    return ['What homework do I have?', 'What is on my timetable tomorrow?', 'What are my marks?'];
}

/** The chat root element. $mode is 'drawer' (floating button) or 'page'. */
function kreck_assistant_markup(string $mode, string $role, $session): string
{
    $esc = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $ajax = rtrim((string) $session->get('absoluteURL'), '/') . '/modules/Kreck%20Bridge/kreck_assistant_ajax.php';
    return '<div class="kai-root" data-mode="' . $esc($mode) . '" data-ajax="' . $esc($ajax) . '" data-token="' . $esc(kreck_assistant_token($session))
        . '" data-admin="' . ($role === KreckAssistantApi::ROLE_ADMIN ? '1' : '0') . '" data-title="KRECK Assistant" data-examples="'
        . $esc(json_encode(kreck_assistant_examples($role))) . '"></div>';
}

/** Footer snippet for every page, or '' when the assistant is off, the button is off, or this person is not served. */
function kreck_assistant_widget($guid, $connection2, $session): string
{
    if (!$session->exists('gibbonPersonID')) {
        return '';
    }
    if (strpos((string) ($_GET['q'] ?? ''), 'kreck_assistant.php') !== false) {
        return '';   // the menu page already has the chat
    }
    $chat = new KreckAssistantChat($connection2);
    if ($chat->api()->setting_public('assistantChatButton', 'Y') !== 'Y') {
        return '';
    }
    $personID = (int) $session->get('gibbonPersonID');
    $a = $chat->availability($personID);
    if (!$a['ok'] || !isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_assistant.php')) {
        return '';
    }
    return kreck_assistant_assets() . kreck_assistant_markup('drawer', $a['role'], $session);
}
