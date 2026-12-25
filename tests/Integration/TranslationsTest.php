<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Inferno\User\TitleLadder;
use Inferno\User\UserRepository;
use Override;
use Time\Duration;

/**
 * What administrators named themselves, in several languages: written beside
 * the original, read in each reader's language, kept in logs and addresses
 * as the administrators wrote it.
 */
final class TranslationsTest extends ForumTestCase
{
    /** Without the translations the installer adds (see DefaultNamesTest). */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        static::$db->execute('DELETE FROM content_translations');
        $this->cache->clear();
    }

    public function testForumsHaveTheirNamesInTheReadersLanguage(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/translations?kind=forum&locale=de')->assertOk()->assertSee('General Discussion')->assertSee('Forums: 0 of ')
            ->assertSee('name="forum-' . self::GENERAL . '-title"', false);
        $this->translate($admin, 'forum', [
            'forum-' . self::GENERAL . '-title' => '  Allgemeines   Gespräch ',
            'forum-' . self::GENERAL . '-description' => "Alles, was\r\nsonst nirgends passt.",
        ])->assertRedirect('/admin/translations?kind=forum&locale=de');

        $german = $this->germanClient('Mira');
        $german->get('/')->assertOk()->assertSee('Allgemeines Gespräch')->assertSee('sonst nirgends passt.')->assertDontSee('General Discussion');
        // The address is the same in every language, and old ones keep working.
        $german->get('/')->assertSee('/forums/' . self::GENERAL . '/general-discussion', false);
        $german->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()->assertSee('Allgemeines Gespräch');
        // Where nothing is translated, readers see the original; so does everyone who reads English.
        $german->get('/')->assertSee('Introductions');
        $this->memberClient('Jonas')->get('/')->assertSee('General Discussion')->assertDontSee('Allgemeines');
        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertSee('General Discussion');
        $guest->post('/language', ['locale' => 'de'], ['Referer' => 'http://localhost/']);
        $guest->get('/')->assertOk()->assertSee('Allgemeines Gespräch');

        // In a thread, its form, the search and the API.
        $thread = $this->startThread($german, 'Hallo zusammen');
        $german->follow($german->get("/threads/{$thread}"))->assertOk()->assertSee('Allgemeines Gespräch')->assertDontSee('General Discussion');
        $german->get('/search')->assertOk()->assertSee('Allgemeines Gespräch');
        $key = $this->app()->container->get(ApiKeys::class)->create('Key', $this->userId('Mira'), [ApiScope::Read], 0, 1)[0];
        self::assertContains('Allgemeines Gespräch', array_column($this->newClient()->get('/api/v1/forums', ['Authorization' => 'Bearer ' . $key])->assertOk()->json()['data'], 'title'));

        // The administration log names the forum as it is called, with both texts.
        $entry = $this->row("SELECT * FROM admin_log WHERE action = 'translation_update'") ?? [];
        self::assertSame(['node', self::GENERAL, 'General Discussion', '{"locale":"de"}'], [$entry['target_type'], (int) $entry['target_id'], $entry['target_label'], $entry['details']]);
        self::assertSame(['title', 'description'], array_column((array) json_decode((string) $entry['changes'], true), 'field'));
        $admin->get('/admin/log')->assertOk()->assertSee('Changed a translation');

        // Emptied, the original is back at once.
        $this->translate($admin, 'forum', ['forum-' . self::GENERAL . '-title' => '', 'forum-' . self::GENERAL . '-description' => ''])->assertRedirect();
        $german->get('/')->assertSee('General Discussion');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM content_translations'));
    }

    public function testTheControlPanelWorksOnTheOriginals(): void
    {
        $this->translate($this->adminClient(), 'forum', ['forum-' . self::GENERAL . '-title' => 'Allgemeines']);
        static::$db->update('users', ['locale' => 'de'], ['id' => 1]);
        $admin = $this->adminClient();
        $admin->get('/')->assertSee('Allgemeines')->assertDontSee('General Discussion');
        $admin->get('/admin/nodes')->assertOk()->assertSee('General Discussion')->assertDontSee('Allgemeines');
        $admin->get('/admin/nodes/' . self::GENERAL . '/edit')->assertOk()->assertSee('value="General Discussion"', false)
            ->assertSee('/admin/translations?kind=forum&amp;id=' . self::GENERAL, false);

        // From there: this forum alone, in the first language that is not the board's own.
        $admin->get('/admin/translations?kind=forum&id=' . self::GENERAL)->assertOk()->assertSee('value="Allgemeines"', false)
            ->assertSee('Nur „General Discussion“ wird angezeigt.')->assertDontSee('Introductions');
        // The search of the control panel finds it by either name.
        $admin->get('/admin/search?q=allgemeines')->assertOk()->assertSee('General Discussion')->assertSee('/admin/nodes/' . self::GENERAL . '/edit');
    }

    public function testTextsWhoseOriginalChangedAreMarkedUntilSomeoneLooked(): void
    {
        $admin = $this->adminClient();
        $input = 'forum-' . self::GENERAL . '-title';
        $this->translate($admin, 'forum', [$input => 'Allgemeines']);
        $admin->get('/admin/translations?kind=forum&locale=de&filter=outdated')->assertOk()->assertSee('No original changed since it was translated.');
        static::$db->update('nodes', ['title' => 'Everything Else'], ['id' => self::GENERAL]);

        $admin->get('/admin/translations?kind=forum&locale=de&filter=outdated')->assertOk()->assertSee('Everything Else')->assertSee('General Discussion')->assertSee('The translation still fits');
        // Saving the page without a word about it leaves the mark.
        $this->translate($admin, 'forum', [$input => 'Allgemeines']);
        self::assertSame('General Discussion', $this->scalar('SELECT source FROM content_translations'));
        $this->translate($admin, 'forum', [$input => 'Allgemeines', 'fits-' . $input => '1']);
        self::assertSame('Everything Else', $this->scalar('SELECT source FROM content_translations'));
        // Nothing changed for readers, so the log has only the first entry.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'translation_update'"));
        $admin->get('/admin/translations?kind=forum&locale=de&filter=missing')->assertOk()->assertSee('Introductions');
    }

    public function testRulesAndNoticesAreFormattedLikeTheirOriginals(): void
    {
        $admin = $this->adminClient();
        static::$db->update('nodes', ['rules' => '**Be kind.**', 'rules_html' => '<p><strong>Be kind.</strong></p>', 'rules_version' => 1], ['id' => self::GENERAL]);
        $admin->post('/admin/notices/create', ['title' => 'Maintenance', 'message' => 'Back at **noon**.', 'style' => 'info', 'audience' => 'all', 'active' => '1', 'dismissible' => '1'])->assertRedirect();
        $notice = (int) $this->scalar('SELECT MAX(id) FROM notices');
        $this->translate($admin, 'forum', ['forum-' . self::GENERAL . '-rules' => '**Sei nett.**']);
        $this->translate($admin, 'notice', ["notice-{$notice}-title" => 'Wartung', "notice-{$notice}-message" => 'Zurück um **zwölf**. ![x](https://example.org/x.png)']);

        $german = $this->germanClient('Mira');
        $german->get('/')->assertSee('Wartung')->assertSee('Zurück um <strong>zwölf</strong>.', false)->assertDontSee('Back at')->assertDontSee('<img src="https://example.org', false);
        $german->follow($german->get('/forums/' . self::GENERAL))->assertSee('<strong>Sei nett.</strong>', false)->assertDontSee('Be kind.');
        $this->memberClient('Jonas')->get('/')->assertSee('Maintenance')->assertSee('Back at <strong>noon</strong>.', false);
    }

    public function testGroupsAndTheTitlesTheyGive(): void
    {
        $admin = $this->adminClient();
        $group = static::$db->insert('user_groups', ['title' => 'Book club', 'user_title' => 'Reader', 'display_priority' => 50, 'is_system' => false, 'is_staff' => false, 'access' => 'open', 'description' => 'We *read*.', 'description_html' => null, 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(TitleLadder::class)->replace([['min_messages' => 0, 'title' => 'Newcomer'], ['min_messages' => 1, 'title' => 'Regular']]);
        $this->translate($admin, 'group', [
            "group-{$group}-title" => 'Buchclub', "group-{$group}-user_title" => 'Leseratte', "group-{$group}-description" => 'Wir *lesen*.',
            'title_ladder-1-title' => 'Stammgast',
        ])->assertRedirect();

        $lea = $this->memberClient('Lea');
        static::$db->update('users', ['primary_group_id' => $group], ['username' => 'Lea']);
        $german = $this->germanClient('Mira');
        $thread = $this->startThread($german, 'Titles');
        $this->reply($lea, $thread, 'Hello from the club');
        $page = $german->follow($german->get("/threads/{$thread}"))->assertOk()->body();
        self::assertStringContainsString('Leseratte', $page);
        self::assertStringContainsString('Stammgast', $page);
        $english = $this->memberClient('Jonas');
        $page = $english->follow($english->get("/threads/{$thread}"))->assertOk()->body();
        self::assertStringContainsString('Reader', $page);
        self::assertStringContainsString('Regular', $page);
        $german->get('/members')->assertSee('Leseratte')->assertSee('Stammgast');
        $german->follow($german->get('/members/' . $this->userId('Lea')))->assertSee('Leseratte');

        $german->get('/groups')->assertOk()->assertSee('Buchclub')->assertSee("/groups/{$group}/book-club", false);
        $german->get("/groups/{$group}/book-club")->assertOk()->assertSee('Wir <em>lesen</em>.', false);
        // Rendered again after an update of the formatter, each language keeps its own text.
        static::$db->execute('UPDATE content_translations SET render_version = 0');
        static::$db->execute('UPDATE user_groups SET render_version = 0');
        $this->cache->clear();
        $german->get("/groups/{$group}/book-club")->assertSee('Wir <em>lesen</em>.', false);
        $english->get("/groups/{$group}/book-club")->assertSee('We <em>read</em>.', false);
        self::assertStringContainsString('We <em>read</em>.', (string) $this->scalar('SELECT description_html FROM user_groups WHERE id = ?', [$group]));

        // A step of the ladder that moves takes its translation along; one that goes leaves none.
        $this->app()->container->get(TitleLadder::class)->replace([['min_messages' => 0, 'title' => 'Newcomer'], ['min_messages' => 5, 'title' => 'Regular']]);
        self::assertSame([5], static::$db->ints("SELECT content_id FROM content_translations WHERE content_type = 'title_ladder'"));
        $this->app()->container->get(TitleLadder::class)->replace([['min_messages' => 0, 'title' => 'Newcomer']]);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM content_translations WHERE content_type = 'title_ladder'"));
        $admin->post("/admin/groups/{$group}/delete");
        static::$db->update('users', ['primary_group_id' => SystemGroup::Registered->value], ['username' => 'Lea']);
        $admin->post("/admin/groups/{$group}/delete")->assertRedirect('/admin/groups');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM content_translations'));
    }

    public function testOptionsAreShownTranslatedAndKeptAsWritten(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/profile-fields/create', ['title' => 'Favourite colour', 'field_type' => 'choice', 'choices' => "Red\nGreen", 'audience' => 'everyone', 'show_in_posts' => '1'])->assertRedirect();
        $field = (int) $this->scalar('SELECT MAX(id) FROM profile_fields');
        $page = '/admin/translations?kind=profile_field&locale=de';
        // One line for each option, in their order.
        $admin->follow($this->translate($admin, 'profile_field', ["profile_field-{$field}-title" => 'Lieblingsfarbe', "profile_field-{$field}-choices" => 'Rot'], $page))
            ->assertSee('The original has 2 lines. Write one line for each.')->assertSee('value="Lieblingsfarbe"', false);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM content_translations'));
        $this->translate($admin, 'profile_field', ["profile_field-{$field}-title" => 'Lieblingsfarbe', "profile_field-{$field}-choices" => "Rot\nGrün"], $page)->assertRedirect($page);

        $german = $this->germanClient('Mira');
        $german->get('/account')->assertOk()->assertSee('Lieblingsfarbe')->assertSee('value="Green"', false)->assertSee('>Grün</option>', false);
        static::$db->insert('user_field_values', ['user_id' => $this->userId('Mira'), 'field_id' => $field, 'value' => 'Green'], idColumn: null);
        $profile = '/members/' . $this->userId('Mira') . '/mira?tab=about';
        $german->follow($german->get($profile))->assertSee('Lieblingsfarbe')->assertSee('Grün')->assertDontSee('Green');
        $english = $this->memberClient('Jonas');
        $english->follow($english->get($profile))->assertSee('Favourite colour')->assertSee('Green');

        // Options of a thread field have their own names.
        $threadField = static::$db->insert('thread_fields', ['title' => 'Platform', 'field_type' => 'choice', 'description' => 'What you play on', 'display_order' => 1, 'created_at' => $this->clock->timestamp()]);
        $option = static::$db->insert('thread_field_options', ['field_id' => $threadField, 'title' => 'Handheld', 'display_order' => 1]);
        static::$db->insert('thread_field_nodes', ['field_id' => $threadField, 'node_id' => self::GENERAL], idColumn: null);
        $admin->get('/admin/translations?kind=thread_field&locale=de')->assertOk()->assertSee('Option of “Platform”');
        $this->translate($admin, 'thread_field', ["thread_field-{$threadField}-title" => 'Plattform', "thread_field_option-{$option}-title" => 'Tragbar']);
        $german->follow($german->get('/forums/' . self::GENERAL . '/post-thread'))->assertOk()->assertSee('Plattform')->assertSee('Tragbar')->assertDontSee('Handheld');
        $admin->post("/admin/thread-fields/{$threadField}/delete")->assertRedirect();
        self::assertSame(['profile_field'], static::$db->strings('SELECT DISTINCT content_type FROM content_translations'));
    }

    public function testWhatIsKeptForOthersSpeaksTheirLanguage(): void
    {
        $admin = $this->adminClient();
        $this->translate($admin, 'forum', ['forum-' . self::GENERAL . '-title' => 'Allgemeines', 'forum-' . self::ANNOUNCEMENTS . '-title' => 'Ankündigungen']);
        $english = $this->memberClient('Jonas');
        $german = $this->germanClient('Mira');
        $thread = $this->startThread($english, 'Moving soon');
        $own = $this->startThread($german, 'Zieht bald um');

        // A moderator who reads German moves both threads.
        static::$db->update('users', ['locale' => 'de'], ['id' => 1]);
        $moderator = $this->adminClient();
        foreach ([$thread, $own] as $id) {
            $moderator->post("/threads/{$id}/moderate", ['action' => 'move', 'node_id' => (string) self::ANNOUNCEMENTS])->assertRedirect();
        }
        $english->get('/alerts')->assertOk()->assertSee('Announcements')->assertDontSee('Ankündigungen');
        $german->get('/alerts')->assertOk()->assertSee('Ankündigungen')->assertDontSee('Announcements');
        $details = json_decode((string) $this->scalar("SELECT details FROM moderation_log WHERE action = 'thread_move' AND content_id = ?", [$thread]), true);
        self::assertSame('Announcements', is_array($details) ? ($details['forum'] ?? null) : null);

        // E-mails to those who watch the forum.
        static::$db->execute('DELETE FROM jobs');
        $sent = count($this->mail->messages);
        foreach ([$english, $german] as $client) {
            $client->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread', 'email' => '1'])->assertRedirect();
        }
        $this->startThread($this->memberClient('Kenji'), 'Something new');
        $this->app()->container->get(JobRunner::class)->run(20, 5.0);
        $texts = [];
        foreach (array_slice($this->mail->messages, $sent) as $message) {
            $texts[$message->to] = $message->subject . $message->html;
        }
        self::assertStringContainsString('General Discussion', $texts['jonas@example.test'] ?? '');
        self::assertStringContainsString('Allgemeines', $texts['mira@example.test'] ?? '');
        self::assertStringNotContainsString('General Discussion', $texts['mira@example.test'] ?? '');
    }

    public function testWhatVisitorsReadFromTheSettings(): void
    {
        $this->app()->container->get(Settings::class)->save(['registration_question' => 'Which season is cold?', 'registration_answers' => 'Winter', 'board_description' => 'A place for gardeners.']);
        $admin = $this->adminClient();
        $this->translate($admin, 'setting', [
            'setting-0-registration_question' => 'Welche Jahreszeit ist nass?', 'setting-0-registration_answers' => "Herbst\nder Herbst", 'setting-0-board_description' => 'Ein Ort für Gärtner.',
        ])->assertRedirect();
        $guest = $this->newClient();
        $guest->get('/')->assertSee('A place for gardeners.');
        $guest->post('/language', ['locale' => 'de'], ['Referer' => 'http://localhost/']);
        $guest->get('/')->assertSee('Ein Ort für Gärtner.');
        $page = $guest->get('/register')->assertOk()->assertSee('Welche Jahreszeit ist nass?');
        $fields = ['pow' => '', 'check_answer' => ' der  HERBST'] + $this->registrationFields($page);
        $this->clock->advance(Duration::fromSeconds(10));
        $guest->post('/register', ['username' => 'Rose', 'email' => 'rose@example.test', 'password' => 'Garden-pass-1-x', 'password_confirmation' => 'Garden-pass-1-x'] + $fields)->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE username = 'Rose'"));

        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => 'Back at noon.', 'duration' => '60'])->assertRedirect();
        $this->translate($admin, 'setting', ['setting-0-board_closed_message' => 'Zurück um zwölf.'])->assertRedirect();
        $this->newClient()->get('/')->assertStatus(503)->assertSee('Back at noon.');
        $german = $this->newClient();
        $german->post('/language', ['locale' => 'de'], ['Referer' => 'http://localhost/']);
        $german->get('/')->assertStatus(503)->assertSee('Zurück um zwölf.');
    }

    public function testOnlyThoseWhoMayChangeTheOriginalsTranslateThem(): void
    {
        $this->memberClient('Lea')->get('/admin/translations')->assertStatus(403);
        $group = static::$db->insert('user_groups', ['title' => 'Forum keepers', 'display_priority' => 10, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(PermissionService::class)->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.nodes' => PermissionValue::Allow]);
        $keeper = $this->memberClient('Keeper');
        $this->app()->container->get(UserRepository::class)->setGroups($this->userId('Keeper'), SystemGroup::Registered->value, [$group]);

        $keeper->get('/admin/translations')->assertOk()->assertSee('Thread prefixes')->assertDontSee('value="group"', false)->assertDontSee('value="setting"', false);
        $keeper->get('/admin/translations?kind=group')->assertStatus(403);
        $this->translate($keeper, 'group', ['group-2-title' => 'Alle'])->assertStatus(403);
        // What belongs to another kind is not saved along with an allowed one.
        $this->translate($keeper, 'forum', ['group-2-title' => 'Alle', 'forum-' . self::GENERAL . '-title' => 'Allgemeines'])->assertRedirect();
        self::assertSame(['forum'], static::$db->strings('SELECT content_type FROM content_translations'));
        $keeper->get('/admin/translations?kind=nonsense')->assertStatus(404);
        $keeper->get('/admin/translations?kind=thread_field_option')->assertStatus(404);
        // No more than the original may have.
        $long = $this->translate($keeper, 'forum', ['forum-' . self::GENERAL . '-title' => str_repeat('a', 151)], '/admin/translations?kind=forum&locale=de');
        $keeper->follow($long)->assertSee('At most 150 characters.');
    }

    public function testTrophiesPrefixesAndReactions(): void
    {
        $admin = $this->adminClient();
        $prefix = static::$db->insert('thread_prefixes', ['title' => 'Guide', 'style' => 'neutral', 'display_order' => 1, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('node_prefixes', ['node_id' => self::GENERAL, 'prefix_id' => $prefix], idColumn: null);
        $trophy = static::$db->insert('trophies', ['title' => 'First steps', 'description' => 'Wrote something.', 'points' => 5, 'min_messages' => 1, 'is_active' => true, 'evaluated_at' => 1, 'display_order' => 1, 'created_at' => $this->clock->timestamp()]);
        $reaction = (int) $this->scalar('SELECT MIN(id) FROM reactions');
        // The reactions the board brings speak every language already; a renamed one needs help.
        $admin->get('/admin/translations?kind=reaction&locale=de')->assertOk()->assertSee('There is nothing to translate here yet.');
        static::$db->update('reactions', ['title' => 'Splendid', 'phrase' => ''], ['id' => $reaction]);
        $this->translate($admin, 'prefix', ["prefix-{$prefix}-title" => 'Anleitung']);
        $this->translate($admin, 'trophy', ["trophy-{$trophy}-title" => 'Erste Schritte', "trophy-{$trophy}-description" => 'Hat etwas geschrieben.']);
        $this->translate($admin, 'reaction', ["reaction-{$reaction}-title" => 'Prächtig']);

        $german = $this->germanClient('Mira');
        $thread = $this->startThread($german, 'Trophies for all');
        static::$db->update('threads', ['prefix_id' => $prefix], ['id' => $thread]);
        $german->follow($german->get('/forums/' . self::GENERAL))->assertSee('Anleitung')->assertDontSee('Guide');
        $this->app()->container->get(\Inferno\Trophy\TrophyService::class)->award();
        $german->get('/alerts')->assertSee('Erste Schritte')->assertDontSee('First steps');
        self::assertStringContainsString('First steps', (string) $this->scalar("SELECT data FROM alerts WHERE alert_type = 'trophy' AND user_id = ?", [$this->userId('Mira')]));
        $jonas = $this->memberClient('Jonas');
        $jonas->follow($jonas->get("/threads/{$thread}"))->assertSee('Splendid')->assertSee('Guide');
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Jonas']);
        $jonas->follow($jonas->get("/threads/{$thread}"))->assertSee('Prächtig')->assertDontSee('Splendid');

        $admin->post("/admin/prefixes/{$prefix}/delete")->assertRedirect();
        $admin->post("/admin/trophies/{$trophy}/delete")->assertRedirect();
        self::assertSame(['reaction'], static::$db->strings('SELECT DISTINCT content_type FROM content_translations'));
    }

    public function testAnotherLanguageCanBeAskedForWithoutChangingTheReaders(): void
    {
        $this->translate($this->adminClient(), 'forum', ['forum-' . self::GENERAL . '-title' => 'Allgemeines']);
        $translations = $this->app()->container->get(ContentTranslations::class);
        self::assertSame('General Discussion', $translations->text(Translatable::Forum, self::GENERAL, 'title', 'General Discussion'));
        self::assertSame('Allgemeines', $translations->text(Translatable::Forum, self::GENERAL, 'title', 'General Discussion', 'de'));
        self::assertSame('Introductions', $translations->text(Translatable::Forum, 4, 'title', 'Introductions', 'de'));
        self::assertSame('', $translations->text(Translatable::Forum, self::GENERAL, 'title', '', 'de'));
    }

    /**
     * @param array<string, string> $texts
     */
    private function translate(TestClient $client, string $kind, array $texts, string $from = '/admin/translations'): TestResponse
    {
        return $client->post('/admin/translations', ['kind' => $kind, 'locale' => 'de'] + $texts, ['Referer' => 'http://localhost' . $from]);
    }

    private function germanClient(string $name): TestClient
    {
        $client = $this->memberClient($name);
        static::$db->update('users', ['locale' => 'de'], ['username' => $name]);
        return $client;
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
