<?php
// 0.2.2: single points (batching off) reuse one connection by default. A local keep-alive
// server (tests/keepalive_server.php) logs every accepted connection and request; nothing
// leaves the machine. Run: php tests/keepalive.php   (exit code 0 when every check passes)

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

/** @return array{0: resource, 1: int, 2: string} */
function startServer(): array
{
    $dir = sys_get_temp_dir() . '/ezstat-ka-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $portFile = $dir . '/port';
    $logFile = $dir . '/log';
    touch($logFile);
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/keepalive_server.php', $portFile, $logFile],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    for ($i = 0; $i < 100 && !is_file($portFile); $i++) {
        usleep(50000);
    }
    usleep(100000);

    return [$proc, (int) file_get_contents($portFile), $dir];
}

function stopServer($proc, string $dir): void
{
    proc_terminate($proc);
    proc_close($proc);
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
}

/** @return array{conns: int, reqs: array<int, string>} */
function readLog(string $dir): array
{
    $lines = array_filter(explode("\n", (string) file_get_contents($dir . '/log')));
    $conns = 0;
    $reqs = [];
    foreach ($lines as $line) {
        if ($line === 'CONN') {
            $conns++;
        } elseif (str_starts_with($line, 'REQ ')) {
            $reqs[] = substr($line, 4);
        }
    }

    return ['conns' => $conns, 'reqs' => $reqs];
}

function withServer(callable $run): void
{
    [$proc, $port, $dir] = startServer();
    try {
        $run($port, $dir);
    } finally {
        stopServer($proc, $dir);
    }
}

// 1. One TCP connection for many sends.
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
    $allOk = true;
    for ($i = 0; $i < 25; $i++) {
        $allOk = $c->count('signups') && $allOk;
    }
    $log = readLog($dir);
    check($allOk, '25 sends all succeed');
    check($log['conns'] === 1, 'one TCP connection over 25 sends (got ' . $log['conns'] . ')');
    check(count($log['reqs']) === 25, '25 requests seen');
    check($c->stats() === ['sent' => 25, 'failed' => 0, 'dropped' => 0], 'stats 25 sent');
});

// 2. keepalive false: one connection per send.
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez", 'keepalive' => false]);
    for ($i = 0; $i < 4; $i++) {
        $c->count('signups');
    }
    check(readLog($dir)['conns'] === 4, 'keepalive false opens a connection per send');
});

// 3. Reconnect after the server closes the connection (it answers, then closes).
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
    check($c->count('bye') === true, 'the point before the close is stored');
    usleep(150000);
    check($c->count('after') === true, 'a send after the server closed the connection works');
    $log = readLog($dir);
    check($log['conns'] === 2, 'a new connection was opened after the server closed one');
    check($log['reqs'] === ['bye', 'after'], 'each point reached the server once');
});

// 4. Connection: close in the answer: the next send reconnects.
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
    for ($i = 0; $i < 3; $i++) {
        check($c->count('closeheader') === true, "closeheader send $i");
    }
    check(readLog($dir)['conns'] === 3, 'one connection per answer that closes');
});

// 5. No duplicate when the connection dies after the request was read.
withServer(static function (int $port, string $dir): void {
    $logs = [];
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez", 'logger' => static function (string $l) use (&$logs): void { $logs[] = $l; }]);
    check($c->count('warm') === true, 'warm-up point');
    check($c->count('dies') === false, 'a dropped connection is a failure');
    $log = readLog($dir);
    check(count(array_keys($log['reqs'], 'dies', true)) === 1, 'the dropped point reached the server once, no retry');
    check($c->count('after') === true, 'the next point opens a new connection');
    check($c->stats() === ['sent' => 2, 'failed' => 1, 'dropped' => 0], 'stats 2 sent 1 failed');
});

