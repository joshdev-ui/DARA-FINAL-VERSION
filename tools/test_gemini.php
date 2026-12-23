<?php
// tools/test_gemini.php - verifies the Gemini API key in config.php works.
// Safe: sends one tiny request and prints the result. No key is printed.
//
//   php tools/test_gemini.php        (or C:\php85\php.exe tools\test_gemini.php)
// Command line only: never reachable as a web page on servers that ignore .htaccess.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once __DIR__ . '/../config.php';

if (!defined('GEMINI_API_KEY') || GEMINI_API_KEY === '') {
    echo "NOT TESTED - GEMINI_API_KEY is empty in config.php.\n";
    echo "Paste your key (it starts with AIza) between the quotes on line 39.\n";
    exit(1);
}
if (!str_starts_with(GEMINI_API_KEY, 'AIza') && !str_starts_with(GEMINI_API_KEY, 'AQ.')) {
    echo "KEY LOOKS WRONG - it should start with 'AIza' (older format) or 'AQ.' (newer format).\n";
    exit(1);
}

$payload = json_encode([
    'contents' => [['parts' => [['text' => 'Reply with exactly: OK']]]],
]);
$ch = curl_init('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent?key=' . urlencode(GEMINI_API_KEY));
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['content-type: application/json'],
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_TIMEOUT        => 20,
]);
$body = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$err  = curl_error($ch);

if ($body === false) {
    echo "NETWORK ERROR - could not reach Google: $err\n";
    exit(1);
}
$data = json_decode($body, true);
if ($code === 200) {
    $reply = $data['candidates'][0]['content']['parts'][0]['text'] ?? '(no text)';
    echo "KEY WORKS - Gemini replied: " . trim($reply) . "\n";
    exit(0);
}
// common failures, named plainly
$msg = $data['error']['message'] ?? substr($body, 0, 200);
if ($code === 400 && str_contains($msg, 'API key')) {
    echo "KEY REJECTED - Google says the API key is not valid.\n  $msg\n";
} elseif ($code === 429) {
    echo "RATE LIMITED - the key works but the free quota is used up for now.\n  $msg\n";
} else {
    echo "GOOGLE ANSWERED HTTP $code\n  $msg\n";
}
exit(1);
