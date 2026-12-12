<?php
/**
 * EzStat PHP SDK - Simple stat tracking for your PHP apps.
 */

namespace EzStat;

/**
 * Client for tracking stats with EzStat.
 */
class Client
{
    /** SDK version, sent in the User-Agent of every request. */
    public const VERSION = '0.4.2';

    // Batching bounds. A batch request carries at most 1000 points and at most 64 KiB of JSON
    // (the server takes 1000 points or 1,000,000 bytes per request).
    private const MAX_BATCH_POINTS = 1000;
    private const MAX_BATCH_BYTES = 65536;
    // A batch is due when its oldest point has waited this many seconds, spread by the flush
    // jitter.
    private const FLUSH_INTERVAL = 10.0;
    // Fast mode ('fast' => true): the flush interval when no 'flush_interval' option is given.
    private const FAST_FLUSH_INTERVAL = 1.0;
    // The longest flush interval used; a longer one asked for is clamped to this.
    private const MAX_FLUSH_INTERVAL = 30.0;
    /**
     * Default 'flush_jitter': a timed flush waits the interval in use times a factor drawn from
     * [1 - j, 1 + j] (0.8 to 1.2), drawn again for every flush, so clients started together do
     * not flush in lockstep. 0 turns it off; larger values are capped at MAX_FLUSH_JITTER.
     */
    public const FLUSH_JITTER = 0.2;
    public const MAX_FLUSH_JITTER = 0.5;
    // Points waiting to be sent, the batch being retried included.
    private const MAX_BUFFER_POINTS = 10000;
    // Attempts per batch, the first one included. Retries back off exponentially with jitter.
    private const MAX_TRIES = 5;
    private const BACKOFF_BASE = 0.5;
    private const BACKOFF_MAX = 30.0;
    // A batch of this many points or more is zstd-compressed (level 3); smaller ones never are.
    private const COMPRESS_MIN_POINTS = 10;
    private const ZSTD_LEVEL = 3;
    private const MAX_COMPRESSED_BYTES = 262144;
    // What one point's ikey and closing brace add at most, and what the batch token adds.
    private const IKEY_ITEM_BYTES = 42;
    private const TOKEN_BYTES = 69;
    // Seconds to wait before trying again after the connection could not be opened.
    private const CONNECT_RETRY_WAIT = 1.0;
    // Longest Retry-After honoured, in seconds; a larger value is treated as this.
    private const MAX_RETRY_AFTER = 300;
    // A connection idle for longer than this many seconds is replaced before the next batch.
    private const KEEPALIVE_IDLE = 30.0;
    /** Single points (batching off): an idle connection is closed after this, before a server's own idle limit. */
    private const POINT_IDLE = 15.0;

    /** @var \WeakMap<Client, bool>|null Every live batching client, held weakly. */
    private static ?\WeakMap $live = null;
    /** True once the one end-of-script hook of the process has been registered. */
    private static bool $shutdownHookRegistered = false;
    private const MAX_STAT_NAME_LENGTH = 128;
    private const MAX_ABS_NUMBER = 1e15;
    private const BATCH_SUFFIX = ']}';

    private const ACCEPTED = 'accepted';
    private const RETRY_AFTER = 'retry_after';
    private const CONNECT_FAIL = 'connect_fail';
    private const FAILED = 'failed';
    private const RETRY = 'retry';
    private const ENCODING = 'encoding';

    // The whitespace the server's trim removes from both ends of a stat name,
    // as PCRE code points for a pattern with the /u modifier.
    private const TRIM_CLASS = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    private string $apiKey;
    private int $timeout;
    private string $baseUrl;

    private bool $batch = false;
    /** Seconds the oldest waiting point may wait before its batch is due. */
    private float $flushInterval = self::FLUSH_INTERVAL;
    /** @var callable|null */
    private $logger = null;
    /** True while the logger is running: a log line raised from inside it is dropped. */
    private bool $logging = false;
    private int $sent = 0;
    private int $failed = 0;
    private int $dropped = 0;

    // Batch mode state.
    private ?\SplQueue $buffer = null;
    /** Monotonic time each buffered point was recorded, in the same order as $buffer. */
    private ?\SplQueue $times = null;
    private bool $compress = true;
    private int $maxTries = self::MAX_TRIES;
    private float $backoffBase = self::BACKOFF_BASE;
    /** @var callable|null */
    private $onDrop = null;
    private float $flushJitter = self::FLUSH_JITTER;
    /** The wait of the next timed flush, drawn when first needed after the last batch was taken. */
    private ?float $flushWait = null;
    private string $sender = '';
    private string $ikeyPrefix = '';
    private int $batchSeq = 0;
    /** Most points in one batch: 1,000, lowered to 100 for good after a 429 with Retry-After on a bigger batch. */
    private int $batchPointsCap = self::MAX_BATCH_POINTS;
    private const REDUCED_BATCH_POINTS = 100;
    private int $bufferBytes = 0;
    /** @var array<string, mixed>|null The batch being retried: same bytes, token and ikeys on every try. */
    private ?array $pending = null;
    private float $notBefore = 0.0;
    /** Set when a batch went back to the buffer after bare 429/503 answers on every try. */
    private bool $requeued = false;
    private bool $closed = false;
    private bool $draining = false;
    /** True once the last close at shutdown has run: a point recorded after it still goes out. */
    private bool $atShutdown = false;
    /** Late points (recorded after the last close at shutdown) that could not be sent. */
    private int $lateFailed = 0;
    /** True once one late point failed: the late path has one budget, so later ones are counted and logged without sending. */
    private bool $lateGaveUp = false;
    /** Set by __destruct: each failing late point after it writes its own stderr line (when no logger is set), since nothing runs later. */
    private bool $destructed = false;
    /** How many failed late points have already been reported to stderr. */
    private int $lateReported = 0;
    private string $prefix = '';
    /** @var resource|null One open socket, so one kept-alive connection. */
    private $socket = null;
    private string $socketOrigin = '';
    private float $lastUsed = 0.0;
    /** Without batching: reuse one connection for the single points (default), or open one per point. */
    private bool $keepAlive = true;
    /** The process that opened the socket: a forked child never uses its parent's. */
    private int $socketPid = 0;
    /** @var array<int, resource> Sockets a forked child inherited: kept open, never closed from here. */
    private static array $orphans = [];
    private int $ownerPid = 0;

