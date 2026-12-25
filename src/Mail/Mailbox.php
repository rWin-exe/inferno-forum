<?php

declare(strict_types=1);

namespace Inferno\Mail;

/** A mailbox that e-mails come back to. */
interface Mailbox
{
    /**
     * @return array<string, int> the size of each message in bytes, by an id that stays the same
     * @throws MailException when the mailbox cannot be opened
     */
    public function messages(): array;

    /** The message, or as much of a large one as matters; null if it is gone. */
    public function read(string $id): ?string;

    public function delete(string $id): void;

    /** Ends the visit; what was deleted is gone after it. */
    public function close(): void;
}
