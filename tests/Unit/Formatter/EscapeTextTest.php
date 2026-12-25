<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\Formatter;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/FormatterTestCase.php';

/** Names and titles put into a message show just as they were written. */
final class EscapeTextTest extends FormatterTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function texts(): iterable
    {
        yield 'emphasis' => ['Help with *stars* and _under_scores_'];
        yield 'link' => ['[click](https://evil.example)'];
        yield 'mention' => ['@bob and @"Lisa Marie"'];
        yield 'heading' => ['# not a heading'];
        yield 'markup' => ['<b>bold</b> & [quote]x[/quote]'];
        yield 'backslash' => ['a \\ b \\* c'];
        yield 'code' => ['`code` ~~strike~~ :fire:'];
        yield 'web addresses' => ['www.spam.example and https://spam.example'];
        yield 'list' => ['1. not a list'];
        yield 'dash list' => ['- not a list'];
        yield 'quote' => ['> not a quote'];
        yield 'table' => ['a | b'];
    }

    public function testOrdinaryPunctuationStaysAsItIs(): void
    {
        $text = 'Flow phone-dark 3.5, “quoted” (twice)? #1 and 2) – fine.';
        self::assertSame($text, Formatter::escapeText($text));
        self::assertSame($text, $this->format(Formatter::escapeText($text))->text);
    }

    #[DataProvider('texts')]
    public function testEscapedTextShowsAsWritten(string $text): void
    {
        $result = $this->format(Formatter::escapeText($text));
        self::assertSame($text, $result->text);
        self::assertSame([], $result->mentionedUserIds);
        self::assertSame(0, $result->linkCount);
    }
}
