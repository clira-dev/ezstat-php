<?php
// 0.4.1: batching on by default, 10 s flush interval (1 s in fast mode, 'flush_interval' up to
// 30 s), each timed flush jittered by 'flush_jitter' (default 0.2; 0 = off; tests/jitter041.php
// covers the band), a batch of at most 1,000 points or 64 KiB. A local `php -S` engine mock
// (engine_router.php) only; nothing leaves the machine. Run: php tests/batching04.php
// (exit code 0 when every test passes)

require __DIR__ . '/../src/EzStat.php';

use EzStat\Client;

const KEY = 'loadtest-sdk04';
const IKEY_RE = '/^[A-Za-z0-9_-]{1,32}$/D';
$failures = 0;
$checks = 0;
$zstdCli = trim((string) shell_exec('command -v zstd')) !== '';

function check(bool $ok, string $what): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

/** Compresses with the zstd command, standing in for ext-zstd (not built here). */
class CliZstdClient extends Client
{
    protected function compressBody(string $data): ?string
    {
        $p = proc_open(['zstd', '-3', '-c', '-q'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        fwrite($pipes[0], $data);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);

        return $out;
    }
}

/** The monotonic clock under the test's control, so a flush interval is checked without waiting for it. */
class ClockClient extends Client
{
    public float $clock = 1000.0;

    protected function now(): float
    {
        return $this->clock;
    }
}

/** Put $n synthetic points (smaller than a real one, so the byte cap does not fire first) in the buffer. */
function fillBuffer(Client $c, int $n): void
{
    $class = new ReflectionClass(Client::class);
    $ikeyBytes = (int) $class->getConstant('IKEY_ITEM_BYTES');
    $buffer = new SplQueue();
    $times = new SplQueue();
    $bytes = 0;
    for ($i = 0; $i < $n; $i++) {
        $item = '{"s":"a","c":1,"t":1';
        $buffer->enqueue($item);
        $times->enqueue(0.0);
        $bytes += strlen($item) + $ikeyBytes;
    }
    foreach (['buffer' => $buffer, 'times' => $times, 'bufferBytes' => $bytes] as $name => $value) {
        $property = $class->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($c, $value);
    }
}

function engine(array $faults, callable $run): void
{
    $dir = sys_get_temp_dir() . '/ezstat-eng-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/faults.json', json_encode((object) $faults));
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
    fclose($sock);
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/engine_router.php'],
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
    try {
        $run("http://127.0.0.1:$port/api/ez", $dir);
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }
}

function seen(string $dir): array
{
    $out = [];
    foreach (file($dir . '/seen.jsonl', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $e = json_decode($line, true);
        $e['json'] = json_decode($e['text'], true);
        $out[] = $e;
    }
    return $out;
}

function stored(string $dir): array
{
    return json_decode((string) @file_get_contents($dir . '/stored.json'), true) ?: ['keys' => [], 'dups' => 0, 'values' => []];
}

// version, default on, opt-out
check(Client::VERSION === '0.4.2', 'version is 0.4.2');
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url]);
    check($c->count('a') && $c->count('b') && $c->value('c', 1.5), 'queued');
    check(!file_exists($dir . '/seen.jsonl'), 'nothing sent before a trigger');
    check($c->__debugInfo()['batch'] === true, 'batching is on by default');
    $c->close();
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'close sends the 3 points in one batch');
});
foreach (['batch', 'batching'] as $opt) {
    engine([], static function (string $url, string $dir) use ($opt): void {
        $c = new Client(KEY, 3, ['base_url' => $url, $opt => false]);
        $c->count('a');
        $c->value('b', 2);
        $s = seen($dir);
        check(count($s) === 2 && str_starts_with($s[0]['content_type'], 'application/x-www-form-urlencoded'), "$opt => false sends each point");
    });
}

