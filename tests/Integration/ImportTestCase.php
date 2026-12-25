<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Console\Commands\ImportCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Group\RequestState;
use Inferno\Kernel\Application;
use Inferno\Kernel\Paths;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Storage\Stores;
use Inferno\Tests\Support\ImportCoverage;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Override;

/**
 * What the importer tests share: running `bin/inferno import` against a
 * fixture board, with avatars and attachments written next to the fixture
 * (never into the developer's own board), and looking up what an old id
 * became.
 */
abstract class ImportTestCase extends ForumTestCase
{
    /** The importer's name on the command line ("phpbb"). */
    abstract protected function source(): string;

    /** Where the fixture keeps its database and the old board's files. */
    abstract protected function fixtureDirectory(): string;

    /** The fixture's database file. */
    abstract protected function fixtureDatabase(): string;

    /** Puts everything the importer knows into the fixture, for the test below. */
    abstract protected function fillFixture(): void;

    /**
     * Whatever the board has a place for comes along, unless ImportCoverage
     * says why not. A gap here is a kind of content members would miss after
     * the move without anybody having told them.
     */
    public function testBringsAlongWhatTheBoardHasAPlaceFor(): void
    {
        $this->fillFixture();
        $columns = array_fill_keys(array_map(static fn (array $column): string => strtolower("{$column[0]}.{$column[1]}"), $this->databaseColumns()), true);
        $coverage = new ImportCoverage(static::$db, $this->source(), $columns);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['missing' => [], 'unexpected' => []], $coverage->problems(), 'See ' . ImportCoverage::class);
        // A thread that waits for approval, or was deleted, hides its first post; once it is back, that is, too.
        self::assertSame([], static::$db->column("SELECT t.title FROM threads t LEFT JOIN posts p ON p.id = t.first_post_id WHERE t.state <> 'visible' AND (p.id IS NULL OR p.state <> 'visible')"));
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        $app->container->instance(Stores::class, Stores::local(new Paths($this->fixtureDirectory() . '/target')));
        return $app;
    }

    /**
     * @param list<string> $options
     * @return array{int, string} exit code and what the command printed
     */
    protected function import(array $options = []): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = $this->app()->container->get(ImportCommand::class)->run(new Input([
            $this->source(), ...$this->sourceOptions(), '--path=' . $this->fixtureDirectory() . '/board', '--yes', ...$options,
        ], false), new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    /**
     * Where the old board's database is, as `bin/inferno import` is told.
     *
     * @return list<string>
     */
    protected function sourceOptions(): array
    {
        return ['--db=sqlite', '--db-path=' . $this->fixtureDatabase()];
    }

    protected function page(TestClient $client, string $uri): TestResponse
    {
        return $client->follow($client->get($uri));
    }

    protected function mapped(string $type, int $oldId): int
    {
        return (int) ($this->scalar('SELECT new_id FROM import_map WHERE source = ? AND content_type = ? AND old_id = ?', [$this->source(), $type, $oldId]) ?? 0);
    }

    /**
     * @return array<string, mixed>
     */
    protected function member(int $oldId): array
    {
        return $this->row('SELECT * FROM users WHERE id = ?', [$this->mapped('user', $oldId)]) ?? self::fail("Member {$oldId} was not imported.");
    }

    /** What a member reads in an imported forum: "" does not see it, "title" sees that it is there, "own" their own threads in it, or "all". */
    protected function reads(string $username, int $oldForum): string
    {
        $forum = $this->mapped('forum', $oldForum);
        $rights = $this->app()->container->get(PermissionService::class)
            ->load((int) $this->scalar('SELECT permission_combination_id FROM users WHERE username = ?', [$username]));
        return match (true) {
            !$rights->has(Permission::ViewNode, $forum) => '',
            !$rights->has(Permission::ViewThreads, $forum) => 'title',
            !$rights->has(Permission::ViewOthersThreads, $forum) => 'own',
            default => 'all',
        };
    }

    /**
     * What a member may write in an imported forum: "t" for threads, "r" for
     * replies, each with "?" when it waits for approval.
     */
    protected function writes(string $username, int $oldForum): string
    {
        $forum = $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', $oldForum)]) ?? self::fail("Forum {$oldForum} was not imported.");
        $rights = $this->app()->container->get(PermissionService::class)
            ->load((int) $this->scalar('SELECT permission_combination_id FROM users WHERE username = ?', [$username]));
        $waits = static fn (string $what): string => (int) $forum[$what] === 1 && !$rights->has(Permission::BypassModeration, (int) $forum['id']) ? '?' : '';
        return ($rights->has(Permission::PostThread, (int) $forum['id']) ? 't' . $waits('moderate_threads') : '')
            . ($rights->has(Permission::PostReply, (int) $forum['id']) ? 'r' . $waits('moderate_replies') : '');
    }

    /**
     * How members get into an imported group, who leads it, who asked to join
     * and who is invited: all by the ids they had in the old forum.
     *
     * @return array{string, list<int>, list<int>, list<int>}
     */
    protected function groupRoles(int $oldGroup): array
    {
        $group = $this->mapped('group', $oldGroup);
        $members = fn (string $table, string $condition = '1 = 1'): array => array_map(intval(...), static::$db->column(
            "SELECT m.old_id FROM {$table} t INNER JOIN import_map m ON m.new_id = t.user_id AND m.content_type = 'user' AND m.source = ? WHERE t.group_id = ? AND {$condition} ORDER BY m.old_id",
            [$this->source(), $group],
        ));
        return [
            (string) $this->scalar('SELECT access FROM user_groups WHERE id = ?', [$group]),
            $members('group_leaders'),
            $members('group_requests', "t.state = '" . RequestState::Requested->value . "'"),
            $members('group_requests', "t.state = '" . RequestState::Invited->value . "'"),
        ];
    }

    /**
     * The accounts at other services that members can go on signing in with: the member's old id,
     * the service, the number of the account there, since when it is connected and when it was used.
     *
     * @return list<array{int, string, string, int, int}>
     */
    protected function signInAccounts(): array
    {
        return array_map(static fn (array $row): array => [(int) $row['old_id'], (string) $row['name'], (string) $row['subject'], (int) $row['created_at'], (int) $row['last_used_at']], static::$db->select(
            "SELECT m.old_id, p.name, i.subject, i.created_at, i.last_used_at FROM user_identities i
             INNER JOIN auth_providers p ON p.id = i.provider_id
             INNER JOIN import_map m ON m.new_id = i.user_id AND m.content_type = 'user' AND m.source = ?
             ORDER BY m.old_id, p.name",
            [$this->source()],
        ));
    }

    /**
     * The providers an import added, switched off and without a client: name, kind and issuer.
     *
     * @return list<array{string, string, string}>
     */
    protected function providersToSetUp(): array
    {
        return array_map(static fn (array $row): array => [(string) $row['name'], (string) $row['kind'], (string) $row['issuer']], static::$db->select(
            "SELECT name, kind, issuer FROM auth_providers WHERE client_id = '' AND is_enabled = ? AND allow_registration = ? ORDER BY name",
            [false, false],
        ));
    }

    /**
     * The profile fields an import made, in their order: "title: type, audience" and what else is special about them.
     *
     * @return list<string>
     */
    protected function profileFields(): array
    {
        return array_map(static fn (array $field): string => $field['title'] . ': ' . $field['field_type'] . ', ' . $field['audience']
            . ((bool) $field['is_required'] ? ', required' : '') . ((bool) $field['show_in_posts'] ? ', in posts' : '')
            . ((string) $field['choices'] !== '' ? ' [' . str_replace("\n", '|', (string) $field['choices']) . ']' : ''), static::$db->select('SELECT * FROM profile_fields ORDER BY display_order, id'));
    }

    /**
     * What a member had entered in them.
     *
     * @return array<string, string> title => answer
     */
    protected function answers(int $oldId): array
    {
        return array_map(strval(...), static::$db->pairs(
            'SELECT f.title, v.value FROM user_field_values v INNER JOIN profile_fields f ON f.id = v.field_id WHERE v.user_id = ? ORDER BY f.display_order, f.id',
            [$this->mapped('user', $oldId)],
        ));
    }

    /** @return array{int, int, int} day, month and year of a member's birthday (0 for what is not known) */
    protected function birthday(int $oldId): array
    {
        $member = $this->member($oldId);
        return [(int) $member['birth_day'], (int) $member['birth_month'], (int) $member['birth_year']];
    }

    /**
     * A member's warnings, oldest first; what is empty is left out.
     *
     * @return list<array<string, string>>
     */
    protected function warningsOf(int $oldId): array
    {
        return array_map(static fn (array $row): array => array_filter([
            'reason' => (string) $row['reason'], 'by' => (string) $row['warned_by_username'], 'about' => (string) $row['content_title'],
            'message' => (string) $row['member_message'], 'note' => (string) $row['staff_note'], 'points' => (string) ((int) $row['points'] ?: ''),
            'state' => (int) $row['withdrawn_at'] > 0 ? "withdrawn by {$row['withdrawn_by_username']}" : ((bool) $row['expired'] ? 'expired' : ((int) $row['expires_at'] > 0 ? 'until ' . $row['expires_at'] : '')),
        ], static fn (string $value): bool => $value !== ''), static::$db->select('SELECT * FROM warnings WHERE user_id = ? ORDER BY created_at, id', [$this->mapped('user', $oldId)]));
    }

    /** @return array{int, string}|null until when a member's posts wait for approval (0: until somebody lifts it), and why */
    protected function holdOf(int $oldId): ?array
    {
        $hold = $this->row('SELECT expires_at, reason FROM posting_holds WHERE user_id = ?', [$this->mapped('user', $oldId)]);
        return $hold === null ? null : [(int) $hold['expires_at'], (string) $hold['reason']];
    }

    /** @return array{bool, string} whether posts in an old forum count, and how its threads are sorted */
    protected function countsAndSorts(int $oldForum): array
    {
        $node = $this->row('SELECT count_messages, default_sort FROM nodes WHERE id = ?', [$this->mapped('forum', $oldForum)]) ?? [];
        return [(bool) ($node['count_messages'] ?? false), (string) ($node['default_sort'] ?? '')];
    }

    /** @return array<string, array{string, string, bool}> address => title, text and whether the page is published */
    protected function ownPages(): array
    {
        $pages = [];
        foreach (static::$db->select('SELECT p.slug, p.is_published, t.title, t.body FROM pages p INNER JOIN page_translations t ON t.page_id = p.id ORDER BY p.id') as $row) {
            $pages[(string) $row['slug']] = [(string) $row['title'], (string) $row['body'], (bool) $row['is_published']];
        }
        return $pages;
    }

    /** @return list<string> what the team noted about a member, oldest first: "author: note" */
    protected function notesOf(int $oldId): array
    {
        return array_map(static fn (array $row): string => "{$row['author_username']}: {$row['body']}", static::$db->select(
            'SELECT author_username, body FROM member_notes WHERE user_id = ? ORDER BY created_at, id',
            [$this->mapped('user', $oldId)],
        ));
    }

    /**
     * The open reports, oldest first.
     *
     * @return array<string, list<string>> "kind author: thread" => "reporter: reason" of each who reported it
     */
    protected function openReports(): array
    {
        $reports = [];
        foreach (static::$db->select(
            "SELECT r.content_type, r.content_username, r.content_title, c.username, c.message FROM reports r INNER JOIN report_comments c ON c.report_id = r.id WHERE r.state = 'open' ORDER BY r.first_report_at, c.id",
        ) as $row) {
            $reports["{$row['content_type']} {$row['content_username']}: {$row['content_title']}"][] = trim("{$row['username']}: {$row['message']}");
        }
        return $reports;
    }

    /** @return array<int, string> messages => title */
    protected function titleLadder(): array
    {
        return array_map(strval(...), static::$db->pairs('SELECT min_messages, title FROM title_ladder ORDER BY min_messages'));
    }

    /** @return list<string> the lines of a setting that are not there by default */
    protected function addedLines(Setting $setting): array
    {
        return array_values(array_diff($this->app()->container->get(Settings::class)->lines($setting), explode("\n", (string) $setting->default())));
    }

    /**
     * The members someone ignores ("user_ignores") or follows ("member_follows"), by their old ids.
     *
     * @return list<int>
     */
    protected function others(string $table, int $oldId): array
    {
        $column = $table === 'member_follows' ? 'followed_user_id' : 'ignored_user_id';
        return array_map(intval(...), static::$db->column(
            "SELECT m.old_id FROM {$table} t INNER JOIN import_map m ON m.new_id = t.{$column} AND m.content_type = 'user' AND m.source = ? WHERE t.user_id = ? ORDER BY m.old_id",
            [$this->source(), $this->mapped('user', $oldId)],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function post(int $oldId): array
    {
        return $this->row('SELECT * FROM posts WHERE id = ?', [$this->mapped('post', $oldId)]) ?? self::fail("Post {$oldId} was not imported.");
    }

    /**
     * The one file among a conversation's messages, which its message counts and shows.
     *
     * @return array<string, scalar|null>
     */
    protected function conversationFile(int $conversationId): array
    {
        $files = static::$db->select(
            "SELECT a.*, m.attach_count, m.message_html FROM attachments a INNER JOIN conversation_messages m ON m.id = a.content_id
             WHERE a.content_type = 'conversation_message' AND m.conversation_id = ?",
            [$conversationId],
        );
        self::assertCount(1, $files);
        self::assertSame([1, ''], [(int) $files[0]['attach_count'], $files[0]['temp_key']]);
        self::assertStringContainsString('/attachments/' . $files[0]['id'], (string) $files[0]['message_html']);
        return $files[0];
    }

    /** @return array<string, scalar|null> */
    protected function threadRow(int $oldId, string $columns): array
    {
        return static::$db->first("SELECT {$columns} FROM threads WHERE id = ?", [$this->mapped('thread', $oldId)]) ?? self::fail("Thread {$oldId} was not imported.");
    }

    /** @return array<string, int> */
    protected function reactionsTo(int $oldPost): array
    {
        return array_map(intval(...), static::$db->pairs('SELECT r.emoji, COUNT(*) FROM post_reactions p INNER JOIN reactions r ON r.id = p.reaction_id WHERE p.post_id = ? GROUP BY r.emoji, r.display_order ORDER BY r.display_order', [$this->mapped('post', $oldPost)]));
    }

    /** @return list<list<int|string>> the old ids of member and thread or forum, whether by e-mail, and for forums of what */
    protected function watches(string $kind): array
    {
        return array_map(static fn (array $row): array => [(int) $row['member'], (int) $row['content'], (int) $row['notify_email'], ...($kind === 'node' ? [(string) $row['notify_on']] : [])], static::$db->select(
            "SELECT m.old_id AS member, c.old_id AS content, w.* FROM {$kind}_watches w INNER JOIN import_map m ON m.new_id = w.user_id AND m.content_type = 'user'
             INNER JOIN import_map c ON c.new_id = w.{$kind}_id AND c.content_type = ? ORDER BY m.old_id, c.old_id",
            [$kind === 'node' ? 'forum' : 'thread'],
        ));
    }

    /** @return list<string> */
    protected function formerNames(): array
    {
        return array_map(static fn (array $row): string => "{$row['old_name']} > {$row['new_name']}", static::$db->select('SELECT old_name, new_name FROM username_changes ORDER BY id'));
    }

    /** @return array<string, int> how much there is of everything */
    protected function counts(): array
    {
        $counts = [];
        foreach (['users', 'user_groups', 'user_field_values', 'username_changes', 'user_identities', 'nodes', 'permission_entries', 'thread_prefixes', 'thread_fields', 'thread_field_values', 'threads', 'posts', 'post_revisions', 'attachments', 'thread_tags',
            'thread_votes', 'post_votes', 'polls', 'poll_votes', 'post_reactions', 'conversations', 'conversation_messages', 'profile_posts', 'bans', 'thread_reply_bans', 'posting_holds', 'warnings', 'reports', 'report_comments', 'title_ladder', 'thread_watches', 'node_watches',
            'bookmarks', 'featured_threads', 'pages', 'custom_emoji', 'member_follows', 'user_ignores', 'deletion_log', 'group_leaders', 'group_requests', 'user_group_members', 'invited_members', 'thread_schedules', 'scheduled_threads', 'mod_macros', 'conversation_folders'] as $table) {
            $counts[$table] = (int) $this->scalar("SELECT COUNT(*) FROM {$table}");
        }
        return $counts;
    }
}