    /**
     * Create a new EzStat client.
     *
     * @param string $apiKey Your EzStat API key
     * @param int $timeout Request timeout in seconds (default: 5)
     * @param array $options Optional settings:
     *   - 'batch' (bool): send points together in batches (default: true); 'batching' is the same
     *     and wins when both are given
     *   - 'flush_interval' (float): seconds the oldest waiting point may wait before its batch is
     *     sent (default: 10). At most 30: a longer one is clamped to 30. Zero, a negative number
     *     and anything that is not a number are not used: the default of 10 applies. It wins over
     *     'fast' when both are given
     *   - 'fast' (bool): use a flush interval of 1 second (default: false)
     *   - 'compress' (bool): zstd for batches of 10 points or more, when ext-zstd is loaded (default: true)
     *   - 'max_tries' (int): tries per batch, the first included (default: 5, at most 20)
     *   - 'backoff_base' (float): base of the retry backoff in seconds (default: 0.5)
     *   - 'on_drop' (callable): called as fn(int $n, int $total) when the buffer is full and its
     *     oldest point is dropped
     *   - 'flush_jitter' (float): spread of the timed flush (default: 0.2): each timed flush waits
     *     the flush interval in use times a factor drawn from [1 - flush_jitter, 1 + flush_jitter],
     *     again for every flush; 0 turns it off, at most 0.5. The jittered wait is not clamped to
     *     30 s: a 30 s interval may wait up to 36 s
     *   - 'logger' (callable): receives one line for each point or batch that was not sent
     *   - 'base_url' (string): the endpoint to send to (default: https://api.ezstat.dev/api/ez)
     *   - 'keepalive' (bool): without batching, reuse one connection for the points (default:
     *     true); false opens a new connection for every point, as 0.2.1 did
     * @throws \InvalidArgumentException when 'logger' is set and is not callable
     */
    public function __construct(#[\SensitiveParameter] string $apiKey, int $timeout = 5, array $options = [])
    {
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
        $this->baseUrl = 'https://api.ezstat.dev/api/ez';

        if (isset($options['base_url'])) {
            $this->baseUrl = (string) $options['base_url'];
        }
        if (isset($options['logger'])) {
            if (!is_callable($options['logger'])) {
                throw new \InvalidArgumentException('ezstat: the logger option must be callable');
            }
            $this->logger = $options['logger'];
        }
        $this->batch = !isset($options['batch']) || self::boolOption($options['batch']);
        if (isset($options['batching'])) {
            $this->batch = self::boolOption($options['batching']);
        }
        $this->compress = !isset($options['compress']) || self::boolOption($options['compress']);
        // Fast mode first: an explicit flush interval, when given, wins over it.
        if (isset($options['fast']) && self::boolOption($options['fast'])) {
            $this->flushInterval = self::FAST_FLUSH_INTERVAL;
        }
        if (isset($options['flush_interval'])) {
            $this->flushInterval = self::intervalOption($options['flush_interval']) ?? self::FLUSH_INTERVAL;
        }
        if (isset($options['max_tries'])) {
            $this->maxTries = max(1, min(20, (int) $options['max_tries']));
        }
        if (isset($options['backoff_base']) && (float) $options['backoff_base'] >= 0) {
            $this->backoffBase = (float) $options['backoff_base'];
        }
        if (isset($options['on_drop'])) {
            if (!is_callable($options['on_drop'])) {
                throw new \InvalidArgumentException('ezstat: the on_drop option must be callable');
            }
            $this->onDrop = $options['on_drop'];
        }
        if (isset($options['flush_jitter'])) {
            $this->flushJitter = self::flushJitterOption($options['flush_jitter']);
        }
        $this->keepAlive = !isset($options['keepalive']) || self::boolOption($options['keepalive']);

        if ($this->batch) {
            $this->buffer = new \SplQueue();
            $this->times = new \SplQueue();
            $this->ownerPid = $this->currentPid();
            $this->newSender();
            $key = json_encode($apiKey, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $this->prefix = '{"ezkey":' . (is_string($key) ? $key : '""');
            $this->registerShutdownHook();
        }
    }

    /**
     * Send what is still waiting (batch mode) when the client goes away.
     */
    public function __destruct()
    {
        $this->destructed = true;
        try {
            $this->close();
            // Every destructor that may still record a point has run by now, or this client
            // is going away first and each failing late point after it writes its own stderr
            // line (when no logger is set).
            $this->reportLateFailure();
        } catch (\Throwable $e) {
            // Tracking must never break the caller.
        }
    }

    /**
     * A copy never sends what the original still owns: it starts with an empty queue, no
     * batch under way, no connection, its own counts and its own place in the process-wide
     * end-of-script hook.
     */
    public function __clone()
    {
        $this->logging = false;
        $this->sent = 0;
        $this->failed = 0;
        $this->dropped = 0;
        // Drop the inherited socket without closing it: the original still uses it.
        $this->socket = null;
        $this->socketOrigin = '';
        $this->lastUsed = 0.0;
        if (!$this->batch) {
            return;
        }
        $this->buffer = new \SplQueue();
        $this->times = new \SplQueue();
        // Its own sender id: a copy never reuses the original's batch tokens or ikeys.
        $this->newSender();
        $this->bufferBytes = 0;
        $this->pending = null;
        $this->notBefore = 0.0;
        $this->requeued = false;
        $this->flushWait = null; // a copy draws its own flush wait
        $this->closed = false;
        $this->draining = false;
        $this->atShutdown = false;
        // Drop the inherited socket without closing it: the original still uses it.
        $this->socket = null;
        $this->socketOrigin = '';
        $this->lastUsed = 0.0;
        $this->ownerPid = $this->currentPid();
        $this->registerShutdownHook();
    }

    /**
     * A client cannot be serialized: the bytes would carry the key and the queue, and a copy
     * made from them would send the same points a second time.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('ezstat: a client cannot be serialized');
    }

    /**
     * @return array<int, string>
     */
    public function __sleep(): array
    {
        throw new \LogicException('ezstat: a client cannot be serialized');
    }

    /**
     * What var_dump() and print_r() show: the settings and the counts, never the key, the
     * encoded prefix or a waiting batch.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'timeout' => $this->timeout,
            'baseUrl' => $this->baseUrl,
            'batch' => $this->batch,
            'flushInterval' => $this->flushInterval,
            'sent' => $this->sent,
            'failed' => $this->failed,
            'dropped' => $this->dropped,
            'waiting' => $this->batch && $this->buffer !== null ? $this->buffer->count() : 0,
            'closed' => $this->closed,
        ];
    }

    /**
     * Send what is still waiting when the script ends. One hook for the whole process: it
     * holds every batching client weakly in a WeakMap, so a client that goes away earlier is
     * closed by its destructor and never kept alive by the hook.
     *
     * PHP runs shutdown functions in registration order and destructors after all of them.
     * This hook therefore registers the real close again: a function registered while
     * shutdown is running runs after every function the script registered before it, so
     * points recorded in a shutdown function registered after the client are queued first
     * and sent by that final close.
     */
    private function registerShutdownHook(): void
    {
        if (self::$live === null) {
            self::$live = new \WeakMap();
        }
        self::$live[$this] = true;
        if (self::$shutdownHookRegistered) {
            return;
        }
        self::$shutdownHookRegistered = true;
        register_shutdown_function(static function (): void {
            register_shutdown_function(static function (): void {
                $live = self::$live;
                if ($live === null) {
                    return;
                }
                $clients = [];
                foreach ($live as $client => $unused) {
                    $clients[] = $client;
                }
                foreach ($clients as $client) {
                    try {
                        $client->closeAtShutdown();
                    } catch (\Throwable $e) {
                        // Tracking must never break the end of a script.
                    }
                }
            });
        });
    }

    /**
     * The last close of a script: sends what is waiting and then still sends, one point per
     * request, a point recorded later by a destructor. When it gives up and no logger is set,
     * it writes one line to stderr with the count only.
     */
    private function closeAtShutdown(): void
    {
        $failedBefore = $this->failed;
        $this->close();
        $this->atShutdown = true;
        $lost = $this->failed - $failedBefore;
        if ($lost > 0 && $this->logger === null) {
            $what = $lost === 1 ? '1 point was' : $lost . ' points were';
            self::writeStderr(sprintf("ezstat: %s not sent before the script ended\n", $what));
        }
    }

    private static function writeStderr(string $line): void
    {
        if (defined('STDERR')) {
            @fwrite(STDERR, $line);

            return;
        }
        error_log(rtrim($line, "\n"));
    }

    /**
     * Increment a stat by a count (default: 1).
     *
     * @param string $stat Stat name
     * @param int $count Amount to increment (default: 1)
     * @return bool true on success, false on error (batch mode: true when the point is queued)
     */
    public function count(string $stat, int $count = 1): bool
    {
        if ($this->batch) {
            return $this->enqueue($stat, 'count', $count);
        }

        return $this->record($this->send($stat, ['count' => $count]));
    }

    /**
     * Record a value for a stat.
     *
     * @param string $stat Stat name
     * @param float|int $value Value to record
     * @return bool true on success, false on error (batch mode: true when the point is queued)
     */
    public function value(string $stat, float|int $value): bool
    {
        if ($this->batch) {
            return $this->enqueue($stat, 'value', $value);
        }

        return $this->record($this->send($stat, ['value' => $value]));
    }

    /**
     * Send the points that are waiting now (batch mode), waiting for the answers for at most
     * about the client's timeout. Points it could not send in that time stay queued.
     * Does nothing when batching is off.
     */
    public function flush(): void
    {
        if (!$this->batch || $this->closed || $this->draining) {
            return;
        }
        $this->claimOwnership();
        $this->drain(true, $this->now() + $this->budget());
    }

    /**
     * Send the points that are waiting and stop (batch mode). Spends at most about the client's
     * timeout; points it did not send are counted as failed. Later count() and
     * value() calls return false. Runs on its own when the script ends. Safe to call twice.
     * With batching off it only closes the connection kept for single points (the client still
     * works and opens a new one when it needs it).
     */
    public function close(): void
    {
        if (!$this->batch) {
            $this->closeSocket(); // the connection kept for single points; the client still works
            return;
        }
        if ($this->closed) {
            return;
        }
        if ($this->draining) {
            // Asked for from inside a send (a logger that closes): the close that is running
            // finishes the work, so nothing is counted failed twice or left unsent.
            return;
        }
        // In a forked child this empties the queue first: a child never sends what its parent queued.
        $this->claimOwnership();
        $this->drain(true, $this->now() + $this->budget());
        $left = $this->waitingCount();
        if ($left > 0) {
            $this->failed += $left;
            $this->log(sprintf('ezstat: %d points not sent before the client closed', $left));
        }
        $this->buffer = new \SplQueue();
        $this->times = new \SplQueue();
        $this->bufferBytes = 0;
        $this->pending = null;
        $this->closed = true;
        $this->closeSocket();
    }

    /**
     * Points dropped because the buffer was full (the oldest go first).
     */
    public function dropped(): int
    {
        return $this->stats()['dropped'];
    }

    /**
     * The most points this client puts in one batch: 1,000, or 100 once the server has refused a
     * bigger batch with 429 and Retry-After. Read-only.
     */
    public function batchPointsCap(): int
    {
        return $this->batchPointsCap;
    }

    /**
     * The ikey of point $index of batch $seq: the sender's 16-character prefix, the sequence in
     * base 36, "-", the index. 1 to 32 characters of [A-Za-z0-9_-], as the server requires.
     */
    public static function batchIkey(string $prefix, int $seq, int $index): string
    {
        return $prefix . base_convert((string) $seq, 10, 36) . '-' . $index;
    }

    /**
     * Seconds to wait before retry number $tries (1 = the first retry): exponential, capped at
     * 30 s, with jitter between half and all of the step. $r is in [0, 1).
     */
    public static function backoffSeconds(int $tries, float $r, float $base = self::BACKOFF_BASE): float
    {
        $step = min(self::BACKOFF_MAX, $base * (2 ** max(1, min($tries, 60))));

        return $step / 2 + $r * $step / 2;
    }

    /**
     * How many points were sent, failed and dropped.
     *
     * @return array{sent: int, failed: int, dropped: int}
     */
    public function stats(): array
    {
        if ($this->batch) {
            // A forked child reports its own counts, not its parent's.
            $this->claimOwnership();
        }

        return [
            'sent' => $this->sent,
            'failed' => $this->failed,
            'dropped' => $this->dropped,
        ];
    }

    /**
     * Send one stat to the EzStat API.
     *
     * The request is a POST with the key and the point in the form-encoded body, never in the
     * URL (the StatHat-compatible /ez form that the JavaScript SDK uses). Any answer other than
     * 2xx is a failure, and so is a 2xx whose JSON has "status": "error" (or a non-empty
     * "error"): the server can refuse a point that way. The reason goes to the logger, with the
     * key redacted.
     *
     * @param string $stat Stat name
     * @param array $params Additional parameters
     * @return bool true on success, false on error
     */
    private function send(string $stat, array $params = []): bool
    {
        $params = array_merge([
            'ezkey' => $this->apiKey,
            'stat' => $stat,
        ], $params);

        if ($this->keepAlive) {
            $url = self::splitBaseUrl(self::singleUrl($this->baseUrl));
            if ($url !== null) {
                return $this->sendKept($url, http_build_query($params, '', '&'));
            }
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n"
                    . "Accept: application/json\r\n"
                    . 'User-Agent: ezstat-php/' . self::VERSION . "\r\n",
                'content' => http_build_query($params, '', '&'),
                'timeout' => $this->timeout,
                'ignore_errors' => true,
                // Never send the key to a redirect target.
                'follow_location' => 0,
            ],
        ]);

        // A failure raises a PHP warning; the handler installed here keeps it away from the
        // application's error handler, which PHP calls even for a suppressed warning.
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $response = @file_get_contents(self::singleUrl($this->baseUrl), false, $context);
            $headers = function_exists('http_get_last_response_headers')
                ? http_get_last_response_headers()
                : ($http_response_header ?? null);
        } finally {
            restore_error_handler();
        }

