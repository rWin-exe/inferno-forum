<?php

declare(strict_types=1);

namespace Inferno\Media;

/** An image as another site sent it, after its type was checked. */
final readonly class RemoteImage
{
    public function __construct(
        public string $type,
        public string $body,
    ) {
    }
}
