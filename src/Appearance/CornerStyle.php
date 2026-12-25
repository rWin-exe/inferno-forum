<?php

declare(strict_types=1);

namespace Inferno\Appearance;

/**
 * How round the corners of cards, buttons and fields are. Pills and avatars
 * keep their shape.
 */
enum CornerStyle: string
{
    case Sharp = 'sharp';
    /** The built-in corners. */
    case Standard = 'standard';
    case Round = 'round';

    /**
     * The radius tokens of app.css for this style.
     *
     * @return array<string, string>
     */
    public function radii(): array
    {
        return match ($this) {
            self::Sharp => ['--radius-s' => '2px', '--radius-m' => '4px', '--radius-l' => '6px', '--radius-xl' => '8px'],
            self::Standard => ['--radius-s' => '6px', '--radius-m' => '10px', '--radius-l' => '14px', '--radius-xl' => '20px'],
            self::Round => ['--radius-s' => '9px', '--radius-m' => '15px', '--radius-l' => '21px', '--radius-xl' => '28px'],
        };
    }
}
