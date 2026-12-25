<?php

declare(strict_types=1);

namespace Inferno\Media;

/** Fetches an image from another site for the image proxy. */
interface ImageFetcher
{
    /**
     * @throws ImageProxyException when the address may not be fetched, the
     *         site does not answer with an image, or the image is too large
     */
    public function fetch(string $url): RemoteImage;
}
