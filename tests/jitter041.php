<?php
// 0.4.1 flush jitter: each timed flush waits the flush interval in use (10 s by default, 1 s in
// fast mode) x U(1 - j, 1 + j), j = 'flush_jitter' (default 0.2), drawn again for every flush; 0
// turns it off; size-triggered flushes never wait. The draw's source and the clock are
// injectable: JitterClient overrides flushRandom() and now(). A local `php -S` engine mock
// (engine_router.php) only; nothing leaves the machine.
// Run: php tests/jitter041.php   (exit code 0 when every check passes)

require __DIR__ . '/../src/EzStat.php';

use EzStat\Client;

const KEY = 'loadtest-sdk041';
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

/** A client whose flush draws and clock the test sets: now() is the real clock plus $skew. */
class JitterClient extends Client
{
    /** @var array<int, float> Played in turn, the last one repeated; empty: the real source. */
    public array $values = [];
    /** @var array<int, float> */
    public array $draws = [];
    public float $skew = 0.0;

    protected function flushRandom(): float
    {
        if ($this->values === []) {
            return parent::flushRandom();
        }
        $r = count($this->values) > 1 ? array_shift($this->values) : $this->values[0];
        $this->draws[] = $r;

        return $r;
    }

    protected function now(): float
    {
        return parent::now() + $this->skew;
    }

    /** The drawn wait of the next timed flush (private in Client). */
    public function wait(): float
    {
        $m = new \ReflectionMethod(Client::class, 'nextFlushWait');
        if (PHP_VERSION_ID < 80100) {
            $m->setAccessible(true);
        }

        return $m->invoke($this);
    }
}