// early flush (1,000 points or 64 KiB), the flush interval, explicit flush
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url]);
    for ($i = 0; $i < 1000; $i++) {
        $c->count('thousand');
    }
    $s = seen($dir);
    check(count($s) === 1, 'a full batch goes out at once, without waiting for the flush interval');
    $n = count($s[0]['json']['data']);
    check($n <= 1000 && strlen($s[0]['text']) <= 65536, "that batch holds at most 1,000 points and 64 KiB: $n points, " . strlen($s[0]['text']) . ' bytes');
    $c->close();
    $sizes = array_map(static fn ($e) => count($e['json']['data']), seen($dir));
    check(array_sum($sizes) === 1000, 'the rest goes out on close: ' . json_encode($sizes));
});
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url]);
    $name = str_repeat('k', 100);
    for ($i = 0; $i < 400; $i++) {
        $c->count($name);
    }
    $s = seen($dir);
    check(count($s) === 1, 'a batch that reaches 64 KiB goes out at once');
    check(strlen($s[0]['text']) <= 65536 && count($s[0]['json']['data']) < 400, 'the 64 KiB cap holds: ' . strlen($s[0]['text']) . ' bytes, ' . count($s[0]['json']['data']) . ' points');
    $c->close();
    $bodies = array_column(seen($dir), 'text');
    check(max(array_map('strlen', $bodies)) <= 65536, 'no body is larger than 64 KiB');
});

// The flush interval option, without a server: nothing is recorded, so nothing is sent.
$interval = static fn (array $o): float => (new Client(KEY, 1, $o))->__debugInfo()['flushInterval'];
check($interval([]) === 10.0, 'the default flush interval is 10 s');
check($interval(['fast' => true]) === 1.0, 'fast mode uses a 1 s flush interval');
check($interval(['flush_interval' => 2.5]) === 2.5, "'flush_interval' is honoured");
check($interval(['flush_interval' => '7.5']) === 7.5, "'flush_interval' takes a numeric string");
check($interval(['fast' => true, 'flush_interval' => 2.5]) === 2.5, 'an explicit flush interval wins over fast');
check($interval(['flush_interval' => 30]) === 30.0, '30 s is used as given');
check($interval(['flush_interval' => 60]) === 30.0, 'a flush interval above 30 s is clamped to 30 s');
check($interval(['flush_interval' => INF]) === 30.0, 'an endless flush interval is clamped to 30 s');
check($interval(['flush_interval' => NAN]) === 10.0, 'a flush interval that is not a number falls back to the default 10 s');
foreach ([0, -1, 'abc', [], true] as $bad) {
    check($interval(['flush_interval' => $bad]) === 10.0, 'flush_interval ' . json_encode($bad) . ' falls back to the default 10 s');
}
check($interval(['fast' => true, 'flush_interval' => 0]) === 10.0, 'an unusable flush interval still wins over fast and falls back to 10 s');

