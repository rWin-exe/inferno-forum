<?php

declare(strict_types=1);

/*
 * Scripted POP3 server for tests: serves the messages in a directory to one
 * client, and deletes on QUIT what the client asked to delete.
 *
 *   php fake-pop3-server.php <directory> <transcript-file>
 *
 * Prints the listening port on stdout. The account is board / s3cret.
 */

[$_, $directory, $transcriptFile] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$error}\n");
    exit(1);
}
echo explode(':', (string) stream_socket_get_name($server, false))[1], "\n";
fflush(STDOUT);
$client = stream_socket_accept($server, 10);
if ($client === false) {
    exit(1);
}

$files = glob($directory . '/*.eml') ?: [];
$delete = [];
$transcript = '';
$send = static fn (string $line) => fwrite($client, $line . "\r\n");
$list = static function (callable $line) use ($files, $send): void {
    $send('+OK');
    foreach ($files as $i => $file) {
        $send($line($i + 1, $file));
    }
    $send('.');
};
$body = static function (string $text) use ($send): void {
    $send('+OK');
    foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $line) {
        $send(str_starts_with($line, '.') ? '.' . $line : $line);
    }
    $send('.');
};

$send('+OK fake.test POP3 ready');
while (($line = fgets($client, 1024)) !== false) {
    $transcript .= $line;
    [$verb, $argument, $second] = [...explode(' ', rtrim($line), 3), '', ''];
    match ($verb) {
        'USER' => $send('+OK'),
        'PASS' => $send($argument === 's3cret' ? '+OK' : '-ERR [AUTH] Authentication failed'),
        'LIST' => $list(static fn (int $n, string $file): string => $n . ' ' . (str_contains($file, 'large') ? 900_000 : filesize($file))),
        'UIDL' => $list(static fn (int $n, string $file): string => $n . ' ' . basename($file, '.eml')),
        'RETR' => $body((string) file_get_contents($files[(int) $argument - 1])),
        'TOP' => $body(implode("\n", array_slice(explode("\n", (string) file_get_contents($files[(int) $argument - 1])), 0, (int) $second))),
        'DELE' => (static function () use (&$delete, $files, $argument, $send): void {
            $delete[] = $files[(int) $argument - 1];
            $send('+OK');
        })(),
        'QUIT' => $send('+OK Bye'),
        default => $send('-ERR Unknown command'),
    };
    if ($verb === 'QUIT') {
        // Only now, as RFC 1939 says.
        array_map(unlink(...), $delete);
        break;
    }
}
file_put_contents($transcriptFile, $transcript);
