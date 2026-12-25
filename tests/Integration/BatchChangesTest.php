<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Batch\BatchAction;
use Inferno\Admin\Batch\BatchJobs;
use Inferno\Admin\Batch\MemberCriteria;
use Inferno\Admin\Batch\ThreadCriteria;
use Inferno\Auth\ActingMember;
use Inferno\Privacy\AccountEraser;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Time\Duration;

/**
 * Batch changes: threads or members found by criteria, previewed, then
 * changed in the background with the starter's rights; staff accounts are
 * never among the members, and deleting for good asks for an explicit yes.
 */
final class BatchChangesTest extends ForumTestCase
{
    private const int SHOWCASE = 6;
    private const int OFF_TOPIC = 7;

    public function testThreadsAreFoundPreviewedAndMovedInTheBackground(): void
    {
        $mira = $this->memberClient('Mira');
        $first = $this->startThread($mira, 'First old thread here');
        $this->pass();
        $second = $this->startThread($mira, 'Second old thread here');
        $this->pass();
        $elsewhere = $this->startThread($mira, 'Thread in another forum', node: self::OFF_TOPIC);

        $admin = $this->adminClient();
        $admin->get('/admin/batch/threads')->assertOk()->assertSee('Batch changes to threads')->assertDontSee('threads match');
        $preview = $admin->get('/admin/batch/threads?preview=1&node_ids%5B%5D=' . self::GENERAL . '&max_replies=0')->assertOk()
            ->assertSee('2 threads match.')->assertSee('First old thread here')->assertSee('Second old thread here')->assertDontSee('Thread in another forum');
        // The form that starts it carries the criteria along.
        $preview->assertSee('name="node_ids[]" value="' . self::GENERAL . '"')->assertSee('name="max_replies" value="0"');

        $response = $admin->post('/admin/batch/threads', [
            'node_ids' => [(string) self::GENERAL], 'max_replies' => '0', 'state' => 'visible',
            'action' => 'move', 'node_id' => (string) self::SHOWCASE,
        ])->assertRedirect();
        $batch = (int) $this->scalar('SELECT MAX(id) FROM batch_jobs');
        self::assertStringEndsWith("/admin/batch/{$batch}", $response->location());

        // The first chunk ran after the response.
        self::assertSame(self::SHOWCASE, (int) $this->thread($first)['node_id']);
        self::assertSame(self::SHOWCASE, (int) $this->thread($second)['node_id']);
        self::assertSame(self::OFF_TOPIC, (int) $this->thread($elsewhere)['node_id']);
        $job = $this->row('SELECT state, total, processed, changed, skipped, username FROM batch_jobs WHERE id = ?', [$batch]) ?? [];
        self::assertSame(['done', 2, 2, 2, 0, 'Admin'], [$job['state'], (int) $job['total'], (int) $job['processed'], (int) $job['changed'], (int) $job['skipped'], $job['username']]);

        // Each thread is in the moderation log as if moved by hand; the batch itself in the admin log.
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_move' AND username = 'Admin'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'batch_threads' AND target_id = ?", [$batch]));

        $admin->get("/admin/batch/{$batch}")->assertOk()->assertSee('Move, started by Admin')->assertSee('Done')->assertSee('2 of 2 done: 2 changed, 0 left as they were.')
            ->assertDontSee('data-batch-refresh');
        $status = $admin->get("/admin/batch/{$batch}/status")->assertOk()->json();
        self::assertSame(['done', 2, 2, true], [$status['state'], $status['total'], $status['processed'], $status['finished']]);
        $admin->get('/admin/batch/threads')->assertSee('Recent batch changes')->assertSee("/admin/batch/{$batch}");

        // Running it again finds them where they are now: nothing to do.
        $admin->post('/admin/batch/threads', ['node_ids' => [(string) self::GENERAL], 'max_replies' => '0', 'action' => 'move', 'node_id' => (string) self::SHOWCASE])->assertRedirect();
        self::assertSame($batch, (int) $this->scalar('SELECT MAX(id) FROM batch_jobs'));
    }

