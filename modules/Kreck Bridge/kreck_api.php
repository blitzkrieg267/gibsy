<?php
/*
Kreck Bridge — read-only assistant API endpoint (for an external AI client).

Authenticates with the user's own token (Authorization: Bearer kat_...), never a shared secret, and answers only
what that user may see. POST JSON {"op":"tools"} to list the lookups, or {"op":"run","name":"...","args":{...}}.
*/

require_once __DIR__ . '/../../gibbon.php';
require_once __DIR__ . '/src/AssistantApi.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$respond = static function (int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $respond(405, ['error' => 'POST required.']);
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 8192) {
    $respond(413, ['error' => 'Request body is missing or too large.']);
}
$req = json_decode($raw, true);
if (!is_array($req)) {
    $respond(400, ['error' => 'Send a JSON object.']);
}

$header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$token = stripos($header, 'Bearer ') === 0 ? trim(substr($header, 7)) : '';

$api = new KreckAssistantApi($connection2);
$personID = $token === '' ? 0 : $api->personForToken($token);
if ($personID <= 0) {
    $respond(401, ['error' => 'A valid token is required.']);
}

$op = (string) ($req['op'] ?? '');
if ($op === 'tools') {
    $respond(200, $api->listTools($personID));
}
if ($op === 'run') {
    $name = (string) ($req['name'] ?? '');
    $args = $req['args'] ?? [];
    $out = $api->runTool($personID, $name, is_array($args) ? json_encode($args) : 'x');
    $respond(200, $out);
}
$respond(400, ['error' => 'Unknown op. Use "tools" or "run".']);
