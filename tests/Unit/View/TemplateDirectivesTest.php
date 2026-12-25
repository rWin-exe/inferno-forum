<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\View;

use FilesystemIterator;
use Inferno\Support\Value;
use Inferno\View\TemplateCompiler;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * "@else" right before a word is another word to the compiler, which leaves
 * unknown ones alone: an attribute written as '@elsetype="number"' stays in
 * the page as it is, and browsers say nothing about it.
 */
final class TemplateDirectivesTest extends TestCase
{
    public function testNoDirectiveRunsIntoTheWordAfterIt(): void
    {
        $directory = dirname(__DIR__, 3) . '/resources/views';
        $checked = 0;
        $wrong = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $checked++;
            foreach (self::gluedWords((string) file_get_contents($file->getPathname())) as $word) {
                $wrong[] = substr($file->getPathname(), strlen($directory) + 1) . ': @' . $word;
            }
        }
        self::assertGreaterThan(200, $checked, 'The templates were not found.');
        self::assertSame([], $wrong, 'Put a space between the directive and the word');
    }

    public function testTheCheckKnowsWordsFromDirectives(): void
    {
        self::assertSame(['elsetype', 'endifhidden'], self::gluedWords('<input @if ($a)type="date"@elsetype="number"@endif @if ($b)x@endifhidden> @elseif (1) @endforeach @endfor me@example.com @media'));
    }

    /**
     * Words that begin with a directive that ends something, without being a
     * directive themselves.
     *
     * @return list<string>
     */
    private static function gluedWords(string $source): array
    {
        $compiler = new ReflectionClass(TemplateCompiler::class);
        $terminators = Value::strings($compiler->getConstant('TERMINATORS'));
        $known = [...$terminators, ...Value::strings($compiler->getConstant('WITH_ARGS')), ...array_keys(Value::map($compiler->getConstant('SIMPLE')))];
        preg_match_all('/@([A-Za-z]+)/', $source, $matches);
        return array_values(array_filter(
            $matches[1],
            static fn (string $word): bool => !in_array($word, $known, true) && array_any($terminators, static fn (string $end): bool => str_starts_with($word, $end)),
        ));
    }
}