    public function testTheOtherThreadChangesWorkAndLeaveAlonePlainThreadsTheyDoNotConcern(): void
    {
        $mira = $this->memberClient('Mira');
        $one = $this->startThread($mira, 'Thread number one');
        $this->pass();
        $two = $this->startThread($mira, 'Thread number two');
        $admin = $this->adminClient();
        $criteria = ['node_ids' => [(string) self::GENERAL]];

        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'lock'])->assertRedirect();
        self::assertSame([1, 1], [(int) $this->thread($one)['is_locked'], (int) $this->thread($two)['is_locked']]);
        $admin->post('/admin/batch/threads', [...$criteria, 'locked' => '1', 'action' => 'stick'])->assertRedirect();
        self::assertSame([1, 1], [(int) $this->thread($one)['is_sticky'], (int) $this->thread($two)['is_sticky']]);
        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'tag', 'tag' => 'Archive'])->assertRedirect();
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE t.name = 'Archive'"));

        // Unlocking only what is locked: the second time nothing is left to change.
        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'unlock'])->assertRedirect();
        self::assertSame([0, 0], [(int) $this->thread($one)['is_locked'], (int) $this->thread($two)['is_locked']]);
        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'unlock'])->assertRedirect();
        $last = $this->row('SELECT changed, skipped FROM batch_jobs ORDER BY id DESC') ?? [];
        self::assertSame([0, 2], [(int) $last['changed'], (int) $last['skipped']]);

        // Deleted threads can be found again and restored.
        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'delete', 'reason' => 'Clean-up'])->assertRedirect();
        self::assertSame(['deleted', 'deleted'], [$this->thread($one)['state'], $this->thread($two)['state']]);
        $admin->get('/admin/batch/threads?preview=1&state=deleted')->assertSee('2 threads match.');
        $admin->post('/admin/batch/threads', ['state' => 'deleted', 'action' => 'restore'])->assertRedirect();
        self::assertSame(['visible', 'visible'], [$this->thread($one)['state'], $this->thread($two)['state']]);
    }

    public function testThreadsOfAForumBecomeSuggestionsAndGetAStatus(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $threads = [];
        foreach (['Dark mode', 'Polls', 'Attachments'] as $title) {
            $threads[] = $this->startThread($mira, $title);
            $this->pass();
        }
        $admin = $this->adminClient();
        $criteria = ['node_ids' => [(string) self::GENERAL]];

        // The change says what it changes to.
        $admin->follow($admin->post('/admin/batch/threads', [...$criteria, 'action' => 'type'], ['Referer' => 'http://localhost/admin/batch/threads?preview=1&node_ids%5B%5D=' . self::GENERAL]))
            ->assertSee('<p class="field__error" id="set_type-error">');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM batch_jobs'));

        $admin->follow($admin->post('/admin/batch/threads', [...$criteria, 'action' => 'type', 'set_type' => 'suggestion'])->assertRedirect())->assertOk();
        self::assertSame([['suggestion', 'open']], array_values(array_unique(array_map(fn (int $id): array => [$this->thread($id)['thread_type'], $this->thread($id)['suggestion_status']], $threads), SORT_REGULAR)));
        $jonas->postJson("/threads/{$threads[0]}/vote", ['support' => '1'])->assertOk();
        $admin->post("/threads/{$threads[1]}/suggestion", ['status' => 'planned'])->assertRedirect();

        // Found by kind and by status, and answered without telling anybody.
        $admin->get('/admin/batch/threads?preview=1&type=suggestion&suggestion_status=open')->assertSee('2 threads match.');
        $admin->get('/admin/batch/threads?preview=1&type=question')->assertDontSee('threads match.');
        $before = (int) $this->scalar('SELECT COUNT(*) FROM alerts');
        $admin->post('/admin/batch/threads', ['type' => 'suggestion', 'suggestion_status' => 'open', 'action' => 'status', 'set_status' => 'declined'])->assertRedirect();
        self::assertSame(['declined', 'planned', 'declined'], array_map(fn (int $id): string => (string) $this->thread($id)['suggestion_status'], $threads));
        self::assertSame($before, (int) $this->scalar('SELECT COUNT(*) FROM alerts'));

        // A plain thread has no status to set.
        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'type', 'set_type' => 'discussion'])->assertRedirect();
        $admin->post('/admin/batch/threads', [...$criteria, 'action' => 'status', 'set_status' => 'done'])->assertRedirect();
        $last = $this->row('SELECT changed, skipped FROM batch_jobs ORDER BY id DESC') ?? [];
        self::assertSame([0, 3], [(int) $last['changed'], (int) $last['skipped']]);
    }

    public function testDeletingThreadsForGoodNeedsAnExplicitYesAndARecentConfirmation(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Spam thread to remove');
        $admin = $this->adminClient();
        $fields = ['node_ids' => [(string) self::GENERAL], 'action' => 'delete_hard'];

        $admin->post('/admin/batch/threads', $fields)->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM batch_jobs'));
        self::assertNotNull($this->row('SELECT id FROM threads WHERE id = ?', [$thread]));

        // After a while the password is asked again first.
        $this->clock->advance(Duration::fromSeconds(16 * 60));
        self::assertStringContainsString('/confirm', $admin->post('/admin/batch/threads', [...$fields, 'confirm' => '1'])->assertRedirect()->location());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM batch_jobs'));

        $this->confirmAgain($admin);
        $admin->post('/admin/batch/threads', [...$fields, 'confirm' => '1'])->assertRedirect();
        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$thread]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_delete_hard'"));
    }

    public function testMistakesInThePreviewAreShownNextToTheFields(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/batch/threads?preview=1&author=Nobody')->assertOk()->assertSee('There is no member of that name.')->assertDontSee('threads match');
        $admin->get('/admin/batch/members?preview=1&email_domain=not%20a%20domain')->assertOk()->assertSee('Enter a domain such as example.com.');
        $admin->post('/admin/batch/threads', ['node_ids' => [(string) self::GENERAL], 'action' => 'lock'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM batch_jobs'), 'Nothing matched, so nothing started.');
    }

    public function testMemberBatchesNeverIncludeTheTeamOrTheStarter(): void
    {
        $members = $this->app()->container->get(UserRepository::class);
        $old = $this->createMember('Oldtimer');
        $quiet = $this->createMember('Quietone');
        $this->createMember('Helper', group: SystemGroup::Moderator->value);
        static::$db->update('users', ['created_at' => $this->clock->timestamp() - 400 * 86_400], ['id' => $old->id]);
        $group = (int) static::$db->insert('user_groups', ['title' => 'Alumni', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);

        $admin = $this->adminClient();
        // Everyone without posts: Admin and Helper never show.
        $admin->get('/admin/batch/members?preview=1&max_messages=0')->assertOk()->assertSee('2 members match.')
            ->assertSee('Oldtimer')->assertSee('Quietone')->assertDontSee('>Helper<')->assertSee('Members of the team and your own account are never included.');
        $before = date('Y-m-d', $this->clock->timestamp() - 300 * 86_400);
        $admin->get('/admin/batch/members?preview=1&registered_to=' . $before)->assertSee('1 member matches.')->assertSee('Oldtimer');

        $admin->post('/admin/batch/members', ['max_messages' => '0', 'action' => 'add_group', 'group_id' => (string) $group])->assertRedirect();
        self::assertContains($group, $members->find($old->id)?->groupIds ?? []);
        self::assertContains($group, $members->find($quiet->id)?->groupIds ?? []);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM user_group_members m INNER JOIN users u ON u.id = m.user_id WHERE m.group_id = ? AND u.username = 'Oldtimer'", [$group]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_group_members m INNER JOIN users u ON u.id = m.user_id WHERE m.group_id = ? AND u.username IN ('Admin', 'Helper')", [$group]));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'member_update'"));

        $admin->post('/admin/batch/members', ['group_ids' => [(string) $group], 'action' => 'remove_group', 'group_id' => (string) $group])->assertRedirect();
        self::assertNotContains($group, $members->find($old->id)?->groupIds ?? []);

        // Neither guests nor a group of the team are handed out in a batch: those go one person at a time.
        $admin->get('/admin/batch/members?preview=1&max_messages=0')->assertSee('>Alumni<')->assertDontSee('>Moderators<')->assertDontSee('>Guests<');
        foreach ([SystemGroup::Guest, SystemGroup::Moderator, SystemGroup::Administrator] as $refused) {
            $admin->post('/admin/batch/members', ['max_messages' => '0', 'action' => 'primary_group', 'group_id' => (string) $refused->value])->assertRedirect();
        }
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM batch_jobs'), 'Only the two batches above and none of these.');
        self::assertSame(SystemGroup::Registered->value, $members->find($old->id)?->primaryGroupId);
        // A group that joins the team after the batch started is still not handed out.
        $keeper = $this->app()->container->get(ActingMember::class)->visitor(1) ?? self::fail('No visitor');
        $batch = $this->app()->container->get(BatchJobs::class)->start($keeper, BatchJobs::MEMBERS, new MemberCriteria(maxMessages: 0), new BatchAction('add_group', $group));
        static::$db->update('user_groups', ['is_staff' => true], ['id' => $group]);
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame([0, 2], [(int) $this->scalar('SELECT changed FROM batch_jobs WHERE id = ?', [$batch]), (int) $this->scalar('SELECT skipped FROM batch_jobs WHERE id = ?', [$batch])]);
    }

    public function testMembersAreBannedOrDeletedWithTheirPostsIfChosen(): void
    {
        $spammer = $this->memberClient('Spammy');
        $thread = $this->startThread($spammer, 'Buy cheap things now', 'Spam spam spam');
        $this->createMember('Lurker');
        static::$db->update('users', ['email' => 'spammy@spam.example'], ['username' => 'Spammy']);

        $admin = $this->adminClient();
        $admin->get('/admin/batch/members?preview=1&email_domain=SPAM.example')->assertSee('1 member matches.')->assertSee('Spammy');
        $admin->post('/admin/batch/members', ['email_domain' => 'spam.example', 'action' => 'ban', 'days' => '0'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM batch_jobs'), 'A ban needs days.');
        $admin->post('/admin/batch/members', ['email_domain' => 'spam.example', 'action' => 'ban', 'days' => '30', 'reason' => 'Spam wave'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT is_banned FROM users WHERE username = 'Spammy'"));
        self::assertSame(0, (int) $this->scalar("SELECT is_banned FROM users WHERE username = 'Lurker'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_ban'"));

        // Deleting accounts needs the yes; their posts go only when asked.
        $admin->post('/admin/batch/members', ['email_domain' => 'spam.example', 'action' => 'delete', 'remove_content' => '1'])->assertRedirect();
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Spammy'"));
        $admin->post('/admin/batch/members', ['email_domain' => 'spam.example', 'action' => 'delete', 'remove_content' => '1', 'confirm' => '1'])->assertRedirect();
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Spammy'"));
        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$thread]));
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Lurker'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'member_delete'"));
    }

    public function testABatchStopsWhenItsStarterNoLongerHasTheRight(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Thread to lock later');
        $keeper = $this->createMember('Keeper', group: SystemGroup::Administrator->value);
        $visitor = $this->app()->container->get(ActingMember::class)->visitor($keeper->id) ?? self::fail('No visitor');
        $batch = $this->app()->container->get(BatchJobs::class)->start($visitor, BatchJobs::THREADS, new ThreadCriteria(nodeIds: [self::GENERAL]), new BatchAction('lock'));

        // Before it ran, Keeper left the team.
        $this->app()->container->get(UserRepository::class)->setGroups($keeper->id, SystemGroup::Registered->value, []);
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        $job = $this->row('SELECT state, error, processed FROM batch_jobs WHERE id = ?', [$batch]) ?? [];
        self::assertSame(['failed', 0], [$job['state'], (int) $job['processed']]);
        self::assertSame(0, (int) $this->thread($thread)['is_locked']);

        $admin = $this->adminClient();
        $admin->get("/admin/batch/{$batch}")->assertSee('Stopped')->assertSee('Whoever started it can no longer do this, so it stopped.');
        // Any other reason to stop is told too, in the reader's language.
        static::$db->update('batch_jobs', ['error' => BatchJobs::ERROR], ['id' => $batch]);
        $admin->get("/admin/batch/{$batch}")->assertSee('Something went wrong, so it stopped here');
        // A member without the right cannot see it.
        $mira->get("/admin/batch/{$batch}")->assertStatus(403);
        $mira->get('/admin/batch/members')->assertStatus(403);
    }

    public function testLargeBatchesRunInChunks(): void
    {
        $members = [];
        for ($i = 1; $i <= BatchJobs::CHUNK + 5; $i++) {
            $members[] = $this->createMember(sprintf('Bulk%03d', $i))->id;
        }
        $keeper = $this->app()->container->get(ActingMember::class)->visitor(1) ?? self::fail('No visitor');
        $group = (int) static::$db->insert('user_groups', ['title' => 'Bulk', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $batches = $this->app()->container->get(BatchJobs::class);
        $batch = $batches->start($keeper, BatchJobs::MEMBERS, new MemberCriteria(maxMessages: 0), new BatchAction('add_group', $group));

        self::assertTrue($batches->process($batch));
        $job = $this->row('SELECT state, processed FROM batch_jobs WHERE id = ?', [$batch]) ?? [];
        self::assertSame(['running', BatchJobs::CHUNK], [$job['state'], (int) $job['processed']]);
        self::assertFalse($batches->process($batch));
        $job = $this->row('SELECT state, processed, changed FROM batch_jobs WHERE id = ?', [$batch]) ?? [];
        self::assertSame(['done', count($members), count($members)], [$job['state'], (int) $job['processed'], (int) $job['changed']]);
        self::assertFalse($batches->process($batch), 'A finished batch does nothing more.');
    }

    public function testUnconfirmedAccountsAreRemovedAfterTheDaysTheBoardGives(): void
    {
        // A fresh application each time, as each cron run is: settings are read anew.
        $erase = fn (): int => $this->app()->container->get(AccountEraser::class)->eraseUnconfirmed();
        $waiting = $this->createMember('Waiting', confirmed: false);
        $this->startThread($this->memberClient('Wrote'), 'Written before the address changed');
        $wrote = $this->app()->container->get(UserRepository::class)->findByUsername('Wrote') ?? self::fail('No member');
        $fine = $this->createMember('Fine');
        static::$db->update('users', ['state' => UserState::EmailPending->value], ['id' => $waiting->id]);
        static::$db->update('users', ['state' => UserState::EmailPending->value], ['id' => $wrote->id]);
        $this->clock->advance(Duration::fromSeconds(10 * 86_400));

        self::assertSame(0, $erase(), 'Kept while the setting is 0.');
        $this->app()->container->get(Settings::class)->save(['unconfirmed_account_days' => 14]);
        self::assertSame(0, $erase(), 'Not yet 14 days.');

        $late = $this->createMember('Late', confirmed: false);
        static::$db->update('users', ['state' => UserState::EmailPending->value], ['id' => $late->id]);
        $this->clock->advance(Duration::fromSeconds(5 * 86_400));
        self::assertSame(1, $erase());
        self::assertNull($this->row('SELECT id FROM users WHERE id = ?', [$waiting->id]));
        self::assertNotNull($this->row('SELECT id FROM users WHERE id = ?', [$wrote->id]), 'Accounts that posted stay.');
        self::assertNotNull($this->row('SELECT id FROM users WHERE id = ?', [$late->id]), 'Registered only 5 days ago.');
        self::assertNotNull($this->row('SELECT id FROM users WHERE id = ?', [$fine->id]));

        $this->adminClient()->get('/admin/settings')->assertSee('name="unconfirmed_account_days"');
    }

    public function testDeletingTheStarterKeepsTheirBatchesWithoutThem(): void
    {
        $keeper = $this->createMember('Keeper', group: SystemGroup::Administrator->value);
        $visitor = $this->app()->container->get(ActingMember::class)->visitor($keeper->id, '203.0.113.9') ?? self::fail('No visitor');
        $batch = $this->app()->container->get(BatchJobs::class)->start($visitor, BatchJobs::MEMBERS, new MemberCriteria(maxMessages: 0), new BatchAction('ban', days: 3));
        $this->app()->container->get(UserRepository::class)->setGroups($keeper->id, SystemGroup::Registered->value, []);
        $this->app()->container->get(AccountEraser::class)->erase($this->user($keeper->id));

        $job = $this->row('SELECT user_id, username, ip FROM batch_jobs WHERE id = ?', [$batch]) ?? [];
        self::assertSame([0, ''], [(int) $job['user_id'], $job['ip']]);
        self::assertNotSame('Keeper', $job['username']);
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame('failed', $this->scalar('SELECT state FROM batch_jobs WHERE id = ?', [$batch]));
    }
}
