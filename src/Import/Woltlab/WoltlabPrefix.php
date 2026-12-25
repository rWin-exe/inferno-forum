<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** What stood before the titles of threads: a label since version 4 of Burning Board, before that a prefix. */
final readonly class WoltlabPrefix
{
    /**
     * @param string $key tells it from all others
     * @param string $color by the name WoltLab has for it
     * @param list<int> $forums those it was offered or used in
     */
    public function __construct(public string $key, public string $title, public string $color, public array $forums)
    {
    }
}
