<?php
// A tiny keep-alive HTTP/1.1 server for tests/keepalive.php. Usage: php keepalive_server.php <port-file> <log-file>
// It logs "CONN" for each accepted connection and "REQ <stat>" for each request (to <log-file>).
// The stat name picks the behaviour: "dies" reads the request and closes without an answer,
// "closeheader" answers with Connection: close, "bye" answers and then closes the socket,
// "redirect:<port>" answers 307 to that port, "hang" never answers. Anything else: 200 {"status":"ok"}.
[$self, $portFile, $logFile] = $argv;
$cert = $argv[3] ?? null; // a PEM with key and certificate: serve TLS instead of plain TCP
if ($cert !== null) {
    $ctx = stream_context_create(['ssl' => ['local_cert' => $cert]]);
    $server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
} else {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
}
file_put_contents($portFile, (string) (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1));
$clients = [];
$buffers = [];
function logLine(string $line): void
{
    global $logFile;
    file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
}
while (true) {
    $read = array_merge([$server], $clients);
    $w = $e = null;
    if (@stream_select($read, $w, $e, 1) === false) {
        break;
    }
    foreach ($read as $sock) {
        if ($sock === $server) {
            $c = stream_socket_accept($server, 0);
            if ($c) {
                $clients[(int) $c] = $c;
                $buffers[(int) $c] = '';
                logLine('CONN');
            }
            continue;
        }
        $id = (int) $sock;
        $data = @fread($sock, 65536);
        if ($data === false || $data === '') {
            if (feof($sock)) {
                fclose($sock);
                unset($clients[$id], $buffers[$id]);
            }
            continue;
        }
        $buffers[$id] .= $data;
        while (($pos = strpos($buffers[$id], "\r\n\r\n")) !== false) {
            $head = substr($buffers[$id], 0, $pos);
            if (!preg_match('/content-length:\s*(\d+)/i', $head, $m)) {
                $m = [0, 0];
            }
            $len = (int) $m[1];
            if (strlen($buffers[$id]) < $pos + 4 + $len) {
                break;
            }
            $body = substr($buffers[$id], $pos + 4, $len);
            $buffers[$id] = substr($buffers[$id], $pos + 4 + $len);
            parse_str($body, $form);
            $stat = (string) ($form['stat'] ?? '?');
            logLine('REQ ' . $stat);
            if ($stat === 'dies') {
                fclose($sock);
                unset($clients[$id], $buffers[$id]);
                break;
            }
            if ($stat === 'hang') {
                continue;
            }
            $payload = '{"status":"ok"}';
            $extra = '';
            $code = '200 OK';
            if (str_starts_with($stat, 'redirect:')) {
                $code = '307 Temporary Redirect';
                $extra = 'Location: http://127.0.0.1:' . substr($stat, 9) . "/ez\r\n";
                $payload = '';
            } elseif ($stat === 'closeheader') {
                $extra = "Connection: close\r\n";
            } elseif (str_starts_with($stat, 'body:')) {
                $payload = (string) base64_decode(substr($stat, 5));
            }
            fwrite($sock, "HTTP/1.1 $code\r\nContent-Type: application/json\r\n$extra" . 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload);
            // A real server closes after the answer when the request says Connection: close.
            if ($stat === 'bye' || $stat === 'closeheader' || preg_match('/^connection:\s*close/mi', $head)) {
                fclose($sock);
                unset($clients[$id], $buffers[$id]);
                break;
            }
        }
    }
}
