<?php
declare(strict_types=1);

const JOIA_STREAM_TYPE = 'application/x-ndjson';

final class JoiaOpenAIFailure extends RuntimeException
{
    public function __construct(public string $reason, public int $http = 0, public int $curlError = 0)
    {
        parent::__construct("OpenAI: {$reason} (HTTP {$http}, cURL {$curlError})");
    }

    public function canRetry(bool $streaming): bool
    {
        return $this->reason === 'upstream' || $this->reason === 'unreachable'
            || ($streaming && $this->reason === 'invalid_response');
    }

    public function studentMessage(): string
    {
        return match ($this->reason) {
            'configuration', 'access', 'billing', 'request_rejected' => 'O serviço de respostas da JOIA está indisponível. Avise o professor.',
            'rate_limit' => 'O serviço de respostas está ocupado. Aguarde um pouco e envie novamente.',
            'context_length' => 'O contexto deste pedido ficou longo para o serviço de respostas. Envie uma parte da dúvida por vez.',
            default => 'O serviço de respostas da JOIA não concluiu a resposta. Tente novamente em instantes.',
        };
    }
}

function joiaOpenAIHttpFailure(int $status, int $curlError, array $body = []): JoiaOpenAIFailure
{
    $code = $body['error']['code'] ?? $body['error']['type'] ?? null;
    $reason = match (true) {
        in_array($code, ['insufficient_quota', 'billing_hard_limit_reached'], true) => 'billing',
        $code === 'context_length_exceeded' => 'context_length',
        $status === 401 || $status === 403 => 'access',
        $status === 429 => 'rate_limit',
        in_array($status, [500, 502, 503, 504], true) => 'upstream',
        $status >= 400 && $status < 500 => 'request_rejected',
        $status === 0 && in_array($curlError, [6, 7], true) => 'unreachable', // DNS or connection failed.
        $curlError === 28 => 'timeout',
        $status === 0 => 'transport',
        default => 'invalid_response',
    };
    return new JoiaOpenAIFailure($reason, $status, $curlError);
}

function joiaOpenAICompletionText(array $body, array &$usage, ?string &$finishReason): string
{
    if (is_array($body['usage'] ?? null)) $usage = $body['usage'];
    $choice = $body['choices'][0] ?? [];
    if (is_string($choice['finish_reason'] ?? null)) $finishReason = $choice['finish_reason'];
    $text = $choice['message']['content'] ?? $choice['message']['refusal'] ?? '';
    return is_string($text) ? $text : '';
}

function startJoiaStream(): void
{
    ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0 && ob_end_flush()) {}
    header('Content-Type: ' . JOIA_STREAM_TYPE . '; charset=utf-8');
    header('Cache-Control: no-cache, no-store, no-transform');
    header('X-Accel-Buffering: no');
    header('X-Content-Type-Options: nosniff');
    sendJoiaStreamEvent('start', ['mode' => 'paragraphs', 'stage' => 'context']);
}

function sendJoiaStreamEvent(string $type, array $payload = []): void
{
    echo json_encode(['type' => $type] + $payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
    flush();
}

function readJoiaOpenAIStream(
    CurlHandle $request, callable $onDelta, array &$usage, ?string &$finishReason, ?int &$http
): string {
    $buffer = '';
    $body = '';
    $answer = '';
    $done = false;
    $sawEvent = false;
    $broken = false;
    $eventError = [];
    curl_setopt($request, CURLOPT_WRITEFUNCTION, static function (CurlHandle $handle, string $chunk) use (
        &$buffer, &$body, &$answer, &$done, &$sawEvent, &$broken, &$eventError, &$usage, &$finishReason, $onDelta
    ): int {
        if ($done || $broken) return strlen($chunk);
        if (!$sawEvent) $body .= $chunk;
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $successful = $status >= 200 && $status < 300;
        $buffer .= $chunk;
        while (($newline = strpos($buffer, "\n")) !== false) {
            $line = rtrim(substr($buffer, 0, $newline), "\r");
            $buffer = substr($buffer, $newline + 1);
            if (!str_starts_with($line, 'data:')) continue;

            $sawEvent = true;
            $body = '';
            $data = ltrim(substr($line, 5));
            if ($data === '[DONE]') {
                $done = true;
                break;
            }
            $event = json_decode($data, true);
            if (!is_array($event) || isset($event['error'])) {
                $eventError = is_array($event) ? $event : [];
                $broken = true;
                break;
            }
            if (!$successful) continue;
            if (is_array($event['usage'] ?? null)) $usage = $event['usage'];
            $choice = $event['choices'][0] ?? [];
            if (is_string($choice['finish_reason'] ?? null)) $finishReason = $choice['finish_reason'];
            $text = $choice['delta']['content'] ?? $choice['delta']['refusal'] ?? '';
            if (is_string($text) && $text !== '') {
                $answer .= $text;
                $onDelta($text);
            }
        }
        return strlen($chunk);
    });
    $ok = curl_exec($request);
    $http = (int) curl_getinfo($request, CURLINFO_HTTP_CODE);
    $curlError = $ok === false ? curl_errno($request) : 0;
    $json = $sawEvent ? $eventError : json_decode($body, true);
    if ($http < 200 || $http >= 300) {
        throw joiaOpenAIHttpFailure($http, $curlError, is_array($json) ? $json : []);
    }
    if (!$sawEvent && $ok !== false && is_array($json)) {
        $text = joiaOpenAICompletionText($json, $usage, $finishReason);
        if (trim($text) !== '') {
            $onDelta($text);
            return $text;
        }
    }
    if (trim($answer) === '') throw joiaOpenAIHttpFailure($http, $curlError, is_array($json) ? $json : []);
    if ($ok === false || !$done) $finishReason = 'transport';
    return $answer;
}