function jitterOf(Client $c): float
{
    $p = new \ReflectionProperty(Client::class, 'flushJitter');
    if (PHP_VERSION_ID < 80100) {
        $p->setAccessible(true);
    }

    return $p->getValue($c);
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

$near = static fn (float $a, float $b): bool => abs($a - $b) < 1e-12;

// version, constants, defaults
check(Client::VERSION === '0.4.1', 'version is 0.4.1');
check(Client::FLUSH_JITTER === 0.2 && Client::MAX_FLUSH_JITTER === 0.5, 'jitter constants are 0.2 and 0.5');
check(jitterOf(new Client(KEY)) === 0.2, 'flush_jitter defaults to 0.2');
check(jitterOf(new Client(KEY, 5, ['flush_jitter' => 0])) === 0.0, 'flush_jitter 0 is kept');
check(jitterOf(new Client(KEY, 5, ['flush_jitter' => 0.1])) === 0.1, 'flush_jitter 0.1 is kept');

// clamp: 0..0.5; not a finite number gives the default
check(Client::flushJitterOption(0.9) === 0.5, 'clamp 0.9 to 0.5');
check(Client::flushJitterOption(0.5) === 0.5, '0.5 stays');
check(Client::flushJitterOption(-1) === 0.0, 'clamp -1 to 0');
check(Client::flushJitterOption(0) === 0.0, '0 stays');
check(Client::flushJitterOption(0.35) === 0.35, '0.35 stays');
check(Client::flushJitterOption('0.3') === 0.3, 'a numeric string is read as a number');
check(Client::flushJitterOption('0') === 0.0, "'0' turns it off");
foreach ([null, NAN, INF, -INF, true, false, [], 'abc'] as $bad) {
    check(Client::flushJitterOption($bad) === 0.2, 'not a finite number gives 0.2: ' . var_export($bad, true));
}
check(jitterOf(new Client(KEY, 5, ['flush_jitter' => 2])) === 0.5, 'option 2 is clamped to 0.5');
check(jitterOf(new Client(KEY, 5, ['flush_jitter' => -0.3])) === 0.0, 'option -0.3 is clamped to 0');
check(jitterOf(new Client(KEY, 5, ['flush_jitter' => 'x'])) === 0.2, "option 'x' gives the default");

// range: the default 10 s interval x [0.8, 1.2]
check($near(Client::flushWait(10.0, 0.2, 0.0), 8.0), 'r=0 gives 8 s');
check($near(Client::flushWait(10.0, 0.2, 0.5), 10.0), 'r=0.5 gives 10 s');
$top = Client::flushWait(10.0, 0.2, 1 - 2 ** -53);
check($top > 11.99999 && $top <= 12.0, "r~1 gives 12 s: $top");
check($near(Client::flushWait(10.0, 0.2, -5.0), 8.0), 'r below 0 is clamped');
check($near(Client::flushWait(10.0, 0.2, 7.0), 12.0), 'r above 1 is clamped');
check($near(Client::flushWait(10.0, 0.2, NAN), 10.0), 'r NAN gives the interval');
check($near(Client::flushWait(10.0, 0.9, 0.0), 5.0), 'jitter 0.9 acts as 0.5');
mt_srand(41);
$min = INF;
$max = -INF;
for ($i = 0; $i < 20000; $i++) {
    $w = Client::flushWait(10.0, Client::FLUSH_JITTER, mt_rand() / (mt_getrandmax() + 1));
    $min = min($min, $w);
    $max = max($max, $w);
}
check($min >= 8.0 && $max <= 12.0, "20,000 waits within 8..12 s: $min..$max");
check($min < 8.05 && $max > 11.95, "the whole band is used: $min..$max");

// mean near the interval (seeded mt_rand and random_int)
foreach (['seeded' => static fn (): float => mt_rand() / (mt_getrandmax() + 1), 'random_int' => static fn (): float => random_int(0, mt_getrandmax()) / (mt_getrandmax() + 1)] as $name => $src) {
    mt_srand(7);
    $sum = 0.0;
    for ($i = 0; $i < 20000; $i++) {
        $sum += Client::flushWait(10.0, 0.2, $src());
    }
    $mean = $sum / 20000;
    // sd of U(8, 12) is 1.155 s; the sd of a 20,000-draw mean is 0.0082 s.
    check(abs($mean - 10.0) < 0.1, "$name: mean $mean is near 10 s");
}

// the jitter applies to the interval in use: fast mode, an explicit interval, the 30 s clamp
$c = new JitterClient(KEY, 5, ['fast' => true]);
$c->values = [0.0];
check(abs($c->wait() - 0.8) < 1e-12, 'fast mode: r=0 draws 0.8 s');
$c = new JitterClient(KEY, 5, ['fast' => true]);
$c->values = [1 - 2 ** -53];
check($c->wait() > 1.19999 && $c->wait() <= 1.2, 'fast mode: r~1 draws 1.2 s');
$c = new JitterClient(KEY, 5, ['flush_interval' => 2.5]);
$c->values = [0.5];
check($c->wait() === 2.5, "'flush_interval' 2.5 with r=0.5 draws 2.5 s");
$c = new JitterClient(KEY, 5, ['flush_interval' => 60]); // clamped to 30 s
$c->values = [1 - 2 ** -53];
$w = $c->wait();
check($w > 35.99 && $w <= 36.0, "the jittered wait is not clamped: a 30 s interval may wait up to 36 s: $w");

// 0 disables
foreach ([0.0, 0.25, 0.5, 0.999] as $r) {
    check(Client::flushWait(10.0, 0, $r) === 10.0, "jitter 0, r=$r gives exactly 10 s");
}
$c = new JitterClient(KEY, 5, ['flush_jitter' => 0]);
$c->values = [0.0]; // 8 s with jitter on
check($c->wait() === 10.0, 'a client with flush_jitter 0 waits exactly the 10 s interval');

// clients started together get different waits
$waits = [];
for ($i = 0; $i < 50; $i++) {
    $waits[] = (new JitterClient(KEY))->wait();
}
check(count(array_unique(array_map(static fn (float $w): string => sprintf('%.9f', $w), $waits))) > 40, 'clients started together get different waits');
check(min($waits) >= 8.0 && max($waits) <= 12.0, 'and every one is within 8..12 s');

// a clone draws its own wait
$a = new JitterClient(KEY);
$a->values = [0.0];
$wa = $a->wait();
$b = clone $a;
$b->values = [0.999];
check(abs($wa - 8.0) < 1e-12 && $b->wait() > 11.95, 'a clone draws its own wait');

// the wait is drawn again for every flush, not once per process
engine([], static function (string $url, string $dir): void {
    $c = new JitterClient(KEY, 3, ['base_url' => $url]);
    $c->values = [0.0, 0.5, 0.75, 0.25];
    $waits = [];
    for ($i = 0; $i < 4; $i++) {
        $c->count("d$i");
        $w = $c->wait();
        check($w === $c->wait(), "flush $i: the wait is stable until the batch is taken");
        $waits[] = round($w, 9);
        $c->flush();
    }
    check($waits === [8.0, 10.0, 11.0, 9.0], 'one new wait per flush: ' . json_encode($waits));
    check(count($c->draws) === 4, 'one draw per flush: ' . count($c->draws));
    check(count(seen($dir)) === 4, 'four flushes sent four batches');
    $c->close();
});

// the timed flush follows the drawn wait (injected clock: no real waiting)
engine([], static function (string $url, string $dir): void {
    $c = new JitterClient(KEY, 3, ['base_url' => $url]);
    $c->values = [0.0]; // 8 s
    $c->count('early');
    $c->skew = 7.75;
    $c->count('early');
    check(!file_exists($dir . '/seen.jsonl'), 'low draw: not due at 7.75 s');
    $c->skew = 8.25;
    $c->count('early');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'low draw: due by 8.25 s, before the 10 s interval');
    $c->close();
});
engine([], static function (string $url, string $dir): void {
    $c = new JitterClient(KEY, 3, ['base_url' => $url]);
    $c->values = [0.99]; // 11.96 s
    $c->count('late');
    $c->skew = 11.5;
    $c->count('late');
    check(!file_exists($dir . '/seen.jsonl'), 'high draw: not due at 11.5 s (the interval alone would have sent at 10 s)');
    $c->skew = 12.2;
    $c->count('late');
    $s = seen($dir);
    check(count($s) === 1 && count($s[0]['json']['data']) === 3, 'high draw: due by 12.2 s');
    $c->close();
});

// size flush unchanged
engine([], static function (string $url, string $dir): void {
    $c = new JitterClient(KEY, 3, ['base_url' => $url, 'flush_jitter' => 0.5, 'compress' => false]);
    $c->values = [0.999]; // a 15 s timed wait
    for ($i = 0; $i < 1000; $i++) {
        $c->count('s' . $i);
    }
    $s = seen($dir);
    check(count($s) === 1, 'a full batch (1,000 points or 64 KiB) goes out at once whatever the drawn wait');
    check(count($s[0]['json']['data']) <= 1000 && strlen($s[0]['text']) <= 65536, 'that batch holds at most 1,000 points and 64 KiB: ' . count($s[0]['json']['data']) . ' points, ' . strlen($s[0]['text']) . ' bytes');
    $c->close();
});

echo "$checks checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
