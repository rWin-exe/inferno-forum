<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;

/**
 * Runs with committed data: InnoDB (MySQL/MariaDB) applies FULLTEXT index
 * changes at commit time, exactly as in production.
 */
final class SearchTest extends ForumTestCase
{
    protected static bool $transactional = false;

    public function testSearchUsesTheNativeFullTextIndex(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Partial application', 'The new placeholder syntax is wonderful');
        $this->reply($mira, $thread, 'Pipelines compose nicely with it');
        $this->reply($mira, $thread, 'Unrelated chatter about gardening');

        $this->newClient()->get('/search?q=placeholder')->assertOk()->assertSee('1 result')->assertSee('<mark>placeholder</mark>');
        $this->newClient()->get('/search?q=pipelines+compose')->assertOk()->assertSee('1 result');
        $this->newClient()->get('/search?q=partial')->assertOk()->assertSee('<mark>Partial</mark>');
        $this->newClient()->get('/search?q=garden')->assertOk()->assertSee('1 result'); // prefix matching
        $this->newClient()->get('/search?q=wonderful+-placeholder')->assertOk()->assertSee('No matches found'); // exclusion
        $this->newClient()->get('/search?q=%22nonexistent+phrase%22')->assertOk()->assertSee('No matches found');
        $this->newClient()->get('/search?q=' . rawurlencode('") OR 1=1 -- \' * +AGAINST(')) ->assertOk();

        // Content in forums the visitor cannot read is not searchable for them.
        static::$db->insert('permission_entries', ['group_id' => 1, 'node_id' => self::GENERAL, 'permission' => 'forum.view_threads', 'value' => 3], idColumn: null);
        $this->app()->container->get(\Inferno\Permission\PermissionService::class)->rebuildAll();
        $this->newClient()->get('/search?q=placeholder')->assertOk()->assertSee('No matches found');
    }

    public function testSearchingTitlesOnly(): void
    {
        // (Searched as a member: an earlier test in this class, which keeps its data, hides the forum from guests.)
        $member = $this->memberClient('Tabea');
        $named = $this->startThread($member, 'Sourdough starters', 'Flour and water, nothing else');
        $other = $this->startThread($member, 'Bread for beginners', 'You need no sourdough for this one');
        $this->reply($member, $named, 'My sourdough is three years old');

        $member->get('/search?q=sourdough')->assertOk()->assertSee('3 results');
        $member->get('/search?q=sourdough&type=threads')->assertOk()->assertSee('2 results');
        $member->get('/search?q=sourdough&type=titles')->assertOk()->assertSee('1 result')
            ->assertSee('<mark>Sourdough</mark> starters')->assertDontSee('Bread for beginners')
            ->assertSee('<option value="titles" selected>Titles only</option>');
        $member->get('/search?q=sourd&type=titles')->assertOk()->assertSee('1 result');
        $member->get('/search?q=sourdough+flour&type=titles')->assertOk()->assertSee('No matches found');
        $member->get('/search?q=sourdough+-starters&type=titles')->assertOk()->assertSee('No matches found');
        $member->get('/search?q=%22for+beginners%22&type=titles')->assertOk()->assertSee('1 result');
        $member->get('/search?q=%22starters+sourdough%22&type=titles')->assertOk()->assertSee('No matches found');

        // A renamed thread is found by its new name.
        $this->adminClient()->post("/threads/{$other}/moderate", ['action' => 'rename', 'title' => 'Sourdough for beginners', 'prefix_id' => '0'])->assertRedirect();
        $member->get('/search?q=sourdough&type=titles')->assertOk()->assertSee('2 results');
    }

    public function testQuotesAreNotMatchesAndSnippetsKeepSpoilersHidden(): void
    {
        $anna = $this->memberClient('Annika');
        $mira = $this->memberClient('Miriam');
        $thread = $this->startThread($anna, 'Kitchen gear', 'Brass kettles whistle loudly');
        $first = (int) $this->thread($thread)['first_post_id'];
        $this->reply($mira, $thread, "[quote=Annika post={$first}]\nBrass kettles whistle loudly\n[/quote]\nI agree completely\n\n[spoiler=Plot]\nthe zeppelin arrives\n[/spoiler]");

        // (Searched as a member: an earlier test in this class, which keeps its data, hides the forum from guests.)
        // The quoting reply does not match the quoted words a second time.
        $mira->get('/search?q=kettles')->assertOk()->assertSee('1 result');
        // Spoilers can be found, but the snippet shows the post's own words, not the spoiler.
        $page = $mira->get('/search?q=zeppelin')->assertOk()->assertSee('1 result');
        preg_match('~<p class="result__snippet" dir="auto">(.*?)</p>~s', $page->body(), $snippet);
        self::assertSame('I agree completely', trim($snippet[1] ?? ''));

        // Rebuilding the index keeps both rules.
        $this->app()->container->get(Maintenance::class)->rebuildSearch();
        $mira->get('/search?q=kettles')->assertOk()->assertSee('1 result');
        $mira->get('/search?q=zeppelin')->assertOk()->assertSee('1 result')->assertDontSee('<mark>zeppelin</mark>');
    }

