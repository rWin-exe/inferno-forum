<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

/**
 * Full pages that stand in for script-driven dialogs when JavaScript is
 * off: editing a post, reporting it and listing who reacted.
 */
final class NoScriptPagesTest extends ForumTestCase
{
    public function testPostsCanBeEditedWithoutJavaScript(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Plain forms', 'Original text');
        $post = (int) $this->thread($thread)['first_post_id'];

        $form = $mira->get("/posts/{$post}/edit")->assertOk();
        $form->assertSee('action="/posts/' . $post . '/edit"')->assertSee('Original text')->assertSee('name="title"');

        $mira->post("/posts/{$post}/edit", ['message' => 'Edited without scripts', 'title' => 'Plain forms'])->assertRedirect("/posts/{$post}");
        self::assertSame('Edited without scripts', $this->scalar('SELECT message FROM posts WHERE id = ?', [$post]));
    }

    public function testPostsCanBeReportedWithoutJavaScript(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'));
        $post = (int) $this->thread($thread)['first_post_id'];
        $jonas = $this->memberClient('Jonas');

        $jonas->get("/posts/{$post}/report")->assertOk()->assertSee('action="/posts/' . $post . '/report"');
        $jonas->post("/posts/{$post}/report", ['reason' => 'Spam link'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM reports'));
    }

    public function testReactionListsWorkWithoutJavaScript(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'));
        $post = (int) $this->thread($thread)['first_post_id'];
        $jonas = $this->memberClient('Jonas');
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();

        $jonas->get("/posts/{$post}/reactions")->assertOk()->assertSee('Jonas');
    }
}
