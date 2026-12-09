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

## Batching (optional)

By default each `count()` and `value()` call sends one request, exactly as before.

Turn on batching to send many points in one request:

```php
$client = new Client("your_api_key_here", 5, ['batch' => true]);
```

With batching on:

- Points are kept in memory and sent together. A batch is sent when it holds 100 points or
  when it reaches 7 KB, whichever comes first.
- PHP has no background thread, so points still waiting are also sent when the script ends.
  Call `$client->flush()` to send them now and keep going, or `$client->close()` to send them
  and stop, for example when a worker shuts down.
- Batches reuse one open connection.
- Up to 10,000 points can wait. If more arrive, for example while the network is down, the
  oldest are dropped and counted.
- A batch is sent again only when nothing from it was stored: when the server answers 503 or
  429 with a `Retry-After` header (the client waits that long, up to 300 seconds, plus up to
  one second), or when the connection could not be opened. Only a failure to connect is
  retried besides those two answers. Each batch is tried at most three times. A batch that
  timed out or lost its connection is not sent again, because it may already be stored.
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

- The server stores a batch whole or not at all. The client checks each stat name and number
  before queueing it, so one invalid point does not hold back the others; `count()` and
  `value()` return `false` for a point they refuse. Use each stat name for one kind of point:
  counts or values.
- Each point is timed when its batch arrives. In a web request that is at the latest when the
  script ends. A long-running script, such as a queue worker, should call `$client->flush()`
  regularly, for example after each job.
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
  normally, for example when it is killed, the points still waiting in it are lost.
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
(0.2.1 opened a new one, with a new TLS handshake, for each point; on a benchmark through nginx
that cost 88-91% of the throughput). The connection is an ordinary stream socket, so there is no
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
  - `'batch'` (bool): Send points in batches (see above). Defaults to `false`. A string such
    as `'false'`, `'0'` or `''` means off.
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
```

The same tests also run under PHPUnit, if it is installed: `composer install && vendor/bin/phpunit`.
Every test server listens on 127.0.0.1 only.

## Requirements

- PHP 8.0+
- No external dependencies (uses stdlib only)

## License

MIT
