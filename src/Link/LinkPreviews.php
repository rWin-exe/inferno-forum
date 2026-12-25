<?php

declare(strict_types=1);

namespace Inferno\Link;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Media\ImageProxyException;
use Inferno\Queue\Handlers\FetchLinkPreview;
use Inferno\Queue\JobQueue;
use Inferno\Security\ContentFilter;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Time\Duration;
use Uri\WhatWg\Url;

/**
 * Titles, descriptions and pictures of pages elsewhere that members link to.
 *
 * The board reads a page itself, in the background, once somebody sees a
 * message that links to it: readers' browsers contact nobody, and links that
 * were posted before the feature was on get their cards too. What it learnt
 * serves for 30 days, then the page is read again when the link is next
 * shown. A page that cannot be read is tried again after an hour, a day, a
 * week, and then every 30 days.
 *
 * The board asks for at most 300 pages an hour, and for 30 of the same site
 * in ten minutes, so that members cannot use it to flood other sites.
 */
final readonly class LinkPreviews
{
    public const int PENDING_SECONDS = 60;
    private const int DAY = 86_400;
    private const int FRESH_SECONDS = 30 * self::DAY;
    private const array RETRY_SECONDS = [3_600, self::DAY, 7 * self::DAY, 30 * self::DAY];
    /** Failures in a row after which what was known about a page is forgotten. */
    private const int GONE_AFTER = 3;
    /** Nobody has seen the link for this long after its page was due. */
    private const int UNSEEN_SECONDS = 60 * self::DAY;
    private const int ADDRESS_LENGTH = 2048;
    private const int PAGES_PER_HOUR = 300;
    private const int PAGES_PER_SITE = 30;
    private const string COLUMNS = 'url_hash, id, url, title, description, image_url, failures, requested_at, fetched_at, due_at';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private PageFetcher $pages,
        private JobQueue $queue,
        private RateLimiter $limiter,
        private ContentFilter $filter,
    ) {
    }

    /** Whether the board reads pages elsewhere at all. */
    public function isOn(): bool
    {
        return in_array($this->settings->string(Setting::LinkPreviews), ['text', 'pictures'], true);
    }

    /**
     * What is known about pages, by the address of the link. Pages that are
     * not known yet, or not anymore, are read in the background.
     *
     * @param array<string, bool> $links addresses, each with whether its page may be read now
     * @return array<string, LinkPreview>
     */
    public function of(array $links): array
    {
        if (!$this->isOn()) {
            return [];
        }
        $addresses = [];
        $hashes = [];
        foreach ($links as $link => $mayRead) {
            $address = $this->address($link);
            if ($address !== null) {
                $addresses[$link] = $address;
                $hashes[$link] = hash('sha256', $address);
            }
        }
        if ($addresses === []) {
            return [];
        }
        $rows = $this->db->keyed('SELECT ' . self::COLUMNS . ' FROM link_previews WHERE url_hash IN (?)', [array_values(array_unique($hashes))]);
        $now = $this->clock->timestamp();
        $previews = [];
        foreach ($addresses as $link => $address) {
            $row = $rows[$hashes[$link]] ?? null;
            $preview = $row !== null ? LinkPreview::fromRow($row) : null;
            if ($links[$link] && ($preview === null || $preview->dueAt <= $now)) {
                $preview = $this->request($hashes[$link], $address, $preview) ?? $preview;
            }
            if ($preview !== null) {
                $previews[$link] = $preview;
            }
        }
        return $previews;
    }

    public function find(int $id): ?LinkPreview
    {
        $row = $this->db->first('SELECT ' . self::COLUMNS . ' FROM link_previews WHERE id = ?', [$id]);
        $preview = $row !== null ? LinkPreview::fromRow($row) : null;
        return $preview !== null && $this->isOn() && $this->address($preview->url) !== null ? $preview : null;
    }

    /** Reads a page and keeps what it says about itself (background job). */
    public function read(int $id): void
    {
        $preview = $this->find($id);
        if ($preview === null) {
            return;
        }
        $host = Url::parse($preview->url)?->getAsciiHost() ?? '';
        if ($this->limiter->hit(RateLimiter::bucket('link-previews', 'site:' . $host), self::PAGES_PER_SITE, Duration::fromMinutes(10)) !== null) {
            return; // It is due again in an hour, as if nobody had asked.
        }
        $now = $this->clock->timestamp();
        try {
            $summary = PageSummary::of($this->pages->fetch($preview->url));
            $isPage = true;
        } catch (ImageProxyException $e) {
            $summary = null;
            $isPage = $e->status !== 415;
        }
        // The members' word filter counts for what others write into the members' posts, too.
        if ($summary !== null && $this->filter->match($summary->title, $summary->description) !== null) {
            $summary = null;
            $isPage = false;
        }
        if ($summary !== null) {
            $this->db->update('link_previews', [
                'title' => $summary->title,
                'description' => $summary->description,
                'image_url' => $summary->image,
                'failures' => 0,
                'fetched_at' => $now,
                'due_at' => $now + self::FRESH_SECONDS,
            ], ['id' => $id]);
            return;
        }
        $failures = $preview->failures + 1;
        $this->db->update('link_previews', [
            ...(!$isPage || $failures >= self::GONE_AFTER ? ['title' => '', 'description' => '', 'image_url' => null] : []),
            'failures' => min($failures, 100),
            'fetched_at' => $now,
            // Pictures, documents and the like do not turn into pages by tomorrow.
            'due_at' => $now + ($isPage ? self::RETRY_SECONDS[min($failures, count(self::RETRY_SECONDS)) - 1] : self::FRESH_SECONDS),
        ], ['id' => $id]);
    }

    /** Forgets pages whose links nobody has seen for months. */
    public function prune(): int
    {
        return $this->db->execute('DELETE FROM link_previews WHERE due_at < ?', [$this->clock->timestamp() - self::UNSEEN_SECONDS]);
    }

    /**
     * Asks for a page to be read, unless another request was faster or the
     * board has read enough for now.
     */
    private function request(string $hash, string $address, ?LinkPreview $known): ?LinkPreview
    {
        if ($this->limiter->hit(RateLimiter::bucket('link-previews', 'board'), self::PAGES_PER_HOUR, Duration::fromHours(1)) !== null) {
            return null;
        }
        $now = $this->clock->timestamp();
        // A job that gets lost is made up for in an hour.
        $times = ['requested_at' => $now, 'due_at' => $now + self::RETRY_SECONDS[0]];
        if ($known !== null) {
            if ($this->db->execute('UPDATE link_previews SET requested_at = ?, due_at = ? WHERE id = ? AND due_at <= ?', [$times['requested_at'], $times['due_at'], $known->id, $now]) === 0) {
                return null;
            }
            $id = $known->id;
        } else {
            if (!$this->db->insertIgnore('link_previews', ['url_hash' => $hash, 'url' => $address, ...$times], ['url_hash'])) {
                return null;
            }
            $id = (int) $this->db->scalar('SELECT id FROM link_previews WHERE url_hash = ?', [$hash]);
        }
        FetchLinkPreview::queue($this->queue, $id);
        return $this->find($id);
    }

    /**
     * The address a link's page is read from: without the place in the page.
     * Null for addresses the board does not ask: sites an administrator
     * ruled out, ports other than the usual ones, and addresses with a
     * password in them.
     */
    private function address(string $link): ?string
    {
        $url = strlen($link) <= self::ADDRESS_LENGTH ? Url::parse($link) : null;
        if ($url === null || !in_array($url->getScheme(), ['http', 'https'], true) || $url->getPort() !== null
            || ($url->getUsername() ?? '') !== '' || ($url->getPassword() ?? '') !== '') {
            return null;
        }
        $host = $url->getAsciiHost() ?? '';
        if ($host === '' || $this->isRuledOut($host)) {
            return null;
        }
        return $url->withFragment(null)->toAsciiString();
    }

    private function isRuledOut(string $host): bool
    {
        return array_any(
            $this->settings->lines(Setting::LinkPreviewExceptions),
            static function (string $line) use ($host): bool {
                // "example.com", "*.example.com" and a whole address mean the site with everything below it.
                $line = strtolower(trim(preg_replace('~^(?:https?://)?(?:\*\.)?([^/]*).*$~i', '$1', trim($line)) ?? ''));
                $site = $line !== '' ? Url::parse('https://' . $line)?->getAsciiHost() ?? '' : '';
                return $site !== '' && ($host === $site || str_ends_with($host, '.' . $site));
            },
        );
    }
}
