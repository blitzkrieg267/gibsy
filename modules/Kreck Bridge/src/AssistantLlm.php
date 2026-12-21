<?php
/*
Kreck Bridge — the model client for the in-site AI Assistant.

Talks to a language model the school runs or rents: Ollama (/api/generate) or any OpenAI-compatible service
(/chat/completions, including OpenCode, OpenAI, vLLM, LM Studio). Plain PHP + curl, no libraries.

Rules it keeps:
 - only http(s) endpoints, no credentials inside the URL, redirects are never followed;
 - the prompt and the reply are never written to a log; errors carry a plain-words hint, never the key or the prompt;
 - a "format" request (a JSON schema, or "json") is retried in a fixed chain schema -> "json" -> plain, but only when the
   server refuses the request itself (HTTP 4xx other than 401/403/404/429), never for an outage, so a down server is
   not called three times.
*/

class KreckAssistantLlm
{
    public const TIMEOUT = 120;
    public const MAXREPLY = 20000;

    private $provider;
    private $endpoint;
    private $model;
    private $user;
    private $secret;
    private $timeout;
    /** @var callable|null fn(string $url, array $headers, string $body, int $timeout): array [int status, string body, string curlError] */
    private $transport;

    public function __construct(array $cfg, ?callable $transport = null)
    {
        $this->provider = ($cfg['provider'] ?? 'ollama') === 'openai' ? 'openai' : 'ollama';
        $this->endpoint = rtrim(trim((string) ($cfg['endpoint'] ?? '')), '/');
        $this->model = trim((string) ($cfg['model'] ?? ''));
        $this->user = (string) ($cfg['user'] ?? '');
        $this->secret = (string) ($cfg['secret'] ?? '');
        $this->timeout = max(5, min(300, (int) ($cfg['timeout'] ?? self::TIMEOUT)));
        $this->transport = $transport;
    }

    /** Build from the module's settings (gibbonSetting scope 'Kreck Bridge'). */
    public static function fromSettings(\PDO $db, ?callable $transport = null): self
    {
        $get = function (string $name, string $default = '') use ($db) {
            $s = $db->prepare("SELECT value FROM gibbonSetting WHERE scope='Kreck Bridge' AND name=:n");
            $s->execute(['n' => $name]);
            $v = $s->fetchColumn();
            return $v === false || $v === null ? $default : (string) $v;
        };
        return new self([
            'provider' => $get('assistantChatProvider', 'ollama'),
            'endpoint' => $get('assistantChatEndpoint'),
            'model' => $get('assistantChatModel'),
            'user' => $get('assistantChatUser'),
            'secret' => $get('assistantChatSecret'),
        ], $transport);
    }

    /** True when an endpoint and a model are saved and the endpoint is a plain http(s) URL. */
    public function configured(): bool
    {
        return $this->model !== '' && self::validEndpoint($this->endpoint);
    }