// 6. Timeout still applies on the kept connection.
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 1, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
    check($c->count('fast') === true, 'fast point');
    $t = microtime(true);
    check($c->count('hang') === false, 'a stalled answer is a failure');
    check(microtime(true) - $t < 4, 'it returned within the timeout');
});

// 7. A redirect is refused and not followed; the target gets nothing.
withServer(static function (int $tport, string $tdir): void {
    withServer(static function (int $port, string $dir) use ($tport, $tdir): void {
        $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
        for ($i = 0; $i < 3; $i++) {
            check($c->count("redirect:$tport") === false, "redirect $i is a failure");
        }
        check(readLog($tdir)['reqs'] === [], 'nothing reached the redirect target');
        check(count(readLog($dir)['reqs']) === 3, 'the source saw 3 requests');
    });
});

// 8. close() closes the kept connection; the client still works.
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
    $c->count('a');
    $c->close();
    check($c->count('b') === true, 'a client works after close()');
    check(readLog($dir)['conns'] === 2, 'close() closed the connection');
});

// 9. A clone does not share the connection.
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
    $c->count('a');
    $d = clone $c;
    check($d->count('b') === true && $c->count('c') === true, 'both the clone and the original send');
    check(readLog($dir)['conns'] === 2, 'the clone opened its own connection');
});

// 9b. A forked child opens its own connection and leaves the parent's alone.
if (function_exists('pcntl_fork')) {
    withServer(static function (int $port, string $dir): void {
        $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez"]);
        $c->count('parent1');
        $pid = pcntl_fork();
        if ($pid === 0) {
            $ok = $c->count('child1') && $c->count('child2');
            exit($ok ? 0 : 1);
        }
        pcntl_waitpid($pid, $status);
        check(pcntl_wexitstatus($status) === 0, 'the child sends');
        check($c->count('parent2') === true, 'the parent still sends on its own connection');
        $log = readLog($dir);
        check($log['conns'] === 2, 'parent 1 connection + child 1 connection (got ' . $log['conns'] . ')');
        check(count($log['reqs']) === 4, 'four requests');
    });
}

// 9c. S3 (CoS review of 0.2.2): over TLS, a forked child that ends normally makes PHP close the
// TLS streams it inherited, which sends a TLS close_notify; the parent's kept connection is then
// closed by the server. The parent reconnects before its next write: every point is delivered once.
if (function_exists('pcntl_fork') && trim((string) shell_exec('command -v openssl')) !== '') {
    $tlsDir = sys_get_temp_dir() . '/ezstat-tls-' . bin2hex(random_bytes(4));
    mkdir($tlsDir);
    $q = escapeshellarg($tlsDir);
    shell_exec("openssl req -x509 -newkey rsa:2048 -keyout $q/ca.key -out $q/ca.pem -days 2 -nodes -subj /CN=ezstat-test-ca 2>/dev/null");
    shell_exec("openssl req -newkey rsa:2048 -keyout $q/server.key -out $q/server.csr -nodes -subj /CN=127.0.0.1 2>/dev/null");
    file_put_contents($tlsDir . '/ext.cnf', "subjectAltName=IP:127.0.0.1\n");
    shell_exec("openssl x509 -req -in $q/server.csr -CA $q/ca.pem -CAkey $q/ca.key -CAcreateserial -days 2 -extfile $q/ext.cnf -out $q/server.pem 2>/dev/null");
    $combo = $tlsDir . '/combo.pem';
    file_put_contents($combo, file_get_contents($tlsDir . '/server.key') . file_get_contents($tlsDir . '/server.pem'));
    $oldCa = getenv('SSL_CERT_FILE');
    putenv('SSL_CERT_FILE=' . $tlsDir . '/ca.pem');

    $dir = sys_get_temp_dir() . '/ezstat-ka-' . bin2hex(random_bytes(4));
    mkdir($dir);
    touch($dir . '/log');
    $proc = proc_open(
        [PHP_BINARY, __DIR__ . '/keepalive_server.php', $dir . '/port', $dir . '/log', $combo],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    for ($i = 0; $i < 100 && !(is_file($dir . '/port') && filesize($dir . '/port')); $i++) {
        usleep(50000);
    }
    $port = (int) file_get_contents($dir . '/port');
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "https://127.0.0.1:$port/api/ez"]);
    check($c->count('parent1') === true, 'TLS: the parent sends');
    $pid = pcntl_fork();
    if ($pid === 0) {
        exit($c->count('child') ? 0 : 1);
    }
    pcntl_waitpid($pid, $status);
    check(pcntl_wexitstatus($status) === 0, 'TLS: the child sends on its own connection');
    usleep(200000);
    check($c->count('parent2') === true, 'TLS: the parent sends after the child ended');
    usleep(200000);
    $log = readLog($dir);
    check(count($log['reqs']) === 3 && count(array_unique($log['reqs'])) === 3, 'TLS: every point reached the server exactly once');
    check($log['conns'] >= 2 && $log['conns'] <= 3, 'TLS: parent, child, and at most one reconnect (got ' . $log['conns'] . ')');
    check($c->stats() === ['sent' => 2, 'failed' => 0, 'dropped' => 0], 'TLS: the parent counted its two points sent');
    proc_terminate($proc);
    proc_close($proc);
    if ($oldCa === false) {
        putenv('SSL_CERT_FILE');
    } else {
        putenv('SSL_CERT_FILE=' . $oldCa);
    }
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
    array_map('unlink', glob($tlsDir . '/*') ?: []);
    rmdir($tlsDir);
}

