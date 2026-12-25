<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Media\OembedLookup;
use Override;

/** Stands in for video sites' oEmbed endpoints in tests: answers from a list and records what was asked. */
final class RecordingOembedLookup implements OembedLookup
{
    /** @var array<string, string> page address => preview image */
    public array $thumbnails = [];
    /** @var list<array{string, string}> endpoint and page of each question */
    public array $asked = [];

    #[Override]
    public function thumbnail(string $endpoint, string $pageUrl): ?string
    {
        $this->asked[] = [$endpoint, $pageUrl];
        return $this->thumbnails[$pageUrl] ?? null;
    }
}
