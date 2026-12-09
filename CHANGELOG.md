# Changelog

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