// The flush interval on the clock: with 'flush_jitter' => 0 the batch goes out when its oldest
// point has waited exactly the interval, with no jitter (tests/jitter041.php covers the band).
engine([], static function (string $url, string $dir): void {
    $c = new ClockClient(KEY, 3, ['base_url' => $url, 'flush_jitter' => 0]);
    check($c->__debugInfo()['flushInterval'] === 10.0, 'default: 10 s');
    $c->count('t');
    $c->clock = 1000.0 + 9.9;
    $c->count('t');
    check(!file_exists($dir . '/seen.jsonl'), 'default: nothing is sent after 9.9 s');
    $c->clock = 1000.0 + 10.0;
    $c->count('t');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'default: sent once the oldest point has waited 10 s, and not a moment later');
});
engine([], static function (string $url, string $dir): void {
    $c = new ClockClient(KEY, 3, ['base_url' => $url, 'fast' => true, 'flush_jitter' => 0]);
    check($c->__debugInfo()['flushInterval'] === 1.0, 'fast: 1 s');
    $c->count('f');
    $c->clock = 1000.0 + 0.9;
    $c->count('f');
    check(!file_exists($dir . '/seen.jsonl'), 'fast: nothing is sent after 0.9 s');
    $c->clock = 1000.0 + 1.0;
    $c->count('f');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'fast: sent once the oldest point has waited 1 s');
});
engine([], static function (string $url, string $dir): void {
    $c = new ClockClient(KEY, 3, ['base_url' => $url, 'flush_interval' => 2.5, 'flush_jitter' => 0]);
    $c->count('i');
    $c->clock = 1000.0 + 2.4;
    $c->count('i');
    check(!file_exists($dir . '/seen.jsonl'), "option: nothing is sent after 2.4 s of 2.5 s");
    $c->clock = 1000.0 + 2.5;
    $c->count('i');
    check(count(seen($dir)) === 1, 'option: sent once the oldest point has waited 2.5 s');
});
engine([], static function (string $url, string $dir): void {
    $c = new ClockClient(KEY, 3, ['base_url' => $url, 'flush_interval' => 60, 'flush_jitter' => 0]);
    $c->count('c');
    $c->clock = 1000.0 + 29.9;
    $c->count('c');
    check(!file_exists($dir . '/seen.jsonl'), 'clamped: nothing is sent after 29.9 s');
    $c->clock = 1000.0 + 30.0;
    $c->count('c');
    check(count(seen($dir)) === 1, 'clamped: sent once the oldest point has waited 30 s');
});

// The same two intervals in real time, with the default jitter on: the bounds are wide enough
// for the +-20% band (0.48-0.72 s of 0.6 s, 0.8-1.2 s of 1 s).
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url, 'flush_interval' => 0.6]);
    $c->count('timer');
    usleep(300000);
    $c->count('timer');
    check(!file_exists($dir . '/seen.jsonl'), 'not sent before the flush interval');
    usleep(500000);
    $c->count('timer');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'a batch is due when its oldest point has waited the flush interval');
});
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url, 'fast' => true]);
    $c->count('fast');
    usleep(300000);
    $c->count('fast');
    check(!file_exists($dir . '/seen.jsonl'), 'fast mode: not sent after 0.3 s');
    usleep(1200000);
    $c->count('fast');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'fast mode: sent after about 1 s');
});
// An explicit 2 s interval with 'flush_jitter' => 0 waits exactly 2 s, as 0.4.0 did
// (tests/jitter041.php covers the jittered band of the interval in use).
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url, 'flush_interval' => 2, 'flush_jitter' => 0]);
    $c->count('timer');
    usleep(1200000);
    $c->count('timer');
    check(!file_exists($dir . '/seen.jsonl'), 'not sent before 2 s');
    usleep(900000);
    $c->count('timer');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'a batch is due when its oldest point is 2 s old');
});
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url]);
    for ($i = 0; $i < 5; $i++) {
        $c->count('f');
    }
    $c->flush();
    check(count(seen($dir)) === 1 && $c->stats()['sent'] === 5, 'flush sends now');
});
// process exit: a script that records points and ends without flush() or close() still sends
engine([], static function (string $url, string $dir): void {
    $script = sys_get_temp_dir() . '/ezstat-exit-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($script, "<?php\nrequire '" . __DIR__ . "/../src/EzStat.php';\n"
        . '$c = new EzStat\Client(' . var_export(KEY, true) . ', 3, [' . var_export('base_url', true) . ' => ' . var_export($url, true) . "]);\n"
        . "\$c->count('exit');\n\$c->count('exit2');\n");
    shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
    @unlink($script);
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 2, 'the end of the script sends what is waiting');
});

