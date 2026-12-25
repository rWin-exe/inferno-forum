<?php

declare(strict_types=1);

namespace Inferno\Appearance;

/**
 * Colours other forums store as CSS ("#c00", "#ff8800", "rgb(0, 128, 0)",
 * "green"), read only as far as importing needs them: for their hue, so a
 * prefix or a group can take the board's own colour closest to it.
 */
final class CssColor
{
    private const array NAMED = [
        'red' => '#ff0000', 'darkred' => '#8b0000', 'maroon' => '#800000', 'crimson' => '#dc143c', 'brown' => '#a52a2a',
        'orange' => '#ffa500', 'darkorange' => '#ff8c00', 'gold' => '#ffd700', 'yellow' => '#ffff00', 'olive' => '#808000',
        'green' => '#008000', 'darkgreen' => '#006400', 'lime' => '#00ff00', 'limegreen' => '#32cd32', 'teal' => '#008080',
        'cyan' => '#00ffff', 'aqua' => '#00ffff', 'turquoise' => '#40e0d0', 'blue' => '#0000ff', 'navy' => '#000080',
        'darkblue' => '#00008b', 'royalblue' => '#4169e1', 'steelblue' => '#4682b4', 'purple' => '#800080', 'indigo' => '#4b0082',
        'violet' => '#ee82ee', 'magenta' => '#ff00ff', 'fuchsia' => '#ff00ff', 'pink' => '#ff69b4', 'hotpink' => '#ff69b4',
        'deeppink' => '#ff1493',
    ];

    /**
     * A colour typed as "#rgb" or "#rrggbb" (the "#" may be left out), as
     * lowercase "#rrggbb"; null for anything else.
     */
    public static function hex(string $color): ?string
    {
        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/D', strtolower(trim($color)), $m) !== 1) {
            return null;
        }
        $hex = $m[1];
        return '#' . (strlen($hex) === 3 ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex);
    }

    /**
     * The hue in degrees (0 to 360, as in HSL), or null for greys and for
     * anything that is not a colour this understands.
     */
    public static function hue(string $color): ?float
    {
        $color = strtolower(trim($color));
        $color = self::NAMED[$color] ?? $color;
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $color, $m) === 1) {
            $hex = strlen($m[1]) === 3 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];
            [$r, $g, $b] = array_map(hexdec(...), str_split($hex, 2));
        } elseif (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})/', $color, $m) === 1) {
            [$r, $g, $b] = [min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3])];
        } else {
            return null;
        }
        $max = max($r, $g, $b);
        $spread = $max - min($r, $g, $b);
        if ($spread < 40) {
            return null;
        }
        $hue = 60 * match ($max) {
            $r => fmod(($g - $b) / $spread, 6),
            $g => ($b - $r) / $spread + 2,
            default => ($r - $g) / $spread + 4,
        };
        return $hue < 0 ? $hue + 360 : (float) $hue;
    }
}
