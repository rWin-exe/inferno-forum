<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

/**
 * The board is closed for maintenance and the visitor may not use it: 503
 * with Retry-After, and a page of its own (see RenderErrors).
 */
final class BoardClosedException extends HttpException
{
    /**
     * @param string $customMessage the administrators' message, or '' for the standard one
     * @param int|null $reopensAt when the board expects to reopen, if anyone knows
     */
    public function __construct(
        public readonly string $customMessage,
        public readonly ?int $reopensAt,
        int $retryAfter,
    ) {
        parent::__construct(
            503,
            $customMessage !== '' ? $customMessage : 'The board is closed for maintenance.',
            ['Retry-After' => (string) $retryAfter],
            phrase: $customMessage === '' ? 'errors.message_503' : null,
            fixedCode: 'board_closed',
        );
    }
}