// The 1,000-point cap. A real point is at least ~80 bytes with its ikey, so 64 KiB normally
// fills first (as intended); the cap itself is checked on points small enough for it to bind.
$class = new ReflectionClass(Client::class);
check($class->getConstant('MAX_BATCH_POINTS') === 1000, 'a batch holds at most 1,000 points');
$cap = new Client(KEY, 1, ['base_url' => 'http://127.0.0.1:1/api/ez']);
$full = new ReflectionMethod(Client::class, 'fullBatchReady');
$take = new ReflectionMethod(Client::class, 'takeBatch');
$full->setAccessible(true);
$take->setAccessible(true);
fillBuffer($cap, 999);
check($full->invoke($cap) === false, '999 waiting points are not a full batch');
fillBuffer($cap, 1000);
check($full->invoke($cap) === true, '1,000 waiting points are a full batch: it is sent at once');
fillBuffer($cap, 1200);
$batch = $take->invoke($cap);
check($batch['n'] === 1000, 'a batch takes at most 1,000 points: ' . $batch['n']);
check(strlen($batch['body']) <= 65536, 'the 1,000-point batch still fits in 64 KiB: ' . strlen($batch['body']) . ' bytes');
check($cap->__debugInfo()['waiting'] === 200, 'the other 200 points stay queued: ' . $cap->__debugInfo()['waiting']);
fillBuffer($cap, 0);
unset($cap);

// split
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url]);
    for ($i = 0; $i < 2500; $i++) {
        $c->value('split', $i);
    }
    $c->close();
    $s = seen($dir);
    $sizes = array_map(static fn ($e) => count($e['json']['data']), $s);
    check(array_sum($sizes) === 2500 && max($sizes) <= 1000, '2,500 points go out in batches of at most 1,000: ' . json_encode($sizes));
    check(max(array_map('strlen', array_column($s, 'text'))) <= 65536, 'and no body is larger than 64 KiB');
    check($c->stats()['sent'] === 2500 && $c->stats()['failed'] === 0, 'every point sent: ' . json_encode($c->stats()));
});

// compression threshold and fallback
if ($zstdCli) {
    engine([], static function (string $url, string $dir): void {
        $c = new CliZstdClient(KEY, 3, ['base_url' => $url]);
        for ($i = 0; $i < 9; $i++) {
            $c->count('nine');
        }
        $c->flush();
        for ($i = 0; $i < 10; $i++) {
            $c->count('ten');
        }
        $c->flush();
        $s = seen($dir);
        check($s[0]['encoding'] === '', '9 points go plain');
        check($s[1]['encoding'] === 'zstd' && count($s[1]['json']['data']) === 10, '10 points are compressed');
    });
    engine([], static function (string $url, string $dir): void {
        $c = new CliZstdClient(KEY, 3, ['base_url' => $url, 'compress' => false]);
        for ($i = 0; $i < 20; $i++) {
            $c->count('plain');
        }
        $c->flush();
        check(seen($dir)[0]['encoding'] === '', "'compress' => false never compresses");
    });
    foreach ([415, 400] as $code) {
        engine(['*' => "zstd:status:$code"], static function (string $url, string $dir) use ($code): void {
            $c = new CliZstdClient(KEY, 3, ['base_url' => $url]);
            for ($i = 0; $i < 12; $i++) {
                $c->count('fb');
            }
            $c->flush();
            for ($i = 0; $i < 12; $i++) {
                $c->count('fb2');
            }
            $c->flush();
            $s = seen($dir);
            check(count($s) === 3, "$code: zstd, then plain twice");
            check($s[0]['encoding'] === 'zstd' && $s[1]['encoding'] === '' && $s[0]['text'] === $s[1]['text'], "$code: the same JSON goes again plain");
            check($s[2]['encoding'] === '', "$code: compression stays off");
            check($c->stats()['sent'] === 24 && count(stored($dir)['keys']) === 24, "$code: every point stored");
        });
    }
} else {
    fwrite(STDERR, "SKIP: zstd command not installed\n");
}
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url, 'batch' => false]);
    $c->count('one');
    check(seen($dir)[0]['encoding'] === '', 'a single point is never compressed');
});

