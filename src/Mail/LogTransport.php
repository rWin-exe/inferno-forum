<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Override;

/**
 * Development transport: writes each message as an .eml file.
 */
final readonly class LogTransport implements Transport
{
    public function __construct(private string $directory)
    {
    }

    #[Override]
    public function send(Message $message): void
    {
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0o775, true);
        }
        $name = sprintf('%s-%s.eml', gmdate('Ymd-His'), bin2hex(random_bytes(4)));
        file_put_contents($this->directory . '/' . $name, $message->toMime('localhost'));
    }
}
