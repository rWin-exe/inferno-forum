<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** A thread of vBulletin's, by its own numbers. */
final readonly class VbulletinThread
{
    /**
     * @param 'visible'|'moderated'|'deleted' $state
     * @param array{int, int, string}|null $deletion by whom, when and why
     */
    public function __construct(
        public int $id,
        public int $forum,
        public string $title,
        public int $user,
        public string $username,
        public int $createdAt,
        public int $views,
        public bool $isSticky,
        public bool $isClosed,
        public string $state,
        public string $prefix,
        public ?array $deletion = null,
    ) {
    }
}