// retry classification
foreach ([502, 504] as $code) {
    engine(['1' => "status:$code"], static function (string $url, string $dir) use ($code): void {
        $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
        $c->count('r');
        $c->flush();
        check(count(seen($dir)) === 2 && $c->stats()['sent'] === 1, "$code without Retry-After is retried");
    });
}
foreach ([429, 503] as $code) {
    engine(['1' => "status:$code:ra1"], static function (string $url, string $dir) use ($code): void {
        $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
        $c->count('r');
        $c->flush();
        check(count(seen($dir)) === 2 && $c->stats()['sent'] === 1 && count(stored($dir)['keys']) === 1, "$code with Retry-After: 1 is retried and then stored");
    });
    engine(['1' => "status:$code"], static function (string $url, string $dir) use ($code): void {
        $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
        $c->count('r');
        $c->count('r2');
        $c->flush();
        $st = $c->stats();
        check(count(seen($dir)) === 2 && $st['sent'] === 2 && $st['failed'] === 0 && count(stored($dir)['keys']) === 2, "$code without Retry-After is retried, then stored exactly once " . json_encode($st));
    });
    foreach (['' => 'without', ':ra0' => 'with'] as $ra => $word) {
        engine(['*' => "status:$code$ra:dnr"], static function (string $url, string $dir) use ($code, $word): void {
            $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
            $c->count('r');
            $c->flush();
            check(count(seen($dir)) === 1 && $c->stats()['failed'] === 1, "$code body 'do not retry' $word Retry-After is final");
        });
    }
}
engine(['*' => 'status:502:ra0:dnr'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
    $c->count('r');
    $c->flush();
    check(count(seen($dir)) === 1 && $c->stats()['failed'] === 1, "502 with a 'do not retry' body is final");
});
foreach ([400, 401, 403, 404, 409, 413, 422] as $code) {
    engine(['*' => "status:$code"], static function (string $url, string $dir) use ($code): void {
        $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
        $c->count('r');
        $c->flush();
        check(count(seen($dir)) === 1 && $c->stats()['failed'] === 1, "$code is not retried");
    });
}
engine(['1' => 'store_hang'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 1, ['base_url' => $url, 'backoff_base' => 0.01]);
    for ($i = 0; $i < 4; $i++) {
        $c->count('hang');
    }
    $c->flush();
    usleep(1500000);
    $c->flush();
    $st = stored($dir);
    check(count(seen($dir)) === 2, 'a timeout after sending is retried');
    check(count($st['keys']) === 4 && $st['dups'] === 4, 'the copy is recognised by its ikeys (stored 4, dups dropped 4)');
});
engine(['1' => 'status:429:ra1'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01]);
    $c->count('ra');
    $c->flush();
    $s = seen($dir);
    $gap = count($s) === 2 ? $s[1]['at'] - $s[0]['at'] : 0;
    check($gap >= 1.0 && $gap < 2.5, 'Retry-After is honoured: ' . $gap);
});
engine(['*' => 'status:502'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01, 'max_tries' => 4]);
    $c->count('cap');
    $c->flush();
    check(count(seen($dir)) === 4 && $c->stats()['failed'] === 1, 'max_tries caps the tries');
});
engine(['*' => 'status:503:ra0'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.005]);
    $c->count('cap5');
    $c->flush();
    check(count(seen($dir)) === 5, 'default is 5 tries');
});
check(abs(Client::backoffSeconds(1, 0.0) - 0.5) < 1e-9 && abs(Client::backoffSeconds(1, 1.0) - 1.0) < 1e-9, 'backoff 1st retry 0.5..1 s');
check(abs(Client::backoffSeconds(3, 1.0) - 4.0) < 1e-9, 'backoff doubles');
check(abs(Client::backoffSeconds(30, 1.0) - 30.0) < 1e-9 && abs(Client::backoffSeconds(30, 0.0) - 15.0) < 1e-9, 'backoff capped at 30 s');

