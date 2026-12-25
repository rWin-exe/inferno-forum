<?php

declare(strict_types=1);

namespace Inferno\View;

use Override;
use Stringable;

final readonly class SafeHtml implements Htmlable, Stringable
{
    public function __construct(public string $html)
    {
    }

    #[Override]
    public function toHtml(): string
    {
        return $this->html;
    }

    #[Override]
    public function __toString(): string
    {
        return $this->html;
    }
}
