<?php

declare(strict_types=1);

namespace Inferno\Formatter;

/**
 * How images from other sites appear in rendered messages. Images on the
 * board's own host are always shown as they are.
 */
enum ExternalImages: string
{
    /** An <img> that the reader's browser loads from the other site. */
    case Direct = 'direct';
    /** An <img> served by the board (FormatOptions::$imageProxy gives its address). */
    case Proxy = 'proxy';
    /** A link that the browser turns into the image once the reader agrees. */
    case Consent = 'consent';
    /** A link to the image. */
    case Links = 'links';
}
