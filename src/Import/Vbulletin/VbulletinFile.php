<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** A file of a post or message, by vBulletin's numbers. It lies in the database, or in a directory of its member's. */
final readonly class VbulletinFile
{
    /**
     * @param int $stored its number in the table that holds what is in it, which files on disk are named after
     * @param int $storedBy whose directory it is in
     */
    public function __construct(
        public int $id,
        public bool $ofPost,
        public int $owner,
        public int $user,
        public string $name,
        public int $createdAt,
        public int $downloads,
        public int $stored,
        public int $storedBy,
    ) {
    }
}
