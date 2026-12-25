<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

use Time\Duration;

final class TooManyRequestsException extends HttpException
{
    public function __construct(public readonly Duration $retryAfter, string $message = '')
    {
        $seconds = max(1, $retryAfter->seconds);
        parent::__construct(
            429,
            $message !== '' ? $message : "You are doing that too often. Please wait {$seconds} seconds and try again.",
            ['Retry-After' => (string) $seconds],
            phrase: $message !== '' ? null : 'errors.message_429',
            phraseArgs: ['seconds' => $seconds],
        );
    }
}