    public static function validEndpoint(string $url): bool
    {
        $p = parse_url($url);
        return is_array($p) && in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) && !empty($p['host'])
            && empty($p['user']) && empty($p['pass']) && strlen($url) <= 255;
    }

    public function provider(): string
    {
        return $this->provider;
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * One model call.
     *
     * @param string|array|null $format a JSON schema (array) or "json" to ask the server for strict JSON on this call only
     * @return array ['ok' => bool, 'text' => string, 'error' => string, 'hint' => string, 'format' => 'schema'|'json'|'']
     */
    public function complete(string $prompt, $format = null): array
    {
        if (!$this->configured()) {
            return $this->fail('notconfigured', 0);
        }
        $chain = $format === null ? [null] : (is_array($format) ? [$format, 'json', null] : [$format, null]);
        $last = null;
        $used = null;
        foreach ($chain as $attempt) {
            $last = $this->once($prompt, $attempt);
            if ($last['ok']) {
                $used = $attempt;
                break;
            }
            $code = (int) $last['code'];
            $refused = $code >= 400 && $code < 500 && !in_array($code, [401, 403, 404, 429], true);
            if (!$refused) {
                break;
            }
        }
        unset($last['code']);
        $last['format'] = $last['ok'] && $used !== null ? (is_array($used) ? 'schema' : 'json') : '';
        return $last;
    }

    /** "Test connection": a tiny real request, reported in plain words. */
    public function test(): array
    {
        $t0 = microtime(true);
        $r = $this->complete('Reply with the single word OK.');
        return ['ok' => $r['ok'], 'hint' => $r['ok'] ? '' : $r['hint'], 'error' => $r['error'],
            'ms' => (int) round((microtime(true) - $t0) * 1000), 'model' => $this->model, 'provider' => $this->provider,
            'sample' => $r['ok'] ? mb_substr(trim($r['text']), 0, 80) : ''];
    }

    private function once(string $prompt, $format): array
    {
        if ($this->provider === 'openai') {
            $url = $this->endpoint . '/chat/completions';
            $body = ['model' => $this->model, 'temperature' => 0.2, 'stream' => false,
                'messages' => [['role' => 'user', 'content' => $prompt]]];
            if ($format !== null) {
                $body['response_format'] = ['type' => 'json_object'];
            }
        } else {
            $url = $this->endpoint . '/api/generate';
            $body = ['model' => $this->model, 'prompt' => $prompt, 'stream' => false, 'options' => ['temperature' => 0.2]];
            if ($format !== null) {
                $body['format'] = $format;   // top-level key, as Ollama requires
            }
        }
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->provider === 'openai' && $this->secret !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->secret;
        } elseif ($this->provider === 'ollama' && $this->user !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($this->user . ':' . $this->secret);
        }
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        [$status, $raw, $err] = $this->transport
            ? ($this->transport)($url, $headers, (string) $json, $this->timeout)
            : $this->curl($url, $headers, (string) $json, $this->timeout);

        if ($status === 0) {
            return $this->fail(stripos($err, 'timed out') !== false || stripos($err, 'timeout') !== false ? 'timeout' : 'unreachable', 0);
        }
        if ($status < 200 || $status >= 300) {
            return $this->fail($status === 401 || $status === 403 ? 'auth' : ($status === 404 ? 'notfound' : ($status === 429 ? 'ratelimit' : 'http')), $status);
        }
        $data = json_decode((string) $raw, true);
        $text = is_array($data)
            ? ($this->provider === 'openai' ? ($data['choices'][0]['message']['content'] ?? null) : ($data['response'] ?? null))
            : null;
        if (!is_string($text) || trim($text) === '') {
            return $this->fail('badresponse', $status);
        }
        return ['ok' => true, 'text' => mb_substr($text, 0, self::MAXREPLY), 'error' => '', 'hint' => '', 'code' => $status];
    }

    /** @return array [int status, string body, string error] */
    private function curl(string $url, array $headers, string $body, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            return [0, '', 'curl is not available'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = (string) curl_error($ch);
        curl_close($ch);
        return [$raw === false ? 0 : $status, $raw === false ? '' : (string) $raw, $err];
    }

    private function fail(string $error, int $code): array
    {
        return ['ok' => false, 'text' => '', 'error' => $error, 'hint' => self::hint($error, $this->provider), 'code' => $code];
    }

    /** Plain-words explanation for a person who runs the school, never mentioning keys or prompts. */
    public static function hint(string $error, string $provider = 'ollama'): string
    {
        switch ($error) {
            case 'notconfigured':
                return 'The model address or model name is not saved yet. Open Kreck Settings, AI Assistant, and fill both in.';
            case 'unreachable':
                return 'Could not reach the model server. Check the address, that the server is running and that this website\'s host may connect to it (firewall, tunnel).';
            case 'timeout':
                return 'The model server took too long to answer. A smaller model, or a machine with a GPU, usually fixes this.';
            case 'auth':
                return 'The model server refused the login. Check the user name and password or key in Kreck Settings.';
            case 'notfound':
                return $provider === 'openai'
                    ? 'The server answered "not found". Check the address ends where /chat/completions lives (often ending in /v1) and that the model name exists.'
                    : 'The server answered "not found". Check the model name is installed there (ollama list) and the address has no extra path.';
            case 'ratelimit':
                return 'The model service says too many requests. Try again in a minute.';
            case 'badresponse':
                return 'The server answered, but not in the expected shape. Check that the provider (Ollama or OpenAI-compatible) matches the server.';
            default:
                return 'The model server refused the request. Check the model name and server logs.';
        }
    }
}
