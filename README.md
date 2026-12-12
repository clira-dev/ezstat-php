# EzStat PHP SDK

Simple stat tracking for your PHP applications.

## Installation

Install via Composer:

```bash
composer require clira-dev/ezstat
```

## Usage

```php
<?php

require 'vendor/autoload.php';

use EzStat\Client;

// Initialize with your API key
$client = new Client("your_api_key_here");

// Track counts (increment by 1)
$client->count("page_views");
$client->count("api_requests");

// Track counts with increment
$client->count("user_signups", 5);

// Track values
$client->value("load_time", 42.5);
$client->value("response_size", 1024);
$client->value("temperature", 23.7);
```

## Laravel Example

```php
// config/services.php
'ezstat' => [
    'api_key' => env('EZSTAT_API_KEY'),
],

// app/Http/Middleware/TrackPageViews.php
public function handle($request, Closure $next)
{
    $client = new \EzStat\Client(config('services.ezstat.api_key'));
    $client->count('page_views');
    
    return $next($request);
}
```

## Batching (on by default)

Since 0.4.0, `count()` and `value()` keep points in memory and send them together. To send
each point in its own request, as 0.2 did by default:

```php
$client = new Client("your_api_key_here", 5, ['batch' => false]); // or 'batching' => false
```

With batching on:

- A batch is sent when it holds 1,000 points or 64 KiB of JSON, or when its oldest waiting point
  has waited the flush interval (10 seconds by default), whichever comes first. PHP has no
  background thread, so the flush interval is checked on each `count()` and `value()` call. Each
  timed flush waits the flush interval times a factor drawn between 0.8 and 1.2
  (`'flush_jitter'`, default 0.2), drawn again for every flush, so processes started together do
  not all flush at the same moment; `'flush_jitter' => 0` waits exactly the interval, and a full
  batch never waits. A request never carries more than 1,000 points (the server takes at most
  1000 points or 1,000,000 bytes per request) or 64 KiB of JSON; more points are split. With
  points of a typical size, the 64 KiB limit is reached before the 1,000 points.
- The flush interval is set per client, in seconds, and may be a float:
  `'flush_interval' => 2.5`. The longest one used is 30 seconds: a longer one is clamped to 30.
  Zero, a negative number and anything that is not a number are not used: the default of 10
  seconds applies. `'fast' => true` uses a flush interval of 1 second; an explicit
  `'flush_interval'` wins over it. The default stays 10 seconds. The jitter applies to the
  interval in use, so the default waits 8 to 12 seconds and fast mode 0.8 to 1.2 seconds; the
  jittered wait is not clamped to 30 seconds, so a 30 second interval may wait up to 36 seconds.
  Size-triggered flushes (1,000 points or 64 KiB), `flush()`, `close()`, the end of the script and
  retries are never delayed by it.
- Points still waiting are also sent when the script ends. Call `$client->flush()` to send
  them now and keep going, or `$client->close()` to send them and stop, for example when a
  worker shuts down.
- A batch of 10 points or more is compressed with zstd (level 3) when the `zstd` extension is
  loaded; smaller batches, and every batch without the extension, go uncompressed. If the
  server answers 415, or 400 to a compressed body, the same batch is sent again uncompressed
  and the client stops compressing. `'compress' => false` turns compression off.
- Each point carries the second it was recorded (`t`). Each batch carries one batch id
  (`"batch": "<sender>:<seq>"`, also sent as the `X-Ez-Batch-Id` header), and each point an
  `ikey` derived from it. A retry sends the same bytes, so a batch that was partly stored before
  an error is not stored twice.
- A batch is retried on 502 and 504, on a timeout and on a lost or refused connection, with
  exponential backoff and jitter (0.5 s doubling, at most 30 s between tries). 429 and 503 with a
  usable `Retry-After` header (seconds or an HTTP date, honoured up to 300 seconds) wait that long.
  429 and 503 without one are retried with the same backoff; if the last try (five in all,
  `'max_tries'`) still gets such an answer, the batch is not counted as failed and not lost: its
  points go back to the front of the buffer, in order, with their original `t`, and the client
  waits a long backoff step before it sends again. They are dropped (and counted as dropped) only
  if the 10,000-point buffer overflows. An answer whose body says "do not retry" (looked for in
  the first 64 KiB, in any letter case) is final whatever its status, even with `Retry-After`.
  Any other answer, 4xx included, is not retried.
- If the server refuses a batch of more than 100 points with 429 and `Retry-After`, the client
  lowers its batch size cap from 1,000 to 100 points for the rest of its life. The points of that
  batch go back to the front of the buffer in their original order, with the time they were
  recorded, and leave again in batches of at most 100 points (nothing was stored, so they are not
  counted as failed). The 10,000-point buffer bound still applies. A 429 for a batch of 100 points
  or fewer is retried as it is. `$client->batchPointsCap()` returns the current cap.
