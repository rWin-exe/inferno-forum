<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Http\Controller\PostController;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;

final class QuotesTest extends ForumTestCase
{
    public function testCollectedPostsAreQuotedInTheOrderAsked(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $thread = $this->startThread($mira, 'Quoting several posts', 'The first post, with **bold** text.');
        $first = (int) $this->thread($thread)['first_post_id'];
        $reply = $this->reply($jonas, $thread, "A reply.\n\n[quote=\"Mira\" post={$first}]\nThe first post\n[/quote]\n\nAnd my answer.");

        $quotes = $lena->postJson('/posts/quotes', ['quotes' => [['post' => $reply], ['post' => (string) $first]]])->assertOk()->json()['quotes'];

        self::assertSame([
            "[quote=\"Jonas\" post={$reply}]\nA reply.\n\nAnd my answer.\n[/quote]\n",
            "[quote=\"Mira\" post={$first}]\nThe first post, with **bold** text.\n[/quote]\n",
        ], $quotes);
    }

    public function testPassagesAreCreditedToTheirPostOrToThePostTheyWereQuotedFrom(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $thread = $this->startThread($mira, 'Quoting passages', 'Something worth quoting, said first.');
        $first = (int) $this->thread($thread)['first_post_id'];
        $reply = $this->reply($jonas, $thread, "[quote=\"Mira\" post={$first}]\nSomething worth quoting\n[/quote]\n\nI agree.");

        $quotes = $lena->postJson('/posts/quotes', ['quotes' => [
            ['post' => $reply, 'text' => 'I *agree*.'],
            // Selected inside Jonas's quote of Mira: the name the quote shows does not matter.
            ['post' => $reply, 'quote' => $first, 'name' => 'Somebody else', 'text' => 'Something worth quoting'],
            // A quote of a post that is gone keeps only the name it shows.
            ['post' => $reply, 'quote' => 999999, 'name' => 'An "old" [friend]', 'text' => 'Long ago'],
            ['post' => $reply, 'quote' => 0, 'name' => '', 'text' => 'Nobody in particular'],
        ]])->assertOk()->json()['quotes'];

        self::assertSame([
            "[quote=\"Jonas\" post={$reply}]\nI *agree*.\n[/quote]\n",
            "[quote=\"Mira\" post={$first}]\nSomething worth quoting\n[/quote]\n",
            "[quote=\"An old friend\"]\nLong ago\n[/quote]\n",
            "[quote]\nNobody in particular\n[/quote]\n",
        ], $quotes);
    }

    public function testWhatCannotBeQuotedComesBackEmptyInItsPlace(): void
    {
        $this->countersMayDrift = true; // deletes a post by hand
        $mira = $this->memberClient('Mira');
        $lena = $this->memberClient('Lena');
        $thread = $this->startThread($mira, 'Some gone, some here', 'Still here.');
        $first = (int) $this->thread($thread)['first_post_id'];
        $gone = $this->reply($mira, $thread, 'Deleted soon.');
        static::$db->execute("UPDATE posts SET state = 'deleted' WHERE id = ?", [$gone]);
        $staffThread = $this->startThread($this->adminClient(), 'For the team', 'Only the team reads this.', self::ANNOUNCEMENTS);
        static::$db->execute('DELETE FROM permission_entries WHERE node_id = ? AND permission = ? AND group_id = ?', [self::ANNOUNCEMENTS, 'forum.view', SystemGroup::Registered->value]);
        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Registered->value, 'node_id' => self::ANNOUNCEMENTS, 'permission' => 'forum.view', 'value' => PermissionValue::Never->value], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $hidden = (int) $this->thread($staffThread)['first_post_id'];

        $quotes = $lena->postJson('/posts/quotes', ['quotes' => [
            ['post' => $gone],
            ['post' => $hidden],
            ['post' => $hidden, 'text' => 'Only the team'],
            ['post' => 'nonsense'],
            'not an item',
            ['post' => $first, 'text' => '   '],
            ['post' => $first, 'text' => str_repeat('a', PostController::MAX_PASSAGE + 1)],
            ['post' => $first, 'text' => ['an', 'array']],
            ['post' => $first],
        ]])->assertOk()->json()['quotes'];

