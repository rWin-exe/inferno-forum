<?php

declare(strict_types=1);

namespace Inferno\Website;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Str;

/** Which thread holds the comments on which page of a website. */
final readonly class WebsitePages
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Websites $websites,
    ) {
    }

    /** The thread with the comments on a page, 0 when it has none yet. */
    public function threadOf(string $address): int
    {
        $threads = array_map(intval(...), $this->db->pairs(
            'SELECT url_hash, thread_id FROM website_pages WHERE url_hash IN (?)',
            [[self::hash($address), self::hash($address, anyCase: true)]],
        ));
        return ($threads[self::hash($address)] ?? 0) ?: $threads[self::hash($address, anyCase: true)] ?? 0;
    }

    /**
     * The page a thread belongs to, if any.
     *
     * @return array{url: string, title: string, host: string}|null
     */
    public function ofThread(int $threadId): ?array
    {
        // Most boards show no comments elsewhere: nothing to ask the database then.
        if ($this->websites->all() === []) {
            return null;
        }
        $row = $this->db->first('SELECT url, title FROM website_pages WHERE thread_id = ? ORDER BY id LIMIT 1', [$threadId]);
        return $row === null ? null : ['url' => (string) $row['url'], 'title' => (string) $row['title'], 'host' => self::host((string) $row['url'])];
    }

    /**
     * Keeps that a page has its comments in a thread, under each of its
     * addresses. An address that led elsewhere follows.
     *
     * @param list<string> $addresses
     * @param bool $anyCase whether capital and small letters are the same in them, as
     *                      for addresses another forum kept in small letters only
     */
    public function remember(Website $site, array $addresses, string $title, int $threadId, bool $anyCase = false): void
    {
        foreach (array_unique($addresses) as $address) {
            $this->db->upsert('website_pages', [
                'website_id' => $site->id,
                'url_hash' => self::hash($address, $anyCase),
                'url' => $address,
                'title' => Str::limit($title, 200, '…'),
                'thread_id' => $threadId,
                'created_at' => $this->clock->timestamp(),
            ], ['url_hash'], ['website_id', 'title', 'thread_id']);
        }
    }

    /**
     * Claims an address for the thread about to be started, so that two
     * readers who want to write the first comment at the same moment share
     * one. Only inside a transaction.
     *
     * @return int the thread that is there already, 0 when it can be started
     */
    public function claim(Website $site, string $address, string $title): int
    {
        $this->db->insertIgnore('website_pages', [
            'website_id' => $site->id,
            'url_hash' => self::hash($address),
            'url' => $address,
            'title' => Str::limit($title, 200, '…'),
            'thread_id' => 0,
            'created_at' => $this->clock->timestamp(),
        ], ['url_hash']);
        return (int) $this->db->scalar('SELECT thread_id FROM website_pages WHERE url_hash = ?' . $this->db->dialect->lockRows(), [self::hash($address)])
            ?: $this->threadOf($address);
    }

    /** A thread went into another one: the page's comments are there now. */
    public function carry(int $threadId, int $successorId): void
    {
        $this->db->update('website_pages', ['thread_id' => $successorId], ['thread_id' => $threadId]);
    }

    /**
     * The website's latest pages with a thread, for the administrators.
     *
     * @return list<array{url: string, title: string, thread_id: int, thread: string, replies: int}>
     */
    public function latest(int $websiteId, int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'url' => (string) $row['url'],
            'title' => (string) $row['title'],
            'thread_id' => (int) $row['thread_id'],
            'thread' => (string) $row['thread_title'],
            'replies' => (int) $row['reply_count'],
        ], $this->db->select(
            'SELECT p.url, p.title, p.thread_id, t.title AS thread_title, t.reply_count FROM website_pages p
             INNER JOIN threads t ON t.id = p.thread_id
             WHERE p.website_id = ? AND p.id = (SELECT MIN(o.id) FROM website_pages o WHERE o.thread_id = p.thread_id)
             ORDER BY p.created_at DESC, p.id DESC LIMIT ?',
            [$websiteId, $limit],
        ));
    }

    /** @return array<int, int> website id => threads its pages have */
    public function counts(): array
    {
        return array_map(intval(...), $this->db->intPairs('SELECT website_id, COUNT(DISTINCT thread_id) FROM website_pages WHERE thread_id > 0 GROUP BY website_id'));
    }

    /** What readers know a website by: "blog.example". */
    public static function host(string $address): string
    {
        return (string) preg_replace('~^https?://(?:www\.)?|/.*$~', '', $address);
    }

    /**
     * What an address is found by. Whether it starts with http or https and
     * whether it ends in a slash makes no other page of it, so a website that
     * moves to https keeps its comments.
     */
    private static function hash(string $address, bool $anyCase = false): string
    {
        $page = (string) preg_replace('~^https?://|/(?=$|\?)~', '', $address);
        return hash('sha256', $anyCase ? 'any case ' . mb_strtolower($page) : $page);
    }
}
