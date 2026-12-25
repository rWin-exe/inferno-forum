<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Media\ImageFetcher;
use Inferno\Media\ImageProxyException;
use Inferno\Media\RemoteImage;
use Override;

/** Stands in for the network in tests: answers from a list and records what was asked. */
final class RecordingImageFetcher implements ImageFetcher
{
    /** @var array<string, RemoteImage|ImageProxyException> */
    public array $responses = [];
    /** @var list<string> */
    public array $fetched = [];

    #[Override]
    public function fetch(string $url): RemoteImage
    {
        $this->fetched[] = $url;
        $response = $this->responses[$url] ?? new ImageProxyException('Unknown in this test.', 404);
        if ($response instanceof ImageProxyException) {
            throw $response;
        }
        return $response;
    }
}
