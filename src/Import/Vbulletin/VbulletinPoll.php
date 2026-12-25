<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** A poll of vBulletin's, by its own numbers. */
final readonly class VbulletinPoll
{
    /**
     * @param list<string> $options
     * @param list<array{user: int, option: int, at: int}> $votes option is an index into $options
     * @param int $closesAt 0 for never
     */
    public function __construct(
        public int $thread,
        public string $question,
        public array $options,
        public array $votes,
        public bool $takesSeveral,
        public int $createdAt,
        public int $closesAt,
    ) {
    }
}
