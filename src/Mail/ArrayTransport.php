<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Override;

/**
 * Keeps sent messages in memory (tests and previews).
 */
final class ArrayTransport implements Transport
{
    /** @var list<Message> */
    public private(set) array $messages = [];

    #[Override]
    public function send(Message $message): void
    {
        $this->messages[] = $message;
    }

    public function last(): ?Message
    {
        return array_last($this->messages);
    }
}
