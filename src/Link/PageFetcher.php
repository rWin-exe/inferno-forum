<?php

declare(strict_types=1);

namespace Inferno\Link;

use Inferno\Media\ImageProxyException;

/** Reads web pages that members link to. */
interface PageFetcher
{
    /**
     * @throws ImageProxyException when there is no web page to read at the
     *         address (status 415: something else is there)
     */
    public function fetch(string $url): FetchedPage;
}
