<?php

/*
 * Two local HTTP servers in one process: one stands in for the API, the other
 * for the upload and media hosts. MockApi starts it and holds the answers.
 *
 *     php mock-server.php <routes.json> <requests.log>
 *
 * It prints both ports, writes every request to the log before answering it,
 * and stops when its standard input is closed.
 */

declare(strict_types=1);

[, $routesFile, $logFile] = $argv;
$routes = json_decode((string) file_get_contents($routesFile), true, flags: JSON_THROW_ON_ERROR);
$counters = [];

$servers = [];
$ports = [];
foreach (['api', 'external'] as $name) {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    if ($server === false) {
        exit(1);
    }
    $servers[$name] = $server;
    $ports[$name] = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
}
$external = "http://127.0.0.1:{$ports['external']}";
fwrite(STDOUT, json_encode($ports) . "\n");

/** @var array<int, array{socket: resource, server: string, input: string}> $clients */
$clients = [];

/** Returns the request once it is complete. */
$parse = static function (string $input): ?array {
    $end = strpos($input, "\r\n\r\n");
    if ($end === false) {
        return null;
    }
    $lines = explode("\r\n", substr($input, 0, $end));
    [$method, $path] = explode(' ', (string) array_shift($lines));
    $headers = [];
    foreach ($lines as $line) {
        [$header, $value] = explode(':', $line, 2);
        $headers[strtolower($header)] = trim($value);
    }
    $length = (int) ($headers['content-length'] ?? 0);
    if (strlen($input) < $end + 4 + $length) {
        return null;
    }

    return [
        'method' => $method,
        'path' => $path,
        'headers' => $headers,
        'body' => base64_encode(substr($input, $end + 4, $length)),
    ];
};

while (true) {
    $read = [STDIN, ...array_values($servers), ...array_column($clients, 'socket')];
    $write = $except = null;
    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }
    foreach ($read as $socket) {
        if ($socket === STDIN) {
            exit(0);
        }
        $name = array_search($socket, $servers, true);
        if ($name !== false) {
            $client = stream_socket_accept($socket, 0);
            if ($client !== false) {
                stream_set_blocking($client, false);
                $clients[(int) $client] = ['socket' => $client, 'server' => $name, 'input' => ''];
            }
            continue;
        }

        $id = (int) $socket;
        $chunk = fread($socket, 1 << 20);
        if ($chunk === '' || $chunk === false) {
            if (feof($socket)) {
                fclose($socket);
                unset($clients[$id]);
            }
            continue;
        }
        $clients[$id]['input'] .= $chunk;
        $seen = $parse($clients[$id]['input']);
        if ($seen === null) {
            continue;
        }
        $clients[$id]['input'] = '';
        file_put_contents(
            $logFile,
            json_encode(['server' => $clients[$id]['server']] + $seen, JSON_THROW_ON_ERROR) . "\n",
            FILE_APPEND,
        );

        $route = $seen['method'] . ' ' . explode('?', $seen['path'])[0];
        $answers = $routes[$route] ?? $routes['*'];
        $index = $counters[$route] ?? 0;
        $counters[$route] = $index + 1;
        $answer = $answers[min($index, count($answers) - 1)];

        if ($answer['kind'] === 'hang') {
            // Accept the request and stay silent until the client gives up.
            continue;
        }
        if ($answer['kind'] !== 'drop') {
            $body = str_replace('{external}', $external, (string) base64_decode($answer['body'], true));
            $head = "HTTP/1.1 {$answer['status']} Mock\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n";
            foreach ($answer['headers'] as $header => $value) {
                $head .= $header . ': ' . str_replace('{external}', $external, $value) . "\r\n";
            }
            $whole = $answer['kind'] === 'reply';
            stream_set_blocking($socket, true);
            fwrite($socket, "{$head}\r\n" . ($whole ? $body : substr($body, 0, -1)));
            if ($answer['kind'] === 'stall') {
                // Everything but the last byte has been sent. Send no more.
                stream_set_blocking($socket, false);
                continue;
            }
        }
        fclose($socket);
        unset($clients[$id]);
    }
}
