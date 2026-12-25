<?php

// A real server for CurlTransport and register.php, which can't be tested against a fake one.
// Prints its port, then answers by path until it is killed.
//
//   php tcp-server.php [certificate.pem]

declare(strict_types=1);

$context = stream_context_create(isset($argv[1]) ? ['ssl' => ['local_cert' => $argv[1]]] : []);
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message, context: $context);
$name = (string) stream_socket_get_name($server, false);
echo substr((string) strrchr($name, ':'), 1), "\n";

while (true) {
    $client = @stream_socket_accept($server, 3600);
    if ($client === false) {
        continue;
    }
    if (isset($argv[1]) && @stream_socket_enable_crypto($client, true, \STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($client);

        continue;
    }
    $request = '';
    while (!str_ends_with($request, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $request .= $line;
    }
    $path = explode(' ', $request)[1] ?? '';
    $reply = static function (string $status, string $body, string $headers = '') use ($client): void {
        @fwrite($client, "HTTP/1.1 {$status}\r\nConnection: close\r\nContent-Length: " . \strlen($body) . "\r\n{$headers}\r\n{$body}");
    };
    switch ($path) {
        case '/echo':
            $reply('200 OK', $request, "ETag: \"abc\"\r\nX-Request-Id:  req-1 \r\n");
            break;
        case '/redirect':
            $reply('302 Found', '', "Location: /echo\r\n");
            break;
        case '/slow':
            usleep(1_000_000);
            break;
        case '/drop':
            break;
        case '/partial':
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\nshort");
            break;
        case '/endless':
            fwrite($client, "HTTP/1.1 200 OK\r\n\r\n");
            while (@fwrite($client, str_repeat('x', 65536)) !== false);
            break;
            // no break
        case '/api/v1/runtime/secrets':
            $data = [
                'projectId' => 'prj_1',
                'project' => 'shop',
                'environment' => 'dev',
                'environmentId' => 'env_1',
                'revision' => 'r1',
                'entries' => [['key' => 'GREETING', 'value' => 'hello']],
            ];
            $reply('200 OK', (string) json_encode(['success' => true, 'data' => $data]), "ETag: \"r1\"\r\n");
            break;
        default:
            $reply('404 Not Found', '');
    }
    fclose($client);
}
