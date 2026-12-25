<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Appearance\CssColor;

/**
 * The colours a thread prefix can have. Each one is a pair of background
 * and text colours tuned for WCAG AA contrast in both themes, so no
 * choice an administrator makes can produce an unreadable label.
 */
enum PrefixStyle: string
{
    case Neutral = 'neutral';
    case Red = 'red';
    case Orange = 'orange';
    case Yellow = 'yellow';
    case Green = 'green';
    case Teal = 'teal';
    case Blue = 'blue';
    case Purple = 'purple';
    case Pink = 'pink';

    /**
     * The style closest to a CSS colour ("#c00", "#ff8800", "rgb(0, 128, 0)",
     * "green"), for prefixes brought over from other forums: by hue, and
     * Neutral for greys and anything that is not a colour.
     */
    public static function fromColor(string $color): self
    {
        $hue = CssColor::hue($color);
        if ($hue === null) {
            return self::Neutral;
        }
        return match (true) {
            $hue < 15 || $hue >= 345 => self::Red,
            $hue < 40 => self::Orange,
            $hue < 70 => self::Yellow,
            $hue < 160 => self::Green,
            $hue < 195 => self::Teal,
            $hue < 255 => self::Blue,
            $hue < 305 => self::Purple,
            default => self::Pink,
        };
    }
}
