<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\I18n\Translator;
use Inferno\Install\DefaultNames;

/**
 * The forums and groups of a new board have their names in every language
 * from the start, and older boards can add them.
 */
final class DefaultNamesTest extends ForumTestCase
{
    public function testANewBoardSpeaksEveryInstalledLanguage(): void
    {
        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertSee('General Discussion')->assertSee('News and updates from the team.');
        $guest->post('/language', ['locale' => 'de'], ['Referer' => 'http://localhost/']);
        $guest->get('/')->assertOk()->assertSee('Allgemeines')->assertSee('Neuigkeiten vom Team.')->assertDontSee('General Discussion');

        $mira = $this->memberClient('Mira');
        static::$db->execute("UPDATE users SET locale = 'de' WHERE username = 'Mira'");
        $mira->get('/members')->assertOk()->assertSee('Mitglied')->assertDontSee('Member</');

        // Nothing is left to translate, not even what is the same word in both languages.
        $admin = $this->adminClient();
        foreach (['forum', 'group'] as $kind) {
            $admin->get("/admin/translations?kind={$kind}&locale=de&filter=missing")->assertOk()->assertSee('Everything here is translated.')->assertDontSee('as the installer wrote');
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM content_translations WHERE text = '' OR source = '' OR locale <> 'de'"));
    }

    public function testALanguageThatComesLaterBringsTheInstallersNames(): void
    {
        static::$db->execute('DELETE FROM content_translations');
        static::$db->execute("UPDATE nodes SET title = 'Our garden' WHERE id = ?", [self::GENERAL]);
        $this->cache->clear();
        $translations = $this->app()->container->get(ContentTranslations::class);
        $translations->save(Translatable::Forum, self::ANNOUNCEMENTS, 'title', 'de', 'Nachrichten', 'Announcements');
        $translations->refresh();

        $admin = $this->adminClient();
        // Of ten titles and seven descriptions one is translated, one was changed, and two are the same word in German.
        $admin->get('/admin/translations?kind=forum&locale=de')->assertOk()->assertSee('13 texts are still as the installer wrote them');
        // The page for one forum, and a language the names are in already, offer nothing.
        $admin->get('/admin/translations?kind=forum&locale=de&id=2')->assertOk()->assertDontSee('as the installer wrote');
        $admin->get('/admin/translations?kind=forum&locale=en')->assertOk()->assertDontSee('as the installer wrote');

        $admin->post('/admin/translations/brought', ['kind' => 'forum', 'locale' => 'de'])->assertRedirect('/admin/translations?kind=forum&locale=de');
        $guest = $this->newClient();
        $guest->post('/language', ['locale' => 'de'], ['Referer' => 'http://localhost/']);
        $guest->get('/')->assertSee('Vorstellungsrunde')
            // What someone wrote stays: a translation, and a forum with a name of its own.
            ->assertSee('Nachrichten')->assertDontSee('Ankündigungen')->assertSee('Our garden')->assertDontSee('Allgemeines');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM content_translations WHERE content_type = 'group'"));
        self::assertNotNull($this->row("SELECT id FROM admin_log WHERE action = 'translation_update' AND target_label = 'Introductions'"));
        $admin->get('/admin/translations?kind=forum&locale=de')->assertDontSee('as the installer wrote');
        $this->memberClient('Lea')->post('/admin/translations/brought', ['kind' => 'forum', 'locale' => 'de'])->assertStatus(403);
    }

    public function testTheNamesArePlainTextsThatFitTheirFields(): void
    {
        $names = $this->app()->container->get(DefaultNames::class);
        $translator = $this->app()->container->get(Translator::class);
        self::assertSame(['de', 'en'], $names->locales());
        foreach ($names->locales() as $locale) {
            foreach ($translator->defaults($locale) as $name => $text) {
                if (str_starts_with($name, 'defaults.')) {
                    self::assertDoesNotMatchRegularExpression("/[{}'#|<>]/", $text, "{$locale}: {$name} is written into the database as it is");
                    self::assertLessThanOrEqual(str_ends_with($name, '_description') ? 2000 : 100, mb_strlen($text), $name);
                }
            }
            $titles = $names->forumTitles($locale);
            self::assertCount(10, $titles);
            self::assertSame($titles, array_values(array_unique($titles)), $locale);
        }
        self::assertSame('Gäste', $names->translation(Translatable::Group, 'title', 'Guests', 'de'));
        self::assertSame('Guests', $names->translation(Translatable::Group, 'title', 'Gäste', 'en'));
        self::assertNull($names->translation(Translatable::Group, 'title', 'Gäste', 'de'));
        self::assertNull($names->translation(Translatable::Forum, 'title', 'Guests', 'de'));
        self::assertNull($names->translation(Translatable::Prefix, 'title', 'Guests', 'de'));
    }
}