// ikeys and token
engine(['1' => 'status:503:ra0', '2' => 'status:503:ra0'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01]);
    for ($i = 0; $i < 30; $i++) {
        $c->value('ik', $i);
    }
    $c->flush();
    $s = seen($dir);
    check(count($s) === 3 && count(array_unique(array_column($s, 'text'))) === 1, 'every try sends the same JSON');
    $token = $s[0]['json']['batch'];
    check(preg_match('/^[0-9a-f]{32}:[1-9][0-9]*$/D', $token) === 1, 'token format');
    check(count(array_filter($s, static fn ($e) => $e['batch_id'] === $token)) === 3, 'X-Ez-Batch-Id header is the token');
    $ikeys = array_column($s[0]['json']['data'], 'ikey');
    check(count(array_unique($ikeys)) === 30, 'one ikey per point');
    check(count(array_filter($ikeys, static fn ($k) => preg_match(IKEY_RE, $k) === 1)) === 30, 'ikeys are valid');
    check(count(array_filter($s[0]['json']['data'], static fn ($p) => is_int($p['t'] ?? null))) === 30, 'every point carries t');
    for ($i = 0; $i < 5; $i++) {
        $c->count('next');
    }
    $c->flush();
    $s = seen($dir);
    [$a, $seqA] = explode(':', $token);
    [$b, $seqB] = explode(':', end($s)['json']['batch']);
    check($a === $b && (int) $seqB === (int) $seqA + 1, 'next batch: same sender, next sequence');
    $copy = clone $c;
    $copy->count('copy');
    $copy->flush();
    $s = seen($dir);
    check(explode(':', end($s)['json']['batch'])[0] !== $a, 'a clone has its own sender id');
});
check(Client::batchIkey('abcdefghijklmnop', 35, 99) === 'abcdefghijklmnopz-99', 'batchIkey');
check(strlen(Client::batchIkey('abcdefghijklmnop', 2 ** 53 - 1, 999)) <= 32, 'longest ikey fits 32');

// t: the second the point was recorded, kept in the batch and unchanged on a retry
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url]);
    $before = time();
    $c->count('t1');
    usleep(1100000);
    $c->count('t2');
    $c->flush();
    $points = seen($dir)[0]['json']['data'];
    $ts = array_column($points, 't');
    check(count($ts) === 2 && $ts[0] >= $before && $ts[1] - $ts[0] >= 1 && $ts[1] <= time(), 'each point keeps the second it was recorded, not the one it was sent in: ' . json_encode($ts));
});
engine(['1' => 'status:503:ra0'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01]);
    $c->count('rt');
    $c->flush();
    $s = seen($dir);
    $ts = array_map(static fn ($e) => array_column($e['json']['data'], 't'), $s);
    check(count($s) === 2 && $s[0]['text'] === $s[1]['text'] && $ts[0] === $ts[1] && is_int($ts[0][0]), 'a retry resends the same t: ' . json_encode($ts));
});

// overflow
$calls = [];
$c = new Client(KEY, 1, ['base_url' => 'http://127.0.0.1:1/api/ez', 'backoff_base' => 30.0,
    'on_drop' => static function (int $n, int $total) use (&$calls): void { $calls[] = [$n, $total]; }]);
for ($i = 0; $i < 10050; $i++) {
    $c->count('flood');
}
check($c->dropped() === 50, 'overflow drops the oldest and counts them: ' . $c->dropped());
check(array_sum(array_column($calls, 0)) === 50 && end($calls)[1] === 50, 'on_drop gets every drop and the total');
check($c->stats()['dropped'] === 50, 'stats dropped');
unset($c);

// integration: partial 503s and missing answers, no duplicates stored, all points delivered
$faults = [];
for ($n = 1; $n <= 80; $n++) {
    if ($n % 3 === 0) {
        $faults[(string) $n] = 'partial503';
    } elseif ($n % 7 === 0) {
        $faults[(string) $n] = 'store_hang';
    }
}
engine($faults, static function (string $url, string $dir): void {
    $c = new Client(KEY, 1, ['base_url' => $url, 'backoff_base' => 0.01]);
    $offered = 1234;
    for ($i = 0; $i < $offered; $i++) {
        $c->value('int' . ($i % 5), $i);
        if ($i % 100 === 99) {
            // Keep the requests coming: a batch now waits for 1,000 points or 64 KiB.
            $c->flush();
        }
    }
    for ($k = 0; $k < 20 && $c->stats()['sent'] < $offered; $k++) {
        $c->flush();
    }
    $c->close();
    $st = stored($dir);
    $values = $st['values'];
    sort($values);
    check($c->stats()['sent'] === $offered && $c->stats()['failed'] === 0, 'acked == offered: ' . json_encode($c->stats()));
    check(count($st['keys']) === $offered, 'stored == offered: ' . count($st['keys']));
    check($st['dups'] > 0, 'faults did cause resends');
    check($values === range(0, $offered - 1), 'every point stored, none stored twice');
});

