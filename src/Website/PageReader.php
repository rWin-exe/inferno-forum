<?php

declare(strict_types=1);

namespace Inferno\Website;

use Inferno\Kernel\Config;
use Inferno\Link\PageFetcher;
use Inferno\Link\PageSummary;
use Inferno\Media\ImageProxyException;

/**
 * Looks at the page readers want to comment on before it gets a thread.
 * Only a page of the website that shows this board's comments does, so
 * nobody can fill a forum with threads by asking for addresses that do not
 * exist or never wanted comments.
 */
final readonly class PageReader
{
    public function __construct(
        private PageFetcher $pages,
        private Config $config,
    ) {
    }

    /** @throws WebsiteException */
    public function read(Website $site, string $address): WebsitePage
    {
        try {
            $page = $this->pages->fetch($address);
        } catch (ImageProxyException $e) {
            throw WebsiteException::because('unreadable', ['why' => $e->failure->value ?? '', 'status' => (string) $e->answered, 'reason' => $e->getMessage()]);
        }
        $found = PageAddress::of($page->url);
        if ($found === null || !$site->covers($found)) {
            throw WebsiteException::because('elsewhere', ['address' => $page->url]);
        }
        if (!$this->showsComments($page->html)) {
            throw WebsiteException::because('no_code');
        }
        $summary = PageSummary::of($page);
        if ($summary === null) {
            throw WebsiteException::because('no_title');
        }
        // The address the page calls its own, unless it names another website.
        $own = $summary->canonical !== null ? PageAddress::of($summary->canonical) : null;
        $first = $own !== null && $site->covers($own) ? $own : $found;
        return new WebsitePage(array_values(array_unique([$first, $found, $address])), $summary->title, $summary->description);
    }

    /** Whether the page holds the board's script, its frame or a link to the comments. */
    private function showsComments(string $html): bool
    {
        // Pages built by scripts may carry their markup as data, with escaped slashes.
        $html = strtolower(str_replace('\/', '/', $html));
        $board = strtolower((string) preg_replace('~^https?:~i', '', rtrim($this->config->string('app.url'), '/')));
        return str_contains($html, $board . '/embed/comments') || str_contains($html, $board . '/comments?url=');
    }
}
