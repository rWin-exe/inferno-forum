<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\Http\Middleware\ShareViewData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;

/**
 * The code and the catalogue must agree: a phrase the code looks up by its
 * full name has to exist (or visitors read "forum.new_thred"), and the
 * phrases handed to scripts must be the ones the scripts use, in a form their
 * small formatter understands.
 *
 * Names put together at run time ('admin.perm_' . $name) cannot be checked
 * here; CatalogueTest keeps the translations complete for every name.
 */
final class PhraseUsageTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    public function testCodeLooksUpOnlyPhrasesThatExist(): void
    {
        $english = self::catalogue('en');
        $groups = implode('|', array_map(preg_quote(...), array_unique(array_map(
            static fn (string $key): string => strstr($key, '.', true) ?: $key,
            array_keys($english),
        ))));
        // Lookups through the translator with a literal name, in PHP, templates and scripts.
        // A name followed by "." is the start of a name built at run time.
        $lookup = '/(?:@t|(?<![\w$>:])t|->t|::t|t_html|translator\(\)->get|translator->get|\$tr->get|->has|phrase)\(\s*([\'"])((?:'
            . $groups . ')\.[a-z0-9_.]+)\1(?!\s*\.)/';

        $missing = [];
        $count = 0;
        foreach (self::sourceFiles() as $file) {
            preg_match_all($lookup, (string) file_get_contents($file), $matches);
            foreach ($matches[2] as $key) {
                $count++;
                if (!isset($english[$key])) {
                    $missing[$key][] = substr($file, strlen(self::ROOT) + 1);
                }
            }
        }

        self::assertGreaterThan(2000, $count, 'The scan should find the lookups; did the call style change?');
        self::assertSame([], array_map(array_unique(...), $missing), 'Phrases that are looked up but missing from resources/lang/en');
    }

    public function testScriptsAreSentExactlyThePhrasesTheyUse(): void
    {
        $sent = self::clientPhrases();
        $english = self::catalogue('en');
        $used = [];
        foreach (self::sourceFiles('public/assets/js') as $file) {
            preg_match_all('/[\'"]([a-z_]+\.[a-z0-9_.]+)[\'"]/', (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $key) {
                if (isset($english[$key])) {
                    $used[] = $key;
                }
            }
        }
        $used = array_values(array_unique($used));
        sort($used);
        $sorted = $sent;
        sort($sorted);

        self::assertSame([], array_values(array_diff($used, $sent)), 'Scripts use these phrases, but ShareViewData::CLIENT_PHRASES does not send them');
        self::assertSame([], array_values(array_diff($sent, $used)), 'ShareViewData::CLIENT_PHRASES sends these phrases to every page, but no script uses them');
        self::assertSame($sorted, $used);
    }

    /**
     * phrase() in public/assets/js/modules/dom.js understands {name} and
     * {name, plural, ...} whose branches hold plain text and "#", nothing
     * nested, and no ICU quoting with apostrophes.
     */
    #[DataProvider('locales')]
    public function testPhrasesForScriptsUseOnlyWhatScriptsUnderstand(string $locale): void
    {
        $catalogue = self::catalogue($locale) + self::catalogue('en');
        $unsupported = [];
        foreach (self::clientPhrases() as $key) {
            $pattern = $catalogue[$key] ?? '';
            // The same expression as phrase() in dom.js; what remains may only hold plain placeholders.
            $rest = (string) preg_replace('/\{(\w+), plural,((?:[^{}]|\{[^{}]*\})*)\}/', '', $pattern);
            if (preg_match('/\{(?!\w+\})|\'[{}\']/', $rest) === 1 || substr_count($rest, '{') !== substr_count($rest, '}')) {
                $unsupported[$key] = $pattern;
            }
        }
        self::assertSame([], $unsupported, "Phrases sent to scripts in \"{$locale}\" that phrase() in dom.js cannot format: use {name} and plain plurals");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (glob(self::ROOT . '/resources/lang/*', GLOB_ONLYDIR) ?: [] as $directory) {
            yield basename($directory) => [basename($directory)];
        }
    }

    /**
     * @return list<string>
     */
    private static function clientPhrases(): array
    {
        $value = new ReflectionClassConstant(ShareViewData::class, 'CLIENT_PHRASES')->getValue();
        self::assertIsArray($value);
        return array_values(array_map(strval(...), $value));
    }

    /**
     * @return list<string>
     */
    private static function sourceFiles(string ...$directories): array
    {
        $files = [];
        foreach ($directories === [] ? ['src', 'resources/views', 'public/assets/js', 'bin'] : $directories as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && preg_match('/\.(php|html|js)$|^inferno$/', $file->getFilename()) === 1) {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort($files);
        return $files;
    }

    /**
     * @return array<string, string> "group.key" => pattern
     */
    private static function catalogue(string $locale): array
    {
        $flat = [];
        foreach (glob(self::ROOT . "/resources/lang/{$locale}/*.php") ?: [] as $file) {
            $phrases = require $file;
            if (is_array($phrases)) {
                self::flatten($phrases, basename($file, '.php'), $flat);
            }
        }
        return $flat;
    }

    /**
     * @param array<array-key, mixed> $phrases
     * @param array<string, string> $flat
     */
    private static function flatten(array $phrases, string $prefix, array &$flat): void
    {
        foreach ($phrases as $key => $value) {
            if (is_array($value)) {
                self::flatten($value, "{$prefix}.{$key}", $flat);
            } elseif (is_scalar($value)) {
                $flat["{$prefix}.{$key}"] = (string) $value;
            }
        }
    }
}
