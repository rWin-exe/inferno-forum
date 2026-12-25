<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Formatter\Formatter;
use Inferno\Http\Controller\HelpController;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;

/**
 * The formatting help: examples rendered by the board's own formatter, words
 * translated on both sides, notes that follow the board's settings, and links
 * to it from the editor and the footer.
 */
final class FormattingHelpTest extends ForumTestCase
{
    public function testExamplesShowWhatTheFormatterMakesOfThem(): void
    {
        $page = $this->client->get('/help/formatting')->assertOk();
        $page->assertSee('<h1>Formatting help</h1>', false);
        $page->assertSee('<pre><code>**bold**</code></pre>', false);
        $page->assertSee('<div class="message-body" dir="auto"><p><strong>bold</strong></p></div>', false);
        $page->assertSee('<div class="message-body" dir="auto"><p>😄 👍 🎉 🚀</p></div>', false);
        $page->assertSee('<span class="spoiler-inline" tabindex="0">hidden until clicked</span>', false);
        $page->assertSee('<pre><code>[quote=&quot;Alex&quot;]', false);
        $page->assertSee('<div class="message-body" dir="auto"><h3>A heading</h3></div>', false);
        $page->assertSee('<li class="task-item"><label><input type="checkbox" disabled checked> Done</label></li>', false);
        $page->assertSee('<table class="md-table" dir="auto">', false);
        // Code is highlighted as in posts, and the page names every language.
        $page->assertSee('<code class="language-php" data-lang="php">', false);
        $page->assertSee('Highlighted for PHP, JavaScript, TypeScript');
        // Every emoji, with its short name.
        $page->assertSee('All ' . count(Formatter::emojiShortcodes()) . ' built-in emoji')->assertDontSee('own emoji');
        $page->assertSee('<code>:partying_face:</code>', false);
        $page->assertSee('A message may be up to 50,000 characters long.');
        // No group has a name to be mentioned by yet.
        $page->assertDontSee('Some groups can be mentioned');
    }

    public function testSampleWordsAreTranslatedOnBothSides(): void
    {
        $this->client->post('/language', ['locale' => 'de']);
        $page = $this->client->get('/help/formatting')->assertOk();
        $page->assertSee('<h1>Hilfe zur Formatierung</h1>', false);
        $page->assertSee('<pre><code>**fett**</code></pre>', false);
        $page->assertSee('<p><strong>fett</strong></p>', false);
        $page->assertSee('Ein Beitrag darf bis zu 50.000 Zeichen lang sein.');
    }

    public function testNotesFollowTheBoardsSettings(): void
    {
        $settings = $this->app()->container->get(Settings::class);
        $this->client->get('/help/formatting')->assertOk()
            ->assertSee('shown through this board')
            ->assertSee('Videos show their preview frame first');

        $settings->save(['external_images' => 'consent']);
        $this->newClient()->get('/help/formatting')->assertOk()
            ->assertSee('load the picture from its site after agreeing')
            ->assertDontSee('preview frame');

        $settings->save(['external_images' => 'links', 'media_embeds' => '']);
        $this->newClient()->get('/help/formatting')->assertOk()
            ->assertSee('A link to the picture.')
            ->assertSee('A link to the video.')
            ->assertDontSee('a player that loads');
    }

    public function testGroupsAppearOnceOneCanBeMentioned(): void
    {
        static::$db->update('user_groups', ['mention_name' => 'mods', 'mention_key' => 'mods'], ['id' => SystemGroup::Moderator->value]);
        $this->memberClient('Mira')->get('/help/formatting')->assertOk()
            ->assertSee('<pre><code>@mods</code></pre>', false)
            ->assertSee('Some groups can be mentioned too');
    }

    public function testTheEditorAndTheFooterLinkToIt(): void
    {
        $this->client->get('/')->assertOk()->assertSee('<a href="/help/formatting">Formatting help</a>', false);
        $mira = $this->memberClient('Mira');
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()
            ->assertSee('<a href="/help/formatting" target="_blank">Formatting help<span class="visually-hidden"> (opens in a new tab)</span></a>', false);
    }

    public function testEveryHighlightedLanguageHasAName(): void
    {
        foreach (Formatter::highlightedLanguages() as $grammar) {
            self::assertArrayHasKey($grammar, HelpController::LANGUAGE_NAMES, $grammar);
        }
        self::assertCount(count(Formatter::highlightedLanguages()), HelpController::LANGUAGE_NAMES);
    }
}
