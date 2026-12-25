<?php

declare(strict_types=1);

namespace Inferno\Emoji;

use RuntimeException;

/** Why a picture cannot become an emoji; the message is a phrase key. */
final class EmojiException extends RuntimeException
{
    /** @param array<string, int|string> $arguments */
    public function __construct(string $phrase, public readonly array $arguments = [])
    {
        parent::__construct($phrase);
    }
}
