<?php

declare(strict_types=1);

/*
 * Scripted SMTP server for tests: accepts one connection, answers a fixed
 * dialogue and writes the client's side of the conversation to a file.
 *
 *   php fake-smtp-server.php <transcript-file> [--no-starttls-offer]
 *
 * Prints the listening port on stdout, then serves one session.
 */

[$_, $transcriptFile] = $argv;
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
$transcript = '';
$send = static fn (string $line) => fwrite($client, $line . "\r\n");
$read = static function () use ($client, &$transcript): string {
    $line = (string) fgets($client, 4096);
    $transcript .= $line;
    return rtrim($line, "\r\n");
};

$send('220 fake.test ESMTP ready');
while (($line = $read()) !== '') {
    $verb = strtoupper(strtok($line, ' :'));
    match ($verb) {
        'EHLO' => $send("250-fake.test\r\n250-SIZE 1000000\r\n250 AUTH PLAIN LOGIN"),
        'AUTH' => $send('235 2.7.0 Authentication successful'),
        'RCPT' => $send(match (true) {
            str_contains($line, 'nobody@') => "550-5.1.1 The address does not exist.\r\n550 5.1.1 Check it for typing errors.",
            str_contains($line, 'relay@') => '554 5.7.1 Relay access denied',
            str_contains($line, 'later@') => '451 4.7.1 Try again later',
            default => '250 2.1.5 OK',
        }),
        'MAIL' => $send('250 2.1.0 OK'),
        'DATA' => (static function () use ($send, $read): void {
            $send('354 End data with <CR><LF>.<CR><LF>');
            while ($read() !== '.') {
                // body lines are recorded by $read
            }
            $send('250 2.0.0 Queued');
        })(),
        'QUIT' => $send('221 2.0.0 Bye'),
        default => $send('502 5.5.2 Command not recognized'),
    };
    if ($verb === 'QUIT') {
        break;
    }
}
file_put_contents($transcriptFile, $transcript);
