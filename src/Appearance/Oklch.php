<?php

declare(strict_types=1);

namespace Inferno\Appearance;

/**
 * A colour in OKLCH (lightness 0–1, chroma, hue in degrees), the space the
 * board's design tokens use, with the conversion to sRGB that contrast
 * checks need (Björn Ottosson's OKLab, as in CSS Color 4) and the WCAG 2
 * contrast ratio.
 */
final readonly class Oklch
{
    public function __construct(
        public float $lightness,
        public float $chroma,
        public float $hue,
    ) {
    }

    /** A colour given as "#rrggbb" (sRGB), in OKLCH; always in gamut. */
    public static function fromHex(string $hex): self
    {
        [$r, $g, $b] = array_map(static function (string $pair): float {
            $c = hexdec($pair) / 255;
            return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, str_split(substr(ltrim($hex, '#') . '000000', 0, 6), 2));
        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);
        $a = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
        $bb = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;
        $chroma = sqrt($a ** 2 + $bb ** 2);
        return new self(
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            $chroma,
            $chroma < 0.0001 ? 0.0 : fmod(rad2deg(atan2($bb, $a)) + 360.0, 360.0),
        );
    }

    /**
     * Linear-light sRGB channels; outside 0–1 when the colour is out of gamut.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public function linearSrgb(): array
    {
        $a = $this->chroma * cos(deg2rad($this->hue));
        $b = $this->chroma * sin(deg2rad($this->hue));
        $l = ($this->lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($this->lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($this->lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
        return [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];
    }

    public function inSrgbGamut(): bool
    {
        foreach ($this->linearSrgb() as $channel) {
            if ($channel < -0.0001 || $channel > 1.0001) {
                return false;
            }
        }
        return true;
    }

    /**
     * The same lightness and hue with the most chroma sRGB can show, up to
     * this colour's chroma. Colours in gamut look the same everywhere, so
     * their contrast is what the checks compute.
     */
    public function inGamut(): self
    {
        if ($this->inSrgbGamut()) {
            return $this;
        }
        [$low, $high] = [0.0, $this->chroma];
        for ($i = 0; $i < 24; $i++) {
            $mid = ($low + $high) / 2;
            if (new self($this->lightness, $mid, $this->hue)->inSrgbGamut()) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }
        return new self($this->lightness, $low, $this->hue);
    }

    /** WCAG 2 relative luminance. */
    public function luminance(): float
    {
        [$r, $g, $b] = array_map(static fn (float $c): float => max(0.0, min(1.0, $c)), $this->linearSrgb());
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** WCAG 2 contrast ratio between two colours (1 to 21). */
    public static function contrast(self $first, self $second): float
    {
        [$light, $dark] = [max($first->luminance(), $second->luminance()), min($first->luminance(), $second->luminance())];
        return ($light + 0.05) / ($dark + 0.05);
    }

    /** "#rrggbb", for places that take no CSS colour functions (theme-color, the app manifest). */
    public function hex(): string
    {
        $channels = array_map(static function (float $c): int {
            $c = max(0.0, min(1.0, $c));
            $encoded = $c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055;
            return (int) round($encoded * 255);
        }, $this->inGamut()->linearSrgb());
        return sprintf('#%02x%02x%02x', ...$channels);
    }

    public function withLightness(float $lightness): self
    {
        return new self(max(0.0, min(1.0, $lightness)), $this->chroma, $this->hue);
    }

    public function css(?float $alpha = null): string
    {
        $value = sprintf('%s %s %s', self::number($this->lightness), self::number($this->chroma), self::number(fmod($this->hue + 360.0, 360.0), 1));
        return 'oklch(' . $value . ($alpha !== null ? ' / ' . self::number($alpha, 2) : '') . ')';
    }

    private static function number(float $value, int $decimals = 3): string
    {
        $text = rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
        return $text === '' || $text === '-0' ? '0' : $text;
    }
}
