<?php

declare(strict_types=1);

namespace Inferno\Http;

final class RedirectResponse extends Response
{
    public function __construct(public readonly string $url, int $status = 303)
    {
        if (strpbrk($url, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('Redirect target contains illegal characters.');
        }
        parent::__construct('', $status, ['Location' => $url]);
    }
}
