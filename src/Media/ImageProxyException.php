<?php

declare(strict_types=1);

namespace Inferno\Media;

use RuntimeException;

/** Why the image proxy cannot serve an image, with the HTTP status to answer. */
final class ImageProxyException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly int $retryAfter = 0,
        /** What went wrong with the other site, when it is one of the usual things. */
        public readonly ?FetchFailure $failure = null,
        /** The other site's own status, when that is what went wrong. */
        public readonly int $answered = 0,
    ) {
        parent::__construct($message);
    }
}
