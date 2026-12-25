<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\I18n\PhrasePlaceholders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhrasePlaceholdersTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('patterns')]
    public function testFindsTheArgumentsButNotTheWordsOfBranches(string $pattern, array $expected): void
    {
        self::assertSame($expected, PhrasePlaceholders::names($pattern));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function patterns(): iterable
    {
        yield 'plain text' => ['No arguments here.', []];
        yield 'simple' => ['Hello {name}', ['name']];
        yield 'plural' => ['{count, plural, one {# day} other {# days}}', ['count']];
        yield 'select branches are text' => ['{gender, select, male {He} female {She} other {They}} wrote {title}', ['gender', 'title']];
        yield 'formatted' => ['{days, plural, one {a day} other {# days}} after {when, date, short}', ['days', 'when']];
        yield 'apostrophes' => ["It's {n, number} — don't", ['n']];
        yield 'quoted braces' => ["Quote '{literal}' and {real}", ['real']];
        yield 'arguments inside branches' => ['{count, plural, =0 {none} one {{name} alone} other {{name} and # more}}', ['count', 'name']];
        yield 'each once' => ['{a} {b} {a}', ['a', 'b']];
    }
}