    public function testWhatAThreadSaysToTheFieldsOfItsForumIsFound(): void
    {
        $place = static::$db->insert('thread_fields', ['title' => 'Place', 'field_type' => 'text', 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('thread_field_nodes', ['field_id' => $place, 'node_id' => self::GENERAL], idColumn: null);
        $ines = $this->memberClient('Ines');
        $ines->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Spinning wheel', 'message' => 'Hardly used', "field_{$place}" => 'Quedlinburg'])->assertRedirect('/threads/');
        $ines->get('/search?q=quedlinburg')->assertOk()->assertSee('1 result')->assertSee('Spinning wheel');
        $this->app()->container->get(Maintenance::class)->rebuildSearch();
        $ines->get('/search?q=quedlinburg')->assertOk()->assertSee('1 result');
    }

    public function testRebuildingTheIndexKeepsItUpToDate(): void
    {
        $lena = $this->memberClient('Lena');
        $thread = $this->startThread($lena, 'Preserves', 'Marmalade recipes from my grandmother');
        static::$db->execute('DELETE FROM search_index');
        $lena->get('/search?q=marmalade')->assertOk()->assertSee('No matches found');

        self::assertGreaterThanOrEqual(1, $this->app()->container->get(Maintenance::class)->rebuildSearch());
        $lena->get('/search?q=marmalade')->assertOk()->assertSee('1 result');
        $lena->get('/search?q=preserves')->assertOk()->assertSee('<mark>Preserves</mark>');

        // New and edited posts are indexed as before.
        $reply = $this->reply($lena, $thread, 'Quince jelly works too');
        $lena->get('/search?q=quince')->assertOk()->assertSee('1 result');
        $lena->post("/posts/{$reply}/edit", ['message' => 'Rhubarb jam works too'])->assertRedirect();
        $lena->get('/search?q=quince')->assertOk()->assertSee('No matches found');
        $lena->get('/search?q=rhubarb')->assertOk()->assertSee('1 result');
    }

    public function testSearchingOneThread(): void
    {
        $mira = $this->memberClient('Teodora');
        $first = $this->startThread($mira, 'Tea from the hills', 'Oolong grows on misty slopes');
        $this->reply($mira, $first, 'Oolong is half oxidised');
        $other = $this->startThread($mira, 'Kitchen notes', 'Oolong in a stew, surprisingly');

        $mira->get('/search?q=oolong')->assertOk()->assertSee('3 results');
        $page = $mira->get("/search?q=oolong&thread={$first}")->assertOk()->assertSee('2 results');
        $page->assertSee('name="thread" value="' . $first . '"');
        $chip = substr($page->body(), (int) strpos($page->body(), 'data-search-thread'), 600);
        self::assertStringContainsString('Tea from the hills', $chip);
        self::assertStringNotContainsString('Kitchen notes', $page->body());
        // The filter combines with the others.
        $mira->get("/search?q=oolong&thread={$first}&type=threads")->assertOk()->assertSee('1 result');
        $mira->get("/search?q=oolong&thread={$other}")->assertOk()->assertSee('1 result');

        // A thread the visitor may not read is ignored rather than named.
        $hidden = $this->startThread($mira, 'Secret plans', 'Oolong for the party', 3);
        $permissions = $this->app()->container->get(\Inferno\Permission\PermissionService::class);
        $permissions->saveEntries(2, 3, ['forum.view_threads' => \Inferno\Permission\PermissionValue::Never]);
        try {
            $page = $mira->get("/search?q=oolong&thread={$hidden}")->assertOk()->assertSee('3 results');
            $page->assertDontSee('Secret plans');
            $page->assertDontSee('data-search-thread');
        } finally {
            // This class keeps its data between tests.
            $permissions->saveEntries(2, 3, []);
        }
    }
}
