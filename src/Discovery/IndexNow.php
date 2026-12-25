<?php

declare(strict_types=1);

namespace Inferno\Discovery;

use Inferno\Database\Connection;
use Inferno\Forum\ContentState;
use Inferno\Forum\PublicContent;
use Inferno\Forum\Thread;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\Support\Str;
use Inferno\System\SystemState;
use RuntimeException;
use Uri\WhatWg\Url;

use function Inferno\View\absolute_route;

/**
 * Tells search engines which public threads changed, through IndexNow
 * (https://www.indexnow.org): new threads and replies, edits, and what
 * moderators did to them. Search engines that take part then visit those
 * pages soon instead of on their next round; the service passes each
 * submission on to all of them.
 *
 * Only addresses guests can open are sent, and the addresses of threads that
 * were public until a moderator deleted them or moved them out of sight, so
 * that search engines drop those sooner. Nothing is sent until an
 * administrator switches it on, and then only what changes from that moment.
 *
 * Each run covers the time since the last one, minus a delay: search engines
 * visit as guests, and guests see a change once the page cache for guests
 * has let go of the old page.
 *
 * @phpstan-type LastRun array{at: int, status: int, count: int}
 */
final readonly class IndexNow
{
    public const string ENDPOINT = 'https://api.indexnow.org/indexnow';

    public const string KEY = 'indexnow.key';
    public const string COVERED_UNTIL = 'indexnow.covered_until';
    public const string LAST_RUN = 'indexnow.last_run';

    /** Seconds a change waits at least before it is sent. */
    private const int DELAY = 30;
    /** After a long pause only the last day is caught up on; the sitemap covers the rest. */
    private const int MAX_BACKLOG = 86_400;
    /** Addresses in one submission, the most IndexNow takes. */
    private const int MAX_URLS = 10_000;
    /** Threads looked up in one query. */
    private const int CHUNK = 500;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private SystemState $state,
        private PublicContent $public,
        private IndexNowTransport $transport,
        private Logger $logger,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->settings->bool(Setting::IndexNow);
    }

    /** Whether this is the board's key while IndexNow is on, for the key file search engines fetch. */
    public function isKey(string $key): bool
    {
        $stored = $this->state->get(self::KEY);
        return $this->isEnabled() && $stored !== null && hash_equals($stored, $key);
    }

    /**
     * Sends the addresses of the public threads that changed since the last
     * run. A service that is unreachable, busy or failing gets them again
     * (with what changed meanwhile) on the next run.
     *
     * @return int addresses the service accepted
     */
    public function run(): int
    {
        if (!$this->isEnabled()) {
            // Switched on again later, it starts from that moment.
            $this->state->forget(self::COVERED_UNTIL);
            return 0;
        }
        if ($this->settings->bool(Setting::BoardClosed)) {
            // Guests cannot see the changes yet; they are sent once the board opens.
            return 0;
        }
        $covered = $this->state->get(self::COVERED_UNTIL);
        if ($covered === null) {
            // Switched on: what changes from now on is sent.
            $this->state->set(self::COVERED_UNTIL, (string) $this->clock->timestamp());
            return 0;
        }
        $until = $this->clock->timestamp() - max(self::DELAY, $this->settings->int(Setting::GuestCacheSeconds));
        $from = max((int) $covered, $until - self::MAX_BACKLOG);
        if ($until <= $from) {
            return 0;
        }

        $urls = $this->changedUrls($from, $until);
        if ($urls === []) {
            $this->state->set(self::COVERED_UNTIL, (string) $until);
            return 0;
        }
        $status = $this->submit($urls);
        $this->state->set(self::LAST_RUN, json_encode(['at' => $this->clock->timestamp(), 'status' => $status, 'count' => count($urls)], JSON_THROW_ON_ERROR));
        if (self::isTransient($status)) {
            return 0;
        }
        // A refusal is not tried again: it would be refused again. The system page shows it.
        $this->state->set(self::COVERED_UNTIL, (string) $until);
        return $status === 200 || $status === 202 ? count($urls) : 0;
    }

    /**
     * How the last submission went, for the system page.
     *
     * @return LastRun|null
     */
    public function lastRun(): ?array
    {
        $last = json_decode((string) $this->state->get(self::LAST_RUN), true);
        return is_array($last) && is_int($last['at'] ?? null) && is_int($last['status'] ?? null) && is_int($last['count'] ?? null)
            ? ['at' => $last['at'], 'status' => $last['status'], 'count' => $last['count']]
            : null;
    }

    /** Unreachable, too many submissions, or a failure on the service's side: worth trying again. */
    public static function isTransient(int $status): bool
    {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    /**
     * @return list<string>
     */
    private function changedUrls(int $from, int $until): array
    {
        $forums = $this->public->forumIds();
        if ($forums === []) {
            return [];
        }
        $limit = ' LIMIT ' . self::MAX_URLS;
        $threadIds = [];
        // New threads and replies.
        foreach ($this->db->column('SELECT id FROM threads WHERE last_post_at >= ? AND last_post_at < ? ORDER BY last_post_at DESC' . $limit, [$from, $until]) as $id) {
            $threadIds[(int) $id] = true;
        }
        // Edits, the title included.
        foreach ($this->db->column('SELECT DISTINCT thread_id FROM posts WHERE last_edit_at >= ? AND last_edit_at < ?' . $limit, [$from, $until]) as $id) {
            $threadIds[(int) $id] = true;
        }
        // Moderation: approved, restored, moved, merged, renamed, deleted.
        $postIds = [];
        $left = [];
        $entries = $this->db->select(
            "SELECT content_type, content_id, content_title, details FROM moderation_log
             WHERE created_at >= ? AND created_at < ? AND content_type IN ('thread', 'post') ORDER BY id" . $limit,
            [$from, $until],
        );
        foreach ($entries as $entry) {
            $id = (int) $entry['content_id'];
            if ($entry['content_type'] === 'post') {
                $postIds[] = $id;
                continue;
            }
            $threadIds[$id] = true;
            $details = json_decode((string) ($entry['details'] ?? ''), true);
            if (is_array($details) && ($details['public'] ?? false) === true) {
                // Public until this action; still public now unless it went out of sight.
                $left[$id] = (string) $entry['content_title'];
            }
        }
        foreach (array_chunk(array_values(array_unique($postIds)), self::CHUNK) as $chunk) {
            foreach ($this->db->column('SELECT DISTINCT thread_id FROM posts WHERE id IN (' . self::placeholders($chunk) . ')', $chunk) as $id) {
                $threadIds[(int) $id] = true;
            }
        }

        $urls = [];
        $perPage = $this->settings->int(Setting::PostsPerPage);
        foreach (array_chunk(array_keys($threadIds), self::CHUNK) as $chunk) {
            foreach ($this->db->select('SELECT * FROM threads WHERE id IN (' . self::placeholders($chunk) . ')', $chunk) as $row) {
                $thread = Thread::fromRow($row);
                if ($thread->state !== ContentState::Visible || !in_array($thread->nodeId, $forums, true)) {
                    continue;
                }
                unset($left[$thread->id]);
                $urls[] = absolute_route('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
                // Replies land on the last page.
                $pages = $thread->pageCount($perPage);
                if ($pages > 1) {
                    $urls[] = absolute_route('thread', ['id' => $thread->id, 'slug' => $thread->slug()], ['page' => $pages]);
                }
            }
        }
        // Gone for guests now: search engines find the page missing and drop it.
        foreach ($left as $id => $title) {
            $urls[] = absolute_route('thread', ['id' => $id, 'slug' => Str::slug($title)]);
        }
        return array_slice(array_values(array_unique($urls)), 0, self::MAX_URLS);
    }

    /**
     * @param list<string> $urls
     * @return int the HTTP status, 0 when the service could not be reached
     */
    private function submit(array $urls): int
    {
        $key = $this->key();
        $keyLocation = absolute_route('indexnow.key', ['key' => $key]);
        $payload = json_encode([
            'host' => Url::parse($keyLocation)?->getAsciiHost() ?? '',
            'key' => $key,
            'keyLocation' => $keyLocation,
            'urlList' => $urls,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        try {
            $status = $this->transport->post(self::ENDPOINT, $payload);
        } catch (RuntimeException $e) {
            $this->logger->warning('IndexNow could not be reached: {error}', ['error' => $e->getMessage()]);
            return 0;
        }
        if ($status !== 200 && $status !== 202) {
            $this->logger->warning('IndexNow answered with HTTP {status} for {count} addresses.', ['status' => $status, 'count' => count($urls)]);
        }
        return $status;
    }

    /** The board's key, which search engines check against the key file; made the first time it is needed. */
    private function key(): string
    {
        $key = $this->state->get(self::KEY);
        if ($key === null || preg_match('~^[0-9a-f]{32}$~D', $key) !== 1) {
            $this->state->set(self::KEY, bin2hex(random_bytes(16)));
            $key = (string) $this->state->get(self::KEY);
        }
        return $key;
    }

    /**
     * @param list<int> $values
     */
    private static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }
}
