<?php

declare(strict_types=1);

namespace Inferno\Media;

/**
 * Asks a video site's oEmbed endpoint about a page: for now only which
 * preview image it has, for sites whose image address cannot be worked out
 * from the video's id.
 */
interface OembedLookup
{
    /**
     * The preview image the endpoint names for the page, or null when it
     * names none, does not know the page, or cannot be asked.
     */
    public function thumbnail(string $endpoint, string $pageUrl): ?string;
}
