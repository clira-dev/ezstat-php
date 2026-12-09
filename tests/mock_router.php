<?php
// Router for `php -S` used by post_hardening.php: records each request and answers with the
// status and body found in the file named by the EZSTAT_MOCK_DIR environment variable.
$dir = getenv('EZSTAT_MOCK_DIR');
$answer = json_decode((string) file_get_contents($dir . '/answer.json'), true);
$entry = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'body' => file_get_contents('php://input'),
];
file_put_contents($dir . '/seen.jsonl', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($answer['status']);
if (isset($answer['location'])) {
    header('Location: ' . $answer['location']);
}
header('Content-Type: application/json');
echo $answer['body'];