// A large batch that the engine stored half of before answering 503: the retry is recognised
// by its ikeys, so nothing is stored twice.
engine(['1' => 'partial503'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 3, ['base_url' => $url, 'backoff_base' => 0.01]);
    for ($i = 0; $i < 1000; $i++) {
        $c->value('big', $i);
    }
    $c->close();
    $s = seen($dir);
    $st = stored($dir);
    $values = $st['values'];
    sort($values);
    check(count($s) >= 2 && count($s[0]['json']['data']) > 500 && count($s[0]['json']['data']) <= 1000, 'a large batch is retried whole: ' . count($s[0]['json']['data']) . ' points');
    check($s[0]['text'] === $s[1]['text'], 'the retry sends the same bytes');
    check(count($st['keys']) === 1000 && $st['dups'] > 0, 'the partly stored batch is stored once: ' . count($st['keys']) . ' keys, ' . $st['dups'] . ' dups');
    check($values === range(0, 999), 'every point stored, none stored twice');
    check($c->stats()['sent'] === 1000 && $c->stats()['failed'] === 0, 'every point acked: ' . json_encode($c->stats()));
});

// MUST 3: adaptive batch cap
engine(['*' => 'big429'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01]);
    check($c->batchPointsCap() === 1000, 'the cap starts at 1,000');
    $t0 = time();
    for ($i = 0; $i < 500; $i++) {
        $c->value('cap', $i);
    }
    $c->flush();
    $st = stored($dir);
    $values = $st['values'];
    sort($values);
    $s = seen($dir);
    $accepted = array_filter($s, static fn ($e) => count($e['json']['data']) <= 100);
    check($values === range(0, 499) && $st['dups'] === 0, 'all 500 points stored exactly once');
    check($c->stats()['failed'] === 0 && $c->stats()['dropped'] === 0 && $c->stats()['sent'] === 500, 'none failed or dropped: ' . json_encode($c->stats()));
    check($c->batchPointsCap() === 100, 'the cap is 100 after the 429');
    check(count($accepted) === 5 && count($s) === count($accepted) + 1, 'one refused big batch, then batches of at most 100: ' . count($s));
    $ts = [];
    foreach ($accepted as $e) {
        foreach ($e['json']['data'] as $p) {
            $ts[] = $p['t'];
        }
    }
    check(count($ts) === 500 && min($ts) >= $t0 && max($ts) <= time(), 't preserved');
    $tokens = array_unique(array_column($s, 'batch_id'));
    check(count($tokens) === count($s), 'new batch tokens');
    $c->value('after', 1);
    $c->flush();
    check($c->batchPointsCap() === 100, 'the cap is sticky');
});
engine([], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url]);
    for ($i = 0; $i < 300; $i++) {
        $c->count('ok');
    }
    $c->flush();
    check($c->batchPointsCap() === 1000, 'no 429: the cap stays 1,000');
});
engine(['*' => 'status:429:ra0'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01, 'max_tries' => 3]);
    for ($i = 0; $i < 100; $i++) {
        $c->count('exact');
    }
    $c->flush();
    $s = seen($dir);
    check($c->batchPointsCap() === 1000, 'a 429 for exactly 100 points does not lower the cap');
    check(count($s) === 3 && count(array_unique(array_column($s, 'text'))) === 1, 'it is retried with the same bytes');
});

