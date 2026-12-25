<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** A forum of vBulletin's, whichever version it is. */
final readonly class VbulletinForum
{
    public function __construct(
        public int $id,
        /** The forum it is in; 0 at the top. */
        public int $parent,
        public string $title,
        public string $description,
        public int $order,
        /** See VbulletinBits. */
        public int $options,
        public bool $isCategory = false,
        /** Where it leads, if it only leads elsewhere. */
        public string $link = '',
        public string $password = '',
        public string $sort = '',
        /** Whether lists of forums show it. */
        public bool $isListed = true,
    ) {
    }

    public function is(int $bit): bool
    {
        return ($this->options & $bit) !== 0;
    }

    /** @return 'link'|'category'|'forum' */
    public function kind(): string
    {
        return $this->link !== '' ? 'link' : ($this->isCategory ? 'category' : 'forum');
    }

    public function hasPassword(): bool
    {
        return $this->password !== '' && $this->is(VbulletinBits::PASSWORD);
    }
}
