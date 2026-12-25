<?php

declare(strict_types=1);

namespace Inferno\Appearance;

/**
 * The tone of the greys: pages, cards, borders and text. Only chroma and
 * hue change; lightness, and with it contrast, stays as designed.
 */
enum SurfaceTone: string
{
    /** The built-in greys, a little warm. */
    case Warm = 'warm';
    /** Pure greys. */
    case Neutral = 'neutral';
    /** Greys with a touch of blue. */
    case Cool = 'cool';
    /** Greys with a touch of the accent colour. */
    case Tinted = 'tinted';
}