// Ruling: bare 429/503 are retried, and after the last try the points go back into the buffer
foreach ([503, 429] as $code) {
    engine(['*' => "status:$code"], static function (string $url, string $dir) use ($code): void {
        $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01]);
        $t0 = time();
        for ($i = 0; $i < 20; $i++) {
            $c->value('rq', $i);
        }
        $c->flush();
        $s = seen($dir);
        $st = $c->stats();
        check(count($s) === 5 && count(array_unique(array_column($s, 'text'))) === 1, "bare $code: 5 tries with the same bytes");
        check($st['failed'] === 0 && $st['sent'] === 0 && $st['dropped'] === 0, "bare $code exhausted: not failed, not sent, not dropped " . json_encode($st));
        file_put_contents($dir . '/faults.json', '{}');
        $c->flush();
        $stored = stored($dir);
        $values = $stored['values'];
        sort($values);
        $s = seen($dir);
        $ts = array_column(end($s)['json']['data'], 't');
        check($values === range(0, 19) && $stored['dups'] === 0, "bare $code: stored exactly once after recovery");
        check(count($ts) === 20 && min($ts) >= $t0 && max($ts) <= time(), 'the requeued points keep their t');
        check(array_column(end($s)['json']['data'], 'value') === range(0, 19), 'original order');
        check($c->stats()['sent'] === 20 && $c->stats()['failed'] === 0, 'sent after recovery ' . json_encode($c->stats()));
    });
}
// no retry storm: the waits grow, and after the requeue nothing is sent until the wait is over
engine(['*' => 'status:503'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.05]);
    $c->count('storm');
    $c->flush();
    $s = seen($dir);
    $gaps = [];
    for ($i = 1; $i < count($s); $i++) {
        $gaps[] = $s[$i]['at'] - $s[$i - 1]['at'];
    }
    $grow = count($gaps) === 4;
    for ($i = 1; $i < count($gaps); $i++) {
        $grow = $grow && $gaps[$i] >= $gaps[$i - 1] * 0.9;
    }
    check(count($s) === 5 && $grow, 'the waits grow: ' . json_encode($gaps));
    $until = microtime(true) + 0.25;
    while (microtime(true) < $until) {
        $c->count('more');
        usleep(10000);
    }
    check(count(seen($dir)) === 5, 'no request while the shared wait runs: ' . count(seen($dir)));
});
// overflow: the requeue drops only the oldest points and counts them
class OverflowClient extends Client
{
    public bool $added = false;

    protected function sleepFor(float $seconds): void
    {
        if (!$this->added) {
            $this->added = true;
            for ($i = 0; $i < 50; $i++) {
                $this->count('late');
            }
        }
        parent::sleepFor(min($seconds, 0.01));
    }
}
engine(['*' => 'status:503'], static function (string $url, string $dir): void {
    $calls = [];
    $c = new OverflowClient(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.001, 'max_tries' => 3,
        'on_drop' => static function (int $n, int $total) use (&$calls): void { $calls[] = [$n, $total]; }]);
    fillBuffer($c, 10000);
    $c->flush();
    $st = $c->stats();
    check($st['dropped'] === 50 && $st['failed'] === 0 && $st['sent'] === 0, 'requeue overflow: 50 oldest dropped, none failed ' . json_encode($st));
    check(array_sum(array_column($calls, 0)) === 50, 'on_drop called for the requeue drops');
    check(count(seen($dir)) === 3, 'tries: ' . count(seen($dir)));
});
// 503 with Retry-After still honoured: not requeued, counted failed after the tries
engine(['*' => 'status:503:ra0'], static function (string $url, string $dir): void {
    $c = new Client(KEY, 5, ['base_url' => $url, 'backoff_base' => 0.01]);
    $c->count('ra');
    $c->flush();
    check(count(seen($dir)) === 5 && $c->stats()['failed'] === 1, '503 with Retry-After is retried, then failed');
});

echo "$checks checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
