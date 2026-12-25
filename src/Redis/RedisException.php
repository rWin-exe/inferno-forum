<?php

declare(strict_types=1);

namespace Inferno\Redis;

use RuntimeException;

final class RedisException extends RuntimeException
{
    /**
     * @param bool $connectionLost true when the connection is gone (unreachable, closed, timed
     *                             out); false when Redis answered with an error
     */
    public function __construct(string $message, public readonly bool $connectionLost = true)
    {
        parent::__construct($message);
    }
}
