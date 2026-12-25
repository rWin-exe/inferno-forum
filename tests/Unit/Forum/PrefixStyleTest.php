<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Forum;

use Inferno\Forum\PrefixStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrefixStyleTest extends TestCase
{
    /** @return iterable<string, array{string, PrefixStyle}> */
    public static function colors(): iterable
    {
        yield 'short hex' => ['#c00', PrefixStyle::Red];
        yield 'hex, any case' => ['#FF8800', PrefixStyle::Orange];
        yield 'gold' => ['#ffd700', PrefixStyle::Yellow];
        yield 'rgb()' => ['rgb(0, 128, 0)', PrefixStyle::Green];
        yield 'named teal' => ['teal', PrefixStyle::Teal];
        yield 'named navy' => ['navy', PrefixStyle::Blue];
        yield 'named purple' => ['Purple', PrefixStyle::Purple];
        yield 'hot pink' => ['#ff69b4', PrefixStyle::Pink];
        yield 'grey' => ['#888888', PrefixStyle::Neutral];
        yield 'black' => ['#000', PrefixStyle::Neutral];
        yield 'not a colour' => ['var(--accent)', PrefixStyle::Neutral];
    }

    #[DataProvider('colors')]
    public function testColoursOfOtherForumsBecomeTheClosestStyle(string $color, PrefixStyle $style): void
    {
        self::assertSame($style, PrefixStyle::fromColor($color));
    }
}
