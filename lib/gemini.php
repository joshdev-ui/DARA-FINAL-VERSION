<?php
// Reusable Google Gemini REST client for DARA (server-side only).
// Uses GEMINI_API_KEY from config.php and never exposes the key to browsers.

const GEMINI_MODEL_CHAIN = [
    'gemini-3.5-flash-lite',
    'gemini-3.5-flash',
    'gemini-flash-lite-latest',
];

function gemini_configured(): bool
{
    return defined('GEMINI_API_KEY') && is_string(GEMINI_API_KEY) && trim(GEMINI_API_KEY) !== '';
}

/**
 * Send a multi-turn chat request to Gemini generateContent with automatic
 * failover across fast Flash models if one is busy or slow.
 *
 * @param string $systemInstruction Grounding & persona instructions
 * @param array  $messages          List of ['role' => 'user'|'model', 'text' => '...']
 * @param array  $opts              Optional overrides: models, temperature, max_tokens, timeout
 * @return array{ok:bool, text?:string, model?:string, error?:string, code?:int}
 */
function gemini_chat(string $systemInstruction, array $messages, array $opts = []): array
{
    if (!gemini_configured()) {
        return [
            'ok'    => false,
            'code'  => 0,
            'error' => 'GEMINI_API_KEY is not configured in config.php.',
        ];
    }

    $models      = $opts['models'] ?? GEMINI_MODEL_CHAIN;
    $temperature = (float) ($opts['temperature'] ?? 0.25);
    $maxTokens   = (int) ($opts['max_tokens'] ?? 900);
    $timeout     = (int) ($opts['timeout'] ?? 12);

    $contents = [];
    foreach ($messages as $m) {
        $role = ($m['role'] ?? 'user') === 'model' ? 'model' : 'user';
        $text = trim((string) ($m['text'] ?? ''));
        if ($text === '') continue;
        $contents[] = [
            'role'  => $role,
            'parts' => [['text' => $text]],
        ];
    }
    if (!$contents) {
        return ['ok' => false, 'code' => 400, 'error' => 'Empty prompt.'];
    }

    $lastCode = 0;
    $lastErr  = '';
    $lastBody = '';

    foreach ($models as $model) {
        $genCfg = [
            'temperature'     => $temperature,
            'maxOutputTokens' => $maxTokens,
        ];
        // Non-lite Gemini 3.x models default to thinking; disable thinking budget for crisp, fast Q&A.
        if (!str_contains($model, 'lite')) {
            $genCfg['thinkingConfig'] = ['thinkingBudget' => 0];
        }
        $payload = json_encode([
            'system_instruction' => [
                'parts' => [['text' => $systemInstruction]],
            ],
            'contents'         => $contents,
            'generationConfig' => $genCfg,
        ], JSON_UNESCAPED_UNICODE);

        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model)
            . ':generateContent?key=' . urlencode(GEMINI_API_KEY);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = curl_error($ch);

        if ($body !== false && $code === 200) {
            $data = json_decode($body, true);
            $parts = $data['candidates'][0]['content']['parts'] ?? [];
            $out = '';
            foreach ($parts as $p) {
                if (!empty($p['thought'])) continue;
                if (isset($p['text'])) {
                    $out .= $p['text'];
                }
            }
            $out = trim($out);
            if ($out !== '') {
                $um = $data['usageMetadata'] ?? [];
                return [
                    'ok'    => true,
                    'text'  => $out,
                    'model' => $model,
                    'usage' => [
                        'prompt' => (int) ($um['promptTokenCount'] ?? 0),
                        'output' => (int) ($um['candidatesTokenCount'] ?? 0),
                        'total'  => (int) ($um['totalTokenCount'] ?? 0),
                    ],
                ];
            }
        }

        $lastCode = $code;
        $lastErr  = $err;
        $lastBody = (string) $body;

        // Auth errors won't be fixed by trying another model - stop immediately.
        if ($code === 401 || $code === 403 || ($code === 400 && str_contains($lastBody, 'API key'))) {
            break;
        }
    }

    if ($lastCode === 0) {
        return [
            'ok'    => false,
            'code'  => 0,
            'error' => 'Could not reach Gemini API: ' . ($lastErr ?: 'connection timed out'),
        ];
    }

    $data = json_decode($lastBody, true);
    $apiMsg = $data['error']['message'] ?? '';
    if ($lastCode === 429) {
        $friendly = 'Gemini rate limit reached. Please wait a moment and try again.';
    } elseif ($lastCode === 503) {
        $friendly = 'Gemini is temporarily busy due to high demand. Please try again in a few seconds.';
    } elseif ($lastCode === 401 || $lastCode === 403 || ($lastCode === 400 && str_contains($apiMsg, 'API key'))) {
        $friendly = 'Gemini API authentication failed. Check GEMINI_API_KEY in config.php.';
    } else {
        $friendly = 'Gemini API error (HTTP ' . $lastCode . ')' . ($apiMsg ? ': ' . $apiMsg : '.');
    }

    return ['ok' => false, 'code' => $lastCode, 'error' => $friendly];
}
