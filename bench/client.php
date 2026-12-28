<?php

declare(strict_types=1);

/* Sends one upload in one request. Usage: php bench/client.php <port> <path> <bytes> <file that says go> */

[, $port, $path, $size, $go] = $argv;
$size = (int) $size;
$block = random_bytes(262_144);
$socket = stream_socket_client("tcp://127.0.0.1:{$port}") ?: exit(1);
echo "ready\n";
while (! is_file($go)) {
    usleep(500);
    clearstatcache();
}
$bytes = "PATCH {$path} HTTP/1.1\r\nHost: bench\r\nTus-Resumable: 1.0.0\r\nContent-Type: application/offset+octet-stream\r\nUpload-Offset: 0\r\nContent-Length: {$size}\r\n\r\n";
for ($sent = 0; $sent <= $size; $sent += strlen($block)) {
    while ($bytes !== '') {
        $bytes = substr($bytes, (int) fwrite($socket, $bytes));
    }
    $bytes = substr($block, 0, $size - $sent);
}
exit(str_contains((string) fgets($socket), ' 204 ') ? 0 : 1);
