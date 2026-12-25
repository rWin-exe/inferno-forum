<?php

declare(strict_types=1);

namespace Inferno\Import\Flarum;

use DateTimeImmutable;
use DateTimeZone;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Import\Markup\S9eXmlParser;
use Inferno\Poll\PollResults;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports a Flarum 1 or 2 forum: groups, members (with their passwords,
 * avatars and fof/user-bio's bios), primary tags as forums and the other
 * tags as the board's tags, discussions and their comments, who may see
 * them, files of fof/upload, likes and fof/reactions, polls of fof/polls,
 * best answers of fof/best-answer, private discussions of fof/byobu and
 * Flarum 2's direct messages as conversations, suspensions, and followed
 * discussions and tags.
 *
 * Flarum lets a group see a discussion only when it may see every tag the
 * discussion has. A discussion whose other tags let fewer groups see it
 * than its primary tag's forum (a restricted secondary tag) goes into a
 * forum of its own below that one, open to exactly those groups, so the
 * import never shows it to more people than Flarum did.
 */
final class FlarumImporter extends Importer
{
    private const int ADMIN = 1;
    private const int GUEST = 2;
    private const int MEMBER = 3;
    private const int MODERATOR = 4;
    /** The name shown for what members wrote whose accounts are gone (Flarum keeps no name). */
    private const string FORMER_MEMBER = 'Former member';
    /** Flarum suspends "indefinitely" until 2038; a suspension that long is a ban without end here. */
    private const int INDEFINITELY = 2_145_916_800;

    /** @var array<string, string> */
    private array $settings = [];
    /** @var array<int, array{name: string, slug: string, description: string, parent: int, primary: bool, restricted: bool, position: int, qna: bool, sort: ThreadSort}> */
    private array $tags = [];
    /** @var array<string, array<int, true>> permission => the Flarum groups that hold it */
    private array $grants = [];
    /** @var array<int, list<int>> the board's group => the Flarum groups whose permissions its members have */
    private array $viewerGroups = [];
    /** @var array<string, int> the forum of each combination of tags met so far */
    private array $forums = [];
    private ?FlarumMarkup $markup = null;
    private ?bool $uploadsTable = null;
    /** @var array<int, list<int>> the members of groups (Flarum's ids) */
    private array $groupMembers = [];
    private bool $filesWithoutPath = false;

    #[Override]
    public static function key(): string
    {
        return 'flarum';
    }

    #[Override]
    public static function title(): string
    {
        return 'Flarum 1 and 2';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return '';
    }

    /** Without a prefix, which is Flarum's default, one of them is "groups". */
    #[Override]
    protected function table(string $name): string
    {
        return $this->quotedTable($name);
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['settings', 'users', 'groups', 'group_user', 'group_permission', 'discussions', 'posts']);
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->source->select("SELECT * FROM {$this->table('settings')}") as $row) {
            $this->settings[(string) $row['key']] = self::text($row['value'] ?? '');
        }
        $version = $this->settings['version'] ?? '';
        if (preg_match('/^[12]\./', $version) !== 1) {
            return ["This is Flarum \"{$version}\"; the importer reads Flarum 1 and 2 (update a beta version to 1.0 first)."];
        }
        $this->loadTags();
        foreach ($this->source->select("SELECT group_id, permission FROM {$this->table('group_permission')}") as $row) {
            // Flarum 1.0 renamed "viewDiscussions" to "viewForum", also for single tags; both are read.
            $permission = preg_replace('/(^|\.)viewDiscussions$/', '$1viewForum', (string) $row['permission']) ?? '';
            $this->grants[$permission][(int) $row['group_id']] = true;
        }
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->groups(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Ignored members' => $this->ignored(...),
            'Sign-in accounts' => $this->accounts(...),
            'Forums' => $this->forums(...),
            'Threads' => $this->threads(...),
            'Posts' => $this->posts(...),
            'Best answers' => $this->answers(...),
            'Polls' => $this->polls(...),
            'Likes and reactions' => $this->reactions(...),
            'Conversations' => $this->conversations(...),
            'Suspensions' => $this->suspensions(...),
            'Warnings and notes' => $this->warningsAndNotes(...),
            'Open flags' => $this->reported(...),
            'Followed discussions and tags' => $this->follows(...),
            'Hidden tags' => $this->hiddenTags(...),
            'Pages' => $this->pages(...),
        ];
    }

    private function loadTags(): void
    {
        if (!$this->hasTable('tags') || !$this->hasTable('discussion_tag')) {
            return;
        }
        $primaryColumn = $this->hasColumn('tags', 'is_primary');
        foreach ($this->source->select("SELECT * FROM {$this->table('tags')} ORDER BY id") as $row) {
            $this->tags[(int) $row['id']] = [
                'name' => trim((string) $row['name']),
                'slug' => (string) $row['slug'],
                'description' => trim((string) ($row['description'] ?? '')),
                'parent' => (int) ($row['parent_id'] ?? 0),
                // Flarum 2 marks primary tags; Flarum 1 knew them by their place in the order.
                'primary' => $primaryColumn ? (bool) $row['is_primary'] : $row['position'] !== null,
                'restricted' => (bool) $row['is_restricted'],
                'position' => (int) ($row['position'] ?? 0),
                // fof/best-answer: discussions with this tag are questions.
                'qna' => (bool) ($row['is_qna'] ?? false),
                'sort' => match ((string) ($row['default_sort'] ?? '')) {
                    'newest' => ThreadSort::Created,
                    'top' => ThreadSort::Replies,
                    default => ThreadSort::LastPost,
                },
            ];
        }
    }

    private function groups(): int
    {
        $created = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('groups')} ORDER BY id") as $row) {
            $id = (int) $row['id'];
            $system = match ($id) {
                self::ADMIN => SystemGroup::Administrator,
                self::GUEST => SystemGroup::Guest,
                self::MEMBER => SystemGroup::Registered,
                self::MODERATOR => SystemGroup::Moderator,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
            } elseif ($this->map->get('group', $id) === null) {
                $title = trim((string) $row['name_plural']);
                $hidden = in_array($row['is_hidden'] ?? 0, [1, '1', true, 't'], true);
                $this->writer->group($id, $title, access: $hidden ? GroupAccess::Private : GroupAccess::Internal);
                $created++;
                if ($hidden) {
                    $this->report->note("\"{$title}\" was a hidden group in Flarum; here only its members and administrators see it.");
                }
            }
        }
        $this->map->preload('group');
        return $created;
    }

    /** The profile fields of the extension "Masquerade" (fof/masquerade). */
    private function ownFields(): int
    {
        if ($this->missingTables(['fof_masquerade_fields', 'fof_masquerade_answers']) !== []) {
            return 0;
        }
        [$yes, $no] = $this->writer->yesAndNo();
        $fields = [];
        $boxes = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('fof_masquerade_fields')} WHERE deleted_at IS NULL ORDER BY sort, id") as $row) {
            $id = (int) $row['id'];
            $rules = self::text($row['validation'] ?? '');
            // "required,in:red,green,blue"
            $choices = preg_match('/(?:^|,)in:([^|]+)/', $rules, $m) === 1 ? explode(',', $m[1]) : [];
            $type = self::text($row['type'] ?? '');
            $boxes[$id] = $type === 'boolean';
            $fields[] = new ImportedField(
                oldId: $id,
                title: self::text($row['name']),
                type: match (true) {
                    $type === 'boolean', $choices !== [] => 'choice',
                    $type === 'url' => 'url',
                    default => 'text',
                },
                description: self::text($row['description'] ?? ''),
                choices: $type === 'boolean' ? [$yes, $no] : $choices,
                isRequired: (bool) $row['required'],
                audience: (bool) ($row['is_restricted'] ?? false) ? 'staff' : 'everyone',
                showInPosts: (bool) ($row['on_bio'] ?? false),
            );
        }
        return $this->profileFields($fields, (function () use ($boxes, $yes, $no): iterable {
            foreach ($this->batches('fof_masquerade_answers', 'id', 0) as $rows) {
                yield array_map(static function (array $row) use ($boxes, $yes, $no): array {
                    $value = self::text($row['content'] ?? '');
                    $field = (int) $row['field_id'];
                    if ($boxes[$field] ?? false) {
                        $value = in_array(strtolower($value), ['1', 'true', 'yes'], true) ? $yes : $no;
                    }
                    return ['member' => (int) $row['user_id'], 'field' => $field, 'value' => $value];
                }, $rows);
            }
        })());
    }

    /** Members ignored with the extension "Ignore users" (fof/ignore-users). */
    private function ignored(): int
    {
        if (!$this->hasTable('ignored_user')) {
            return 0;
        }
        return $this->ignoredMembers((function (): iterable {
            foreach ($this->pairs('ignored_user', 'user_id', 'ignored_user_id', 'user_id, ignored_user_id, ignored_at') as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['user_id'], 'ignored' => (int) $row['ignored_user_id'], 'at' => self::time($row['ignored_at'])], $rows);
            }
        })());
    }

    private function members(): int
    {
        $count = 0;
        $nicknames = 0;
        $avatarsWithoutPath = false;
        foreach ($this->batches('users', 'id', $this->map->last('user'), '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $groups = [];
            foreach ($this->source->select("SELECT user_id, group_id FROM {$this->table('group_user')} WHERE user_id IN (?)", [$ids]) as $row) {
                $groups[(int) $row['user_id']][] = (int) $row['group_id'];
            }
            $count += $this->atomically(function () use ($rows, $groups, &$nicknames, &$avatarsWithoutPath): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $mapped = array_values(array_unique(array_filter(array_map(
                        fn (int $group): ?int => $this->map->get('group', $group),
                        $groups[$oldId] ?? [],
                    ))));
                    $primary = match (true) {
                        in_array(SystemGroup::Administrator->value, $mapped, true) => SystemGroup::Administrator->value,
                        in_array(SystemGroup::Moderator->value, $mapped, true) => SystemGroup::Moderator->value,
                        default => SystemGroup::Registered->value,
                    };
                    $password = self::password((string) $row['password']);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $username = (string) $row['username'];
                    $nickname = trim((string) ($row['nickname'] ?? ''));
                    $nicknames += $nickname !== '' && $nickname !== $username ? 1 : 0;
                    $preferences = self::json($row['preferences'] ?? null);
                    $avatar = trim(self::text($row['avatar_url'] ?? ''));
                    $avatarsWithoutPath = $avatarsWithoutPath || ($avatar !== '' && !str_contains($avatar, '//') && $this->from->path === '');
                    $id = $this->writer->user(
                        oldId: $oldId,
                        username: $username,
                        email: (string) $row['email'],
                        passwordHash: $password,
                        primaryGroupId: $primary,
                        groupIds: array_values(array_diff($mapped, [SystemGroup::Guest->value])),
                        createdAt: self::time($row['joined_at']),
                        lastActivityAt: self::time($row['last_seen_at']),
                        state: (bool) $row['is_email_confirmed'] ? 'valid' : 'email_pending',
                        locale: $this->writer->locale(is_string($preferences['locale'] ?? null) ? $preferences['locale'] : ''),
                        showOnline: (bool) ($preferences['discloseOnline'] ?? true),
                        // fof/byobu: members who block private discussions.
                        allowConversations: !(bool) ($row['blocks_byobu_pd'] ?? false),
                        avatarPath: $this->avatar($avatar),
                        about: $this->bio($row['bio'] ?? null),
                        // fof/signature
                        signature: $this->markup()->write($this->markup()->parse(self::text($row['signature'] ?? null))),
                    );
                    // Flarum's profile address: /u/<username>.
                    $this->writer->name('user', mb_strtolower($username), $id);
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        if ($nicknames > 0) {
            $this->report->note("{$nicknames} members had a display name (nickname) in Flarum; here they go by their username.");
        }
        if ($avatarsWithoutPath) {
            $this->report->warn("Avatars were not imported: give Flarum's directory (--path) to bring them over.");
        }
        return $count;
    }

    /** Accounts at GitHub, Discord, Google … that members signed in with (fof/oauth and Flarum's own extensions). */
    private function accounts(): int
    {
        if (!$this->hasTable('login_providers')) {
            return 0;
        }
        return $this->signInAccounts((function (): iterable {
            foreach ($this->batches('login_providers', 'id', 0) as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'service' => self::text($row['provider']), 'subject' => self::text($row['identifier']),
                    'at' => self::time($row['created_at'] ?? null), 'used' => self::time($row['last_login_at'] ?? null),
                ], $rows);
            }
        })());
    }

    /** An uploaded avatar (Flarum keeps them in public/assets/avatars); none for one on another site. */
    private function avatar(string $file): ?string
    {
        $relative = $file !== '' && !str_contains($file, '//') && $this->from->path !== '' ? self::relative($file) : null;
        if ($relative === null) {
            return null;
        }
        foreach (['public/assets/avatars/', 'assets/avatars/'] as $directory) {
            $path = (string) $this->from->file($directory . $relative);
            if (is_file($path)) {
                return $path;
            }
        }
        $this->report->count('avatar files missing');
        return null;
    }

    /**
     * Pages of fof/pages. One that is hidden, or only for some groups, is
     * not published here; the administrators decide about it.
     */
    private function pages(): int
    {
        if (!$this->hasTable('pages') || !$this->hasColumn('pages', 'content')) {
            return 0;
        }
        $pages = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('pages')} ORDER BY id") as $row) {
            $stored = self::text($row['content'] ?? null);
            $tree = !(bool) ($row['is_html'] ?? false) ? $this->markup()->parse($stored)
                // Written as HTML; Flarum keeps it as text among its own marks.
                : new HtmlParser(breaks: true)->parse(S9eXmlParser::isXml($stored) ? self::decode(strip_tags($stored)) : $stored);
            $pages[] = [
                'id' => (int) $row['id'], 'slug' => self::text($row['slug'] ?? null), 'title' => self::text($row['title'] ?? null), 'body' => $this->markup()->write($tree),
                'published' => !(bool) ($row['is_hidden'] ?? false) && !(bool) ($row['is_restricted'] ?? false),
            ];
        }
        return $this->ownPages($pages);
    }

    /** fof/user-bio's bio: plain text, or formatted (its newer versions) and shown here as its words. */
    private function bio(mixed $value): string
    {
        $bio = trim(self::text($value));
        return S9eXmlParser::isXml($bio) ? $this->markup()->plain($bio) : $bio;
    }

    /** A password hash the board can check, or "" when the member must choose a new one. */
    private static function password(string $hash): string
    {
        return preg_match('/^\$(?:2[aby]|argon2id?)\$/', $hash) === 1 ? $hash : '';
    }

    private function forums(): int
    {
        $this->writer->removeDefaultForums();
        $primary = array_filter($this->tags, static fn (array $tag): bool => $tag['primary']);
        $order = array_keys($primary);
        // Parents before their children, each in Flarum's order.
        usort($order, static fn (int $a, int $b): int => [$primary[$a]['parent'] > 0, $primary[$a]['position'], $a] <=> [$primary[$b]['parent'] > 0, $primary[$b]['position'], $b]);
        $created = 0;
        $this->atomically(function () use ($order, $primary, &$created): void {
            foreach ($order as $id) {
                $tag = $primary[$id];
                if ($this->map->get('forum', $id) !== null) {
                    continue;
                }
                $node = $this->writer->node(
                    oldId: $id,
                    type: 'forum',
                    title: $tag['name'],
                    parentId: $tag['parent'] > 0 ? ($this->map->get('forum', $tag['parent']) ?? 0) : 0,
                    displayOrder: $tag['position'],
                    description: $tag['description'],
                    sort: $tag['sort'],
                );
                $this->writer->nodeAccess($node, $this->access([$id]));
                // A tag's address: /t/<slug>.
                $this->writer->name('forum', mb_strtolower($tag['slug']), $node);
                $created++;
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    /**
     * The forum of a discussion with these tags: its primary tag's (a child
     * tag's rather than its parent's), unless its other tags let fewer
     * groups see it; then, and for discussions without a primary tag, a
     * forum open to exactly the groups that could see it, and write there.
     *
     * @param list<int> $tagIds
     */
    private function forumOf(array $tagIds): int
    {
        $key = implode(',', $tagIds);
        if (isset($this->forums[$key])) {
            return $this->forums[$key];
        }
        $primary = array_values(array_filter($tagIds, fn (int $tag): bool => $this->tags[$tag]['primary'] && $this->map->get('forum', $tag) !== null));
        usort($primary, fn (int $a, int $b): int => [$this->tags[$a]['parent'] === 0, $this->tags[$a]['position'], $a] <=> [$this->tags[$b]['parent'] === 0, $this->tags[$b]['position'], $b]);
        $target = $primary[0] ?? 0;
        if ($target > 0 && $this->viewers($tagIds) === $this->viewers([$target])) {
            return $this->forums[$key] = (int) $this->map->get('forum', $target);
        }
        $restricted = array_values(array_filter($tagIds, fn (int $tag): bool => !$this->tags[$tag]['primary'] && $this->tags[$tag]['restricted']));
        $title = match (true) {
            $restricted !== [] => implode(', ', array_map(fn (int $tag): string => $this->tags[$tag]['name'], $restricted)),
            $target > 0 => $this->tags[$target]['name'] . ' (restricted)',
            $this->tags === [] => 'Discussions',
            default => 'Discussions without a tag',
        };
        return $this->forums[$key] = $this->extraForum($target, $tagIds, $title);
    }

    /**
     * A forum the import adds for discussions no tag's forum can take,
     * below the tag's forum they belong to (if any).
     *
     * @param list<int> $tagIds
     */
    private function extraForum(int $parentTag, array $tagIds, string $title): int
    {
        // One for all discussions that the same groups could read and write in.
        $access = $this->access($tagIds);
        $key = $parentTag . ':' . implode(',', array_map(
            static fn (int $group, ForumAccess $may): string => $group . ($may->start === true ? 's' : '') . ($may->reply === true ? 'r' : ''),
            array_keys(array_filter($access, static fn (ForumAccess $may): bool => $may->view)),
            array_filter($access, static fn (ForumAccess $may): bool => $may->view),
        ));
        $existing = $this->writer->named('forum-extra', $key);
        if ($existing !== null) {
            return $existing;
        }
        $number = $this->map->count('forum-extra') + 1;
        $parent = $parentTag > 0 ? ($this->map->get('forum', $parentTag) ?? 0) : 0;
        $id = $this->writer->node(oldId: $number, type: 'forum', title: $title, parentId: $parent, displayOrder: 10_000 + $number, mapAs: 'forum-extra');
        $this->writer->nodeAccess($id, $access);
        $this->writer->name('forum-extra', $key, $id);
        if ($parent > 0) {
            $this->report->note("Discussions in \"{$this->tags[$parentTag]['name']}\" whose other tags let fewer groups see them are in the forum \"{$title}\" below it, which only those groups may see.");
        }
        return $id;
    }

    /**
     * The Flarum groups whose permissions the members of each of the
     * board's groups have: everyone has the guests', members those of
     * "Members" and of their own groups.
     *
     * @return array<int, list<int>>
     */
    private function viewerGroups(): array
    {
        if ($this->viewerGroups !== []) {
            return $this->viewerGroups;
        }
        $groups = [SystemGroup::Guest->value => [self::GUEST], SystemGroup::Registered->value => [self::GUEST, self::MEMBER]];
        foreach (array_map(intval(...), $this->source->column("SELECT id FROM {$this->table('groups')}")) as $id) {
            $board = $this->map->get('group', $id);
            if ($board !== null && !in_array($id, [self::GUEST, self::MEMBER], true)) {
                $groups[$board] = $id === self::ADMIN ? [self::ADMIN] : [self::GUEST, self::MEMBER, $id];
            }
        }
        ksort($groups);
        return $this->viewerGroups = $groups;
    }

    /**
     * The board's groups that may see a discussion with these tags: in
     * Flarum, one that may see each of them (and their parents).
     *
     * @param list<int> $tagIds
     * @return list<int>
     */
    private function viewers(array $tagIds): array
    {
        $viewers = [];
        foreach ($this->viewerGroups() as $board => $groups) {
            foreach ($tagIds === [] ? [0] : $tagIds as $tagId) {
                if (!$this->sees($groups, $tagId)) {
                    continue 2;
                }
            }
            $viewers[] = $board;
        }
        return $viewers;
    }

    /**
     * Whether members with these groups see a tag (0: the forum itself):
     * a restricted tag with its own permission, any other one with the
     * forum's, and its parent as well. Administrators see everything.
     *
     * @param list<int> $groups
     */
    private function sees(array $groups, int $tagId, int $depth = 0): bool
    {
        if (in_array(self::ADMIN, $groups, true)) {
            return true;
        }
        $tag = $this->tags[$tagId] ?? null;
        $permission = $tag !== null && $tag['restricted'] ? "tag{$tagId}.viewForum" : 'viewForum';
        if (array_intersect_key($this->grants[$permission] ?? [], array_flip($groups)) === []) {
            return false;
        }
        return $tag === null || $tag['parent'] === 0 || ($depth < 5 && $this->sees($groups, $tag['parent'], $depth + 1));
    }

    /**
     * What each of the board's groups may in a forum for discussions with
     * these tags, and those above them, which such a discussion has too.
     *
     * @param list<int> $tagIds
     * @return array<int, ForumAccess>
     */
    private function access(array $tagIds): array
    {
        $viewers = $this->viewers($tagIds);
        $all = $tagIds;
        for ($i = 0; $i < count($all); $i++) {
            $parent = $this->tags[$all[$i]]['parent'] ?? 0;
            if ($parent > 0 && !in_array($parent, $all, true)) {
                $all[] = $parent;
            }
        }
        // Without the extension "Approval", its permissions mean nothing.
        $approving = str_contains($this->settings['extensions_enabled'] ?? '', '"flarum-approval"');
        $access = [];
        foreach ($this->viewerGroups() as $board => $groups) {
            $sees = in_array($board, $viewers, true);
            $access[$board] = new ForumAccess(
                view: $sees,
                read: $sees,
                start: $this->may($groups, $all, 'startDiscussion'),
                reply: $this->may($groups, $all, 'discussion.reply'),
                threadsHeld: $approving && !$this->may($groups, $all, 'discussion.startWithoutApproval'),
                repliesHeld: $approving && !$this->may($groups, $all, 'discussion.replyWithoutApproval'),
            );
        }
        return $access;
    }

    /**
     * Whether members with these groups could do something in a discussion
     * with these tags: each restricted tag asks for its own permission, and
     * where none is restricted the forum's counts. Starting a discussion
     * also takes the forum's for every tag that is not restricted.
     *
     * @param list<int> $groups
     * @param list<int> $tagIds
     */
    private function may(array $groups, array $tagIds, string $ability): bool
    {
        if (in_array(self::ADMIN, $groups, true)) {
            return true;
        }
        $has = fn (string $permission): bool => array_intersect_key($this->grants[$permission] ?? [], array_flip($groups)) !== [];
        $restricted = array_filter($tagIds, fn (int $tag): bool => $this->tags[$tag]['restricted'] ?? false);
        if (!array_all($restricted, static fn (int $tag): bool => $has("tag{$tag}.{$ability}"))) {
            return false;
        }
        return $has($ability) || ($restricted !== [] && ($ability !== 'startDiscussion' || count($restricted) === count($tagIds)));
    }

    private function threads(): int
    {
        $count = 0;
        $private = $this->hasTable('recipients');
        foreach ($this->batches('discussions', 'id', $this->map->last('thread')) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $tagsOf = [];
            if ($this->tags !== []) {
                foreach ($this->source->select("SELECT discussion_id, tag_id FROM {$this->table('discussion_tag')} WHERE discussion_id IN (?) ORDER BY tag_id", [$ids]) as $row) {
                    if (isset($this->tags[(int) $row['tag_id']])) {
                        $tagsOf[(int) $row['discussion_id']][] = (int) $row['tag_id'];
                    }
                }
            }
            // fof/byobu's private discussions become conversations (see conversations()).
            $conversations = $private ? array_flip(array_map(intval(...), $this->source->column(
                "SELECT DISTINCT discussion_id FROM {$this->table('recipients')} WHERE discussion_id IN (?)",
                [$ids],
            ))) : [];
            $count += $this->atomically(function () use ($rows, $tagsOf, $conversations): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    if (isset($conversations[$oldId])) {
                        continue;
                    }
                    $tagIds = $tagsOf[$oldId] ?? [];
                    $user = $this->user($row['user_id']);
                    $createdAt = self::time($row['created_at']);
                    $state = self::state($row);
                    $id = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: $this->forumOf($tagIds),
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : self::FORMER_MEMBER,
                        title: (string) $row['title'],
                        createdAt: $createdAt,
                        // fof/discussion-views
                        viewCount: (int) ($row['view_count'] ?? 0),
                        sticky: (bool) ($row['is_sticky'] ?? false),
                        locked: (bool) ($row['is_locked'] ?? false),
                        state: $state,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, $this->user($row['hidden_user_id'] ?? null), self::time($row['hidden_at']));
                    }
                    $secondary = array_values(array_filter($tagIds, fn (int $tag): bool => !$this->tags[$tag]['primary']));
                    if ($secondary !== []) {
                        $this->writer->tags($id, $user, array_map(fn (int $tag): string => $this->tags[$tag]['name'], $secondary), $createdAt);
                    }
                    if (array_any($tagIds, fn (int $tag): bool => $this->tags[$tag]['qna'])) {
                        $this->writer->question($id);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Hidden (Flarum's deleted), awaiting approval (flarum/approval; other
     * extensions' private content too), or visible.
     *
     * @param array<string, scalar|null> $row a discussion or a post
     */
    private static function state(array $row): string
    {
        return match (true) {
            ($row['hidden_at'] ?? null) !== null => 'deleted',
            !(bool) ($row['is_approved'] ?? true), (bool) ($row['is_private'] ?? false) => 'moderated',
            default => 'visible',
        };
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->batches('posts', 'id', $this->map->last('post'), "type = 'comment'", [], 250) as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['discussion_id'], $rows));
            $trees = [];
            foreach ($rows as $row) {
                if (isset($threads[(int) $row['discussion_id']])) {
                    $trees[(int) $row['id']] = $this->markup()->parse(self::text($row['content']));
                }
            }
            [$attachments, $addresses] = $this->files($rows, $trees);
            $count += $this->atomically(function () use ($rows, $threads, $trees, $attachments, $addresses): int {
                $done = 0;
                $numbers = [];
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $thread = $threads[(int) $row['discussion_id']] ?? null;
                    if ($thread === null || !isset($trees[$oldId])) {
                        continue;
                    }
                    $user = $this->user($row['user_id']);
                    $state = self::state($row);
                    $edited = self::time($row['edited_at'] ?? null);
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : self::FORMER_MEMBER,
                        createdAt: self::time($row['created_at']),
                        message: $this->markup()->write($trees[$oldId], $attachments[$oldId] ?? [], $addresses),
                        attachments: isset($attachments[$oldId]) ? $this->writer->pendingAttachments(self::fileKey($oldId)) : [],
                        state: $state,
                        editCount: $edited > 0 ? 1 : 0,
                        lastEditAt: $edited,
                        lastEditUserId: $edited > 0 ? $this->user($row['edited_user_id'] ?? null) : 0,
                        ip: self::ipAddress($row['ip_address'] ?? null),
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('post', $id, $this->user($row['hidden_user_id'] ?? null), self::time($row['hidden_at']));
                    }
                    // A post's address: /d/<discussion>/<number>.
                    if ($row['number'] !== null) {
                        $numbers[(int) $row['discussion_id'] . '/' . (int) $row['number']] = $id;
                    }
                    $done++;
                }
                $this->writer->names('post-number', $numbers);
                return $done;
            });
        }
        $this->warnAboutFiles();
        return $count;
    }

    /** Says once that files stayed where they were: posts or private messages show some. */
    private function warnAboutFiles(): void
    {
        if ($this->filesWithoutPath) {
            $this->filesWithoutPath = false;
            $this->report->warn("Files of fof/upload were not imported: give Flarum's directory (--path) to bring them over. What shows them links to where they were.");
        }
    }

    /** What the files of a post, or of a message of a dialog, wait under. */
    private static function fileKey(int $id, bool $dialog = false): string
    {
        return 'import:flarum:' . ($dialog ? 'd' : '') . $id;
    }

    /** Whether fof/upload's files can be looked up: its table, with the ids its versions since 1.0 give them. */
    private function uploadsTable(): bool
    {
        return $this->uploadsTable ??= $this->hasTable('fof_upload_files') && $this->hasColumn('fof_upload_files', 'uuid');
    }

    /**
     * Copies the files of fof/upload that the posts show (those it stored
     * itself; files on other services stay links), before the posts are
     * written: each post claims its copies by its key. A file several posts
     * show (one quoting another) is copied for each.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param array<int, MarkupNode> $trees post => its text
     * @param bool $dialog whether these are messages of dialogs instead, which have ids of their own
     * @return array{array<int, array<string, int>>, array<string, string>} post => file (as FlarumMarkup::uploads()
     *         names it) => attachment here; and where the files were ("uuid:…" => address)
     */
    private function files(array $rows, array $trees, bool $dialog = false): array
    {
        if (!$this->uploadsTable()) {
            return [[], []];
        }
        $wanted = [];
        foreach ($trees as $postId => $tree) {
            $uploads = $this->markup()->uploads($tree);
            if ($uploads !== []) {
                $wanted[$postId] = $uploads;
            }
        }
        $known = $wanted === [] ? [] : $this->uploads(array_values(array_unique(array_merge(...array_values($wanted)))));
        $addresses = self::addresses($known);
        $local = array_filter($known, static fn (array $file): bool => $file['upload_method'] === 'local');
        if ($local === []) {
            return [[], $addresses];
        }
        if ($this->from->path === '') {
            $this->filesWithoutPath = true;
            return [[], $addresses];
        }
        $authors = array_column($rows, 'user_id', 'id');
        $files = [];
        foreach ($wanted as $postId => $uploads) {
            $key = self::fileKey($postId, $dialog);
            $this->writer->discardPending($key);
            $copies = [];
            foreach ($uploads as $upload) {
                $file = $local[$upload] ?? null;
                if ($file === null) {
                    continue;
                }
                $fileId = (int) $file['id'];
                if (!array_key_exists($fileId, $copies)) {
                    $copies[$fileId] = $this->writer->attachment(
                        oldId: null,
                        path: $this->storedFile((string) $file['path']),
                        filename: (string) $file['base_name'],
                        userId: $this->user($file['actor_id'] ?? null) ?: $this->user($authors[$postId] ?? null),
                        key: $key,
                        createdAt: self::time($file['created_at'] ?? null),
                    );
                }
                if ($copies[$fileId] !== null) {
                    $files[$postId]['uuid:' . $file['uuid']] = $copies[$fileId];
                    $files[$postId]['path:' . $file['path']] = $copies[$fileId];
                }
            }
        }
        return [$files, $addresses];
    }

    /**
     * Files of fof/upload by "uuid:…" (wherever it stored them) and by
     * "path:…" (the address of those it stored itself).
     *
     * @param list<string> $uploads
     * @return array<string, array<string, scalar|null>>
     */
    private function uploads(array $uploads): array
    {
        $values = ['uuid' => [], 'path' => []];
        foreach ($uploads as $upload) {
            [$kind, $value] = explode(':', $upload, 2);
            $values[$kind][] = $value;
        }
        $known = [];
        foreach ($values as $column => $list) {
            $local = $column === 'path' ? " AND upload_method = 'local'" : '';
            foreach (array_chunk($list, 200) as $chunk) {
                foreach ($this->source->select("SELECT * FROM {$this->table('fof_upload_files')} WHERE {$column} IN (?){$local}", [$chunk]) as $row) {
                    $known[$column . ':' . $row[$column]] = $row;
                }
            }
        }
        return $known;
    }

    /**
     * Where files were, for the text to link to those it cannot show:
     * "uuid:…" => their web address.
     *
     * @param array<string, array<string, scalar|null>> $known as uploads() found them
     * @return array<string, string>
     */
    private static function addresses(array $known): array
    {
        $addresses = [];
        foreach ($known as $key => $file) {
            $url = trim(self::text($file['url'] ?? ''));
            if (str_starts_with($key, 'uuid:') && preg_match('~^https?://~i', $url) === 1) {
                $addresses[$key] = $url;
            }
        }
        return $addresses;
    }

    /** Where fof/upload keeps a file it stored: public/assets/files below Flarum's directory. */
    private function storedFile(string $path): string
    {
        $relative = self::relative($path) ?? '';
        foreach (['public/assets/files/', 'assets/files/'] as $directory) {
            $file = (string) $this->from->file($directory . $relative);
            if ($relative !== '' && is_file($file)) {
                return $file;
            }
        }
        return '';
    }

    /** fof/best-answer: a discussion with a best answer is a solved question here. */
    private function answers(): int
    {
        if (!$this->hasColumn('discussions', 'best_answer_post_id')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('discussions', 'id', 0, 'best_answer_post_id IS NOT NULL') as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $this->map->get('thread', (int) $row['id']);
                    $post = $this->map->get('post', (int) $row['best_answer_post_id']);
                    if ($thread !== null && $post !== null) {
                        $this->writer->question($thread, $post);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Polls of fof/polls. Its newer versions attach a poll to a post (and a
     * discussion can have several); a thread here has one: the first.
     */
    private function polls(): int
    {
        if (!$this->hasTable('polls') || !$this->hasTable('poll_options') || !$this->hasTable('poll_votes')) {
            return 0;
        }
        $byPost = $this->hasColumn('polls', 'post_id');
        $count = 0;
        $leftOut = 0;
        $elsewhere = 0;
        foreach ($this->batches('polls', 'id', 0, '1 = 1', [], 100) as $rows) {
            $discussions = [];
            $postIds = $byPost ? array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['post_id'] ?? 0), $rows))) : [];
            if ($postIds !== []) {
                $discussions = array_map(intval(...), $this->source->pairs("SELECT id, discussion_id FROM {$this->table('posts')} WHERE id IN (?)", [$postIds]));
            }
            foreach ($rows as $row) {
                $pollId = (int) $row['id'];
                if ($this->map->get('poll', $pollId) !== null) {
                    continue;
                }
                // Polls of no discussion (fof/polls' global ones) and of private discussions have no thread here.
                $thread = $this->map->get('thread', $byPost ? ($discussions[(int) ($row['post_id'] ?? 0)] ?? 0) : (int) $row['discussion_id']);
                if ($thread === null) {
                    $elsewhere++;
                    continue;
                }
                $index = [];
                $labels = [];
                foreach ($this->source->select("SELECT id, answer FROM {$this->table('poll_options')} WHERE poll_id = ? ORDER BY id", [$pollId]) as $option) {
                    $index[(int) $option['id']] = count($labels);
                    $labels[] = (string) $option['answer'];
                }
                $createdAt = self::time($row['created_at'] ?? null);
                $votes = [];
                foreach ($this->source->select("SELECT * FROM {$this->table('poll_votes')} WHERE poll_id = ? ORDER BY id", [$pollId]) as $vote) {
                    $user = $this->user($vote['user_id']);
                    if ($user > 0 && isset($index[(int) $vote['option_id']])) {
                        $votes[] = ['user' => $user, 'option' => $index[(int) $vote['option_id']], 'at' => self::time($vote['created_at'] ?? null) ?: $createdAt];
                    }
                }
                // fof/polls kept these in columns before it kept them in "settings".
                $settings = self::json($row['settings'] ?? null) + [
                    'allow_multiple_votes' => $row['allow_multiple_votes'] ?? false,
                    'max_votes' => $row['max_votes'] ?? 0,
                ];
                $added = $this->atomically(function () use ($thread, $row, $labels, $votes, $settings, $createdAt, $pollId): bool {
                    $added = $this->writer->poll(
                        threadId: $thread,
                        question: (string) $row['question'],
                        options: $labels,
                        votes: $votes,
                        maxChoices: (bool) $settings['allow_multiple_votes'] ? max(0, self::int($settings['max_votes'])) : 1,
                        changeVote: (bool) ($settings['allow_change_vote'] ?? true),
                        closeAt: self::time($row['end_date'] ?? null),
                        createdAt: $createdAt,
                        results: (bool) ($settings['hide_votes'] ?? false) ? PollResults::AfterClose : PollResults::Always,
                    );
                    if ($added) {
                        $this->map->set('poll', $pollId, $thread);
                    }
                    return $added;
                });
                $added ? $count++ : $leftOut++;
            }
        }
        if ($leftOut > 0) {
            $this->report->note("{$leftOut} polls were left out: a thread here has one poll, and their discussions had another before them.");
        }
        if ($elsewhere > 0) {
            $this->report->note("{$elsewhere} polls were left out: they belonged to no discussion here (global polls of fof/polls, or polls in private discussions).");
        }
        return $count;
    }

    /**
     * Likes (flarum/likes) as the board's first reaction, and reactions of
     * fof/reactions where the board has the same emoji (or one close to it).
     */
    private function reactions(): int
    {
        $count = 0;
        $like = $this->hasTable('post_likes') ? $this->writer->likeReaction() : null;
        foreach ($like !== null ? $this->pairs('post_likes', 'post_id', 'user_id', '*') : [] as $rows) {
            $count += $this->react($rows, static fn (array $row): ?int => $like);
        }
        if (!$this->hasTable('reactions') || !$this->hasTable('post_reactions')) {
            return $count;
        }
        $reactions = [];
        $names = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('reactions')}") as $row) {
            $names[(int) $row['id']] = (string) $row['identifier'];
            // Reactions shown as an icon rather than an emoji have no counterpart.
            $reactions[(int) $row['id']] = ($row['type'] ?? 'emoji') === 'emoji' ? $this->writer->reactionByName((string) $row['identifier']) : null;
        }
        $unmatched = [];
        foreach ($this->batches('post_reactions', 'id', 0, 'reaction_id IS NOT NULL', [], 1000) as $rows) {
            $count += $this->react($rows, static function (array $row) use ($reactions, $names, &$unmatched): ?int {
                $reaction = $reactions[(int) $row['reaction_id']] ?? null;
                if ($reaction === null) {
                    $unmatched[$names[(int) $row['reaction_id']] ?? (string) $row['reaction_id']] = true;
                }
                return $reaction;
            });
        }
        if ($unmatched !== []) {
            $this->report->note('Reactions the board has no emoji for were left out: ' . implode(', ', array_keys($unmatched)) . '. Add them as reactions and import again to bring them over.');
        }
        return $count;
    }

    /**
     * @param list<array<string, scalar|null>> $rows likes or reactions: post, member and when
     * @param \Closure(array<string, scalar|null>): ?int $reaction the board's reaction for one of them
     */
    private function react(array $rows, \Closure $reaction): int
    {
        $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['post_id'], $rows));
        return $this->atomically(function () use ($rows, $posts, $reaction): int {
            $done = 0;
            foreach ($rows as $row) {
                $post = $posts[(int) $row['post_id']] ?? null;
                $user = $this->user($row['user_id']);
                $reactionId = $post !== null && $user > 0 ? $reaction($row) : null;
                if ($post !== null && $reactionId !== null && $this->writer->reaction($post, $user, $reactionId, self::time($row['created_at'] ?? null))) {
                    $done++;
                }
            }
            return $done;
        });
    }

    private function conversations(): int
    {
        $count = $this->privateDiscussions() + $this->dialogs();
        $this->warnAboutFiles();
        return $count;
    }

    /**
     * fof/byobu's private discussions: their members (and the members of
     * groups they were sent to, as the groups are now) take part; members
     * who were removed or left have left the conversation.
     */
    private function privateDiscussions(): int
    {
        if (!$this->hasTable('recipients')) {
            return 0;
        }
        $count = 0;
        $withGroups = false;
        $condition = "id IN (SELECT discussion_id FROM {$this->table('recipients')})";
        foreach ($this->batches('discussions', 'id', $this->map->last('conversation'), $condition, [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            // Who takes part, and who left (Flarum's ids).
            $active = [];
            $left = [];
            foreach ($this->source->select("SELECT discussion_id, user_id, group_id, removed_at FROM {$this->table('recipients')} WHERE discussion_id IN (?)", [$ids]) as $recipient) {
                $discussion = (int) $recipient['discussion_id'];
                if (($recipient['user_id'] ?? null) !== null) {
                    $recipient['removed_at'] === null ? $active[$discussion][(int) $recipient['user_id']] = true : $left[$discussion][(int) $recipient['user_id']] = true;
                } elseif (($recipient['group_id'] ?? null) !== null && $recipient['removed_at'] === null) {
                    $withGroups = true;
                    foreach ($this->groupMembers((int) $recipient['group_id']) as $member) {
                        $active[$discussion][$member] = true;
                    }
                }
            }
            $posts = [];
            foreach ($this->source->select(
                "SELECT * FROM {$this->table('posts')} WHERE discussion_id IN (?) AND type = 'comment' AND hidden_at IS NULL ORDER BY discussion_id, number, id",
                [$ids],
            ) as $post) {
                $posts[(int) $post['discussion_id']][] = $post;
            }
            $everyone = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $everyone[$id] = array_values(array_unique(array_filter(array_map(self::int(...), [
                    $row['user_id'], ...array_keys($active[$id] ?? []), ...array_column($posts[$id] ?? [], 'user_id'), ...array_keys($left[$id] ?? []),
                ]))));
            }
            $read = $this->readUpTo($ids, array_values(array_unique(array_merge(...array_values($everyone)))));
            $kept = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $stored = $posts[$id] ?? [];
                $lastNumber = max([0, ...array_map(static fn (array $post): int => (int) $post['number'], $stored)]);
                $participants = [];
                foreach ($everyone[$id] as $member) {
                    $user = $this->user($member);
                    if ($user > 0) {
                        $participants[$user] = ($read[$id][$member] ?? 0) >= $lastNumber;
                    }
                }
                if ($stored !== [] && count($participants) >= 2) {
                    $kept[$id] = ['title' => (string) $row['title'], 'rows' => $stored, 'participants' => $participants, 'left' => array_values(array_filter(array_map(
                        $this->user(...),
                        array_keys(array_diff_key($left[$id] ?? [], $active[$id] ?? [])),
                    )))];
                }
            }
            $messages = $this->messages(array_map(static fn (array $discussion): array => $discussion['rows'], $kept));
            $count += $this->atomically(function () use ($kept, $messages): int {
                $done = 0;
                foreach ($kept as $id => $discussion) {
                    $done += $this->writer->conversation($id, $discussion['title'], $discussion['participants'], $messages[$id] ?? [], $discussion['left']) !== null ? 1 : 0;
                }
                return $done;
            });
        }
        if ($withGroups) {
            $this->report->note('Private discussions sent to a group now have the members of that group as participants.');
        }
        return $count;
    }

    /**
     * How far members had read discussions: discussion => member => the
     * number of the last post they read (Flarum's ids). Asked for by member
     * and discussion, as Flarum's key on these rows is.
     *
     * @param list<int> $discussions
     * @param list<int> $members
     * @return array<int, array<int, int>>
     */
    private function readUpTo(array $discussions, array $members): array
    {
        $read = [];
        foreach (array_chunk($members, 500) as $chunk) {
            foreach ($this->source->select(
                "SELECT user_id, discussion_id, last_read_post_number FROM {$this->table('discussion_user')} WHERE user_id IN (?) AND discussion_id IN (?)",
                [$chunk, $discussions],
            ) as $state) {
                $read[(int) $state['discussion_id']][(int) $state['user_id']] = (int) $state['last_read_post_number'];
            }
        }
        return $read;
    }

    /**
     * The members of a group (Flarum's ids). "Members" and "Guests" hold
     * everyone and no one by name, and are left out.
     *
     * @return list<int>
     */
    private function groupMembers(int $groupId): array
    {
        if (in_array($groupId, [self::GUEST, self::MEMBER], true)) {
            return [];
        }
        return $this->groupMembers[$groupId] ??= array_map(self::int(...), $this->source->column("SELECT user_id FROM {$this->table('group_user')} WHERE group_id = ?", [$groupId]));
    }

    /** Flarum 2's direct messages (flarum/messages): each dialog becomes a conversation. */
    private function dialogs(): int
    {
        if (!$this->hasTable('dialogs') || !$this->hasTable('dialog_messages') || !$this->hasTable('dialog_user')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('dialogs', 'id', $this->map->last('dialog'), '1 = 1', [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $stored = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('dialog_messages')} WHERE dialog_id IN (?) ORDER BY dialog_id, id", [$ids]) as $message) {
                $stored[(int) $message['dialog_id']][] = $message;
            }
            $members = [];
            foreach ($this->source->select("SELECT dialog_id, user_id, last_read_message_id FROM {$this->table('dialog_user')} WHERE dialog_id IN (?)", [$ids]) as $member) {
                $members[(int) $member['dialog_id']][] = $member;
            }
            $participants = [];
            foreach ($stored as $id => $messages) {
                $last = max(array_map(static fn (array $message): int => (int) $message['id'], $messages));
                foreach ($members[$id] ?? [] as $member) {
                    $user = $this->user($member['user_id']);
                    if ($user > 0) {
                        $participants[$id][$user] = (int) ($member['last_read_message_id'] ?? 0) >= $last;
                    }
                }
                foreach (array_filter(array_map(fn (array $message): int => $this->user($message['user_id']), $messages)) as $user) {
                    $participants[$id][$user] ??= true;
                }
            }
            $participants = array_filter($participants, static fn (array $members): bool => count($members) >= 2);
            $messages = $this->messages(array_intersect_key($stored, $participants), dialog: true);
            $count += $this->atomically(function () use ($participants, $messages): int {
                $done = 0;
                foreach ($messages as $id => $written) {
                    if ($written === []) {
                        continue;
                    }
                    $conversation = $this->writer->conversation(null, self::titleFrom($written[0]['message']), $participants[$id] ?? [], $written);
                    if ($conversation !== null) {
                        $this->map->set('dialog', $id, $conversation);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * The posts of private discussions, or the messages of dialogs, as the
     * messages of conversations. Their files are copied, so this comes
     * before the transaction that writes them.
     *
     * @param array<int, list<array<string, scalar|null>>> $conversations discussion or dialog => its posts
     * @return array<int, list<array{user: int, username: string, at: int, message: string, ip: string, files: string}>>
     */
    private function messages(array $conversations, bool $dialog = false): array
    {
        $rows = array_merge(...array_values($conversations));
        $trees = [];
        foreach ($rows as $row) {
            $trees[(int) $row['id']] = $this->markup()->parse(self::text($row['content']));
        }
        [$attachments, $addresses] = $this->files($rows, $trees, $dialog);
        $messages = [];
        foreach ($conversations as $conversation => $stored) {
            foreach ($stored as $row) {
                $id = (int) $row['id'];
                $user = $this->user($row['user_id']);
                $messages[$conversation][] = [
                    'user' => $user,
                    'username' => $user > 0 ? $this->writer->usernameOf($user) : self::FORMER_MEMBER,
                    'at' => self::time($row['created_at']),
                    'message' => $this->markup()->write($trees[$id], $attachments[$id] ?? [], $addresses),
                    'ip' => self::ipAddress($row['ip_address'] ?? null),
                    'files' => isset($attachments[$id]) ? self::fileKey($id, $dialog) : '',
                ];
            }
        }
        return $messages;
    }

    /** flarum/suspend: suspensions still running are bans until they end. */
    private function suspensions(): int
    {
        if (!$this->hasColumn('users', 'suspended_until')) {
            return 0;
        }
        $count = 0;
        $now = $this->writer->now();
        foreach ($this->batches('users', 'id', 0, 'suspended_until IS NOT NULL') as $rows) {
            $count += $this->atomically(function () use ($rows, $now): int {
                $done = 0;
                foreach ($rows as $row) {
                    $until = self::time($row['suspended_until']);
                    $user = $this->user($row['id']);
                    // Flarum keeps no time a suspension began.
                    if ($user > 0 && $this->writer->ban($user, trim(self::text($row['suspend_reason'] ?? '')), $now, $until >= self::INDEFINITELY ? 0 : $until)) {
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** Warnings (fof/moderator-warnings), and what moderators had noted about members (fof/moderator-notes). */
    private function warningsAndNotes(): int
    {
        $warnings = function (): iterable {
            foreach ($this->hasTable('warnings') && $this->hasColumn('warnings', 'public_comment') ? $this->batches('warnings', 'id', 0) : [] as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'by' => self::int($row['created_user_id'] ?? null), 'post' => self::int($row['post_id'] ?? null), 'at' => self::time($row['created_at'] ?? null),
                    'reason' => $this->markup()->plain(self::text($row['public_comment'])),
                    'note' => trim((self::int($row['strikes']) > 0 ? $this->moderation->phrase('warnings.import_points', ['software' => 'Flarum', 'points' => self::int($row['strikes'])]) : '') . "\n" . $this->markup()->plain(self::text($row['private_comment'] ?? null))),
                    'withdrawn' => self::time($row['hidden_at'] ?? null), 'withdrawnBy' => self::int($row['hidden_user_id'] ?? null),
                ], $rows);
            }
        };
        $notes = function (): iterable {
            foreach ($this->hasTable('users_notes') ? $this->batches('users_notes', 'id', 0) : [] as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'by' => self::int($row['added_by_user_id'] ?? null), 'body' => $this->markup()->plain(self::text($row['note'])), 'at' => self::time($row['created_at'] ?? null),
                ], $rows);
            }
        };
        return $this->warnings($warnings()) + $this->memberNotes($notes());
    }

    /** Posts members had flagged; Flarum deletes a flag once it is dealt with. Those of its own are for posts awaiting approval. */
    private function reported(): int
    {
        $posts = [];
        foreach ($this->hasTable('flags') ? $this->batches('flags', 'id', 0, "type = 'user'") : [] as $rows) {
            foreach ($rows as $row) {
                $posts[(int) $row['post_id']][] = [
                    'by' => self::int($row['user_id'] ?? null), 'at' => self::time($row['created_at'] ?? null),
                    'reason' => trim($this->moderation->reason(self::text($row['reason'] ?? null)) . "\n" . self::text($row['reason_detail'] ?? null)),
                ];
            }
        }
        return $this->openReports(array_map(static fn (int $post, array $reports): array => ['post' => $post, 'reports' => $reports], array_keys($posts), $posts));
    }

    /**
     * Discussions members follow (flarum/subscriptions; by e-mail unless
     * they turned that off) and tags they follow (fof/follow-tags; by
     * e-mail where they chose it): primary tags as forums, the others as tags.
     */
    private function follows(): int
    {
        $count = 0;
        if ($this->hasColumn('discussion_user', 'subscription')) {
            // In the order of the table's key (member, discussion).
            foreach ($this->pairs('discussion_user', 'user_id', 'discussion_id', 'user_id, discussion_id', 1000, "subscription = 'follow'") as $rows) {
                $preferences = $this->preferences($rows);
                $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['discussion_id'], $rows));
                $count += $this->atomically(function () use ($rows, $preferences, $threads): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $thread = $threads[(int) $row['discussion_id']] ?? null;
                        if ($user > 0 && $thread !== null) {
                            $this->writer->watchThread($user, $thread, (bool) ($preferences[(int) $row['user_id']]['notify_newPost_email'] ?? true));
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        if ($this->tags !== [] && $this->hasColumn('tag_user', 'subscription')) {
            $now = $this->writer->now();
            foreach ($this->pairs('tag_user', 'user_id', 'tag_id', 'user_id, tag_id', 1000, "subscription IN ('follow', 'lurk')") as $rows) {
                $preferences = $this->preferences($rows);
                $count += $this->atomically(function () use ($rows, $preferences, $now): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $tag = $this->tags[(int) $row['tag_id']] ?? null;
                        $node = $tag !== null && $tag['primary'] ? $this->map->get('forum', (int) $row['tag_id']) : null;
                        if ($user === 0 || $tag === null) {
                            continue;
                        }
                        if ($node !== null) {
                            $this->writer->watchNode($user, $node, (bool) ($preferences[(int) $row['user_id']]['notify_newDiscussionInTag_email'] ?? false));
                            $done++;
                        } elseif (!$tag['primary'] && $this->writer->watchTag($user, $tag['name'], $now)) {
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        // The other tags' addresses (/t/<slug>) lead to the board's tags.
        $this->atomically(function (): void {
            foreach ($this->tags as $tag) {
                $id = $tag['primary'] ? null : $this->writer->tagId($tag['name']);
                if ($id !== null) {
                    $this->writer->name('tag', mb_strtolower($tag['slug']), $id);
                }
            }
        });
        return $count;
    }

    /**
     * Primary tags a member hid (fof/follow-tags): their discussions leave the
     * list of all discussions and notify of nothing, as ignored forums do
     * here. Other tags have no counterpart and are left out.
     */
    private function hiddenTags(): int
    {
        if ($this->tags === [] || !$this->hasColumn('tag_user', 'subscription')) {
            return 0;
        }
        $count = 0;
        foreach ($this->pairs('tag_user', 'user_id', 'tag_id', 'user_id, tag_id', 1000, "subscription = 'hide'") as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user($row['user_id']);
                    $tag = $this->tags[(int) $row['tag_id']] ?? null;
                    $node = $tag !== null && $tag['primary'] ? $this->map->get('forum', (int) $row['tag_id']) : null;
                    if ($user > 0 && $node !== null) {
                        $this->writer->ignoreNode($user, $node);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * The preferences of the members in these rows.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, array<mixed>>
     */
    private function preferences(array $rows): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['user_id'], $rows)));
        $preferences = [];
        foreach ($this->source->select("SELECT id, preferences FROM {$this->table('users')} WHERE id IN (?)", [$ids]) as $row) {
            $preferences[(int) $row['id']] = self::json($row['preferences']);
        }
        return $preferences;
    }

    /** The board's id of a Flarum member, or 0 for members whose accounts are gone. */
    private function user(mixed $oldId): int
    {
        $id = self::int($oldId);
        return $id > 0 ? ($this->map->get('user', $id) ?? 0) : 0;
    }

    private function markup(): FlarumMarkup
    {
        return $this->markup ??= new FlarumMarkup(
            fn (int $id): ?string => ($user = $this->user($id)) > 0 ? $this->writer->usernameOf($user) : null,
            function (int $id): ?array {
                $post = $this->map->get('post', $id);
                $info = $post !== null ? $this->writer->postInfo($post) : null;
                return $post !== null && $info !== null ? ['id' => $post, 'username' => $info['username']] : null;
            },
        );
    }

    /** A moment as Flarum stores it (in UTC), as a Unix timestamp; 0 for none. */
    private static function time(mixed $value): int
    {
        $value = self::text($value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return 0;
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'))->getTimestamp();
        } catch (\Exception) {
            return 0;
        }
    }

    /**
     * A JSON column (a member's preferences, a poll's settings) as an array.
     *
     * @return array<mixed>
     */
    private static function json(mixed $value): array
    {
        $decoded = json_decode(self::text($value), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** A value as text; '' for one that is no single value (an array, an object). */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function ipAddress(mixed $value): string
    {
        $value = self::text($value);
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : '';
    }
}
