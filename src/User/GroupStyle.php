<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Appearance\CssColor;
use Inferno\Appearance\Oklch;

/**
 * The colours a group gives its members' names, and the staff badge of a
 * staff group. Each one reads at 4.5:1 or better on every background of
 * both themes, with every background tone, as a name and on its badge, so
 * no choice an administrator makes can produce a name that is hard to read.
 * Administrators and moderators keep the values they have had from the start.
 */
enum GroupStyle: string
{
    case None = '';
    case Admin = 'admin';
    case Moderator = 'moderator';
    case Amber = 'amber';
    case Green = 'green';
    case Teal = 'teal';
    case Blue = 'blue';
    case Violet = 'violet';
    case Rose = 'rose';

    /**
     * The colour in each theme; app.css declares the same as --style-{value}.
     *
     * @return array{light: Oklch, dark: Oklch}|null null for names in the text colour
     */
    public function colours(): ?array
    {
        $values = match ($this) {
            self::None => null,
            self::Admin => [[0.5, 0.2, 30.0], [0.74, 0.16, 40.0]],
            self::Moderator => [[0.479, 0.096, 231.0], [0.75, 0.11, 210.0]],
            self::Amber => [[0.495, 0.107, 70.0], [0.8, 0.14, 80.0]],
            self::Green => [[0.47, 0.136, 148.0], [0.77, 0.16, 148.0]],
            self::Teal => [[0.475, 0.083, 185.0], [0.77, 0.11, 185.0]],
            self::Blue => [[0.495, 0.19, 264.0], [0.75, 0.12, 264.0]],
            self::Violet => [[0.51, 0.2, 302.0], [0.76, 0.14, 305.0]],
            self::Rose => [[0.505, 0.2, 355.0], [0.77, 0.14, 355.0]],
        };
        return $values === null ? null : ['light' => new Oklch(...$values[0]), 'dark' => new Oklch(...$values[1])];
    }

    /** @return non-empty-list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $style): string => $style->value, self::cases());
    }

    /**
     * The style closest in hue to a CSS colour ("#aa0000", "rgb(0, 128, 0)",
     * "teal"), for groups brought over from other forums; None for greys and
     * anything that is not a colour.
     */
    public static function fromColor(string $color): self
    {
        $hue = CssColor::hue($color);
        if ($hue === null) {
            return self::None;
        }
        [$closest, $distance] = [self::None, 360.0];
        foreach (self::cases() as $style) {
            $colours = $style->colours();
            $own = $colours === null ? null : CssColor::hue($colours['light']->hex());
            if ($own === null) {
                continue;
            }
            $apart = abs($hue - $own);
            $apart = min($apart, 360 - $apart);
            if ($apart < $distance) {
                [$closest, $distance] = [$style, $apart];
            }
        }
        return $closest;
    }
}