        if ($response === false) {
            return false;
        }
        return $this->judge(self::statusCode(is_array($headers) ? $headers : []), $response);
    }

    /**
     * The verdict on an answer to a single point: 2xx and not a refusal. Only the first 64 KiB
     * of the body are looked at. A refusal is `status` "error", or `error` a non-empty string
     * or true (the same rule in every SDK; 0, false, [], {} are not one). The reason goes to
     * the logger, with the key redacted.
     */
    private function judge(int $code, string $response): bool
    {
        $response = substr($response, 0, 65536);
        if ($code < 200 || $code > 299) {
            $this->log(sprintf('ezstat: point not sent: HTTP %d%s', $code, $this->answerMessage($response)));

            return false;
        }
        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            $error = $decoded['error'] ?? null;
            if (($decoded['status'] ?? null) === 'error' || $error === true || (is_string($error) && $error !== '')) {
                $this->log(sprintf('ezstat: point not stored: HTTP %d with an error answer%s', $code, $this->answerMessage($response)));

                return false;
            }
        }

        return true;
    }

    /**
     * One point on the kept connection: the same socket code as a batch (one kept-alive
     * connection, replaced when the server closed it while idle, when it was idle for
     * KEEPALIVE_IDLE seconds or when the endpoint changed, always before a byte is written).
     * A request that fails once it was written is not sent again on another connection: the
     * server may already have stored the point.
     *
     * @param array{scheme: string, host: string, port: int, path: string} $url
     */
    private function sendKept(array $url, string $body): bool
    {
        if ($this->socket !== null && $this->socketPid !== $this->currentPid()) {
            // A forked child: the parent's connection is not ours. Keep it open, never close it.
            self::$orphans[] = $this->socket;
            $this->socket = null;
            $this->socketOrigin = '';
        }
        $headers = "Content-Type: application/x-www-form-urlencoded\r\n"
            . "Accept: application/json\r\n"
            . 'User-Agent: ezstat-php/' . self::VERSION . "\r\n";
        try {
            $answer = $this->exchange($url, $headers, $body, self::POINT_IDLE);
        } catch (\Throwable $e) {
            $this->closeSocket();

            return false;
        }
        if (!isset($answer['code'])) {
            return false; // not connected, or the connection failed: never retried
        }

        return $this->judge((int) $answer['code'], (string) ($answer['body'] ?? ''));
    }

    /**
     * The per-point endpoint. The default base URL is the batch endpoint (.../api/ez); a point
     * goes to .../ez, as in the JavaScript SDK; a trailing slash on it is ignored. Any other
     * base URL is used as given.
     */
    private static function singleUrl(string $base): string
    {
        return preg_replace('#/api/ez/*$#', '/ez', $base) ?? $base;
    }

    /**
     * The status code of the last response in a list of response header lines (0 if none).
     *
     * @param array<int, string> $headers
     */
    private static function statusCode(array $headers): int
    {
        $code = 0;
        foreach ($headers as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $code = (int) $m[1];
            }
        }

        return $code;
    }

    /**
     * " (msg)" from an {"msg": ...} or {"error": ...} answer, redacted and then cut to 200 characters; "" if none.
     */
    private function answerMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return '';
        }
        $text = $decoded['msg'] ?? $decoded['error'] ?? null;
        if ($text === null) {
            return '';
        }
        if (!is_string($text)) {
            $text = (string) json_encode($text);
        }

        // Redact first, then cut: a key that straddles the cut is never shown in part.
        return ' (' . substr($this->redact($text), 0, 200) . ')';
    }

    /**
     * Count the outcome of one per-point send.
     */
    private function record(bool $ok): bool
    {
        if ($ok) {
            $this->sent++;
        } else {
            $this->failed++;
        }

        return $ok;
    }

    /**
     * Check one point, queue it, and send full batches.
     *
     * @param int|float $number
     */
    private function enqueue(string $stat, string $field, $number): bool
    {
        $this->claimOwnership();
        $closed = $this->closed;
        if ($closed && !$this->atShutdown) {
            $this->failed++;
            $this->log('ezstat: point not queued: the client is closed');
            return false;
        }

        // The server stores a batch whole or not at all, so one invalid point would sink the
        // others. Points are checked here, with the rule the server applies, before queueing.
        $problem = self::nameProblem($stat) ?? self::numberProblem($number);
        $item = null;
        if ($problem === null) {
            // The point carries the second it was recorded, so a retry stores the same (time,
            // ikey) and the server's ikey dedupe drops the copy. The ikey and "}" are added
            // when the point is taken into a batch.
            $encoded = json_encode(['stat' => $stat, $field => $number, 't' => time()], JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $encoded = substr($encoded, 0, -1);
            }
            if (!is_string($encoded)) {
                $problem = 'the point could not be encoded';
            } elseif (strlen($this->prefix) + self::TOKEN_BYTES + strlen($encoded) + self::IKEY_ITEM_BYTES + strlen(self::BATCH_SUFFIX) > self::MAX_BATCH_BYTES) {
                $problem = 'the point is too large for one batch';
            } else {
                $item = $encoded;
            }
        }
        if ($item === null) {
            $this->failed++;
            $this->log('ezstat: point not queued: ' . $problem);
            return false;
        }

        if ($closed) {
            // Recorded after the last close at shutdown, by a destructor: it still goes out,
            // on its own, in one request.
            return $this->sendLate($item);
        }

        $dropped = 0;
        while ($this->waitingCount() >= self::MAX_BUFFER_POINTS && !$this->buffer->isEmpty()) {
            $oldest = $this->buffer->dequeue();
            $this->times->dequeue();
            $this->bufferBytes -= strlen($oldest) + self::IKEY_ITEM_BYTES;
            $this->dropped++;
            $dropped++;
        }
        if ($dropped > 0 && $this->onDrop !== null) {
            try {
                call_user_func($this->onDrop, $dropped, $this->dropped);
            } catch (\Throwable $e) {
                // A callback never breaks recording.
            }
        }
        $this->buffer->enqueue($item);
        $this->times->enqueue($this->now());
        $this->bufferBytes += strlen($item) + self::IKEY_ITEM_BYTES;

        if (!$this->logging && ($this->batchDue() || ($this->pending !== null && $this->now() >= $this->notBefore))) {
            // At most one batch leaves during a count() or value() call; the batches after it
            // go out on a later call, on flush() or when the script ends. A batch the logger
            // itself fills waits for that later call too: its failure line would be dropped
            // while the logger runs.
            $this->drain(false, 0.0, 1);
        }

        return true;
    }

    /**
     * Send one point recorded after the last close at shutdown. It is tried once: nothing may
     * wait at the end of a script. Once one late point has failed, later ones are counted and
     * logged at once without sending, so N destructor points cannot hold the script for N
     * requests. When no logger is set, the client's destructor writes one stderr line with the
     * total; any failing late point recorded after that destructor writes its own stderr line.
     */
    private function sendLate(string $item): bool
    {
        if ($this->lateGaveUp) {
            // One late point has failed already: the late path has one budget for the whole
            // script, so later points are counted and logged at once instead of waiting for a request.
            $this->failed++;
            $this->lateFailed++;
            $this->log('ezstat: 1 point not sent: an earlier late point failed');
            $this->reportLateFailure();

            return false;
        }
        try {
            $late = $this->buildBatch([$item]);
            $result = $this->postBatch($late['body'], $late['token']);
        } catch (\Throwable $e) {
            $this->failed++;
            $this->lateFailed++;
            $this->lateGaveUp = true;
            $this->closeSocket();
            $this->log('ezstat: 1 point not sent: ' . get_class($e));
            $this->reportLateFailure();

            return false;
        }
        if (($result['outcome'] ?? '') === self::ACCEPTED) {
            $this->sent++;

            return true;
        }
        $this->failed++;
        $this->lateFailed++;
        $this->lateGaveUp = true;
        $this->log(sprintf('ezstat: 1 point not sent: %s', (string) ($result['detail'] ?? 'unknown')));
        $this->reportLateFailure();

        return false;
    }

    /**
     * Report late points that could not be sent, when no logger is set: writes to stderr with
     * the count only, never the key. Waits for the client's own destructor so failures before it
     * are summarized in one line; once the client has been destructed, each new failing late
     * point writes its own line because nothing runs later.
     */
    private function reportLateFailure(): void
    {
        if ($this->logger !== null || !$this->destructed) {
            return;
        }
        $unreported = $this->lateFailed - $this->lateReported;
        if ($unreported <= 0) {
            return;
        }
        $this->lateReported = $this->lateFailed;
        $what = $unreported === 1 ? '1 point was' : $unreported . ' points were';
        self::writeStderr(sprintf("ezstat: %s not sent before the script ended\n", $what));
    }

    /**
     * Send waiting batches.
     *
     * Without $blocking (while queueing): sends full batches, and a batch whose retry wait is
     * over; it never sleeps. A batch that has to wait is kept and the call returns at once.
     *
     * With $blocking (flush and close): sends everything, sleeping through retry waits, and
     * stops when the next wait would end after $deadline or $deadline has passed. It sends what
     * was waiting when it began plus one batch more: points a logger records while it runs
     * cannot keep it sending until the deadline, and stay queued for the next call.
     *
     * With $maxBatches: sends at most that many batches and leaves the rest queued.
     */
    private function drain(bool $blocking, float $deadline, ?int $maxBatches = null): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        // A blocking drain sends what was waiting when it began, plus one more batch: points a
        // logger records while the drain runs cannot keep it sending until the deadline.
        $owed = $blocking ? $this->buffer->count() : PHP_INT_MAX;
        $extra = 1;
        try {
            $sentBatches = 0;
            while (true) {
                if ($maxBatches !== null && $sentBatches >= $maxBatches) {
                    return;
                }
                if ($this->pending === null) {
                    $ready = $blocking ? !$this->buffer->isEmpty() : $this->batchDue();
                    if (!$ready) {
                        return;
                    }
                }
                $now = $this->now();
                if ($now < $this->notBefore) {
                    // A retry wait is running. It holds back every batch, not only the one retried.
                    if (!$blocking || $this->notBefore > $deadline) {
                        return;
                    }
                    $this->sleepFor($this->notBefore - $now);
                } elseif ($blocking && $now > $deadline) {
                    return;
                }
                if ($this->pending === null) {
                    if ($owed <= 0 && $extra-- <= 0) {
                        return;
                    }
                    // Points stay in the buffer, under its bound, until the moment they are sent.
                    $this->pending = $this->takeBatch();
                    $owed -= $this->pending['n'];
                }
                $sentBatches++;
                try {
                    // Points a 429 sent back to the buffer are owed again.
                    $owed += $this->sendPending();
                    if ($this->requeued) {
                        // The points are back in the buffer and the client waits: stop here,
                        // so a down server is not hit in a loop.
                        $this->requeued = false;
                        return;
                    }
                } catch (\Throwable $e) {
                    // Tracking must never break the caller: this batch is counted failed.
                    $n = $this->pending === null ? 0 : $this->pending['n'];
                    $this->failed += $n;
                    $this->pending = null;
                    $this->closeSocket();
                    $this->log(sprintf('ezstat: batch of %d points not sent: %s', $n, get_class($e)));
                }
            }
        } finally {
            $this->draining = false;
        }
    }

    /**
     * Try the pending batch once and act on the answer. 502, 504, 429 or 503 (with a usable Retry-After or not), a timeout and a
     * lost or refused connection are retried with exponential backoff and jitter (a
     * Retry-After is honoured); every try sends the same bytes, token and ikeys, so a batch
     * that was partly stored before an error is not stored twice. 415, or 400 to a zstd body,
     * sends the same JSON again uncompressed and turns compression off (not counted as a try).
     */
    private function sendPending(): int
    {
        $batch = $this->pending;
        $n = $batch['n'];
        $compressed = false;
        $body = $batch['body'];
        if ($this->compress && $n >= self::COMPRESS_MIN_POINTS) {
            if (!$batch['zdone']) {
                $batch['zdone'] = true;
                $z = null;
                try {
                    $z = $this->compressBody($batch['body']);
                } catch (\Throwable $e) {
                    $z = null;
                }
                $batch['zbody'] = (is_string($z) && strlen($z) <= self::MAX_COMPRESSED_BYTES) ? $z : null;
            }
            if ($batch['zbody'] !== null) {
                $body = $batch['zbody'];
                $compressed = true;
            }
        }
        $batch['tries']++;
        $this->pending = $batch;
        $result = $this->postBatch($body, $batch['token'], $compressed);
        $outcome = $this->batchOutcome($result, $compressed);

        if ($outcome === self::ACCEPTED) {
            $this->sent += $n;
            $this->pending = null;
            return 0;
        }
        if ($outcome === self::ENCODING) {
            $this->compress = false;
            $batch['tries']--;
            $this->pending = $batch;
            return 0;
        }
        $detail = str_replace('; not retried', '', (string) $result['detail']);
        if ($outcome === self::RETRY && $n > self::REDUCED_BATCH_POINTS && ($result['code'] ?? 0) === 429 && $result['outcome'] === self::RETRY_AFTER) {
            // The server refused a batch bigger than it will take: from now on batches are at
            // most 100 points, and these points go out again, in order, in smaller batches.
            $this->batchPointsCap = self::REDUCED_BATCH_POINTS;
            $this->notBefore = $this->now() + $result['wait'] + $this->jitter();
            $this->requeuePending();
            return $n;
        }
        if ($outcome === self::RETRY) {
            // Every later batch waits too.
            if ($result['outcome'] === self::RETRY_AFTER) {
                $wait = $result['wait'] + $this->jitter();
            } else {
                $wait = self::backoffSeconds($batch['tries'], $this->jitter(), $this->backoffBase);
            }
            $this->notBefore = $this->now() + $wait;
            if ($batch['tries'] < $this->maxTries) {
                $this->pending = $batch;
                return 0;
            }
            $code = (int) ($result['code'] ?? 0);
            if (($code === 429 || $code === 503) && $result['outcome'] !== self::RETRY_AFTER) {
                // Still a bare 429/503 after the last try: nothing was stored and every point
                // is kept. The points go back to the front of the buffer (the cap stays as it is)
                // and the client waits a long backoff step before it sends again.
                $this->notBefore = $this->now() + self::backoffSeconds($this->maxTries, $this->jitter(), $this->backoffBase);
                $this->requeuePending();
                $this->requeued = true;
                return $n;
            }
            $this->failed += $n;
            $this->pending = null;
            $this->log(sprintf('ezstat: batch of %d points not sent: %s (%d tries)', $n, $detail, $batch['tries']));
            return 0;
        }
        $this->failed += $n;
        $this->pending = null;
        $this->log(sprintf('ezstat: batch of %d points not sent: %s', $n, $detail));
        return 0;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function batchOutcome(array $result, bool $compressed): string
    {
        if ($result['outcome'] === self::ACCEPTED) {
            return self::ACCEPTED;
        }
        if (!empty($result['final']) && $result['outcome'] !== self::ACCEPTED) {
            return self::FAILED;
        }
        if ($result['outcome'] === self::RETRY_AFTER || $result['outcome'] === self::CONNECT_FAIL) {
            return self::RETRY;
        }
        if (!isset($result['code'])) {
            // No status line: the request was sent and the answer never came (a timeout or a
            // lost connection). Retried with the same token and ikeys. A bad base URL is final.
            return str_contains((string) $result['detail'], 'base URL') ? self::FAILED : self::RETRY;
        }
        if (!empty($result['final'])) {
            // The body says "do not retry": final whatever the status.
            return self::FAILED;
        }
        $code = (int) $result['code'];
        if ($compressed && ($code === 415 || $code === 400)) {
            return self::ENCODING;
        }
        // 429 and 503 with a usable Retry-After are the RETRY_AFTER outcome above; without one
        // they are retried with the backoff, and requeued when the tries run out.
        if ($code === 502 || $code === 504 || $code === 429 || $code === 503) {
            return self::RETRY;
        }

        return self::FAILED;
    }

    /**
     * @internal zstd frame of $data at level 3, or null when ext-zstd is not loaded.
     */
    protected function compressBody(string $data): ?string
    {
        if (!function_exists('zstd_compress')) {
            return null;
        }
        $out = \zstd_compress($data, self::ZSTD_LEVEL);

        return is_string($out) ? $out : null;
    }

    /**
     * Send one batch body on the client's kept-alive connection and classify the answer.
     *
     * The connection is a plain socket opened with stream_socket_client, so batching needs no
     * extension. One socket is kept and reused; a socket idle for longer than KEEPALIVE_IDLE,
     * one the server closed while it was idle, or one for another endpoint, is replaced
     * before the next batch, and always before a byte of the request is written.
     *
     * @internal
     * @return array{outcome: string, detail: string, wait: float}
     */
    protected function postBatch(string $body, ?string $token = null, bool $compressed = false): array
    {
        $url = self::splitBaseUrl($this->baseUrl);
        if ($url === null) {
            return ['outcome' => self::FAILED, 'detail' => 'the base URL is not http or https', 'wait' => 0.0];
        }

        return $this->exchange(
            $url,
            "Content-Type: application/json\r\nAccept: application/json\r\nX-EzStat-Strict: 1\r\n"
            . 'User-Agent: ezstat-php/' . self::VERSION . "\r\n"
            . ($token !== null ? 'X-Ez-Batch-Id: ' . $token . "\r\n" : '')
            . ($compressed ? "Content-Encoding: zstd\r\n" : ''),
            $body
        );
    }

    /**
     * One POST on the kept-alive socket (a batch or a single point). $headers is the block of
     * extra header lines, each ending in CRLF.
     *
     * @param array{scheme: string, host: string, port: int, path: string} $url
     * @return array<string, mixed>
     */
    private function exchange(array $url, string $headers, string $body, float $idleLimit = self::KEEPALIVE_IDLE): array
    {
        $origin = $url['scheme'] . '://' . $url['host'] . ':' . $url['port'];
        if ($this->socket !== null && ($this->now() - $this->lastUsed > $idleLimit || $this->socketOrigin !== $origin)) {
            // Idle too long, or the endpoint changed: the next request opens a fresh connection.
            $this->closeSocket();
        }
        if ($this->socket !== null && $this->serverClosedSocket()) {
            // The server closed it while it was idle. Reconnecting here, before anything is
            // written, keeps the next batch off a dead socket.
            $this->closeSocket();
        }
        if ($this->socket === null) {
            $socket = $this->openSocket($url);
            if ($socket === null) {
                $this->lastUsed = 0.0;
                return ['outcome' => self::CONNECT_FAIL, 'detail' => 'could not connect', 'wait' => self::CONNECT_RETRY_WAIT];
            }
            $this->socket = $socket;
            $this->socketOrigin = $origin;
            $this->socketPid = $this->currentPid();
        }

        $request = 'POST ' . $url['path'] . " HTTP/1.1\r\n"
            . 'Host: ' . $url['host'] . ($url['port'] === ($url['scheme'] === 'https' ? 443 : 80) ? '' : ':' . $url['port']) . "\r\n"
            . $headers
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "\r\n"
            . $body;

        $sent = $this->writeAll($request);
        if ($sent !== strlen($request)) {
            $this->closeSocket();
            if ($sent === 0) {
                // The connection was open but nothing was written: no byte reached the server.
                return ['outcome' => self::CONNECT_FAIL, 'detail' => 'could not connect', 'wait' => self::CONNECT_RETRY_WAIT];
            }

            return ['outcome' => self::FAILED, 'detail' => 'the connection failed after sending; not retried', 'wait' => 0.0];
        }

        $answer = $this->readAnswer();
        $this->lastUsed = $this->now();
        if ($answer['close']) {
            $this->closeSocket();
        }

        return $answer;
    }

    /**
     * Open the connection a batch is sent on. Null when the connection could not be opened.
     *
     * @param array{scheme: string, host: string, port: int, path: string} $url
     * @return resource|null
     */
    private function openSocket(array $url)
    {
        $remote = ($url['scheme'] === 'https' ? 'ssl://' : 'tcp://') . $url['host'] . ':' . $url['port'];
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $socket = @stream_socket_client($remote, $errno, $errstr, max(1, $this->timeout), STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }
        stream_set_blocking($socket, true);
        stream_set_timeout($socket, max(1, $this->timeout), 0);
        stream_set_read_buffer($socket, 0);

        return $socket;
    }

    /**
     * Write the whole request. Returns the number of bytes written.
     */
    private function writeAll(string $data): int
    {
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            $n = @fwrite($this->socket, (string) substr($data, $written, 65536));
            if ($n === false || $n === 0) {
                break;
            }
            $written += $n;
        }

        return $written;
    }

    /**
     * Read one response: the status line, the headers and the whole body, so the connection
     * can be reused. Classifies what went wrong while reading.
     *
     * @return array{outcome: string, detail: string, wait: float, close: bool}
     */
    private function readAnswer(): array
    {
        $status = $this->readLine();
        if ($status === null) {
            $detail = $this->timedOut() ? 'timed out after sending; not retried' : 'the connection failed after sending; not retried';

            return ['outcome' => self::FAILED, 'detail' => $detail, 'wait' => 0.0, 'close' => true];
        }
        $parts = explode(' ', trim($status), 3);
        if (count($parts) < 2 || !ctype_digit($parts[1])) {
            return ['outcome' => self::FAILED, 'detail' => 'the answer could not be read; not retried', 'wait' => 0.0, 'close' => true];
        }
        $code = (int) $parts[1];
        $headers = [];
        $close = strncmp($status, 'HTTP/1.0', 8) === 0;
        while (true) {
            $line = $this->readLine();
            if ($line === null) {
                return ['outcome' => self::FAILED, 'detail' => 'the answer could not be read; not retried', 'wait' => 0.0, 'close' => true];
            }
            if ($line === '') {
                break;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }
        $close = $close || self::connectionToken($headers, 'close');

        $toEof = false;
        $body = $this->readBody($headers, $toEof);
        if ($body === null) {
            $detail = $this->timedOut() ? 'timed out after sending; not retried' : 'the connection failed after sending; not retried';

            return ['outcome' => self::FAILED, 'detail' => $detail, 'wait' => 0.0, 'close' => true];
        }
        // A body read to the end of the connection means the connection ended: it is not reused.
        $close = $close || $toEof;

        // 'code' and 'body' (the first 64 KiB) are for the single-point path.
        $seen = ['code' => $code, 'body' => substr($body, 0, 65536)];
        if ($code >= 200 && $code < 300) {
            $decoded = json_decode($body, true);
            if (is_array($decoded) && ($decoded['status'] ?? null) === 'error') {
                return ['outcome' => self::FAILED, 'detail' => sprintf('HTTP %d with an error answer', $code), 'wait' => 0.0, 'close' => $close] + $seen;
            }

            return ['outcome' => self::ACCEPTED, 'detail' => '', 'wait' => 0.0, 'close' => $close] + $seen;
        }
        if (stripos(substr($body, 0, 65536), 'do not retry') !== false) {
            return ['outcome' => self::FAILED, 'detail' => sprintf('HTTP %d; the answer says do not retry', $code), 'wait' => 0.0, 'close' => $close, 'final' => true] + $seen;
        }
        if (($code === 503 || $code === 429) && isset($headers['retry-after'])) {
            $seconds = self::parseRetryAfter($headers['retry-after'], time());
            if ($seconds !== null) {
                return ['outcome' => self::RETRY_AFTER, 'detail' => sprintf('HTTP %d', $code), 'wait' => (float) $seconds, 'close' => $close] + $seen;
            }
        }

        return ['outcome' => self::FAILED, 'detail' => sprintf('HTTP %d', $code), 'wait' => 0.0, 'close' => $close] + $seen;
    }

    /**
     * True when a Connection header carries $token, in any letter case and among other tokens.
     *
     * @param array<string, string> $headers
     */
    private static function connectionToken(array $headers, string $token): bool
    {
        foreach (explode(',', (string) ($headers['connection'] ?? '')) as $part) {
            if (strcasecmp(trim($part), $token) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read the body by its Content-Length, its chunks, or to the end of the connection.
     * Null when the body could not be read in full. $toEof is set when the body ended with the
     * connection, which means the connection cannot be reused.
     *
     * @param array<string, string> $headers
     */
    private function readBody(array $headers, bool &$toEof): ?string
    {
        $toEof = false;
        if (isset($headers['transfer-encoding']) && stripos($headers['transfer-encoding'], 'chunked') !== false) {
            $body = '';
            while (true) {
                $line = $this->readLine();
                if ($line === null) {
                    return null;
                }
                $size = (int) hexdec(trim(explode(';', $line, 2)[0]));
                if ($size === 0) {
                    // The last chunk is followed by an optional trailer and an empty line.
                    while (($line = $this->readLine()) !== null && $line !== '') {
                    }

                    return $line === null ? null : $body;
                }
                $part = $this->readBytes($size);
                if ($part === null) {
                    return null;
                }
                $body .= $part;
                if ($this->readLine() === null) {
                    return null;
                }
            }
        }
        if (isset($headers['content-length'])) {
            return $this->readBytes((int) $headers['content-length']);
        }

        $toEof = true;

        return (string) stream_get_contents($this->socket);
    }

    /**
     * Read one line, without its end. Null when the connection ended or failed first.
     */
    private function readLine(): ?string
    {
        $line = '';
        while (true) {
            $char = @fgetc($this->socket);
            if ($char === false) {
                return $line === '' ? null : $line;
            }
            if ($char === "\n") {
                return rtrim($line, "\r");
            }
            $line .= $char;
            if (strlen($line) > 16384) {
                return null;
            }
        }
    }

    /**
     * Read exactly $length bytes. Null when the connection ended or failed first.
     */
    private function readBytes(int $length): ?string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = @fread($this->socket, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function timedOut(): bool
    {
        if (!is_resource($this->socket)) {
            return false;
        }
        $meta = stream_get_meta_data($this->socket);

        return (bool) ($meta['timed_out'] ?? false);
    }

    private function closeSocket(): void
    {
        if (is_resource($this->socket)) {
            if ($this->socketPid !== 0 && $this->socketPid !== $this->currentPid()) {
                // A forked child: this connection belongs to the parent. Never fclose it here
                // (over TLS that sends a close_notify on the shared socket): keep it referenced.
                self::$orphans[] = $this->socket;
            } else {
                @fclose($this->socket);
            }
        }
        $this->socket = null;
        $this->socketOrigin = '';
    }

    /**
     * True when the kept socket cannot be reused: the server closed it while it was idle, so
     * it is at end of file or readable with nothing to read. Checked before any byte of the
     * next request is written.
     */
    private function serverClosedSocket(): bool
    {
        if (!is_resource($this->socket)) {
            return true;
        }
        if (feof($this->socket)) {
            return true;
        }
        $read = [$this->socket];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 0);

        return $ready !== false && $ready > 0;
    }

    /**
     * Split a base URL into the parts a request needs. Null unless it is http or https.
     *
     * @return array{scheme: string, host: string, port: int, path: string}|null
     */
    private static function splitBaseUrl(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => (string) $parts['host'],
            'port' => (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'path' => ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''),
        ];
    }

    /**
     * Seconds to wait from a Retry-After value (delta-seconds or an HTTP date), at most 300.
     * Leading zeros do not count: the value is read as the number it spells. Null when the
     * value cannot be read: then the answer is not retried.
     */
    private static function parseRetryAfter(string $value, int $now): ?int
    {
        $value = trim($value);
        if (preg_match('/^\d+$/D', $value) === 1) {
            $digits = ltrim($value, '0');
            if ($digits === '') {
                return 0;
            }
            if (strlen($digits) > 6) {
                return self::MAX_RETRY_AFTER;
            }
            return min((int) $digits, self::MAX_RETRY_AFTER);
        }
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        if ($date === false) {
            return null;
        }

        return max(0, min($date->getTimestamp() - $now, self::MAX_RETRY_AFTER));
    }

    /**
     * Why the server would refuse this stat name, or null when it accepts it.
     */
    private static function nameProblem(string $raw): ?string
    {
        $invalid = 'the stat name is not valid (letters, numbers, spaces, dot, underscore and hyphen; at most 128)';
        $trimmed = self::serverTrim($raw);
        if ($trimmed === null) {
            return $invalid;
        }
        if ($trimmed === '') {
            return 'the stat name is missing';
        }
        $cleaned = self::serverTrim(str_replace(['<', '>', '"', "'", '&'], '', self::stripHtmlTags($raw)));
        if ($cleaned === null || $cleaned === '') {
            return $invalid;
        }
        if (strlen($cleaned) > self::MAX_STAT_NAME_LENGTH) {
            return $invalid;
        }
        if (preg_match('/^[a-zA-Z0-9_\-. ]+$/D', $cleaned) !== 1) {
            return $invalid;
        }

        return null;
    }

    /**
     * Why the server would refuse this number, or null when it accepts it.
     *
     * @param mixed $number
     */
    private static function numberProblem($number): ?string
    {
        if (is_bool($number) || !(is_int($number) || is_float($number))) {
            return 'the number is not a number';
        }
        if (is_float($number) && !is_finite($number)) {
            return 'the number is not finite';
        }
        if (abs($number) > self::MAX_ABS_NUMBER) {
            return 'the number is larger than 1e15';
        }

        return null;
    }

    /**
     * Trim the whitespace the server trims. Null when the text is not valid UTF-8.
     */
    private static function serverTrim(string $text): ?string
    {
        $trimmed = preg_replace('/^' . self::TRIM_CLASS . '+|' . self::TRIM_CLASS . '+$/Du', '', $text);

        return is_string($trimmed) ? $trimmed : null;
    }

    /**
     * Remove every "<...>" run, scanning left to right in one pass, as the server does.
     */
    private static function stripHtmlTags(string $s): string
    {
        $open = strpos($s, '<');
        if ($open === false) {
            return $s;
        }
        $out = '';
        $pos = 0;
        while ($open !== false) {
            $close = strpos($s, '>', $open + 1);
            if ($close === false) {
                break;
            }
            $out .= substr($s, $pos, $open - $pos);
            $pos = $close + 1;
            $open = strpos($s, '<', $pos);
        }

        return $out . substr($s, $pos);
    }

    /**
     * True when the buffer holds at least one full batch (1,000 points or 64 KiB of body).
     */
    private function fullBatchReady(): bool
    {
        $n = $this->buffer->count();
        if ($n >= $this->batchPointsCap) {
            return true;
        }
        if ($n === 0) {
            return false;
        }

        return strlen($this->prefix) + self::TOKEN_BYTES + $this->bufferBytes + ($n - 1) + strlen(self::BATCH_SUFFIX) > self::MAX_BATCH_BYTES;
    }

    /**
     * True when a batch is due: a full one is waiting, or the oldest waiting point has waited the
     * drawn flush wait: the flush interval in use (10 s by default, 1 s in fast mode, whatever
     * 'flush_interval' asks for up to 30 s) times a factor drawn from [1 - j, 1 + j] (0.8 to 1.2
     * by default). A full batch never waits for that draw.
     * PHP has no background thread, so this is checked on every count() and value() call;
     * flush(), close() and the end of the script send the rest.
     */
    private function batchDue(): bool
    {
        if ($this->fullBatchReady()) {
            return true;
        }

        return !$this->times->isEmpty() && $this->now() - $this->times->bottom() >= $this->nextFlushWait();
    }

    /**
     * The wait of the next timed flush: the interval in use times the jitter factor, drawn once
     * per flush and the same until a batch is taken. The jittered wait is not clamped to
     * MAX_FLUSH_INTERVAL: a 30 s interval may wait up to 36 s.
     */
    private function nextFlushWait(): float
    {
        if ($this->flushWait === null) {
            $this->flushWait = self::flushWait($this->flushInterval, $this->flushJitter, $this->flushRandom());
        }

        return $this->flushWait;
    }

    /**
     * The 'flush_jitter' option as used: a finite number (or numeric string) clamped to
     * 0..MAX_FLUSH_JITTER; anything else (null, a bool, NAN, INF) is FLUSH_JITTER.
     */
    public static function flushJitterOption(mixed $value): float
    {
        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value;
        }
        if (!is_int($value) && !is_float($value)) {
            return self::FLUSH_JITTER;
        }
        $v = (float) $value;
        if (!is_finite($v)) {
            return self::FLUSH_JITTER;
        }

        return min(self::MAX_FLUSH_JITTER, max(0.0, $v));
    }

    /**
     * The wait in seconds of one timed flush: $interval times a factor drawn uniformly from
     * [1 - $jitter, 1 + $jitter] with $r (in [0, 1); values outside are clamped). A jitter of 0
     * gives the interval itself. Size-triggered flushes never wait for this.
     */
    public static function flushWait(float $interval, float $jitter, float $r): float
    {
        $j = self::flushJitterOption($jitter);
        if ($j == 0.0) {
            return $interval;
        }
        if (is_nan($r)) {
            $r = 0.5;
        }
        $r = min(1.0, max(0.0, $r));

        return $interval * (1 + $j * (2 * $r - 1));
    }

    /**
     * Take the oldest points that fit in one batch.
     *
     * @return array<string, mixed>
     */
    private function takeBatch(): array
    {
        $items = [];
        $times = [];
        $size = strlen($this->prefix) + self::TOKEN_BYTES + strlen(self::BATCH_SUFFIX);
        while (!$this->buffer->isEmpty() && count($items) < $this->batchPointsCap) {
            $next = $this->buffer->bottom();
            $add = strlen($next) + self::IKEY_ITEM_BYTES + ($items === [] ? 0 : 1);
            if ($items !== [] && $size + $add > self::MAX_BATCH_BYTES) {
                break;
            }
            $this->buffer->dequeue();
            $times[] = $this->times->dequeue();
            $this->bufferBytes -= strlen($next) + self::IKEY_ITEM_BYTES;
            $items[] = $next;
            $size += $add;
        }
        if ($items !== []) {
            $this->flushWait = null; // the next timed flush draws its own wait
        }

        $batch = $this->buildBatch($items);
        $batch['items'] = $items;
        $batch['times'] = $times;

        return $batch;
    }

    /**
     * Put the points of the pending batch back at the front of the buffer, in their order and
     * with their record time, after a 429 stored nothing. The buffer bound applies: when it
     * would be exceeded the oldest points are dropped and counted.
     */
    private function requeuePending(): void
    {
        $batch = $this->pending;
        $this->pending = null;
        if ($batch === null || !isset($batch['items'])) {
            return;
        }
        for ($i = count($batch['items']) - 1; $i >= 0; $i--) {
            $this->buffer->unshift($batch['items'][$i]);
            $this->times->unshift($batch['times'][$i]);
            $this->bufferBytes += strlen($batch['items'][$i]) + self::IKEY_ITEM_BYTES;
        }
        $dropped = 0;
        while ($this->buffer->count() > self::MAX_BUFFER_POINTS) {
            $oldest = $this->buffer->shift();
            $this->times->shift();
            $this->bufferBytes -= strlen($oldest) + self::IKEY_ITEM_BYTES;
            $this->dropped++;
            $dropped++;
        }
        if ($dropped > 0 && $this->onDrop !== null) {
            try {
                call_user_func($this->onDrop, $dropped, $this->dropped);
            } catch (\Throwable $e) {
                // A callback never breaks recording.
            }
        }
    }

    /**
     * One new batch from encoded points (each without its closing brace): the next sequence
     * number, its token "<sender>:<seq>" and one ikey per point derived from it.
     *
     * @param list<string> $items
     * @return array<string, mixed>
     */
    private function buildBatch(array $items): array
    {
        $seq = ++$this->batchSeq;
        $token = $this->sender . ':' . $seq;
        $parts = [];
        foreach ($items as $i => $item) {
            $parts[] = $item . ',"ikey":"' . self::batchIkey($this->ikeyPrefix, $seq, $i) . '"}';
        }

        return [
            'body' => $this->prefix . ',"batch":"' . $token . '","data":[' . implode(',', $parts) . self::BATCH_SUFFIX,
            'n' => count($items),
            'tries' => 0,
            'token' => $token,
            'zbody' => null,
            'zdone' => false,
        ];
    }

    /**
     * A new sender identity (per client and process): 16 random bytes, as 32 hex characters
     * for the token and a 16-character base64url prefix for the ikeys.
     */
    private function newSender(): void
    {
        $id = random_bytes(16);
        $this->sender = bin2hex($id);
        $this->ikeyPrefix = rtrim(strtr(base64_encode(substr($id, 0, 12)), '+/', '-_'), '=');
        $this->batchSeq = 0;
    }

    private function waitingCount(): int
    {
        return $this->buffer->count() + ($this->pending === null ? 0 : $this->pending['n']);
    }

    /**
     * A forked child starts with an empty queue, no connection and its own counts: it never
     * sends what its parent queued. Run before anything that reads or changes that state.
     */
    private function claimOwnership(): void
    {
        $pid = $this->currentPid();
        if ($pid !== $this->ownerPid) {
            $this->forgetInherited();
            $this->ownerPid = $pid;
        }
    }

    private function forgetInherited(): void
    {
        $this->buffer = new \SplQueue();
        $this->times = new \SplQueue();
        $this->newSender();
        $this->bufferBytes = 0;
        $this->pending = null;
        $this->notBefore = 0.0;
        $this->requeued = false;
        $this->flushWait = null; // a forked child draws its own flush wait
        // Drop the inherited socket without closing it: the parent still uses it. Keep it
        // referenced so the child does not destroy the stream (over TLS that sends close_notify).
        if (is_resource($this->socket)) {
            self::$orphans[] = $this->socket;
        }
        $this->socket = null;
        $this->socketOrigin = '';
        $this->sent = 0;
        $this->failed = 0;
        $this->dropped = 0;
    }

    /**
     * Seconds that flush() and close() may spend: the client's timeout, at least one, and
     * 5 seconds when the timeout is 0 or less.
     */
    private function budget(): float
    {
        return $this->timeout > 0 ? (float) $this->timeout : 5.0;
    }

    /**
     * An option that must be a real boolean: a string such as 'false', '0' or '' means off.
     *
     * @param mixed $value
     */
    private static function boolOption($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return filter_var(trim($value), FILTER_VALIDATE_BOOLEAN);
        }

        return !empty($value);
    }

    /**
     * The flush interval asked for, in seconds, at most 30. Null when the value cannot be used
     * (not a number, not a number at all, zero or negative): the default of 10 s then applies.
     *
     * @param mixed $value
     */
    private static function intervalOption($value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $seconds = (float) $value;
        if (is_nan($seconds) || $seconds <= 0.0) {
            return null;
        }

        return min($seconds, self::MAX_FLUSH_INTERVAL);
    }

    private function log(string $line): void
    {
        if ($this->logger === null) {
            return;
        }
        if ($this->logging) {
            // A logger may record a point on this client. That point is still counted and
            // queued or sent, but a failure line raised while the logger runs is dropped:
            // otherwise a failing late point would make the logger record another one for ever.
            return;
        }
        $this->logging = true;
        try {
            call_user_func($this->logger, $this->redact($line));
        } catch (\Throwable $e) {
            // A broken logger must never break tracking.
        } finally {
            $this->logging = false;
        }
    }

    /**
     * Replace the API key, in every form it could take, with "[redacted]".
     */
    private function redact(string $text): string
    {
        if ($this->apiKey === '') {
            return $text;
        }
        $forms = [$this->apiKey, rawurlencode($this->apiKey), urlencode($this->apiKey)];
        $json = json_encode($this->apiKey, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($json) && strlen($json) > 2) {
            $forms[] = substr($json, 1, -1);
        }

        return str_replace(array_values(array_unique($forms)), '[redacted]', $text);
    }

    /**
     * @internal Monotonic clock, in seconds.
     */
    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /**
     * @internal
     */
    protected function sleepFor(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        $whole = (int) floor($seconds);
        $nanos = min(999999999, (int) (($seconds - $whole) * 1e9));
        $left = time_nanosleep($whole, $nanos);
        while (is_array($left)) {
            $left = time_nanosleep($left['seconds'], $left['nanoseconds']);
        }
    }

    /**
     * @internal Uniform in [0, 1): the draw of each timed flush's wait (CSPRNG, so forked
     * workers never share a sequence).
     */
    protected function flushRandom(): float
    {
        try {
            return random_int(0, mt_getrandmax()) / (mt_getrandmax() + 1);
        } catch (\Throwable $e) {
            return mt_rand() / (mt_getrandmax() + 1);
        }
    }

    /**
     * @internal Uniform jitter in [0, 1) seconds, added to every retry wait.
     */
    protected function jitter(): float
    {
        return mt_rand(0, 999999) / 1000000;
    }

    /**
     * @internal
     */
    protected function currentPid(): int
    {
        return (int) getmypid();
    }
}
