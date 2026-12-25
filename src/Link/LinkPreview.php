<?php

declare(strict_types=1);

namespace Inferno\Link;

use Uri\WhatWg\Url;

/** What the board knows about a page elsewhere. */
final readonly class LinkPreview
{
    public function __construct(
        public int $id,
        public string $url,
        public string $title,
        public string $description,
        public ?string $imageUrl,
        public int $failures,
        public int $requestedAt,
        public int $fetchedAt,
        public int $dueAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            url: (string) $row['url'],
            title: (string) $row['title'],
            description: (string) $row['description'],
            imageUrl: isset($row['image_url']) ? (string) $row['image_url'] : null,
            failures: (int) $row['failures'],
            requestedAt: (int) $row['requested_at'],
            fetchedAt: (int) $row['fetched_at'],
            dueAt: (int) $row['due_at'],
        );
    }

    public function isReady(): bool
    {
        return $this->title !== '';
    }

    /** Whether the page is being read for the first time right now. */
    public function isPending(int $now): bool
    {
        return !$this->isReady() && $this->requestedAt > $this->fetchedAt && $this->requestedAt > $now - LinkPreviews::PENDING_SECONDS;
    }

    /**
     * Where the link leads, as readers know it: the host in the address, not
     * a name the page gives itself. Names with letters of other scripts keep
     * their coded form, since some of those look like Latin ones.
     */
    public function site(): string
    {
        $url = Url::parse($this->url);
        $host = $url?->getUnicodeHost() ?? '';
        if (preg_match('/^[\p{Latin}\p{Nd}.-]+$/u', $host) !== 1) {
            $host = $url?->getAsciiHost() ?? '';
        }
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