- Batches reuse one open connection.
- Up to 10,000 points can wait. If more arrive, for example while the network is down, the
  oldest are dropped, counted in `$client->stats()['dropped']` (also `$client->dropped()`),
  and passed to an `'on_drop'` callable as `($n, $total)` when you set one.
- `count()` and `value()` return `true` when the point is queued.
- `$client->stats()` returns how many points were sent, failed and dropped. With batching off,
  `sent` counts the points that got an HTTP answer, whatever its status; with batching on, it
  counts the points the server accepted.
- Your API key never appears in an error message or a log line. To get one line for each
  batch or point that could not be sent, pass a `'logger'` callable, for example
  `'logger' => function (string $line) { error_log($line); }`. Without it, nothing is logged
  until the script ends: then, if the end-of-script flush could not send some points, one line
  with the count only goes to stderr.

Good to know:

- Alert delay can be up to the flush interval (plus up to 20% from jitter); use fast mode for
  alert-critical keys.
- Flush times are randomized by up to 20% to spread load.
- Points still in the buffer when the process is killed or ends without a normal exit are not sent unless flush or close was called first.
- The server stores a batch whole or not at all. The client checks each stat name and number
  before queueing it, so one invalid point does not hold back the others; `count()` and
  `value()` return `false` for a point they refuse. Use each stat name for one kind of point:
  counts or values.
