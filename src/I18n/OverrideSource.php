<?php

declare(strict_types=1);

namespace Inferno\I18n;

/** Texts laid over the shipped phrases (those the board's administrators changed). */
interface OverrideSource
{
    /** Changes whenever any override changes; '' when there are none. */
    public function version(): string;

    /**
     * @return array<string, string> phrase key => text, for one language
     */
    public function phrases(string $locale): array;
}
