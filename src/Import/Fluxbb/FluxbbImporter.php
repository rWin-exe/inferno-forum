<?php

declare(strict_types=1);

namespace Inferno\Import\Fluxbb;

use Inferno\Forum\ThreadSort;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Import\ModerationWriter;
use Inferno\Import\SerializedArray;
use Inferno\Import\Timezones;
use Inferno\Poll\PollResults;
use Inferno\Support\Value;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports a FluxBB 1.4 or 1.5 forum, or one of PunBB 1.3 or 1.4, which
 * FluxBB came from: their tables are nearly the same. Groups, members (with
 * their passwords), categories and forums with who may read and write in
 * them, topics, posts, bans, reports and subscriptions.
 *
 * Both are lean on purpose; what else their forums have comes from
 * extensions. Read are PunBB's own (pun_pm, pun_poll, pun_attachment,
 * pun_tags) and the private messages of Visman's FluxBB.
 *
 * Texts are BBCode as members typed it. Member 1 stands for all guests.
 */
final class FluxbbImporter extends Importer
{
    private const int GUEST = 1;
    /** The group of members who have not confirmed their address yet, which no row describes. */
    private const int UNVERIFIED = 0;
    private const int ADMINISTRATORS = 1;
    /** BBCode of theirs beyond the common: a heading, and links to parts of the forum by number. */
    private const array TAGS = ['h', 'topic', 'post', 'forum', 'user'];
    private const array PAGES = ['topic' => 'viewtopic.php?id=', 'post' => 'viewtopic.php?pid=', 'forum' => 'viewforum.php?id=', 'user' => 'profile.php?id='];
    private const array SMILIES = [
        ':)' => '🙂', '=)' => '🙂', ':|' => '😐', '=|' => '😐', ':(' => '🙁', '=(' => '🙁', ':D' => '😀', '=D' => '😀', ':o' => '😮', ':O' => '😮', ';)' => '😉', ':/' => '😕',
        ':P' => '😛', ':p' => '😛', ':lol:' => '😂', ':mad:' => '😠', ':rolleyes:' => '🙄', ':cool:' => '😎',
    ];
    /** Accounts elsewhere that others can still use: column => title, address before the name. */
    private const array ACCOUNTS = [
        'facebook' => ['Facebook', 'https://www.facebook.com/'],
        'twitter' => ['X (Twitter)', 'https://x.com/'],
        'linkedin' => ['LinkedIn', 'https://www.linkedin.com/in/'],
    ];
    /** What PunBB's private messages have a state for: written, but not sent. */
    private const string DRAFT = 'draft';
    /** From this state on, a participant of the messages in Visman's FluxBB no longer has them. */
    private const int LEFT = 2;

    /** @var array<string, string> */
    private array $settings = [];
    /** PunBB, whose passwords have a salt and whose groups are numbered differently. */
    private bool $punbb = false;
    /** @var array<int, array<string, scalar|null>> */
    private array $groups = [];
    private int $guests = 0;
    /** @var array<string, ?int> lower-case names => members here */
    private array $byName = [];

    #[Override]
    public static function key(): string
    {
        return 'fluxbb';
    }

