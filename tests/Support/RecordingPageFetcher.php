<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Link\FetchedPage;
use Inferno\Link\PageFetcher;
use Inferno\Media\ImageProxyException;
use Override;

/** Stands in for the network in tests: answers from a list and records what was asked. */
final class RecordingPageFetcher implements PageFetcher
{
    /** @var array<string, string|ImageProxyException> the HTML of a page, by address */
    public array $responses = [];
    /** @var list<string> */
    public array $fetched = [];

    #[Override]
    public function fetch(string $url): FetchedPage
    {
        $this->fetched[] = $url;
        $response = $this->responses[BoardDirectory::strip($url)] ?? new ImageProxyException('Unknown in this test.', 404);
        if ($response instanceof ImageProxyException) {
            throw $response;
        }
        return new FetchedPage($url, 'text/html; charset=utf-8', BoardDirectory::add($response));
    }
}
