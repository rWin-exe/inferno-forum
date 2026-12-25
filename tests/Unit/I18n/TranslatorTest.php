<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\I18n\Translator;
use PHPUnit\Framework\TestCase;

final class TranslatorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/inferno-translator-' . bin2hex(random_bytes(6));
        $this->write('en/demo.php', ['hello' => 'Hello {name}', 'only_english' => 'Only in English', 'posts' => '{count, plural, one {# post} other {# posts}}']);
        $this->write('de/demo.php', ['hello' => 'Hallo {name}', 'posts' => '{count, plural, one {# Beitrag} other {# Beiträge}}']);
        // Directories that are not language codes are never treated as languages.
        mkdir($this->root . '/lang/.hidden');
        mkdir($this->root . '/lang/not a locale');
        mkdir($this->root . '/cache');
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testFormatsInTheCurrentLanguageAndFallsBackToEnglish(): void
    {
        $translator = $this->translator();
        $translator->setLocale('de');

        self::assertSame('Hallo Mira', $translator->get('demo.hello', ['name' => 'Mira']));
        self::assertSame('1.234 Beiträge', $translator->get('demo.posts', ['count' => 1234]));
        self::assertSame('Only in English', $translator->get('demo.only_english'));
        self::assertSame('demo.unknown', $translator->get('demo.unknown'));
    }

    public function testSwitchingBackAndForthKeepsBothLanguagesApart(): void
    {
        $translator = $this->translator();
        foreach (['de' => '1 Beitrag', 'en' => '1 post'] as $locale => $expected) {
            foreach ([1, 2] as $round) {
                $translator->setLocale($locale);
                self::assertSame($expected, $translator->get('demo.posts', ['count' => 1]), "{$locale}, round {$round}");
            }
        }
    }

    public function testOnlyInstalledLanguagesCanBeSelected(): void
    {
        $translator = $this->translator();
        self::assertEqualsCanonicalizing(['de', 'en'], $translator->availableLocales());

        foreach (['fr', '..', '../lang/de', '.hidden', 'not a locale', ''] as $locale) {
            $translator->setLocale($locale);
            self::assertSame('en', $translator->locale(), $locale);
        }
    }

    public function testCachedCatalogueIsRebuiltWhenTheFallbackLanguageChanges(): void
    {
        $first = $this->translator();
        $first->setLocale('de');
        self::assertSame('Only in English', $first->get('demo.only_english'));

        $this->write('en/demo.php', ['hello' => 'Hello {name}', 'only_english' => 'Changed', 'posts' => '{count} posts']);
        touch($this->root . '/lang/en/demo.php', time() + 5); // newer than the cached catalogue

        $second = $this->translator();
        $second->setLocale('de');
        self::assertSame('Changed', $second->get('demo.only_english'));
    }

    public function testExtensionsBringPhrasesNamedForThem(): void
    {
        $this->write('../ext/lang/en/wall.php', ['title' => 'New members', 'greet' => 'Hi {name}']);
        $this->write('../ext/lang/de/wall.php', ['title' => 'Neue Mitglieder']);
        // Their phrases cannot replace the board's: they are always named for the extension.
        $this->write('../ext/lang/en/demo.php', ['hello' => 'Hijacked']);
        $translator = new Translator($this->root . '/lang', $this->root . '/cache', extensions: fn (): array => ['k3y', ['acme/hello' => $this->root . '/ext/lang']]);
        $translator->setLocale('de');

        self::assertSame('Neue Mitglieder', $translator->get('acme/hello::wall.title'));
        self::assertSame('Hi Mira', $translator->get('acme/hello::wall.greet', ['name' => 'Mira']));
        self::assertSame('Hallo Mira', $translator->get('demo.hello', ['name' => 'Mira']));
        self::assertSame('Hijacked', $translator->get('acme/hello::demo.hello'));
        // Cached for this set of extensions; the board alone has a catalogue of its own.
        self::assertFileExists($this->root . '/cache/lang.de.k3y.php');
        $board = $this->translator();
        $board->setLocale('de');
        self::assertSame('acme/hello::wall.title', $board->get('acme/hello::wall.title'));
    }

    private function translator(): Translator
    {
        return new Translator($this->root . '/lang', $this->root . '/cache');
    }

    /**
     * @param array<string, string> $phrases
     */
    private function write(string $path, array $phrases): void
    {
        $file = $this->root . '/lang/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, '<?php return ' . var_export($phrases, true) . ';');
    }
}
