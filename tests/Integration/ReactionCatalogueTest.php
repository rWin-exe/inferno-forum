<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;
use Inferno\Queue\JobRunner;

/**
 * Administrators manage the reactions: add, rename, weight, retire, offer
 * again and delete; scores follow a changed weight, and the names a board
 * starts with are shown in each member's language.
 */
final class ReactionCatalogueTest extends ForumTestCase
{
    public function testAdministratorsManageReactions(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/reactions')->assertOk()->assertSee('Like')->assertSee('Positive')->assertSee('Neutral');
        $form = ['Referer' => 'http://localhost/admin/reactions/create'];

        $admin->post('/admin/reactions/create', ['title' => 'Party', 'emoji' => 'ab', 'weight' => 'positive'], $form)->assertRedirect('/admin/reactions/create');
        $admin->get('/admin/reactions/create')->assertSee('Enter exactly one emoji.');
        $admin->post('/admin/reactions/create', ['title' => 'Party', 'emoji' => '🎉🎉', 'weight' => 'positive'], $form)->assertRedirect('/admin/reactions/create');
        // "❤" without the variation selector is the "❤️" the board already has.
        $admin->post('/admin/reactions/create', ['title' => 'Heart', 'emoji' => '❤', 'weight' => 'positive'], $form)->assertRedirect('/admin/reactions/create');
        $admin->get('/admin/reactions/create')->assertSee('The reaction “Love” already uses this emoji.');

        $admin->post('/admin/reactions/create', ['title' => 'Party', 'emoji' => '🎉', 'weight' => 'neutral', 'display_order' => '5'])->assertRedirect('/admin/reactions');
        $party = (int) $this->scalar("SELECT id FROM reactions WHERE title = 'Party'");
        $row = $this->row('SELECT emoji, score, display_order, is_active, phrase FROM reactions WHERE id = ?', [$party]) ?? [];
        self::assertSame(['🎉', 0, 5, 1, ''], [$row['emoji'], (int) $row['score'], (int) $row['display_order'], (int) $row['is_active'], $row['phrase']]);
        // Flags and keycaps are one emoji too.
        $admin->post('/admin/reactions/create', ['title' => 'Germany', 'emoji' => '🇩🇪', 'weight' => 'neutral'])->assertRedirect('/admin/reactions');

        // The picker offers the new reaction first (lowest number), with its name.
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $jonas = $this->memberClient('Jonas');
        $page = $jonas->follow($jonas->get("/posts/{$post}"));
        self::assertLessThan(strpos($page->body(), 'aria-label="Like"'), strpos($page->body(), 'aria-label="Party"'));

        // Saving a built-in reaction under its own name keeps it translated; renaming it gives the name as written.
        $like = (int) $this->scalar("SELECT id FROM reactions WHERE phrase = 'like'");
        $admin->post("/admin/reactions/{$like}/edit", ['title' => 'Like', 'emoji' => '👍', 'weight' => 'positive', 'display_order' => '10'])->assertRedirect('/admin/reactions');
        self::assertSame('like', $this->scalar('SELECT phrase FROM reactions WHERE id = ?', [$like]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'reaction_update'"));
        $admin->post("/admin/reactions/{$like}/edit", ['title' => 'Thumbs up', 'emoji' => '👍', 'weight' => 'positive', 'display_order' => '10'])->assertRedirect('/admin/reactions');
        self::assertSame('', $this->scalar('SELECT phrase FROM reactions WHERE id = ?', [$like]));

        // Given reactions can be retired but not deleted; a retired one can be taken back, not given.
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => $party])->assertOk();
        $admin->post("/admin/reactions/{$party}/delete", [], ['Referer' => 'http://localhost/admin/reactions'])->assertRedirect('/admin/reactions');
        $admin->get('/admin/reactions')->assertSee('Posts have this reaction, so it can only be retired.');
        $admin->post("/admin/reactions/{$party}/retire")->assertRedirect('/admin/reactions');
        $admin->get('/admin/reactions')->assertSee('Retired')->assertSee('Offer Party again');
        $kim = $this->memberClient('Kim');
        $kim->postJson("/posts/{$post}/react", ['reaction_id' => $party])->assertStatus(404);
        self::assertStringNotContainsString('aria-label="Party"', $kim->follow($kim->get("/posts/{$post}"))->body());
        // Jonas still sees the reaction he gave, and can take it back.
        self::assertStringContainsString('aria-label="Party"', $jonas->follow($jonas->get("/posts/{$post}"))->body());
        $result = $jonas->postJson("/posts/{$post}/react", ['reaction_id' => $party])->assertOk()->json();
        self::assertNull($result['reaction_id']);
        $admin->post("/admin/reactions/{$party}/restore")->assertRedirect('/admin/reactions');
        self::assertSame(1, (int) $this->scalar('SELECT is_active FROM reactions WHERE id = ?', [$party]));
        $admin->post("/admin/reactions/{$party}/delete")->assertRedirect('/admin/reactions');
        self::assertNull($this->scalar('SELECT id FROM reactions WHERE id = ?', [$party]));

        self::assertSame(
            ['reaction_create', 'reaction_create', 'reaction_update', 'reaction_retire', 'reaction_restore', 'reaction_delete'],
            static::$db->column("SELECT action FROM admin_log WHERE target_type = 'reaction' ORDER BY id"),
        );
        $admin->get('/admin/log')->assertSee('Added reaction')->assertSee('Effect on the reaction score: Neutral')
            ->assertSee('Changed reaction')->assertSee('Thumbs up')->assertSee('Retired reaction')->assertSee('Offered reaction again')->assertSee('Deleted reaction');

        $jonas->get('/admin/reactions')->assertStatus(403);
    }

