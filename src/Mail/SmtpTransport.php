<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Override;
use SensitiveParameter;

/**
 * Minimal, dependency-free SMTP client: implicit TLS ("ssl") or STARTTLS
 * ("tls", required — never silently downgraded), AUTH PLAIN/LOGIN.
 */
final class SmtpTransport implements Transport
{
    /** @var resource|null */
    private $socket = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port = 587,
        private readonly string $encryption = 'tls',
        private readonly string $username = '',
        #[SensitiveParameter] private readonly string $password = '',
        private readonly int $timeout = 10,
    ) {
    }

    #[Override]
    public function send(Message $message): void
    {
        try {
            $this->connect();
            $this->command('MAIL FROM:<' . ($message->returnPath !== '' ? $message->returnPath : $message->fromAddress) . '>', 250);
            $this->recipient($message->to);
            $this->command('DATA', 354);

            $domain = substr((string) strrchr($message->fromAddress, '@'), 1) ?: 'localhost';
            $data = preg_replace('/^\./m', '..', str_replace("\r\n", "\n", $message->toMime($domain))) ?? '';
            $this->write(str_replace("\n", "\r\n", $data) . "\r\n.");
            $this->expect(250);
            $this->command('QUIT', 221);
        } finally {
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
            $this->socket = null;
        }
    }

    /**
     * Signs in and out again, to find out whether the settings are right.
     *
     * @throws MailException
     */
    public function check(): void
    {
        try {
            $this->connect();
            $this->command('QUIT', 221);
        } finally {
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
            $this->socket = null;
        }
    }

    private function connect(): void
    {
        $scheme = $this->encryption === 'ssl' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host]]);
        $socket = @stream_socket_client("{$scheme}://{$this->host}:{$this->port}", $errno, $error, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new MailException("SMTP connection to {$this->host}:{$this->port} failed: {$error}");
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;

        $this->expect(220);
        $capabilities = $this->ehlo();

        if ($this->encryption === 'tls') {
            if (!in_array('STARTTLS', $capabilities, true)) {
                throw new MailException('SMTP server does not offer STARTTLS; refusing to send credentials in clear text.');
            }
            $this->command('STARTTLS', 220);
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                throw new MailException('STARTTLS negotiation failed.');
            }
            $capabilities = $this->ehlo();
        }

        if ($this->username !== '') {
            $auth = implode(' ', array_filter($capabilities, static fn (string $c): bool => str_starts_with($c, 'AUTH')));
            if (str_contains($auth, 'PLAIN')) {
                $this->command('AUTH PLAIN ' . base64_encode("\0{$this->username}\0{$this->password}"), 235);
            } else {
                $this->command('AUTH LOGIN', 334);
                $this->command(base64_encode($this->username), 334);
                $this->command(base64_encode($this->password), 235);
            }
        }
    }

    /**
     * @return list<string> upper-cased capability lines
     */
    private function ehlo(): array
    {
        $hostname = (function_exists('gethostname') ? gethostname() : false) ?: 'localhost';
        $lines = $this->command('EHLO ' . $hostname, 250);
        return array_map(static fn (string $l): string => strtoupper(trim(substr($l, 4))), $lines);
    }

    /** @throws RecipientRefused when the server takes nothing for this address, now or later */
    private function recipient(string $address): void
    {
        $this->write('RCPT TO:<' . $address . '>');
        $lines = $this->answer();
        $code = self::code($lines);
        if ($code >= 500 && $code < 600) {
            throw new RecipientRefused(implode(' ', $lines));
        }
        if ($code !== 250 && $code !== 251) {
            throw new MailException('Unexpected SMTP response: ' . implode(' | ', $lines));
        }
    }

    /**
     * @param int|list<int> $expected
     * @return list<string>
     */
    private function command(string $command, int|array $expected): array
    {
        $this->write($command);
        return $this->expect($expected);
    }

    private function write(string $data): void
    {
        if ($this->socket === null || fwrite($this->socket, $data . "\r\n") === false) {
            throw new MailException('Failed to write to the SMTP server.');
        }
    }

    /**
     * @param int|list<int> $expected
     * @return list<string>
     */
    private function expect(int|array $expected): array
    {
        $lines = $this->answer();
        if (!in_array(self::code($lines), (array) $expected, true)) {
            throw new MailException('Unexpected SMTP response: ' . implode(' | ', $lines));
        }
        return $lines;
    }

    /** @param list<string> $lines */
    private static function code(array $lines): int
    {
        return (int) substr($lines[array_key_last($lines) ?? 0] ?? '0', 0, 3);
    }

    /** @return list<string> the lines of the server's next answer */
    private function answer(): array
    {
        $lines = [];
        while ($this->socket !== null && ($line = fgets($this->socket, 1024)) !== false) {
            $lines[] = rtrim($line);
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return $lines;
    }
}