        self::assertSame([null, null, null, null, null, null, null, null, "[quote=\"Mira\" post={$first}]\nStill here.\n[/quote]\n"], $quotes);
    }

    public function testLongPassagesAreShortenedLikeWholePosts(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'A long passage', 'Short.');
        $first = (int) $this->thread($thread)['first_post_id'];

        $passage = "```\n" . str_repeat("line of code\n", 400) . '```';
        [$quote] = $mira->postJson('/posts/quotes', ['quotes' => [['post' => $first, 'text' => $passage]]])->assertOk()->json()['quotes'];

        self::assertLessThan(2200, mb_strlen($quote));
        self::assertStringContainsString(" …\n```\n[/quote]", $quote, 'The cut code block is closed again.');
    }

    public function testTheListMustBeAShortListOfItems(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Limits', 'Body.');
        $first = (int) $this->thread($thread)['first_post_id'];

        $mira->postJson('/posts/quotes', ['quotes' => array_fill(0, PostController::MAX_QUOTES + 1, ['post' => $first])])->assertStatus(422);
        $mira->postJson('/posts/quotes', ['quotes' => []])->assertStatus(422);
        $mira->postJson('/posts/quotes', ['quotes' => ['a' => ['post' => $first]]])->assertStatus(422);
        $mira->postJson('/posts/quotes', ['quotes' => 'all'])->assertStatus(422);
        self::assertCount(PostController::MAX_QUOTES, $mira->postJson('/posts/quotes', ['quotes' => array_fill(0, PostController::MAX_QUOTES, ['post' => $first])])->assertOk()->json()['quotes']);

        $guest = $this->newClient();
        self::assertNotSame(200, $guest->postJson('/posts/quotes', ['quotes' => [['post' => $first]]])->response->status);
    }

    public function testQuotingWithoutJavaScriptOpensThePageWithTheQuoteInTheReplyBox(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Quoting without scripts', 'Worth a quote & more.');
        $first = (int) $this->thread($thread)['first_post_id'];

        $response = $jonas->get("/posts/{$first}/quote")->assertRedirect("/threads/{$thread}/quoting-without-scripts?quote={$first}#reply");
        $jonas->follow($response)->assertSee("[quote=&quot;Mira&quot; post={$first}]\nWorth a quote &amp; more.\n[/quote]");

        // A draft stays first; the quote follows it.
        $jonas->postJson('/api/drafts', ['key' => "thread:{$thread}", 'message' => 'My draft so far.'])->assertOk();
        $jonas->get("/threads/{$thread}/quoting-without-scripts?quote={$first}")->assertSee("My draft so far.\n\n[quote=&quot;Mira&quot; post={$first}]");

        // With JavaScript the same address answers with the Markdown.
        self::assertSame("[quote=\"Mira\" post={$first}]\nWorth a quote & more.\n[/quote]\n", $jonas->get("/posts/{$first}/quote", ['Accept' => 'application/json'])->assertOk()->json()['markdown']);
    }

    public function testThePageIgnoresQuotesOfPostsElsewhereOrWhenTheMemberCannotReply(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $here = $this->startThread($mira, 'Here', 'In this thread.');
        $there = $this->startThread($mira, 'There', 'In another thread.');
        $elsewhere = (int) $this->thread($there)['first_post_id'];
        $own = (int) $this->thread($here)['first_post_id'];

        $jonas->get("/threads/{$here}/here?quote={$elsewhere}")->assertOk()->assertDontSee('In another thread.');
        static::$db->execute('UPDATE threads SET is_locked = 1 WHERE id = ?', [$here]);
        $jonas->get("/threads/{$here}/here?quote={$own}")->assertOk()->assertDontSee('[quote=');
    }

    public function testMembersWhoCanReplyGetTheCollectingControls(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Controls', 'Body.');

        $mira->get("/threads/{$thread}/controls")->assertOk()->assertSee('data-multi-quote-toggle')->assertSee('data-multi-quote ');
        $this->newClient()->get("/threads/{$thread}/controls")->assertOk()->assertDontSee('data-multi-quote');
    }
}
