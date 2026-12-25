<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Mail\Mailbox;
use Inferno\Mail\MailException;
use Override;

/** A mailbox in memory that writes down what is read from it. */
final class ArrayMailbox implements Mailbox
{
    /** @var array<string, string> */
    public array $messages = [];
    /** @var list<string> */
    public array $read = [];
    public ?string $error = null;

    #[Override]
    public function messages(): array
    {
        if ($this->error !== null) {
            throw new MailException($this->error);
        }
        return array_map(strlen(...), $this->messages);
    }

    #[Override]
    public function read(string $id): ?string
    {
        $this->read[] = $id;
        return $this->messages[$id] ?? null;
    }

    #[Override]
    public function delete(string $id): void
    {
        unset($this->messages[$id]);
    }

    #[Override]
    public function close(): void
    {
    }
}
