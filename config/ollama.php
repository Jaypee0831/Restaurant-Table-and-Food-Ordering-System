<?php
// Ollama runs locally and does not need an API key. Override these values with
// environment variables when the web server and Ollama run on different hosts.
if (!defined('OLLAMA_BASE_URL')) {
    define('OLLAMA_BASE_URL', rtrim(getenv('OLLAMA_BASE_URL') ?: 'http://127.0.0.1:11434', '/'));
}
if (!defined('OLLAMA_MODEL')) {
    define('OLLAMA_MODEL', getenv('OLLAMA_MODEL') ?: 'llama3.2:3b');
}
if (!defined('OLLAMA_KEEP_ALIVE')) {
    // Keep the model warm between customer messages to avoid repeated load delays.
    define('OLLAMA_KEEP_ALIVE', getenv('OLLAMA_KEEP_ALIVE') ?: '30m');
}
if (!defined('AI_PROVIDER')) {
    define('AI_PROVIDER', strtolower(getenv('AI_PROVIDER') ?: 'ollama'));
}

/**
 * Send the restaurant prompt and recent conversation to Ollama's local chat API.
 * Returns null when Ollama is unavailable so the caller can use its fallback.
 */
function callOllamaAI(string $systemPrompt, array $chatHistory): ?string
{
    if (!function_exists('curl_init')) {
        error_log('Ollama chat unavailable: PHP cURL extension is not enabled.');
        return null;
    }

    if (function_exists('set_time_limit')) {
        @set_time_limit(100);
    }

    $messages = [['role' => 'system', 'content' => $systemPrompt]];
    foreach ($chatHistory as $entry) {
        $role = ($entry['role'] ?? '') === 'assistant' || ($entry['role'] ?? '') === 'model'
            ? 'assistant'
            : 'user';
        $content = $entry['text'] ?? '';
        if (is_string($content) && trim($content) !== '') {
            $messages[] = ['role' => $role, 'content' => $content];
        }
    }

    $payload = json_encode([
        'model' => OLLAMA_MODEL,
        'messages' => $messages,
        'stream' => false,
        'keep_alive' => OLLAMA_KEEP_ALIVE,
        'options' => [
            'temperature' => 0.5,
            'num_predict' => 96,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        error_log('Ollama chat unavailable: request could not be encoded.');
        return null;
    }

    $ch = curl_init(OLLAMA_BASE_URL . '/api/chat');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 90,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false) {
        error_log('Ollama chat request failed: ' . curl_error($ch));
    } elseif ($httpCode !== 200) {
        error_log('Ollama chat returned HTTP ' . $httpCode);
    }
    curl_close($ch);

    if ($httpCode !== 200 || !is_string($response)) {
        return null;
    }

    $data = json_decode($response, true);
    if (($data['done_reason'] ?? null) === 'length') {
        error_log('Ollama chat reached the reply token limit; trying Gemini.');
        return null;
    }

    $answer = $data['message']['content'] ?? null;
    return is_string($answer) && trim($answer) !== '' ? trim($answer) : null;
}
