<?php
// Router for `php -S` used by batching04.php. Plays the engine: parses batch JSON (zstd bodies
// through the zstd command), keeps (stat, t, ikey) unique as the engine's ikey dedupe does, and
// injects the fault configured for each request number in faults.json. State lives in files of
// EZSTAT_MOCK_DIR; php -S serves one request at a time.
$dir = getenv('EZSTAT_MOCK_DIR');
$faults = json_decode((string) @file_get_contents($dir . '/faults.json'), true) ?: [];
$n = (int) @file_get_contents($dir . '/n') + 1;
file_put_contents($dir . '/n', (string) $n);
$raw = (string) file_get_contents('php://input');
$enc = $_SERVER['HTTP_CONTENT_ENCODING'] ?? '';
$text = $raw;
if ($enc === 'zstd') {
    $p = proc_open(['zstd', '-d', '-c', '-q'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
}
$entry = [
    'n' => $n,
    'at' => microtime(true),
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'encoding' => $enc,
    'batch_id' => $_SERVER['HTTP_X_EZ_BATCH_ID'] ?? '',
    'text' => $text,
];
file_put_contents($dir . '/seen.jsonl', json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);

$fault = $faults[(string) $n] ?? ($faults['*'] ?? null);
if (is_string($fault) && str_starts_with($fault, 'zstd:')) {
    $fault = $enc === 'zstd' ? substr($fault, 5) : null;
}
$json = str_starts_with($entry['content_type'], 'application/json') ? json_decode($text, true) : null;
$points = is_array($json) ? ($json['data'] ?? []) : [];

function store(string $dir, array $points): void
{
    $stored = json_decode((string) @file_get_contents($dir . '/stored.json'), true) ?: ['keys' => [], 'dups' => 0, 'values' => []];
    foreach ($points as $p) {
        $k = json_encode([$p['stat'] ?? '', $p['t'] ?? null, $p['ikey'] ?? null]);
        if (isset($p['ikey']) && isset($stored['keys'][$k])) {
            $stored['dups']++;
            continue;
        }
        $stored['keys'][$k] = 1;
        $stored['values'][] = $p['value'] ?? $p['count'] ?? null;
    }
    file_put_contents($dir . '/stored.json', json_encode($stored));
}

function answer(int $code, array $headers = [], string $body = ''): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    foreach ($headers as $h) {
        header($h);
    }
    echo $body !== '' ? $body : ($code === 200 ? '{"status":"ok"}' : '{"status":"error"}');
}

if ($fault === null) {
    store($dir, $points);
    answer(200);
} elseif ($fault === 'partial503') {
    store($dir, array_slice($points, 0, intdiv(count($points), 2)));
    answer(503, ['Retry-After: 0']);
} elseif ($fault === 'big429') {
    // A batch heavier than the per-minute budget: refused with Retry-After on every try.
    if (count($points) > 100) {
        answer(429, ['Retry-After: 0']);
    } else {
        store($dir, $points);
        answer(200);
    }
} elseif ($fault === 'store_hang') {
    store($dir, $points);
    sleep(2);
    answer(200);
} elseif (preg_match('/^status:(\d+)(?::ra(\d+))?(:dnr)?$/', $fault, $m)) {
    answer((int) $m[1], isset($m[2]) && $m[2] !== '' ? ['Retry-After: ' . $m[2]] : [], isset($m[3]) ? '{"status":"error","msg":"Server busy, Do Not Retry, status unknown"}' : '');
} else {
    answer(500);
}
