<?php
// ==========================================
// GEMINI AI CONFIGURATION
// ==========================================

// Set GEMINI_API_KEY in the server environment; do not store the key in this file.
if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');
}

// Preferred Gemini model
if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', getenv('GEMINI_MODEL') ?: 'gemini-3.1-flash-lite');
}

/**
 * Call Google Gemini REST API using cURL
 *
 * @param string $systemPrompt Instructions and restaurant context
 * @param array $chatHistory Array of ['role' => 'user'|'model', 'text' => '...']
 * @param string $apiKey Gemini API key
 * @return string|null Generated answer text or null on failure/unconfigured
 */
function callGeminiAI($systemPrompt, $chatHistory, $apiKey = GEMINI_API_KEY) {
    if (empty($apiKey)) {
        return null; // Triggers fallback to smart built-in assistant
    }

    $url = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode(GEMINI_MODEL) . ":generateContent";

    $contents = [];
    foreach ($chatHistory as $msg) {
        $contents[] = [
            "role" => ($msg["role"] === "assistant" || $msg["role"] === "model") ? "model" : "user",
            "parts" => [
                ["text" => $msg["text"]]
            ]
        ];
    }

    $payload = [
        "systemInstruction" => [
            "parts" => [
                ["text" => $systemPrompt]
            ]
        ],
        "contents" => $contents,
        "generationConfig" => [
            "temperature" => 0.7,
            "maxOutputTokens" => 400
        ]
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            "Content-Type: application/json",
            "x-goog-api-key: " . $apiKey
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($response === false) {
        error_log("Gemini request failed: " . curl_error($ch));
    } elseif ($httpCode !== 200) {
        error_log("Gemini request returned HTTP " . $httpCode);
    }
    curl_close($ch);

    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);
        if (!empty($data["candidates"][0]["content"]["parts"][0]["text"])) {
            return trim($data["candidates"][0]["content"]["parts"][0]["text"]);
        }
    }

    return null;
}
?>
