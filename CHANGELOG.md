# Changelog

## 0.4.2

- Test wording cleanup.

## 0.4.1

- Retry rule: 429 and 503 with a usable `Retry-After` honour it. Without one (or with an unusable
  one) they are retried with the 502/504 backoff (about 1, 2, 4, 8, 16 s, capped at 30 s, jitter,
  5 tries); if the last try still gets such an answer the points go back to the front of the buffer
  in order with their `t` (not counted as failed; the batch cap is not lowered), the client waits
  before sending again, and points are dropped (counted as dropped) only if the buffer overflows.
  An answer whose body says "do not retry" (first 64 KiB, any letter case) is final whatever its
  status. 502, 504, timeouts and lost connections are retried as before.
- Adaptive batch cap: a 429 with `Retry-After` for a batch of more than 100 points lowers the
  client's cap from 1,000 to 100 points for good; the batch's points return to the front of the
  buffer in order, with their record time, and go out again in batches of at most 100 (not
  counted as failed). `$client->batchPointsCap()` reads the cap.
- Flush jitter: a timed flush now waits the flush interval in use times a factor drawn uniformly
  from 0.8 to 1.2, drawn again for every flush (not once per process; the draw comes from
  `random_int`, so forked workers never share a sequence), so clients started together no longer
  flush in lockstep. With the default 10 s interval that is 8 to 12 s; in fast mode 0.8 to 1.2 s.
  New option `'flush_jitter'` (default 0.2; `0` turns it off, so the wait is exactly the interval;
  clamped to 0..0.5). The jittered wait is not clamped to 30 s: a 30 s interval may wait up to
  36 s. As before, PHP checks the wait on each `count()`/`value()` call. Full (1,000-point /
  64 KiB) batches still go out at once, and `flush()`, `close()`, the end of the script and
  retries are never delayed; backoff is unchanged.
- New `Client::FLUSH_JITTER`, `Client::MAX_FLUSH_JITTER`, `Client::flushJitterOption()` and
  `Client::flushWait()`.

## 0.4.0 (unreleased)

- Batching is on by default: `new Client($key)` batches unless `['batch' => false]` (or
  `'batching' => false`).
- A batch goes out at 1,000 points or 64 KiB of JSON, or when its oldest waiting point has
  waited the flush interval (checked on each `count()` and `value()` call), on `flush()`, on
  `close()` and at the end of the script. Requests carry at most 1,000 points and 64 KiB of JSON
  (was 7 KiB); larger sets are split. With points of a typical size, 64 KiB is reached first.
- The flush interval is 10 s by default. `'flush_interval'` (seconds, may be a float) sets it per
  client, up to 30 s: a longer one is clamped to 30, and zero, a negative number or a non-number
  falls back to the default. `'fast' => true` uses 1 s; an explicit `'flush_interval'` wins over
  it.
- Alert delay can be up to the flush interval (plus up to 20% from jitter, since 0.4.1); use fast
  mode for alert-critical keys.
- Flush times are randomized by up to 20% to spread load.
- Points still in the buffer when the process is killed or ends without a normal exit are not sent unless flush or close was called first.
- Batches of 10 points or more are zstd-compressed (level 3) when the optional `zstd` extension
  is loaded; single points and small batches go uncompressed. A 415, or a 400 to a compressed
  body, sends the same batch again uncompressed and turns compression off for the client.
  `'compress' => false` opts out.
- One batch id per request (`"batch": "<sender>:<seq>"` in the body and the `X-Ez-Batch-Id`
  header) and one `ikey` per point derived from it (`Client::batchIkey`); every point carries the
  second it was recorded (`t`). A retry re-sends the same bytes, so a partly stored batch is not
  stored twice. A clone or a forked child gets its own sender id.
- Retries: 429, 502, 503, 504, timeouts and network errors (also after the request was written),
  with exponential backoff and jitter (`Client::backoffSeconds`: 0.5 s base, 30 s cap,
  `Retry-After` honoured), at most 5 tries (`'max_tries'`). Other 4xx answers are not retried.
- `'on_drop'` and `$client->dropped()` for points dropped when the 10,000-point buffer is full
  (the batch being retried now counts toward it); `stats()['dropped']` as before.

## 0.2.2 (unreleased)

- Without batching, a client keeps one connection and sends every point on it (the socket code the
  batch path already used). `'keepalive' => false` opens a new connection per point as 0.2.1 did.
  `close()` closes the kept connection.
- A connection the server closed, one idle for over 15 s or one the last answer said to close is
  replaced before anything is written. A request that fails after it was written is not retried: the
  point may already be stored. The call returns `false` and is counted failed.
- A `clone` never uses or closes the connection of the original. A forked child never uses it; over
  `https://`, the child's normal exit can close the parent's kept connection (TLS close_notify), and
  the parent reconnects before its next write (see the README).
- Only the first 64 KiB of an answer are looked at; one rule for an error answer in every SDK:
  `status` is `"error"`, or `error` is a non-empty string or `true` (`{"error":0}`, `[]`, `{}` are not).
- The error text is redacted first and then cut to 200 characters, so a key at the cut is never shown in part.
- A trailing slash on a base URL ending in `/api/ez` no longer changes the endpoint.
- README: the Connections and Endpoint sections; the Tests section no longer names the nonexistent `tests/run.php`.

## 0.2.1 (unreleased)

- Single points are sent as `POST /ez` with the key in the form body, never in the URL.
- A non-2xx answer, or a 200 whose body says `{"status":"error"}`, returns `false`; a redirect is not followed.
