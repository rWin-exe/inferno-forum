<?php

declare(strict_types=1);

namespace Inferno\Attachment;

/**
 * Upload rejected; the message is a phrase key safe to show the uploader.
 */
final class AttachmentException extends \RuntimeException
{
    /**
     * @param array<string, scalar> $arguments
     */
    public function __construct(string $phraseKey, public readonly array $arguments = [])
    {
        parent::__construct($phraseKey);
    }
}