    public function testOneReactionStaysOfferedAndTwentyAtMost(): void
    {
        $admin = $this->adminClient();
        $ids = array_map(intval(...), static::$db->column('SELECT id FROM reactions ORDER BY id'));
        foreach (array_slice($ids, 1) as $id) {
            $admin->post("/admin/reactions/{$id}/retire")->assertRedirect('/admin/reactions');
        }
        $admin->post("/admin/reactions/{$ids[0]}/retire", [], ['Referer' => 'http://localhost/admin/reactions'])->assertRedirect('/admin/reactions');
        $admin->get('/admin/reactions')->assertSee('Keep at least one reaction to offer.');
        $admin->post("/admin/reactions/{$ids[0]}/delete", [], ['Referer' => 'http://localhost/admin/reactions'])->assertRedirect('/admin/reactions');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM reactions WHERE is_active = ?', [true]));

        foreach (array_slice($ids, 1) as $id) {
            $admin->post("/admin/reactions/{$id}/restore")->assertRedirect('/admin/reactions');
        }
        $emoji = ['🍀', '🌟', '🎸', '🍕', '🚀', '🧠', '🎯', '🙌', '👀', '🤝', '💯', '🌈', '🎨', '🐢'];
        foreach ($emoji as $i => $e) {
            $admin->post('/admin/reactions/create', ['title' => "Extra {$i}", 'emoji' => $e, 'weight' => 'positive'], ['Referer' => 'http://localhost/admin/reactions/create'])->assertRedirect();
        }
        self::assertSame(20, (int) $this->scalar('SELECT COUNT(*) FROM reactions WHERE is_active = ?', [true]));
        $admin->post('/admin/reactions/create', ['title' => 'One more', 'emoji' => '🦊', 'weight' => 'positive'], ['Referer' => 'http://localhost/admin/reactions/create'])->assertRedirect('/admin/reactions/create');
        $admin->get('/admin/reactions/create')->assertSee('At most 20 reactions can be offered at once. Retire one first.');
        $admin->get('/admin/reactions')->assertDontSee('Add reaction');
    }

    public function testAChangedWeightRescoresPostsAndAuthors(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $like = (int) $this->scalar("SELECT id FROM reactions WHERE phrase = 'like'");
        $sad = (int) $this->scalar("SELECT id FROM reactions WHERE phrase = 'sad'");
        $this->memberClient('Jonas')->postJson("/posts/{$post}/react", ['reaction_id' => $like])->assertOk();
        $this->memberClient('Kim')->postJson("/posts/{$post}/react", ['reaction_id' => $sad])->assertOk();
        $this->memberClient('Lea')->postJson("/posts/{$post}/react", ['reaction_id' => $sad])->assertOk();
        self::assertSame([1, 1], $this->scores($post));

        $admin = $this->adminClient();
        $admin->post("/admin/reactions/{$sad}/edit", ['title' => 'Sad', 'emoji' => '😢', 'weight' => 'negative', 'display_order' => '60'])->assertRedirect('/admin/reactions');
        $admin->get('/admin/reactions')->assertSee('The posts with it and their authors are being rescored in the background.');
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame([-1, -1], $this->scores($post));

        $admin->post("/admin/reactions/{$like}/edit", ['title' => 'Like', 'emoji' => '👍', 'weight' => 'neutral', 'display_order' => '10'])->assertRedirect('/admin/reactions');
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame([-2, -2], $this->scores($post));
        // Rescoring agrees with the full recount.
        $this->app()->container->get(Maintenance::class)->rebuildMembers();
        self::assertSame([-2, -2], $this->scores($post));
        $this->adminClient()->get('/admin/log')->assertSee('<span class="admin-log__from">Neutral</span> <span class="admin-log__arrow"><svg class="icon icon-arrow-right"');
    }

    public function testBuiltInNamesAreShownInTheMembersLanguage(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $jonas = $this->memberClient('Jonas');
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Jonas']);
        $like = (int) $this->scalar("SELECT id FROM reactions WHERE phrase = 'like'");
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => $like])->assertOk();

        $body = $jonas->follow($jonas->get("/posts/{$post}"))->body();
        self::assertStringContainsString('aria-label="Gefällt mir"', $body);
        self::assertStringContainsString('<span data-react-title>Gefällt mir</span>', $body);
        $jonas->get("/posts/{$post}/reactions")->assertSee('title="Gefällt mir"');
        $mira->get("/posts/{$post}/reactions")->assertSee('title="Like"');

        // A name an administrator wrote is shown as written in every language.
        $this->adminClient()->post("/admin/reactions/{$like}/edit", ['title' => 'Daumen hoch', 'emoji' => '👍', 'weight' => 'positive', 'display_order' => '10'])->assertRedirect('/admin/reactions');
        $mira->get("/posts/{$post}/reactions")->assertSee('title="Daumen hoch"');
    }

    /** @return array{0: int, 1: int} the post's reaction score and its author's */
    private function scores(int $postId): array
    {
        return [
            (int) $this->scalar('SELECT reaction_score FROM posts WHERE id = ?', [$postId]),
            (int) $this->scalar('SELECT u.reaction_score FROM users u INNER JOIN posts p ON p.user_id = u.id WHERE p.id = ?', [$postId]),
        ];
    }
}