// 10. S1: a key at the 200-character cut is not shown in part; S5: the one error rule; S4: the slash.
foreach ([180, 188, 192, 196, 199, 200] as $pad) {
    withServer(static function (int $port, string $dir) use ($pad): void {
        $logs = [];
        $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez", 'logger' => static function (string $l) use (&$logs): void { $logs[] = $l; }]);
        $msg = str_repeat('x', $pad) . KEY . ' tail';
        $body = json_encode(['status' => 'error', 'msg' => $msg]);
        check($c->count('body:' . base64_encode($body)) === false, "pad $pad is a refusal");
        $all = implode("\n", $logs);
        $partial = false;
        for ($n = 4; $n <= strlen(KEY); $n++) {
            for ($i = 0; $i + $n <= strlen(KEY); $i++) {
                if (str_contains($all, substr(KEY, $i, $n))) {
                    $partial = true;
                }
            }
        }
        check(!$partial && $logs !== [], "pad $pad: no part of the key in the log");
    });
}
withServer(static function (int $port, string $dir): void {
    $c = new Client(KEY, 3, ['batch' => false, 'base_url' => "http://127.0.0.1:$port/api/ez/"]);
    check($c->count('a') === true, 'a trailing slash on the batch base posts to /ez');
    $refused = ['{"status":"error"}', '{"error":"x"}', '{"error":"0"}', '{"error":true}'];
    $fine = ['{"status":"ok"}', '{"error":0}', '{"error":[]}', '{}', '{"error":false}', '{"error":""}', '{"error":null}',
        '{"Status":"error"}', '{"Error":"x"}', '[]', 'null', 'ok', '', '{"status":"error"'];
    foreach ($refused as $b) {
        check($c->count('body:' . base64_encode($b)) === false, "refused: $b");
    }
    foreach ($fine as $b) {
        check($c->count('body:' . base64_encode($b === '' ? ' ' : $b)) === true, "not refused: $b");
    }
    $big = '{"pad":"' . str_repeat('x', 70000) . '","status":"error"}';
    check($c->count('body:' . base64_encode($big)) === true, 'a 70 KB answer with the error last is not read past 64 KiB');
});

echo ($checks - $failures) . '/' . $checks . " checks passed\n";
exit($failures === 0 ? 0 : 1);
