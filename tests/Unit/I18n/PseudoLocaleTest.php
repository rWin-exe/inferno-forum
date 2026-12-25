<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\I18n\PhrasePlaceholders;
use Inferno\I18n\PseudoLocale;
use Inferno\I18n\Translator;
use Inferno\Kernel\Paths;
use MessageFormatter;
use PHPUnit\Framework\TestCase;

final class PseudoLocaleTest extends TestCase
{
    public function testAccentsMakePhrasesLongerAndKeepTheirArguments(): void
    {
        self::assertSame('[Ñéŵ ţĥŕéåð one]', PseudoLocale::phrase('en_XA', 'New thread'));
        self::assertSame("[Îţ''š {name} one]", PseudoLocale::phrase('en_XA', "It''s {name}"));
        self::assertSame("[Ţýþé '{name}' ĥéŕé one]", PseudoLocale::phrase('en_XA', "Type '{name}' here"));
        self::assertSame(
            '[{count, plural, =0 {Ñö þöšţš} one {# þöšţ} other {# þöšţš ƀý {name}}} öñ {when, date, short} one two three]',
            PseudoLocale::phrase('en_XA', '{count, plural, =0 {No posts} one {# post} other {# posts by {name}}} on {when, date, short}'),
        );
    }

    public function testTheMirroredLanguageTurnsEachWordAround(): void
    {
        $word = static fn (string $word): string => "\u{200F}\u{202E}{$word}\u{202C}\u{200F}";
        self::assertSame("{$word('Settings')} ← {$word('Forum')} ({name}, 15)", PseudoLocale::phrase('ar_XB', 'Settings → Forum ({name}, 15)'));
    }

    /** Whatever the English catalogue holds comes out as a message ICU can read, with the same arguments. */
    public function testEveryEnglishPhraseSurvives(): void
    {
        $paths = new Paths(dirname(__DIR__, 3));
        $cache = sys_get_temp_dir() . '/inferno-pseudo-' . bin2hex(random_bytes(6));
        mkdir($cache);
        try {
            $translator = new Translator($paths->resources('lang'), $cache, pseudoLocales: true);
            $phrases = $translator->defaults('en');
            self::assertGreaterThan(1000, count($phrases));
            foreach ($phrases as $key => $pattern) {
                foreach (PseudoLocale::all() as $locale) {
                    $pseudo = PseudoLocale::phrase($locale, $pattern);
                    self::assertSame(PhrasePlaceholders::names($pattern), PhrasePlaceholders::names($pseudo), "{$key} in {$locale}");
                    self::assertNotNull(MessageFormatter::create($locale, $pseudo), "{$key} in {$locale}: {$pseudo}");
                }
            }
        } finally {
            array_map(unlink(...), glob($cache . '/*.php') ?: []);
            rmdir($cache);
        }
    }
}