    #[Override]
    public static function title(): string
    {
        return 'FluxBB 1.4 and 1.5, PunBB 1.3 and 1.4';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return '';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['config', 'users', 'groups', 'categories', 'forums', 'forum_perms', 'topics', 'posts']);
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->source->select("SELECT conf_name, conf_value FROM {$this->table('config')}") as $row) {
            $this->settings[(string) $row['conf_name']] = (string) $row['conf_value'];
        }
        // Only PunBB manages its extensions itself.
        $this->punbb = $this->hasTable('extensions');
        $version = $this->settings['o_cur_version'] ?? '';
        if (preg_match($this->punbb ? '/^1\.[34](?:$|[.\s])/' : '/^1\.[45](?:$|[.\s])/', $version) !== 1) {
            return ["This is {$this->name()} \"{$version}\"; the importer reads FluxBB 1.4 and 1.5, and PunBB 1.3 and 1.4."];
        }
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Ignored members' => $this->ignored(...),
            'Categories and forums' => $this->forums(...),
            'Topics' => $this->topics(...),
            'Tags' => $this->tags(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Polls' => $this->polls(...),
            'Private messages' => $this->conversations(...),
            'Bans' => $this->bans(...),
            'Notes about members' => $this->notes(...),
            'Open reports' => $this->reported(...),
            'Ranks' => $this->titles(...),
            'Blocked e-mail domains' => $this->refused(...),
            'Subscriptions' => $this->watches(...),
            'Rules' => $this->rules(...),
        ];
    }

    private function name(): string
    {
        return $this->punbb ? 'PunBB' : 'FluxBB';
    }

    private function importGroups(): int
    {
        // The account that stands for guests knows their group; both let administrators choose the members'.
        $this->guests = (int) ($this->source->scalar("SELECT group_id FROM {$this->table('users')} WHERE id = ?", [self::GUEST]) ?? 0) ?: ($this->punbb ? 2 : 3);
        $members = (int) ($this->settings['o_default_user_group'] ?? 0) ?: ($this->punbb ? 3 : 4);
        $created = 0;
        $promoting = [];
        foreach ($this->source->select("SELECT * FROM {$this->quotedTable('groups')} ORDER BY g_id") as $row) {
            $id = (int) $row['g_id'];
            $this->groups[$id] = $row;
            if ((int) ($row['g_promote_next_group'] ?? 0) > 0) {
                $promoting[] = (string) $row['g_title'];
            }
            $system = match ($id) {
                self::ADMINISTRATORS => SystemGroup::Administrator,
                $this->guests => SystemGroup::Guest,
                $members => SystemGroup::Registered,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            $existed = $this->map->get('group', $id) !== null;
            $title = trim((string) $row['g_title']);
            $this->writer->group($id, $title);
            if (!$existed) {
                $created++;
                if ((int) ($row['g_moderator'] ?? 0) === 1) {
                    $this->report->note("Members of \"{$title}\" could moderate the forums they were assigned to; give the group moderation permissions in those forums here if it still should.");
                }
            }
        }
        if ($promoting !== []) {
            $this->report->note('Members left these groups for another by the number of their posts, which automatic promotions do here once you set them up: ' . implode(', ', $promoting) . '.');
        }
        $this->map->preload('group');
        return $created;
    }

    private function members(): int
    {
        $count = 0;
        foreach ($this->batches('users', 'id', max(self::GUEST, $this->map->last('user')), '1 = 1', [], 200) as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $group = $this->map->get('group', (int) $row['group_id']) ?? SystemGroup::Registered->value;
                    $password = self::password((string) $row['password'], (string) ($row['salt'] ?? ''));
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $id = $this->writer->user(
                        oldId: $oldId,
                        username: (string) $row['username'],
                        email: (string) $row['email'],
                        passwordHash: $password,
                        primaryGroupId: $group === SystemGroup::Administrator->value ? $group : SystemGroup::Registered->value,
                        groupIds: $group === SystemGroup::Guest->value ? [] : [$group],
                        createdAt: (int) $row['registered'],
                        lastActivityAt: (int) $row['last_visit'],
                        state: (int) $row['group_id'] === self::UNVERIFIED ? 'email_pending' : 'valid',
                        signature: $this->markdown((string) ($row['signature'] ?? '')),
                        website: (string) ($row['url'] ?? ''),
                        location: (string) ($row['location'] ?? ''),
                        timezone: Timezones::fromOffset((string) $row['timezone']),
                        locale: $this->locale((string) $row['language']),
                        // Visman's FluxBB alone asks whether somebody wants private messages.
                        allowConversations: (int) ($row['messages_enable'] ?? 1) === 1,
                        customTitle: (string) ($row['title'] ?? ''),
                        avatarPath: $this->avatar($oldId),
                    );
                    $this->writer->name('user', mb_strtolower((string) $row['username']), $id);
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        return $count;
    }

    /** Languages go by their name in English ("German", "German_Formal"). */
    private function locale(string $language): string
    {
        return $this->writer->locale(preg_match('/^(?:german|deutsch)/i', $language) === 1 ? 'de' : $language);
    }

    /** Avatars are files named after the member's number. */
    private function avatar(int $member): ?string
    {
        $directory = self::relative($this->settings['o_avatars_dir'] ?? '') ?? 'img/avatars';
        foreach ($this->from->path === '' ? [] : ['jpg', 'png', 'gif', 'webp'] as $extension) {
            $file = $this->from->file("{$directory}/{$member}.{$extension}");
            if ($file !== null && is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    /** A password hash the board can check, or "" when the member must choose a new one. */
    private static function password(string $hash, string $salt): string
    {
        return match (true) {
            // FluxBB's coming version, and Visman's, leave it to PHP.
            preg_match('/^\$(?:2y|argon2id?)\$/', $hash) === 1 => $hash,
            preg_match('/^[0-9a-f]{40}$/i', $hash) === 1 => $salt !== '' ? LegacyPasswords::punbb($salt, $hash) : LegacyPasswords::sha1($hash),
            // From PunBB 1.2, of members who have not signed in since.
            preg_match('/^[0-9a-f]{32}$/i', $hash) === 1 => LegacyPasswords::md5($hash),
            default => '',
        };
    }

    /** The real name, and accounts at services that are still there; those members had at others are gone with them. */
    private function ownFields(): int
    {
        $columns = array_values(array_filter(['realname', ...array_keys(self::ACCOUNTS)], fn (string $column): bool => $this->hasColumn('users', $column)));
        $fields = [];
        foreach ($columns as $number => $column) {
            $fields[] = new ImportedField(
                oldId: $number + 1,
                title: self::ACCOUNTS[$column][0] ?? 'Real name',
                type: $column === 'realname' ? 'text' : 'url',
                onlyIfUsed: true,
            );
        }
        return $this->profileFields($fields, (function () use ($columns): iterable {
            foreach ($columns === [] ? [] : $this->batches('users', 'id', self::GUEST, implode(' OR ', array_map(static fn (string $column): string => "{$column} <> ''", $columns))) as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach ($columns as $number => $column) {
                        $value = trim((string) ($row[$column] ?? ''));
                        // Of an account, members gave the whole address or just its name.
                        $address = $value !== '' && preg_match('~^(?:https?://|www\.)~i', $value) !== 1 ? array_column(self::ACCOUNTS, 1, 0)[self::ACCOUNTS[$column][0] ?? ''] ?? '' : '';
                        $batch[] = ['member' => (int) $row['id'], 'field' => $number + 1, 'value' => $address !== '' ? $address . ltrim($value, '@/') : $value];
                    }
                }
                yield $batch;
            }
        })());
    }

    /** Whom members of Visman's FluxBB wanted no messages from. */
    private function ignored(): int
    {
        return $this->ignoredMembers((function (): iterable {
            foreach ($this->hasTable('pms_new_block') ? $this->pairs('pms_new_block', 'bl_id', 'bl_user_id', 'bl_id, bl_user_id') : [] as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['bl_id'], 'ignored' => (int) $row['bl_user_id'], 'at' => 0], $rows);
            }
        })());
    }

    private function forums(): int
    {
        $this->writer->removeDefaultForums();
        $access = $this->forumAccess();
        $moderated = [];
        $created = 0;
        $this->atomically(function () use ($access, &$moderated, &$created): void {
            foreach ($this->source->select("SELECT * FROM {$this->table('categories')} ORDER BY disp_position, id") as $row) {
                $new = $this->map->get('category', (int) $row['id']) === null;
                $this->writer->node(oldId: (int) $row['id'], type: 'category', title: (string) $row['cat_name'], parentId: 0, displayOrder: (int) $row['disp_position'], mapAs: 'category');
                $created += $new ? 1 : 0;
            }
            foreach ($this->source->select("SELECT * FROM {$this->table('forums')} ORDER BY cat_id, disp_position, id") as $row) {
                $oldId = (int) $row['id'];
                if ($this->map->get('forum', $oldId) !== null) {
                    continue;
                }
                $link = trim((string) ($row['redirect_url'] ?? ''));
                $id = $this->writer->node(
                    oldId: $oldId,
                    type: $link !== '' ? 'link' : 'forum',
                    title: (string) $row['forum_name'],
                    parentId: $this->map->get('category', (int) $row['cat_id']) ?? 0,
                    displayOrder: (int) $row['disp_position'],
                    // The administrators' own HTML.
                    description: trim(preg_replace('/\s+/u', ' ', self::decode(strip_tags((string) ($row['forum_desc'] ?? '')))) ?? ''),
                    linkUrl: $link,
                    sort: match ((int) $row['sort_by']) {
                        1 => ThreadSort::Created,
                        2 => ThreadSort::Title,
                        default => ThreadSort::LastPost,
                    },
                );
                $this->writer->nodeAccess($id, $access[$oldId] ?? []);
                $created++;
                $names = array_keys(SerializedArray::flat((string) ($row['moderators'] ?? '')));
                if ($names !== []) {
                    $moderated[(string) $row['forum_name']] = array_map(strval(...), $names);
                }
            }
        });
        if ($moderated !== []) {
            $this->report->note('Moderators were not carried over: give them, or a group of theirs, moderation permissions in their forums: ' . self::forumGroups($moderated) . '.');
        }
        $this->map->preload('forum');
        return $created;
    }

    /**
     * What a group may in every forum, unless a forum says otherwise for it.
     *
     * @return array<int, array<int, ForumAccess>> forum => group here => what it may
     */
    private function forumAccess(): array
    {
        $exceptions = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('forum_perms')}") as $row) {
            $exceptions[(int) $row['forum_id']][(int) $row['group_id']] = $row;
        }
        $access = [];
        $forums = [];
        foreach ($this->source->select("SELECT id, forum_name, redirect_url FROM {$this->table('forums')} ORDER BY id") as $row) {
            $forum = (int) $row['id'];
            $forums[$forum] = ['name' => (string) $row['forum_name'], 'parent' => 0, 'threads' => trim((string) ($row['redirect_url'] ?? '')) === ''];
            foreach ($this->groups as $id => $group) {
                $here = $this->map->get('group', $id);
                if ($here === null || $id === self::ADMINISTRATORS) {
                    continue;
                }
                $own = $exceptions[$forum][$id] ?? [];
                $read = (int) ($group['g_read_board'] ?? 1) === 1 && (int) ($own['read_forum'] ?? 1) === 1;
                $access[$forum][$here] = new ForumAccess(
                    view: $read,
                    read: $read,
                    start: (int) ($own['post_topics'] ?? $group['g_post_topics'] ?? 1) === 1,
                    reply: (int) ($own['post_replies'] ?? $group['g_post_replies'] ?? 1) === 1,
                );
            }
        }
        // Everybody was in one group, and that group's rights were all they had.
        return $this->noMoreThanBefore($access, $forums, array_map(
            fn (array $row): array => [[$this->map->get('group', (int) $row['group_id']) ?? SystemGroup::Registered->value], (int) $row['members']],
            $this->source->select("SELECT group_id, COUNT(*) AS members FROM {$this->table('users')} WHERE id > ? GROUP BY group_id", [self::GUEST]),
        ));
    }

    private function topics(): int
    {
        $count = 0;
        foreach ($this->batches('topics', 'id', $this->map->last('thread'), 'moved_to IS NULL') as $rows) {
            // A topic has its author's name; who that is, its first post knows.
            $authors = array_column($this->source->select(
                "SELECT id, poster_id FROM {$this->table('posts')} WHERE id IN (?)",
                [array_map(static fn (array $row): int => (int) $row['first_post_id'], $rows)],
            ), 'poster_id', 'id');
            $count += $this->atomically(function () use ($rows, $authors): int {
                $done = 0;
                foreach ($rows as $row) {
                    $node = $this->map->get('forum', (int) $row['forum_id']);
                    if ($node === null) {
                        continue;
                    }
                    $user = $this->user((int) ($authors[(int) $row['first_post_id']] ?? 0));
                    $this->writer->thread(
                        oldId: (int) $row['id'],
                        nodeId: $node,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (string) $row['poster'],
                        title: (string) $row['subject'],
                        createdAt: (int) $row['posted'],
                        viewCount: (int) $row['num_views'],
                        sticky: (int) $row['sticky'] > 0,
                        locked: (int) $row['closed'] === 1,
                    );
                    $done++;
                }
                return $done;
            });
        }
        // Where a topic was moved from, one without posts leads to it.
        foreach ($this->source->select("SELECT id, moved_to FROM {$this->table('topics')} WHERE moved_to IS NOT NULL") as $row) {
            $target = $this->map->get('thread', (int) $row['moved_to']);
            if ($target !== null && $this->map->get('thread', (int) $row['id']) === null) {
                $this->map->set('thread', (int) $row['id'], $target);
            }
        }
        return $count;
    }

    /** Tags of PunBB's extension pun_tags. */
    private function tags(): int
    {
        if (!$this->hasTable('topic_tags') || !$this->hasTable('tags')) {
            return 0;
        }
        $names = array_column($this->source->select("SELECT id, tag FROM {$this->table('tags')}"), 'tag', 'id');
        $count = 0;
        foreach ($this->pairs('topic_tags', 'topic_id', 'tag_id', 'topic_id, tag_id') as $rows) {
            $topics = [];
            foreach ($rows as $row) {
                $topics[(int) $row['topic_id']][] = (string) ($names[(int) $row['tag_id']] ?? '');
            }
            $threads = $this->map->many('thread', array_keys($topics));
            $count += $this->atomically(function () use ($topics, $threads): int {
                $done = 0;
                foreach ($threads as $topic => $thread) {
                    $done += $this->writer->tags($thread, 0, $topics[$topic], $this->writer->now());
                }
                return $done;
            });
        }
        return $count;
    }

    /** Files of PunBB's extension pun_attachment; it shows them below their post. */
    private function attachments(): int
    {
        if (!$this->hasTable('attach_files') || (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attach_files')} WHERE post_id > 0") === 0) {
            return 0;
        }
        if ($this->from->path === '') {
            $this->report->warn("Attachments were not imported: give the old forum's directory (--path) to bring them over.");
            return 0;
        }
        $folder = trim(self::relative($this->settings['attach_basefolder'] ?? '') ?? 'extensions/pun_attachment/attachments', '/');
        $count = 0;
        foreach ($this->batches('attach_files', 'id', $this->map->last('attachment'), 'post_id > 0', [], 100) as $rows) {
            foreach ($rows as $row) {
                $path = self::relative((string) $row['file_path']);
                $id = $path === null ? null : $this->writer->attachment(
                    oldId: (int) $row['id'],
                    path: (string) $this->from->file("{$folder}/{$path}"),
                    filename: (string) $row['filename'],
                    userId: $this->user((int) $row['owner_id']),
                    key: 'import:fluxbb:' . (int) $row['post_id'],
                    createdAt: (int) $row['uploaded_at'],
                    downloads: (int) $row['download_counter'],
                );
                $count += $id !== null ? 1 : 0;
            }
        }
        return $count;
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->batches('posts', 'id', $this->map->last('post')) as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['topic_id'], $rows));
            $count += $this->atomically(function () use ($rows, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $thread = $threads[(int) $row['topic_id']] ?? null;
                    if ($thread === null) {
                        continue;
                    }
                    $user = $this->user((int) $row['poster_id']);
                    $edited = (int) ($row['edited'] ?? 0);
                    $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (string) $row['poster'],
                        createdAt: (int) $row['posted'],
                        message: $this->markdown((string) ($row['message'] ?? ''), (int) $row['hide_smilies'] !== 1),
                        attachments: $this->hasTable('attach_files') ? $this->writer->pendingAttachments("import:fluxbb:{$oldId}") : [],
                        editCount: $edited > 0 ? 1 : 0,
                        lastEditAt: $edited,
                        lastEditUserId: $edited > 0 ? $this->memberNamed((string) ($row['edited_by'] ?? '')) : 0,
                        ip: filter_var((string) ($row['poster_ip'] ?? ''), FILTER_VALIDATE_IP) !== false ? (string) $row['poster_ip'] : '',
                    );
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Polls of PunBB's extension pun_poll. */
    private function polls(): int
    {
        if (!$this->hasTable('questions') || !$this->hasTable('answers') || !$this->hasTable('voting')) {
            // A modification of FluxBB keeps each in a way of its own.
            $others = $this->hasTable('poll') && $this->hasColumn('topics', 'poll_type') ? (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('topics')} WHERE poll_type > 0") : 0;
            if ($others > 0) {
                $this->report->count("polls of FluxBB's modifications, left behind", $others);
            }
            return 0;
        }
        $count = 0;
        foreach ($this->batches('questions', 'topic_id', 0) as $rows) {
            $topics = array_map(static fn (array $row): int => (int) $row['topic_id'], $rows);
            $answers = [];
            foreach ($this->source->select("SELECT id, topic_id, answer FROM {$this->table('answers')} WHERE topic_id IN (?) ORDER BY id", [$topics]) as $row) {
                $answers[(int) $row['topic_id']][(int) $row['id']] = (string) $row['answer'];
            }
            $votes = [];
            foreach ($this->source->select("SELECT topic_id, user_id, answer_id FROM {$this->table('voting')} WHERE topic_id IN (?)", [$topics]) as $row) {
                $votes[(int) $row['topic_id']][] = $row;
            }
            $count += $this->atomically(function () use ($rows, $answers, $votes): int {
                $done = 0;
                foreach ($rows as $row) {
                    $topic = (int) $row['topic_id'];
                    $thread = $this->map->get('thread', $topic);
                    $options = $answers[$topic] ?? [];
                    if ($thread === null || $options === []) {
                        continue;
                    }
                    $places = array_flip(array_keys($options));
                    $created = (int) $row['created'];
                    $given = [];
                    foreach ($votes[$topic] ?? [] as $vote) {
                        $user = $this->user((int) $vote['user_id']);
                        if ($user > 0 && isset($places[(int) $vote['answer_id']])) {
                            $given[] = ['user' => $user, 'option' => $places[(int) $vote['answer_id']], 'at' => $created];
                        }
                    }
                    $days = (int) ($row['days_count'] ?? 0);
                    $wanted = (int) ($row['votes_count'] ?? 0);
                    $this->writer->poll(
                        threadId: $thread,
                        question: (string) $row['question'],
                        options: array_values($options),
                        votes: $given,
                        maxChoices: 1,
                        changeVote: (int) $row['revote'] === 1,
                        // It ends after some days, or with a number of votes, which it may have by now.
                        closeAt: $days > 0 ? $created + $days * 86_400 : ($wanted > 0 && count($votes[$topic] ?? []) >= $wanted ? $this->writer->now() : 0),
                        createdAt: $created,
                        results: (int) $row['read_unvote_users'] === 1 ? PollResults::Always : PollResults::AfterVote,
                    );
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    private function conversations(): int
    {
        return $this->hasTable('pun_pm_messages') ? $this->messagesOfPunbb() : ($this->hasTable('pms_new_topics') ? $this->messagesOfVisman() : 0);
    }

    /**
     * PunBB's extension pun_pm: single messages, of which none says what it
     * answers. Those between the same two members under the same subject
     * ("Re: …" aside) become one conversation.
     */
    private function messagesOfPunbb(): int
    {
        // Only ids are kept, so large forums fit in memory; each conversation is known by its first message.
        $groups = [];
        foreach ($this->batches('pun_pm_messages', 'id', 0, 'status <> ? AND receiver_id > 0', [self::DRAFT], 2000) as $rows) {
            foreach ($rows as $row) {
                [$from, $to] = [(int) $row['sender_id'], (int) $row['receiver_id']];
                if ($from !== $to) {
                    $key = min($from, $to) . ':' . max($from, $to) . ':' . substr(md5(self::subject((string) $row['subject'])), 0, 12);
                    $groups[$key] = ($groups[$key] ?? '') . pack('N', (int) $row['id']);
                }
            }
        }
        $count = 0;
        foreach (array_chunk(array_values($groups), 100) as $chunk) {
            $lists = array_map(static fn (string $packed): array => Value::ints(unpack('N*', $packed)), $chunk);
            $rows = [];
            foreach (array_chunk(array_merge(...$lists), 500) as $ids) {
                foreach ($this->source->select("SELECT * FROM {$this->table('pun_pm_messages')} WHERE id IN (?)", [$ids]) as $row) {
                    $rows[(int) $row['id']] = $row;
                }
            }
            foreach ($lists as $ids) {
                $count += $this->atomically(fn (): bool => $this->conversationOf(array_values(array_filter(array_map(static fn (int $id): ?array => $rows[$id] ?? null, $ids))))) ? 1 : 0;
            }
        }
        return $count;
    }

    /**
     * @param list<array<string, scalar|null>> $rows messages of pun_pm between two members, oldest first
     */
    private function conversationOf(array $rows): bool
    {
        $messages = [];
        $read = [];
        $kept = [];
        foreach ($rows as $row) {
            $sender = $this->user((int) $row['sender_id']);
            $receiver = $this->user((int) $row['receiver_id']);
            $messages[] = $this->message($sender, '', (int) $row['lastedited_at'], (string) ($row['body'] ?? ''));
            foreach ([[$sender, true, (int) $row['deleted_by_sender'] === 0], [$receiver, (string) $row['status'] === 'read' || (int) $row['read_at'] > 0, (int) $row['deleted_by_receiver'] === 0]] as [$member, $hasRead, $has]) {
                $read[$member] = ($read[$member] ?? true) && $hasRead;
                $kept[$member] = ($kept[$member] ?? false) || $has;
            }
        }
        unset($read[0], $kept[0]);
        if (!in_array(true, $kept, true)) {
            return false;
        }
        $title = preg_replace('/^(?:re\s*:\s*)+/i', '', trim((string) ($rows[0]['subject'] ?? ''))) ?? '';
        return $this->writer->conversation((int) $rows[0]['id'], $title, $read, $messages, array_keys(array_filter($kept, static fn (bool $has): bool => !$has))) !== null;
    }

    /** Private messages of Visman's FluxBB, which are topics of two members. */
    private function messagesOfVisman(): int
    {
        $count = 0;
        foreach ($this->batches('pms_new_topics', 'id', $this->map->last('conversation'), '1 = 1', [], 100) as $rows) {
            $posts = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('pms_new_posts')} WHERE topic_id IN (?) ORDER BY id", [array_map(static fn (array $row): int => (int) $row['id'], $rows)]) as $row) {
                $posts[(int) $row['topic_id']][] = $row;
            }
            $count += $this->atomically(function () use ($rows, $posts): int {
                $done = 0;
                foreach ($rows as $row) {
                    $members = [];
                    $left = [];
                    foreach ([['starter_id', 'topic_st'], ['to_id', 'topic_to']] as [$who, $state]) {
                        $member = $this->user((int) $row[$who]);
                        if ($member > 0) {
                            // 0: read, 1: something new; above, they deleted it or it never came to them.
                            $members[$member] = (int) $row[$state] !== 1;
                            $left = (int) $row[$state] >= self::LEFT ? [...$left, $member] : $left;
                        }
                    }
                    if ($members === [] || count($left) === count($members)) {
                        continue;
                    }
                    $messages = array_map(fn (array $post): array => $this->message(
                        $this->user((int) $post['poster_id']),
                        (string) $post['poster'],
                        (int) $post['posted'],
                        (string) ($post['message'] ?? ''),
                        (string) ($post['poster_ip'] ?? ''),
                        (int) ($post['hide_smilies'] ?? 0) !== 1,
                    ), $posts[(int) $row['id']] ?? []);
                    $done += $this->writer->conversation((int) $row['id'], (string) $row['topic'], $members, $messages, $left) !== null ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * @return array{user: int, username: string, at: int, message: string, ip: string}
     */
    private function message(int $user, string $name, int $at, string $text, string $ip = '', bool $smilies = true): array
    {
        return [
            'user' => $user,
            'username' => $user > 0 ? $this->writer->usernameOf($user) : ($name !== '' ? $name : ModerationWriter::FORMER),
            'at' => $at,
            'message' => $this->markdown($text, $smilies),
            'ip' => filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '',
        ];
    }

    /** A message's subject, without the "Re:" of answers. */
    private static function subject(string $subject): string
    {
        return mb_strtolower(trim(preg_replace('/^(?:\s*(?:re|aw)\s*:)+/i', '', $subject) ?? $subject));
    }

    private function bans(): int
    {
        if (!$this->hasTable('bans')) {
            return 0;
        }
        $rows = $this->source->select("SELECT * FROM {$this->table('bans')} ORDER BY id");
        $addresses = 0;
        $count = $this->atomically(function () use ($rows, &$addresses): int {
            $done = 0;
            foreach ($rows as $row) {
                $addresses += trim((string) ($row['ip'] ?? '')) !== '' ? 1 : 0;
                $user = $this->memberNamed((string) ($row['username'] ?? ''));
                // Neither writes down when a ban began.
                $done += $user > 0 && $this->writer->ban($user, trim((string) ($row['message'] ?? '')), $this->writer->now(), (int) ($row['expire'] ?? 0)) ? 1 : 0;
            }
            return $done;
        });
        if ($addresses > 0) {
            $this->report->note(($addresses === 1 ? '1 ban was' : "{$addresses} bans were") . ' of IP addresses, too; those were not carried over.');
        }
        return $count;
    }

    /** The one line administrators could note about a member. */
    private function notes(): int
    {
        return $this->memberNotes((function (): iterable {
            foreach ($this->batches('users', 'id', self::GUEST, "admin_note <> ''") as $rows) {
                yield array_map(fn (array $row): array => ['member' => (int) $row['id'], 'by' => 0, 'name' => $this->name(), 'body' => (string) $row['admin_note'], 'at' => 0], $rows);
            }
        })());
    }

    /** Reports nobody had marked as read ("zapped"). */
    private function reported(): int
    {
        return $this->openReports((function (): iterable {
            $posts = [];
            foreach ($this->hasTable('reports') ? $this->batches('reports', 'id', 0, 'zapped IS NULL') : [] as $rows) {
                foreach ($rows as $row) {
                    $posts[(int) $row['post_id']][] = ['by' => (int) $row['reported_by'], 'reason' => (string) ($row['message'] ?? ''), 'at' => (int) $row['created']];
                }
            }
            foreach ($posts as $post => $reports) {
                yield ['post' => $post, 'reports' => $reports];
            }
        })());
    }

    /** Titles by the number of posts; FluxBB 1.5 gave them up for groups that promote. */
    private function titles(): int
    {
        $titles = [];
        foreach ($this->hasTable('ranks') ? $this->source->select("SELECT * FROM {$this->table('ranks')} ORDER BY min_posts") : [] as $row) {
            $titles[(int) $row['min_posts']] = (string) $row['rank'];
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    /** Mail addresses and whole domains nobody could register with. */
    private function refused(): int
    {
        return $this->registrationRules([], !$this->hasTable('bans') ? [] : array_map(strval(...), $this->source->column(
            "SELECT email FROM {$this->table('bans')} WHERE email <> '' AND (expire IS NULL OR expire = 0 OR expire > ?) ORDER BY id",
            [$this->writer->now()],
        )));
    }

    /** Both tell subscribers by e-mail, and only so. */
    private function watches(): int
    {
        $count = 0;
        $topics = $this->hasTable('topic_subscriptions') ? 'topic_subscriptions' : 'subscriptions';
        foreach ([[$topics, 'topic_id', 'thread'], ['forum_subscriptions', 'forum_id', 'forum']] as [$table, $column, $kind]) {
            foreach ($this->hasTable($table) ? $this->pairs($table, 'user_id', $column, "user_id, {$column}") : [] as $rows) {
                $targets = $this->map->many($kind, array_map(static fn (array $row): int => (int) $row[$column], $rows));
                $count += $this->atomically(function () use ($rows, $column, $kind, $targets): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user((int) $row['user_id']);
                        $target = $targets[(int) $row[$column]] ?? null;
                        if ($user > 0 && $target !== null) {
                            $kind === 'thread' ? $this->writer->watchThread($user, $target, true) : $this->writer->watchNode($user, $target, true);
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        return $count;
    }

    /** The forum's rules, a page of their own in both, written as HTML. */
    private function rules(): int
    {
        $rules = trim($this->settings['o_rules_message'] ?? '');
        return $rules === '' ? 0 : $this->ownPages([[
            'id' => 1, 'slug' => 'rules', 'title' => $this->moderation->phrase('pages.imported_rules', []), 'published' => ($this->settings['o_rules'] ?? '') === '1',
            'body' => new MarkdownWriter()->write(new HtmlParser(breaks: false)->parse($rules)),
        ]]);
    }

    private function user(int $oldId): int
    {
        return $oldId > self::GUEST ? ($this->map->get('user', $oldId) ?? 0) : 0;
    }

    /** Bans and edits name a member instead of pointing to them. */
    private function memberNamed(string $name): int
    {
        $name = mb_strtolower(trim($name));
        if ($name === '') {
            return 0;
        }
        if (count($this->byName) > 10_000) {
            $this->byName = [];
        }
        $this->byName[$name] ??= $this->writer->named('user', $name);
        return $this->byName[$name] ?? 0;
    }

    private function markdown(string $text, bool $smilies = true): string
    {
        if (trim($text) === '') {
            return '';
        }
        $tree = new BbCodeParser(self::TAGS)->parse($text);
        return new MarkdownWriter(textSmilies: $smilies ? array_keys(self::SMILIES) : [], ownSmilies: self::SMILIES)->write($this->resolved($tree));
    }

    /** With links to parts of the forum as addresses of the old one, which lead on, and headings as the board knows them. */
    private function resolved(MarkupNode $node): MarkupNode
    {
        $page = self::PAGES[$node->tag ?? ''] ?? null;
        $named = $node->attribute('default') !== '';
        $number = $page === null ? '' : trim($named ? $node->attribute('default') : $node->text());
        if (ctype_digit($number)) {
            $address = rtrim($this->settings['o_base_url'] ?? '', '/') . '/' . $page . $number;
            $copy = new MarkupNode('url', ['default' => $address], $node->source);
            if (!$named) {
                $copy->append($address);
                return $copy;
            }
        } else {
            $copy = $node->tag === 'h' ? new MarkupNode('h3', [], $node->source) : new MarkupNode($node->tag, $node->attributes, $node->source);
        }
        foreach ($node->children as $child) {
            $copy->append(is_string($child) ? $child : $this->resolved($child));
        }
        return $copy;
    }
}
