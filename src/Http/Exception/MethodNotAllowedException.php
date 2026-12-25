<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

final class MethodNotAllowedException extends HttpException
{
    /**
     * @param list<string> $allowed
     */
    public function __construct(public readonly array $allowed)
    {
        parent::__construct(405, 'This action is not available for this request method.', ['Allow' => implode(', ', $allowed)], phrase: 'errors.message_405');
    }
}
