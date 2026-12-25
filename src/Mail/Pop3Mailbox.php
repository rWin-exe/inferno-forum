<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Override;
use SensitiveParameter;

/**
 * Minimal, dependency-free POP3 client (RFC 1939): implicit TLS ("ssl") or
 * STLS ("tls", required, never silently downgraded), USER and PASS.
 */
final class Pop3Mailbox implements Mailbox
{
    /** Of larger messages only the beginning is fetched. */
    private const int LARGE = 512_000;
    private const int LINES = 400;

    /** @var resource|null */
    private $socket = null;
    /** @var array<string, array{number: int, size: int}> by unique id */
    private array $messages = [];

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $encryption,
        private readonly string $username,
        #[SensitiveParameter] private readonly string $password,
        private readonly int $timeout = 10,
    ) {
    }

    #[Override]
    public function messages(): array
    {
        $this->connect();
        $sizes = [];
        $this->command('LIST');
        foreach ($this->lines() as $line) {
            [$number, $size] = [...explode(' ', $line, 3), '0'];
            $sizes[(int) $number] = (int) $size;
        }
        $this->command('UIDL');
        $this->messages = [];
        foreach ($this->lines() as $line) {
            [$number, $id] = [...explode(' ', $line, 2), ''];
            if ($id !== '') {
                $this->messages[$id] = ['number' => (int) $number, 'size' => $sizes[(int) $number] ?? 0];
            }
        }
        return array_map(static fn (array $message): int => $message['size'], $this->messages);
    }

    #[Override]
    public function read(string $id): ?string
    {
        $message = $this->messages[$id] ?? null;
        if ($message === null) {
            return null;
        }
        try {
            $this->command($message['size'] > self::LARGE ? "TOP {$message['number']} " . self::LINES : "RETR {$message['number']}");
        } catch (MailException $e) {
            // Refused for this one (deleted meanwhile, or no TOP); a lost connection concerns all.
            if ($this->isLost()) {
                throw $e;
            }
            return null;
        }
        return implode("\r\n", iterator_to_array($this->lines(), false));
    }

    #[Override]
    public function delete(string $id): void
    {
        if (isset($this->messages[$id])) {
            $this->command("DELE {$this->messages[$id]['number']}");
            unset($this->messages[$id]);
        }
    }

    #[Override]
    public function close(): void
    {
        $socket = $this->socket;
        if ($socket === null) {
            return;
        }
        try {
            // Without it, the server keeps what was deleted.
            $this->command('QUIT');
        } finally {
            fclose($socket);
            $this->socket = null;
            $this->messages = [];
        }
    }

    private function connect(): void
    {
        $scheme = $this->encryption === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host]]);
        $socket = @stream_socket_client("{$scheme}://{$this->host}:{$this->port}", $errno, $error, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new MailException("The mailbox for returned e-mails at {$this->host}:{$this->port} cannot be reached: {$error}");
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;
        $this->answer('greeting');
        if ($this->encryption === 'tls') {
            $this->command('STLS');
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                throw new MailException('The connection to the mailbox for returned e-mails could not be encrypted.');
            }
        }
        $this->command('USER ' . $this->username);
        $this->command('PASS ' . $this->password);
    }

    private function command(string $command): void
    {
        if (strpbrk($command, "\r\n") !== false) {
            throw new MailException('A POP3 command must not contain line breaks.');
        }
        if ($this->socket === null || @fwrite($this->socket, $command . "\r\n") === false) {
            throw new MailException('The connection to the mailbox for returned e-mails was lost.');
        }
        // Errors name the command, never the password in it.
        $this->answer(strtok($command, ' ') ?: '');
    }

    private function answer(string $to): void
    {
        $line = $this->socket === null ? false : fgets($this->socket, 1024);
        if ($line === false || !str_starts_with($line, '+OK')) {
            throw new MailException("The mailbox for returned e-mails answered {$to} with: " . ($line === false ? 'nothing' : trim($line)));
        }
    }

    private function isLost(): bool
    {
        return $this->socket === null || feof($this->socket) || stream_get_meta_data($this->socket)['timed_out'];
    }

    /**
     * An answer of several lines, up to the full stop that ends it.
     *
     * @return \Generator<int, string>
     */
    private function lines(): \Generator
    {
        while ($this->socket !== null && ($line = fgets($this->socket)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '.') {
                return;
            }
            yield str_starts_with($line, '.') ? substr($line, 1) : $line;
        }
        throw new MailException('The connection to the mailbox for returned e-mails was lost.');
    }
}
