<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Event\EventDispatcher;
use Inferno\Event\PostSubmitting;
use Inferno\Kernel\Application;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\LocalTime;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

/**
 * What a forum asks about its threads: set up by admins, answered with the
 * thread, shown and filtered in the forum's list, and changed later.
 */
final class ThreadFieldsTest extends ForumTestCase
{
    private const string FORUM = '/forums/' . self::GENERAL . '/general-discussion';

    private ?TestClient $team = null;

    /** Asked about every post, as an extension would be. */
    private ?\Closure $listener = null;

    #[\Override]
    protected function prepare(Application $app): Application
    {
        if ($this->listener !== null) {
            $app->container->get(EventDispatcher::class)->listen(PostSubmitting::class, $this->listener);
        }
        return $app;
    }

    public function testAnAdminSetsAFieldUp(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/thread-fields')->assertOk()->assertSee('There are no thread fields yet.');
        $admin->get('/admin/thread-fields/create')->assertOk()->assertSee('General Discussion');

        // A choice needs something to choose from, and every field a name.
        $admin->post('/admin/thread-fields/create', ['title' => ' ', 'field_type' => 'choice'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_fields'));

        $condition = $this->field(['title' => 'Condition', 'field_type' => 'choice', 'new_options' => "New\nUsed\n\nUsed\nFor spares", 'is_required' => '1']);
        self::assertSame(['New', 'Used', 'For spares'], $this->options($condition));
        $admin->get('/admin/thread-fields')->assertOk()->assertSee('Condition');

        // Options change their names and places without losing the threads that chose them.
        $mira = $this->memberClient('Mira');
        [$new, $used, $spares] = $this->optionIds($condition);
        $chair = $this->offer($mira, 'A garden chair', ["field_{$condition}" => (string) $used]);
        $admin->get("/admin/thread-fields/{$condition}/edit")->assertOk()->assertSee('value="For spares"');
        $admin->post("/admin/thread-fields/{$condition}/edit", [
            'title' => 'State', 'field_type' => 'number', 'show_in_lists' => '1', 'node_ids' => [(string) self::GENERAL],
            'option_title' => [$new => 'Unused', $used => 'Used', $spares => 'For spares'],
            'option_order' => [$new => '30', $used => '10', $spares => '20'],
            'option_remove' => [(string) $spares], 'new_options' => 'Repaired',
        ])->assertRedirect('/admin/thread-fields');
        self::assertSame(['Used', 'Unused', 'Repaired'], $this->options($condition));
        self::assertSame('choice', $this->scalar('SELECT field_type FROM thread_fields WHERE id = ?', [$condition]), 'The kind of a field stays.');
        $mira->follow($mira->get("/threads/{$chair}"))->assertSee('State')->assertSee('Used');

        // Who cannot manage forums has no business here.
        $mira->get('/admin/thread-fields')->assertStatus(403);

        $admin->get("/admin/thread-fields/{$condition}/delete")->assertStatus(405);
        $admin->post("/admin/thread-fields/{$condition}/delete")->assertRedirect('/admin/thread-fields');
        foreach (['thread_fields', 'thread_field_options', 'thread_field_nodes', 'thread_field_values'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $table);
        }
        $mira->follow($mira->get("/threads/{$chair}"))->assertOk()->assertDontSee('data-thread-facts');
        $admin->get('/admin/log')->assertSee('State')->assertSee('One of several options');
    }

    public function testAThreadAnswersWhatItsForumAsks(): void
    {
        $fields = $this->market();
        $mira = $this->memberClient('Mira');
        $form = $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()
            ->assertSee('data-thread-fields')->assertSee('Price (€)')->assertSee('step="0.01"')->assertSee('What you would like to get.');
        self::assertStringContainsString('for="field_' . $fields['price'] . '"', $form->body());
        $mira->get('/forums/7/post-thread')->assertOk()->assertDontSee('data-thread-fields');

        // Everything wrong is said at once, and what was typed comes back.
        $path = '/forums/' . self::GENERAL . '/post-thread';
        $bad = [
            'title' => 'A bicycle', 'message' => 'Rides well.',
            "field_{$fields['price']}" => 'cheap', "field_{$fields['condition']}" => '', "field_{$fields['ways']}" => ['999'],
            "field_{$fields['until']}" => '2026-02-30', "field_{$fields['link']}" => 'ftp://example.org', "field_{$fields['place']}" => str_repeat('x', 41),
        ];
        $mira->get($path);
        $mira->post($path, $bad)->assertRedirect($path);
        $again = $mira->get($path)->assertOk()->assertSee('value="cheap"')->assertSee('value="2026-02-30"');
        foreach ($fields as $field) {
            $again->assertSee("field_{$field}-error");
        }
        $mira->post($path, [...$bad, "field_{$fields['price']}" => '49.999'])->assertRedirect($path);
        $mira->get($path)->assertSee('2 decimal places');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads'));

        [$new, $used] = $this->optionIds($fields['condition']);
        [$pickup, $post] = $this->optionIds($fields['ways']);
        $bicycle = $this->offer($mira, 'A bicycle', [
            "field_{$fields['price']}" => ' 049,90 ', "field_{$fields['condition']}" => (string) $used, "field_{$fields['ways']}" => [(string) $post, (string) $pickup],
            "field_{$fields['until']}" => '2027-01-31', "field_{$fields['link']}" => 'www.example.org/bike', "field_{$fields['place']}" => "  Berlin \u{202E}Mitte ",
            'field_999' => 'nobody asked',
        ]);
        self::assertSame(['49.9', '2027-01-31', 'https://www.example.org/bike', 'Berlin Mitte'], $this->db()->strings("SELECT value FROM thread_field_values WHERE value <> '' ORDER BY id"));

        $page = $mira->follow($mira->get("/threads/{$bicycle}"))->assertOk()->assertSee('data-thread-facts')
            ->assertSee('49.90 €')->assertSee('Jan 31, 2027')->assertSee('Berlin Mitte')
            ->assertSee('<a href="https://www.example.org/bike" rel="nofollow ugc noopener">example.org/bike</a>');
        self::assertMatchesRegularExpression('~Pick-up</a>\s*<a[^>]*>By post~', $page->body(), 'Options come in the order the field lists them.');
        // An option leads to the other threads with it.
        $page->assertSee('href="' . self::FORUM . "?f{$fields['condition']}={$used}\"");

        // Numbers and dates are written as the reader's language has them.
        $german = $this->newClient()->get("/threads/{$bicycle}/a-bicycle", ['Accept-Language' => 'de']);
        $german->assertOk()->assertSee('49,90 €')->assertSee('31.01.2027');

        // What is not asked is not answered: the thread still starts.
        $this->offer($mira, 'Only what is needed', ["field_{$fields['condition']}" => (string) $new]);
    }

    public function testTheForumsListIsFilteredByAnswers(): void
    {
        $fields = $this->market();
        [$new, $used] = $this->optionIds($fields['condition']);
        [$pickup, $post] = $this->optionIds($fields['ways']);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->offer($mira, 'Red bicycle', ["field_{$fields['price']}" => '120', "field_{$fields['condition']}" => (string) $used, "field_{$fields['ways']}" => [(string) $pickup], "field_{$fields['until']}" => '2027-01-10']);
        $this->offer($mira, 'Blue bicycle', ["field_{$fields['price']}" => '80.50', "field_{$fields['condition']}" => (string) $used, "field_{$fields['ways']}" => [(string) $pickup, (string) $post], "field_{$fields['until']}" => '2027-02-10']);
        $this->offer($jonas, 'New lamp', ["field_{$fields['price']}" => '35', "field_{$fields['condition']}" => (string) $new, "field_{$fields['ways']}" => [(string) $post]]);
        $this->offer($jonas, 'Free books', ["field_{$fields['condition']}" => (string) $used]);

        $list = $jonas->get(self::FORUM)->assertOk()->assertSee('data-field-filter')->assertSee('80.50 €');
        self::assertSame(['Free books', 'New lamp', 'Blue bicycle', 'Red bicycle'], $this->titles($list->body()));
        // The place is only told in the thread.
        $list->assertDontSee('<dt>Place</dt>');

        $filtered = fn (string $query): array => $this->titles($jonas->get(self::FORUM . '?' . $query)->assertOk()->body());
        self::assertSame(['Free books', 'Blue bicycle', 'Red bicycle'], $filtered("f{$fields['condition']}={$used}"));
        self::assertSame(['New lamp', 'Blue bicycle'], $filtered("f{$fields['ways']}={$post}"));
        self::assertSame(['Blue bicycle', 'Red bicycle'], $filtered("f{$fields['price']}_from=80.5"));
        self::assertSame(['New lamp', 'Blue bicycle'], $filtered("f{$fields['price']}_to=100"));
        self::assertSame(['Blue bicycle'], $filtered("f{$fields['price']}_from=50&f{$fields['price']}_to=100"));
        self::assertSame(['Red bicycle'], $filtered("f{$fields['until']}_to=2027-01-31"));
        self::assertSame(['Blue bicycle'], $filtered("f{$fields['condition']}={$used}&f{$fields['ways']}={$post}"));
        self::assertSame([], $filtered("f{$fields['condition']}={$new}&f{$fields['ways']}={$pickup}"));

        $jonas->get(self::FORUM . "?f{$fields['condition']}={$new}&f{$fields['ways']}={$pickup}")
            ->assertSee('No thread matches these filters.')->assertSee('Remove the filter “Condition: New”')->assertSee('Clear all filters');
        // One filter goes, the other and the order stay.
        $jonas->get(self::FORUM . "?sort=replies&f{$fields['condition']}={$used}&f{$fields['price']}_from=50")
            ->assertSee('href="' . self::FORUM . "?sort=replies&amp;f{$fields['price']}_from=50\"")->assertSee('Price: from 50 €');

        // The form sends all its fields; the address keeps what they say.
        $jonas->get(self::FORUM . "?f{$fields['condition']}=&f{$fields['price']}_from=080,5&f{$fields['price']}_to=&f{$fields['ways']}=999&sort=replies")
            ->assertRedirect(self::FORUM . "?sort=replies&f{$fields['price']}_from=80.5");
        $jonas->get('/forums/' . self::GENERAL . "/old-name?f{$fields['condition']}={$used}")->assertRedirect(self::FORUM . "?f{$fields['condition']}={$used}");
        // Fields that offer no filter are none.
        $jonas->get(self::FORUM . "?f{$fields['place']}=Berlin")->assertOk()->assertDontSee('field-filter__active');

        // The filter counts and pages its own threads.
        $this->app()->container->get(Settings::class)->save([Setting::ThreadsPerPage->value => 5]);
        for ($i = 1; $i <= 6; $i++) {
            $this->offer($jonas, "Box {$i}", ["field_{$fields['condition']}" => (string) $new]);
        }
        $jonas->get(self::FORUM . "?f{$fields['condition']}={$new}")->assertSee("f{$fields['condition']}={$new}&amp;page=2")->assertDontSee('page=3');
        self::assertSame(['Box 1', 'New lamp'], $filtered("f{$fields['condition']}={$new}&page=2"));
    }

    public function testAnswersAreChangedAndReadersLearnOfIt(): void
    {
        $fields = $this->market();
        [$new, $used] = $this->optionIds($fields['condition']);
        $mira = $this->memberClient('Mira');
        $lamp = $this->offer($mira, 'A lamp', ["field_{$fields['price']}" => '30', "field_{$fields['condition']}" => (string) $new, "field_{$fields['place']}" => 'Hamburg']);
        $mira->follow($mira->get("/threads/{$lamp}"))->assertSee('/threads/' . $lamp . '/fields');
        $mira->get("/threads/{$lamp}/fields")->assertOk()->assertSee('value="30"')->assertSee('value="Hamburg"')->assertSee("value=\"{$new}\" selected");

        $form = "/threads/{$lamp}/fields";
        $say = ["field_{$fields['price']}" => '25', "field_{$fields['condition']}" => (string) $new, "field_{$fields['place']}" => 'Hamburg', 'sent' => '1'];
        $mira->get($form);
        $mira->post($form, [...$say, "field_{$fields['condition']}" => ''])->assertRedirect($form);
        $mira->get($form)->assertSee('value="25"')->assertSee("field_{$fields['condition']}-error");
        $mira->post($form, $say)->assertRedirect("/threads/{$lamp}");
        $thread = $mira->follow($mira->get("/threads/{$lamp}"))->assertSee('25 €')->assertSee('The details were saved.');
        // Nobody had answered yet, so there is nothing to tell.
        $thread->assertDontSee('changed the details');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_events'));

        $jonas = $this->memberClient('Jonas');
        $this->reply($jonas, $lamp, 'I would take it.');
        $mira->post($form, [...$say, "field_{$fields['price']}" => '20', "field_{$fields['place']}" => ''])->assertRedirect("/threads/{$lamp}");
        $jonas->follow($jonas->get("/threads/{$lamp}"))->assertSee('Mira</a> changed the details. Price: 20 € (before: 25 €) · Place: no answer (before: Hamburg)');
        // Sending the same again changes nothing.
        $mira->post($form, [...$say, "field_{$fields['price']}" => '20.00', "field_{$fields['place']}" => ' '])->assertRedirect("/threads/{$lamp}");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_events'));

        // Others may not, guests are asked to sign in, and moderators' changes go on record.
        $jonas->get($form)->assertStatus(403);
        $jonas->post($form, $say)->assertStatus(403);
        $this->newClient()->get($form)->assertRedirect('/login');
        $moderator = $this->team();
        $moderator->post($form, [...$say, "field_{$fields['condition']}" => (string) $used])->assertRedirect("/threads/{$lamp}");
        $jonas->follow($jonas->get("/threads/{$lamp}"))->assertSee('Admin</a> changed the details. Price: 25 € (before: 20 €) · Condition: Used (before: New) · Place: Hamburg');
        // Where the board does not name its moderators, authors still have a name.
        $this->app()->container->get(Settings::class)->save([Setting::ThreadEventNames->value => false]);
        $jonas->follow($jonas->get("/threads/{$lamp}"))->assertSee('A moderator changed the details. Price: 25')->assertSee('Mira</a> changed the details. Price: 20');
        $moderator->get('/mod/log')->assertSee('Changed details')->assertSee('Price, Condition, Place');

        // What the forum no longer asks is not told either.
        $moderator->post("/admin/thread-fields/{$fields['price']}/delete");
        $jonas->follow($jonas->get("/threads/{$lamp}"))->assertDontSee('25 €')->assertSee('A moderator changed the details. Condition: Used (before: New) · Place: Hamburg');

        // A forum that asks nothing has no such page.
        $elsewhere = $this->startThread($mira, 'Just talking', node: 7);
        $mira->get("/threads/{$elsewhere}/fields")->assertStatus(404);
    }

    public function testChangesPassTheSameChecksAsAnEditedPost(): void
    {
        $fields = $this->market();
        [$new] = $this->optionIds($fields['condition']);
        $this->app()->container->get(Settings::class)->save([Setting::FilteredWords->value => 'spamalot', Setting::NewMemberMaxLinks->value => 1]);
        $mira = $this->memberClient('Mira');
        $need = ["field_{$fields['condition']}" => (string) $new];

        // A new thread with a filtered word waits, one with too many addresses as well.
        $held = $this->offer($mira, 'A knight', [...$need, "field_{$fields['place']}" => 'Spamalot']);
        self::assertSame('moderated', $this->thread($held)['state']);
        $links = $this->offer($mira, 'A castle', [...$need, "field_{$fields['link']}" => 'https://example.org/castle'], 'See https://example.com/castle');
        self::assertSame('moderated', $this->thread($links)['state']);
        $this->team()->get('/mod/approvals')->assertOk()->assertSee('<dt>Place</dt><dd dir="auto">Spamalot</dd>')->assertSee('example.org/castle');

        // Neither gets in by a change.
        $open = $this->offer($mira, 'A bridge', $need, 'See https://example.com/bridge');
        self::assertSame('visible', $this->thread($open)['state']);
        $form = "/threads/{$open}/fields";
        $mira->get($form);
        $mira->post($form, [...$need, 'sent' => '1', "field_{$fields['place']}" => 'spamalot'])->assertRedirect($form);
        $mira->get($form)->assertSee('spamalot')->assertSee("field_{$fields['place']}-error");
        $mira->post($form, [...$need, 'sent' => '1', "field_{$fields['link']}" => 'https://example.org/bridge'])->assertRedirect($form);
        $mira->get($form)->assertSee("field_{$fields['link']}-error");
        self::assertSame([], $this->answersOf($open));
        // Nor by editing the text around an address already there.
        $quiet = $this->offer($mira, 'A tower', [...$need, "field_{$fields['link']}" => 'https://example.org/tower']);
        self::assertSame('visible', $this->thread($quiet)['state']);
        $mira->postJson('/posts/' . (int) $this->thread($quiet)['first_post_id'] . '/edit', ['message' => 'Now at https://example.com/tower'])->assertStatus(422);

        // Extensions see what was entered, in new threads and in changes.
        $seen = [];
        $this->listener = static function (PostSubmitting $event) use (&$seen): void {
            $seen[] = [$event->isEdit(), $event->fields];
            if (in_array('Atlantis', $event->fields, true)) {
                $event->reject('Nobody lives there.');
            }
        };
        $harbour = $this->offer($mira, 'A harbour', [...$need, "field_{$fields['place']}" => 'Kiel']);
        $form = "/threads/{$harbour}/fields";
        $mira->get($form);
        $mira->post($form, [...$need, 'sent' => '1', "field_{$fields['place']}" => 'Atlantis'])->assertRedirect($form);
        $mira->get($form)->assertSee('Nobody lives there.')->assertSee('value="Atlantis"');
        self::assertSame([[false, [$fields['place'] => 'Kiel']], [true, [$fields['place'] => 'Atlantis']]], $seen);
        self::assertSame(['Kiel'], $this->answersOf($harbour));
    }

    public function testAnswersStayWithTheThreadAndAreFound(): void
    {
        $fields = $this->market();
        [$new] = $this->optionIds($fields['condition']);
        $mira = $this->memberClient('Mira');
        $need = ["field_{$fields['condition']}" => (string) $new];
        $lamp = $this->offer($mira, 'A lamp', [...$need, "field_{$fields['place']}" => 'Quedlinburg']);
        // What the search goes through (SearchTest searches for real).
        $found = function (string $word): bool {
            $posts = static::$db->ints('SELECT content_id FROM search_index WHERE body LIKE ?', ["%{$word}%"]);
            self::assertLessThan(2, count($posts), 'Only the opening post says it.');
            return $posts !== [] && (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE first_post_id = ?', $posts) === 1;
        };
        self::assertTrue($found('Quedlinburg'));
        $mira->post("/threads/{$lamp}/fields", [...$need, 'sent' => '1', "field_{$fields['place']}" => 'Wernigerode']);
        self::assertFalse($found('Quedlinburg'));
        self::assertTrue($found('Wernigerode'));

        // In a forum that asks something else the answers are out of sight, and come back with the thread.
        $admin = $this->team();
        $admin->post("/threads/{$lamp}/moderate", ['action' => 'move', 'node_id' => '7'])->assertRedirect();
        $mira->follow($mira->get("/threads/{$lamp}"))->assertDontSee('Wernigerode');
        self::assertFalse($found('Wernigerode'));
        $admin->post("/threads/{$lamp}/moderate", ['action' => 'move', 'node_id' => (string) self::GENERAL])->assertRedirect();
        $mira->follow($mira->get("/threads/{$lamp}"))->assertSee('Wernigerode');
        self::assertTrue($found('Wernigerode'));

        // The same when the forum stops asking.
        $this->field(['title' => 'Place', 'field_type' => 'text', 'max_length' => '40', 'display_order' => '60', 'node_ids' => ['7']], $fields['place']);
        self::assertFalse($found('Wernigerode'));
        $this->field(['title' => 'Place', 'field_type' => 'text', 'max_length' => '40', 'display_order' => '60', 'node_ids' => [(string) self::GENERAL]], $fields['place']);
        self::assertTrue($found('Wernigerode'));

        // Merged threads complete each other, and what is deleted for good is gone.
        $other = $this->offer($mira, 'The same lamp', [...$need, "field_{$fields['price']}" => '12']);
        $older = $this->offer($mira, 'A lamp shop', $need);
        static::$db->execute('UPDATE posts SET created_at = created_at - 3600 WHERE thread_id = ?', [$older]);
        $merge = $admin->post('/mod/threads', ['ids' => [(string) $lamp, (string) $other], 'action' => 'merge']);
        $admin->post($merge->location(), ['target' => (string) $other])->assertRedirect("/threads/{$other}");
        self::assertSame(['12', 'Wernigerode'], $this->answersOf($other));
        self::assertTrue($found('Wernigerode'));
        $merge = $admin->post('/mod/threads', ['ids' => [(string) $older, (string) $other], 'action' => 'merge']);
        $admin->post($merge->location(), ['target' => (string) $other])->assertRedirect("/threads/{$other}");
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_field_values WHERE thread_id = ?', [$lamp]));
        self::assertTrue($found('Wernigerode'));
        $admin->post("/admin/thread-fields/{$fields['place']}/delete");
        self::assertFalse($found('Wernigerode'));
        $admin->post("/threads/{$other}/moderate", ['action' => 'delete', 'hard' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_field_values'));

        // A forum that goes takes nothing along that others ask.
        $admin->post('/admin/nodes/' . self::GENERAL . '/delete')->assertRedirect('/admin/nodes');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_field_nodes'));
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM thread_fields'));
    }

    public function testThreadsWrittenForLaterKeepTheirAnswers(): void
    {
        $fields = $this->market();
        [$new, $used] = $this->optionIds($fields['condition']);
        $this->createMember('Mira', 'Member-pass-4-x', SystemGroup::Moderator->value);
        $mira = $this->newClient();
        $mira->login('Mira', 'Member-pass-4-x')->assertRedirect('/');
        $when = LocalTime::field($this->clock->timestamp() + 86_400);
        $path = '/forums/' . self::GENERAL . '/post-thread';
        $sale = ['title' => 'A garage sale', 'message' => 'From nine.', 'publish_at' => $when, "field_{$fields['condition']}" => (string) $used, "field_{$fields['place']}" => 'Goslar'];
        $mira->post($path, $sale)->assertRedirect('/scheduled-threads');
        $id = (int) $this->scalar('SELECT id FROM scheduled_threads');
        $mira->get("/scheduled-threads/{$id}/edit")->assertOk()->assertSee('value="Goslar"')->assertSee("value=\"{$used}\" selected");
        $mira->post("/scheduled-threads/{$id}/edit", [...$sale, "field_{$fields['condition']}" => ''])->assertRedirect();
        $mira->get("/scheduled-threads/{$id}/edit")->assertSee("field_{$fields['condition']}-error");
        $mira->post("/scheduled-threads/{$id}/edit", [...$sale, "field_{$fields['price']}" => '5'])->assertRedirect('/scheduled-threads');
        $mira->post("/scheduled-threads/{$id}/publish")->assertRedirect('/threads/');
        self::assertSame(['5', 'Goslar'], $this->answersOf((int) $this->scalar('SELECT MAX(id) FROM threads')));
        $this->pass();

        // What can no longer be answered like that waits for its author.
        $mira->post($path, [...$sale, 'title' => 'Another sale'])->assertRedirect('/scheduled-threads');
        $this->field([
            'title' => 'Condition', 'field_type' => 'choice', 'is_required' => '1', 'node_ids' => [(string) self::GENERAL],
            'option_title' => [$new => 'New', $used => 'Used'], 'option_remove' => [(string) $used], 'new_options' => 'Repaired',
        ], $fields['condition']);
        $id = (int) $this->scalar('SELECT id FROM scheduled_threads');
        $mira->post("/scheduled-threads/{$id}/publish")->assertRedirect('/scheduled-threads');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM threads'));

        // The data a member takes home has them as well.
        $files = $this->exportOf($mira);
        self::assertSame(
            [['A garage sale', 'Price', '5', '€'], ['A garage sale', 'Place', 'Goslar', null]],
            array_map(fn (array $a): array => [$this->thread($a['thread_id'])['title'], $a['field'], $a['answer'], $a['unit'] ?? null], $files['thread_fields.json']),
        );
        self::assertSame(['Place' => 'Goslar'], array_filter($files['scheduled_threads.json'][0]['fields']));
    }

    public function testGuestsAnswerBeforeTheySignIn(): void
    {
        $fields = $this->market();
        [$new, $used] = $this->optionIds($fields['condition']);
        $this->createMember('Jonas', 'Member-pass-5-x');
        $guest = $this->newClient();
        $path = '/forums/' . self::GENERAL . '/post-thread';
        $guest->get($path)->assertOk()->assertSee('data-thread-fields');
        $offer = ['early' => '1', 'title' => 'A tent', 'message' => 'Dry inside.', 'next' => 'login'];
        $guest->post($path, $offer)->assertRedirect($path);
        $guest->get($path)->assertSee("field_{$fields['condition']}-error");
        $guest->post($path, [...$offer, "field_{$fields['condition']}" => (string) $new, "field_{$fields['place']}" => 'Rostock'])->assertRedirect('/login');
        $guest->get($path)->assertSee('value="Rostock"')->assertSee("value=\"{$new}\" selected");
        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/posts/');
        self::assertSame(['Rostock'], $this->answersOf((int) $this->scalar('SELECT MAX(id) FROM threads')));

        // An option that is gone by the time they sign in: back in the form, all the rest is still there.
        $this->pass();
        $guest = $this->newClient();
        $guest->post($path, [...$offer, 'title' => 'A stove', 'tags' => 'camping, heat', "field_{$fields['condition']}" => (string) $new, "field_{$fields['place']}" => 'Kappeln'])->assertRedirect('/login');
        $this->field([
            'title' => 'Condition', 'field_type' => 'choice', 'is_required' => '1', 'node_ids' => [(string) self::GENERAL],
            'option_title' => [$new => 'New', $used => 'Used'], 'option_remove' => [(string) $new], 'new_options' => 'Repaired',
        ], $fields['condition']);
        $guest->login('Jonas', 'Member-pass-5-x')->assertRedirect('/early-posts');
        $early = (int) $this->scalar('SELECT MAX(id) FROM early_posts');
        $form = $guest->follow($guest->post("/early-posts/{$early}/edit")->assertRedirect($path))->assertOk();
        $form->assertSee('value="A stove"')->assertSee('Dry inside.')->assertSee('value="camping, heat"')->assertSee('value="Kappeln"')->assertSee('>Repaired</option>')->assertDontSee('>New</option>');
    }

    public function testProgramsReadFilterAndAnswer(): void
    {
        $fields = $this->market();
        [$new, $used] = $this->optionIds($fields['condition']);
        [$pickup, $post] = $this->optionIds($fields['ways']);
        $mira = $this->createMember('Mira');
        [$key] = $this->app()->container->get(ApiKeys::class)->create('Shop', $mira->id, [ApiScope::Read, ApiScope::Write], 0, $mira->id);
        $auth = ['Authorization' => "Bearer {$key}"];
        $api = $this->newClient();

        $asked = $api->json('GET', '/api/v1/forums/' . self::GENERAL, [], $auth)->assertOk()->json()['data']['fields'];
        self::assertSame(['Price', 'Condition', 'Delivery', 'Available until', 'Link', 'Place'], array_column($asked, 'title'));
        self::assertSame(
            ['id' => $fields['condition'], 'name' => "field_{$fields['condition']}", 'title' => 'Condition', 'description' => '', 'type' => 'choice', 'unit' => '', 'decimals' => null, 'max_length' => null, 'required' => true,
                'filter' => "f{$fields['condition']}", 'options' => [['id' => $new, 'title' => 'New'], ['id' => $used, 'title' => 'Used']]],
            $asked[1],
        );

        $path = '/api/v1/forums/' . self::GENERAL . '/threads';
        $errors = $api->json('POST', $path, ['title' => 'A drill', 'message' => 'Loud.', "field_{$fields['price']}" => 'much'], $auth)->assertStatus(422)->json()['errors'];
        self::assertSame(["field_{$fields['price']}", "field_{$fields['condition']}"], array_keys($errors));
        $drill = $api->json('POST', $path, [
            'title' => 'A drill', 'message' => 'Loud.', "field_{$fields['price']}" => 19.5, "field_{$fields['condition']}" => $used, "field_{$fields['ways']}" => [$post, $pickup],
        ], $auth)->assertStatus(201)->json()['data'];
        self::assertSame([
            ['id' => $fields['price'], 'title' => 'Price', 'value' => 19.5, 'text' => '19.50 €'],
            ['id' => $fields['condition'], 'title' => 'Condition', 'value' => $used, 'text' => 'Used'],
            ['id' => $fields['ways'], 'title' => 'Delivery', 'value' => [$pickup, $post], 'text' => 'Pick-up, By post'],
        ], $drill['fields']);
        self::assertSame($drill['fields'], $api->json('GET', "/api/v1/threads/{$drill['id']}", [], $auth)->json()['data']['fields']);
        self::assertSame($drill['fields'], $api->json('GET', "{$path}?f{$fields['price']}_to=20", [], $auth)->json()['data'][0]['fields']);
        self::assertSame(0, $api->json('GET', "{$path}?f{$fields['price']}_to=19", [], $auth)->json()['meta']['total']);
    }

    /**
     * Creates or changes a field through the admin form; returns its id.
     *
     * @param array<string, mixed> $values
     */
    private function field(array $values, int $id = 0): int
    {
        $answer = $this->team()->post($id === 0 ? '/admin/thread-fields/create' : "/admin/thread-fields/{$id}/edit", $values + [
            'description' => '', 'unit' => '', 'decimals' => '0', 'max_length' => '100', 'display_order' => '10', 'node_ids' => [(string) self::GENERAL],
        ]);
        self::assertSame('/admin/thread-fields', $answer->location(), 'The field was refused.');
        return $id !== 0 ? $id : (int) $this->scalar('SELECT MAX(id) FROM thread_fields');
    }

    /**
     * A forum for offers.
     *
     * @return array{price: int, condition: int, ways: int, until: int, link: int, place: int}
     */
    private function market(): array
    {
        $listed = ['show_in_lists' => '1', 'is_filterable' => '1'];
        return [
            'price' => $this->field(['title' => 'Price', 'description' => 'What you would like to get.', 'field_type' => 'number', 'unit' => '€', 'decimals' => '2', 'display_order' => '10', ...$listed]),
            'condition' => $this->field(['title' => 'Condition', 'field_type' => 'choice', 'new_options' => "New\nUsed", 'is_required' => '1', 'display_order' => '20', ...$listed]),
            'ways' => $this->field(['title' => 'Delivery', 'field_type' => 'choices', 'new_options' => "Pick-up\nBy post", 'display_order' => '30', ...$listed]),
            'until' => $this->field(['title' => 'Available until', 'field_type' => 'date', 'display_order' => '40', ...$listed]),
            'link' => $this->field(['title' => 'Link', 'field_type' => 'url', 'display_order' => '50']),
            'place' => $this->field(['title' => 'Place', 'field_type' => 'text', 'max_length' => '40', 'display_order' => '60']),
        ];
    }

    /**
     * @param array<string, string|list<string>> $answers
     */
    private function offer(TestClient $client, string $title, array $answers, string $message = 'As described.'): int
    {
        $response = $client->post('/forums/' . self::GENERAL . '/post-thread', ['title' => $title, 'message' => $message, ...$answers])->assertRedirect('/threads/');
        $this->pass();
        return preg_match('~/threads/(\d+)~', $response->location(), $m) === 1 ? (int) $m[1] : 0;
    }

    private function team(): TestClient
    {
        return $this->team ??= $this->adminClient();
    }

    private function db(): \Inferno\Database\Connection
    {
        return static::$db;
    }

    /**
     * @return list<string>
     */
    private function options(int $field): array
    {
        return static::$db->strings('SELECT title FROM thread_field_options WHERE field_id = ? ORDER BY display_order, id', [$field]);
    }

    /**
     * @return list<int>
     */
    private function optionIds(int $field): array
    {
        return static::$db->ints('SELECT id FROM thread_field_options WHERE field_id = ? ORDER BY display_order, id', [$field]);
    }

    /**
     * What was typed for a thread, in the order of the fields.
     *
     * @return list<string>
     */
    private function answersOf(int $thread): array
    {
        return static::$db->strings("SELECT v.value FROM thread_field_values v INNER JOIN thread_fields f ON f.id = v.field_id WHERE v.thread_id = ? AND v.value <> '' ORDER BY f.display_order", [$thread]);
    }

    /**
     * The titles of a forum's list, in order.
     *
     * @return list<string>
     */
    private function titles(string $html): array
    {
        preg_match_all('~<div class="thread-row__title">.*?<a href="[^"]*/threads/[^"]*">([^<]+)<~s', $html, $m);
        return $m[1];
    }

    /**
     * @return array<string, array<array-key, mixed>>
     */
    private function exportOf(TestClient $client): array
    {
        $archive = $client->post('/account/privacy/export', ['export_password' => 'Member-pass-4-x'])->assertOk()->body();
        $path = (string) tempnam(sys_get_temp_dir(), 'export');
        file_put_contents($path, $archive);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (str_ends_with($name, '.json')) {
                $files[$name] = (array) json_decode((string) $zip->getFromIndex($i), true);
            }
        }
        $zip->close();
        unlink($path);
        return $files;
    }
}
