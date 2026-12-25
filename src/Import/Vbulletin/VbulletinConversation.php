<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** Private messages that belong together, by vBulletin's numbers. */
final readonly class VbulletinConversation
{
    /**
     * @param array<int, array{read: bool, left: bool, folder: int}> $people member => whether they had read all of it,
     *        kept none of it, and the folder of their own it is in (0 for none)
     * @param non-empty-list<VbulletinPost> $messages in the order of time; thread is 0
     */
    public function __construct(public int $id, public string $title, public array $people, public array $messages)
    {
    }
}
