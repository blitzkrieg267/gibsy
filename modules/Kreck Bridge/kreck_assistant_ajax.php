<?php
require_once __DIR__ . '/src/Diagnostics.php';
KreckBridgeDiagnostics::register(__FILE__);
/*
Kreck Bridge — AI Assistant AJAX endpoint (JSON in, JSON out).

 op=ask   {message, history[]}  -> the logged-in person's question; the person is ALWAYS the session user, never a posted id
 op=test  {provider,endpoint,model,user,secret}  -> administrators only ("Test connection"); blank secret = the saved one

Every call needs the session, the action permission and the per-session token header (CSRF).
The session lock is released before the model is called, so a slow model never freezes the person's other tabs.
*/
require_once __DIR__ . '/../../gibbon.php';
require_once __DIR__ . '/src/AssistantWidget.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = function (array $body, int $status = 200) {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $reply(['success' => false, 'message' => 'POST only.'], 405);
}
if (!$session->exists('gibbonPersonID')) {
    $reply(['success' => false, 'message' => 'Please sign in again.'], 401);
}
$sent = (string) ($_SERVER['HTTP_X_KRECK_TOKEN'] ?? '');
$have = (string) $session->get('kreckAssistantToken');
if (strlen($have) < 32 || !hash_equals($have, $sent)) {
    $reply(['success' => false, 'message' => 'Please reload the page and try again.'], 403);
}
$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body) || strlen((string) file_get_contents('php://input')) > 20000) {
    $reply(['success' => false, 'message' => 'Bad request.'], 400);
}
$personID = (int) $session->get('gibbonPersonID');
$op = (string) ($body['op'] ?? '');

if ($op === 'test') {
    if (!isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_settings.php')) {
        $reply(['success' => false, 'message' => 'Not allowed.'], 403);
    }
    session_write_close();
    $cfg = [];
    $get = function (string $n) use ($connection2) {
        $s = $connection2->prepare("SELECT value FROM gibbonSetting WHERE scope='Kreck Bridge' AND name=:n");
        $s->execute(['n' => $n]);
        return (string) $s->fetchColumn();
    };
    $cfg['provider'] = in_array($body['provider'] ?? '', ['ollama', 'openai'], true) ? $body['provider'] : $get('assistantChatProvider');
    $cfg['endpoint'] = rtrim(trim((string) ($body['endpoint'] ?? '')), '/') ?: $get('assistantChatEndpoint');
    $cfg['model'] = trim((string) ($body['model'] ?? '')) ?: $get('assistantChatModel');
    $cfg['user'] = array_key_exists('user', $body) ? (string) $body['user'] : $get('assistantChatUser');
    $cfg['secret'] = (string) ($body['secret'] ?? '') !== '' ? (string) $body['secret'] : $get('assistantChatSecret');
    if (!KreckAssistantLlm::validEndpoint($cfg['endpoint'])) {
        $reply(['success' => false, 'hint' => 'The address must start with http:// or https:// and contain no user name or password.']);
    }
    @set_time_limit(180);
    $t = (new KreckAssistantLlm($cfg))->test();
    $reply(['success' => $t['ok'], 'hint' => $t['hint'], 'ms' => $t['ms'], 'model' => $t['model'], 'provider' => $t['provider'], 'sample' => $t['sample']]);
}

if ($op !== 'ask') {
    $reply(['success' => false, 'message' => 'Unknown request.'], 400);
}
if (!isActionAccessible($guid, $connection2, '/modules/Kreck Bridge/kreck_assistant.php')) {
    $reply(['success' => false, 'message' => KreckAssistantChat::errorText('nocapability'), 'error' => 'nocapability']);
}

// History comes from the browser: it is only ever data inside the prompt (tags stripped, lengths capped), like the question itself.
$history = [];
foreach (array_slice(is_array($body['history'] ?? null) ? $body['history'] : [], -KreckAssistantChat::MAXTURNS) as $turn) {
    if (is_array($turn) && is_string($turn['q'] ?? null) && is_string($turn['a'] ?? null)) {
        $history[] = ['q' => mb_substr($turn['q'], 0, 400), 'a' => mb_substr($turn['a'], 0, 600)];
    }
}
session_write_close();
@set_time_limit(240);

$chat = new KreckAssistantChat($connection2);
$r = $chat->send($personID, (string) ($body['message'] ?? ''), $history);
$out = ['success' => $r['success'], 'reply' => $r['reply'], 'error' => $r['error'], 'message' => $r['success'] ? '' : KreckAssistantChat::errorText($r['error'])];
if ($r['role'] === KreckAssistantApi::ROLE_ADMIN) {
    // Administrators see how an answer was produced (never any content), plus why a model call failed.
    $how = ['llm' => 'the model', 'fallback' => 'keywords', 'basics' => 'a search of lessons', 'none' => 'nothing matched', 'skipped' => 'no lookup needed'][$r['planner']] ?? '';
    $out['trace'] = 'Looked up: ' . ($r['tools'] ? implode(', ', $r['tools']) : 'nothing') . ($how ? " (chosen by: $how" . ($r['format'] ? ', JSON ' . $r['format'] : '') . ')' : '');
    $out['hint'] = $r['hint'];
}
$reply($out);