- Each point is timed when it is recorded (whole seconds, from this machine's clock). A
  long-running script, such as a queue worker, should still call `$client->flush()` regularly,
  for example after each job, since nothing is sent between calls.
- `count()` and `value()` never wait out a `Retry-After`: the batch is tried again on a later
  call once the wait is over, and one call sends at most one batch. `flush()` and `close()`
  wait for it only as long as the client's timeout allows: they spend about `$timeout`
  seconds (5 when `$timeout` is 0 or less), a request already under way finishes within its
  own timeout, and points they did not send stay queued after `flush()` and are counted
  failed after `close()`. Most points a logger records during `flush()` or `close()`, and a
  batch the logger fills, wait for the next call; up to one batch of them can still go out in
  the same call. `close()` counts them failed, except a point recorded while `close()` logs its
  last line ("N points not sent before the client closed"), which is dropped and not counted.
- Points recorded in a shutdown function registered after the client, or in a destructor, are
  still sent: the client closes last, and a point recorded after that goes out in a request of
  its own.
- A client cannot be serialized, and a copy made with `clone` starts with an empty queue, so
  the same points are never sent twice.
- Create one client and reuse it for the whole script. If a process stops without ending
  normally, for example when it is killed, the points still waiting in it are not sent.
- A process started with `pcntl_fork()` starts with an empty queue and its own counts: it
  sends only the points it records itself.
- Batching needs no extension: the client opens one ordinary connection itself and keeps it
  open between batches. Sending to an `https://` address needs the standard `openssl`
  extension.
- A process that stops without running its shutdown functions, for example one killed with
  `SIGKILL`, sends nothing more. Under PHP-FPM the end-of-script flush delays the end of the
  response unless `fastcgi_finish_request()` was called first.

## Connections

Without batching, a client keeps one connection to the server open and sends every point on it
(0.2.1 opened a new one, with a new TLS handshake, for each point). The connection is an ordinary stream socket, so there is no
extension to install beyond `openssl` for `https://` addresses.

- A connection the server closed while it was idle, one idle for more than 15 seconds, or one
  the last answer said to close, is replaced **before** anything is written.
- A request that fails after it was written (a reset, a timeout, an answer cut short) is **not**
  sent again on a new connection: the server may already have stored the point. The call returns
  `false` and counts as failed, as in 0.2.1.
- The `$timeout` applies to opening the connection and to each request, as before. A redirect is
  never followed.
- A copy made with `clone` never uses or closes the connection of the original: it opens its own.
- A process started with `pcntl_fork()` never uses the original's connection: it opens its own.
  Over plain `http://` it does not close it either. Over `https://`, when the child process ends
  normally, PHP closes the TLS streams it inherited, which sends a TLS close_notify on the shared
  connection, so the server closes the parent's kept connection. The parent usually notices this
  before its next write and opens a new connection. No point is counted twice. A parent send made
  in the moment the child ends, or one under way, can fail and is counted failed; it is not sent
  again (see above).
- `'keepalive' => false` opens a new connection for each point, as 0.2.1 did.
  `close()` closes the kept connection; the client still works afterwards.

## Endpoint

A base URL ending in `/api/ez` (the default; a trailing slash is ignored) is swapped for `/ez` for
single points. Any other base URL is used as given.

## API

### `new Client(string $apiKey, int $timeout = 5, array $options = [])`

Create a new EzStat client.

- `$apiKey` (string): Your EzStat API key
- `$timeout` (int, optional): Request timeout in seconds. Defaults to 5.
- `$options` (array, optional):
  - `'batch'` (bool): Send points in batches (see above). Defaults to `true`. A string such
    as `'false'`, `'0'` or `''` means off. `'batching'` is the same and wins when both are given.
  - `'flush_interval'` (float): Seconds the oldest waiting point may wait before its batch is
    sent. Defaults to 10. At most 30: a longer one is clamped to 30. Zero, a negative number and
    anything that is not a number are not used: the default of 10 applies. It wins over `'fast'`
    when both are given.
  - `'fast'` (bool): Use a flush interval of 1 second. Defaults to `false`.
  - `'compress'` (bool): zstd for batches of 10 points or more. Defaults to `true`.
  - `'max_tries'` (int): Tries per batch, the first included. Defaults to 5; at most 20.
  - `'backoff_base'` (float): Base of the retry backoff in seconds. Defaults to 0.5.
  - `'on_drop'` (callable): Called as `fn(int $n, int $total)` when the buffer is full and its
    oldest point is dropped.
  - `'flush_jitter'` (float): Spread of the timed flush. Each timed flush waits the flush interval
    in use (10 s by default, 1 s in fast mode) times a factor drawn from
    `[1 - flush_jitter, 1 + flush_jitter]`, again for every flush. Defaults to 0.2 (8 to 12 s by
    default, 0.8 to 1.2 s in fast mode); `0` turns it off (exactly the interval); values above
    0.5 count as 0.5. The jittered wait is not clamped to 30 s: a 30 s interval may wait up to
    36 s. Size-triggered flushes, `flush()`, `close()` and retries are never delayed.
  - `'logger'` (callable): With batching on, receives one line for each batch or point that
    could not be sent. Defaults to none.
  - `'base_url'` (string): Where points are sent, for example a test server. Defaults to the
    EzStat API.
  - `'keepalive'` (bool): Without batching, reuse one connection for the points (see
    "Connections"). Defaults to `true`; `false` opens one per point.

### `client->count(string $stat, int $count = 1): bool`

Increment a stat by a count.

- `$stat` (string): Stat name
- `$count` (int, optional): Amount to increment. Defaults to 1.
- Returns: `true` on success, `false` on error. With batching on: `true` when the point is queued.

### `client->value(string $stat, float|int $value): bool`

Record a value for a stat.

- `$stat` (string): Stat name
- `$value` (float|int): Value to record
- Returns: `true` on success, `false` on error. With batching on: `true` when the point is queued.

### `client->flush(): void`

With batching on: sends the points waiting now and waits for the answers. After `$timeout`
seconds it starts no new request; a request already under way may finish, and points still
waiting stay queued.

### `client->close(): void`

With batching on: sends the points still waiting, then stops. After `$timeout` seconds it
starts no new request; a request already under way may finish, and points still waiting are
counted as failed. Points recorded after `close()` are refused. Calling it again does nothing.
It runs on its own when the script ends.

### `client->stats(): array`

Returns an array with the number of points `'sent'`, `'failed'` and `'dropped'` so far.

## Error Handling

The SDK fails silently by design - tracking errors should never crash your app. All methods return `true` on success and `false` on failure. With batching on, `true` means the point is queued; `$client->stats()` shows what happened to it.

```php
if (!$client->count("page_views")) {
    // Handle error (optional)
    error_log("EzStat tracking failed");
}
```

## Security note

Without batching, each point is sent as an HTTP `POST` to `https://api.ezstat.dev/ez` with the key and the
point in the form-encoded body, never in the URL. A non-2xx answer, or an HTTP 200 whose body is
`{"status":"error","msg":"..."}`, makes the call return `false` (the reason goes to the `logger` option, with the key redacted).

## Tests

From this directory, with plain PHP and no Composer (each script exits 0 when every check passes):

```bash
php tests/post_hardening.php   # the per-point send, against a local `php -S` mock server
php tests/keepalive.php        # connection reuse, against a local keep-alive server
php tests/batching04.php       # batching, against a local engine mock (zstd through the zstd command)
php tests/jitter041.php        # the flush jitter, against the same local engine mock
```

The same tests also run under PHPUnit, if it is installed: `composer install && vendor/bin/phpunit`.
Every test server listens on 127.0.0.1 only.

## Requirements

- PHP 8.0+
- No required dependencies; the optional `zstd` extension enables compression

## License

MIT
