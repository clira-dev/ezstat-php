<?php
// Unit tests for the unbatched send: POST, key in the body and never in the URL, and an HTTP
// 200 with an error body is a failure. A local `php -S` mock server only; nothing leaves the
// machine. Run: php tests/post_hardening.php   (exit code 0 when every test passes)

require __DIR__ . '/../src/EzStat.php';

use EzStat\Client;

const KEY = 'SECRETKEY-abc123';
$failures = 0;
$checks = 0;

function check(bool $ok, string $what): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

function startMock(string $dir): array
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/mock_router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['EZSTAT_MOCK_DIR' => $dir, 'PATH' => getenv('PATH')]
    );
    for ($i = 0; $i < 50; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $e, $s, 0.1);
        if ($c) {
            fclose($c);
            break;
        }
        usleep(100000);
    }

    return [$proc, $port];
}

function scenario(int $status, string $body, callable $run, ?array &$logs = null): array
{
    $dir = sys_get_temp_dir() . '/ezstat-mock-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/answer.json', json_encode(['status' => $status, 'body' => $body]));
    [$proc, $port] = startMock($dir);
    $logs = [];
    try {
        $client = new Client(KEY, 3, ['batch' => false, 
            'base_url' => "http://127.0.0.1:$port/api/ez",
            'logger' => static function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
        ]);
        $result = $run($client);
    } finally {
        proc_terminate($proc);
        proc_close($proc);
    }
    $seen = is_file($dir . '/seen.jsonl')
        ? array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($dir . '/seen.jsonl'))))
        : [];
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);

    return [$result, array_values($seen), $client];
}

// 1. count(): POST, key in the body, not in the URL.
[$ok, $seen, $client] = scenario(200, '{"status":"ok"}', static fn (Client $c) => $c->count('signups', 3));
check($ok === true, 'count() returns true on a stored point');
check(count($seen) === 1, 'exactly one request was made');
check(($seen[0]['method'] ?? '') === 'POST', 'method is POST');
check(($seen[0]['uri'] ?? '') === '/ez', 'URI is /ez with no query string');
check(strpos($seen[0]['uri'] ?? '', KEY) === false, 'key is not in the URL');
check(strpos($seen[0]['uri'] ?? '', '?') === false, 'URL has no query');
check(strpos($seen[0]['content_type'] ?? '', 'application/x-www-form-urlencoded') === 0, 'content type is form-encoded');
parse_str($seen[0]['body'] ?? '', $form);
check(($form['ezkey'] ?? '') === KEY && ($form['stat'] ?? '') === 'signups' && ($form['count'] ?? '') === '3', 'body carries ezkey, stat and count');
check($client->stats()['sent'] === 1, 'stats count one sent point');

// 2. value(): the value is in the body.
[$ok, $seen] = scenario(200, '{"status":"ok"}', static fn (Client $c) => $c->value('latency', 42.5));
parse_str($seen[0]['body'] ?? '', $form);
check($ok === true && ($seen[0]['method'] ?? '') === 'POST' && ($form['value'] ?? '') === '42.5', 'value() POSTs the value in the body');

// 3. HTTP 200 with {"status":"error"} is a failure; the log has the message and not the key.
[$ok, $seen, $client] = scenario(200, '{"status":"error","msg":"datapoint limit reached for ' . KEY . '"}', static fn (Client $c) => $c->count('signups'), $logs);
check($ok === false, '200 with status=error is a failure');
check($client->stats()['failed'] === 1 && $client->stats()['sent'] === 0, 'stats count one failed point');
check(count($logs) === 1 && strpos($logs[0], 'datapoint limit reached') !== false, 'logger gets the server message');
check(strpos(implode("\n", $logs), KEY) === false, 'logged line never contains the key');

// 4. HTTP 200 with an {"error": ...} field is a failure.
[$ok, , , ] = scenario(200, '{"error":"invalid api key"}', static fn (Client $c) => $c->count('signups'), $logs);
check($ok === false && strpos(implode("\n", $logs), 'invalid api key') !== false, '200 with an error field is a failure');

// 5. A 4xx answer is a failure (the old code counted every answer as success).
[$ok] = scenario(429, '{"status":"error","msg":"quota"}', static fn (Client $c) => $c->count('signups'));
check($ok === false, 'HTTP 429 is a failure');

// 6. A non-JSON 200 is a success.
[$ok] = scenario(200, 'ok', static fn (Client $c) => $c->count('signups'));
check($ok === true, 'non-JSON 200 is a success');

// 7. /ez answers 301, 302, 307 or 308 pointing at another local port. The key-bearing body
// must never reach the redirect target, and the call must return failure.
function readSeen(string $dir): array
{
    if (!is_file($dir . '/seen.jsonl')) {
        return [];
    }

    return array_values(array_map(
        static fn ($l) => json_decode($l, true),
        array_filter(explode("\n", (string) file_get_contents($dir . '/seen.jsonl')))
    ));
}

foreach ([301, 302, 307, 308] as $code) {
    $targetDir = sys_get_temp_dir() . '/ezstat-mock-' . bin2hex(random_bytes(4));
    $sourceDir = sys_get_temp_dir() . '/ezstat-mock-' . bin2hex(random_bytes(4));
    mkdir($targetDir);
    mkdir($sourceDir);
    file_put_contents($targetDir . '/answer.json', json_encode(['status' => 200, 'body' => '{"status":"ok"}']));
    [$targetProc, $targetPort] = startMock($targetDir);
    file_put_contents($sourceDir . '/answer.json', json_encode([
        'status' => $code, 'body' => '', 'location' => "http://127.0.0.1:$targetPort/ez",
    ]));
    [$sourceProc, $sourcePort] = startMock($sourceDir);
    $client = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$sourcePort/api/ez"]);
    $result = $client->count('signups');
    foreach ([$targetProc, $sourceProc] as $proc) {
        proc_terminate($proc);
        proc_close($proc);
    }
    $sourceSeen = readSeen($sourceDir);
    $targetSeen = readSeen($targetDir);
    foreach ([$targetDir, $sourceDir] as $dir) {
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }
    check(count($sourceSeen) === 1 && ($sourceSeen[0]['method'] ?? '') === 'POST', "$code: the point was POSTed to /ez once");
    check($targetSeen === [], "$code: nothing was sent to the redirect target");
    check($result === false, "$code: a redirect is a failure");
    check($client->stats()['failed'] === 1 && $client->stats()['sent'] === 0, "$code: stats count one failed point");
}

check(Client::VERSION === '0.4.2', 'version is 0.4.2');

echo $checks - $failures, '/', $checks, " checks passed\n";
exit($failures === 0 ? 0 : 1);
