<?php

declare(strict_types=1);

namespace Inferno\Website;

/** A website that shows comments from this board below its pages. */
final readonly class Website
{
    /** @param list<string> $origins its addresses, such as "https://blog.example" */
    public function __construct(
        public int $id,
        public string $title,
        public array $origins,
        /** The forum its threads go to, 0 while none is chosen. */
        public int $nodeId,
        /** Who starts the threads, 0 when the account is gone. */
        public int $userId,
        /** Whether a page gets its thread when it is first opened, not with the first comment. */
        public bool $startsEarly,
        public bool $isActive,
    ) {
    }

    public function covers(string $address): bool
    {
        return in_array(PageAddress::origin($address), $this->origins, true);
    }
}
