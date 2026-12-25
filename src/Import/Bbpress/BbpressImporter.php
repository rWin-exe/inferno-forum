<?php

declare(strict_types=1);

namespace Inferno\Import\Bbpress;

use Closure;
use Generator;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\Markup\CodesInHtml;
use Inferno\Import\OldAddresses;
use Inferno\Import\SerializedArray;
use Inferno\Import\ThreadDetailsWriter;
use Inferno\Import\WordPress\WordPressImporter;
use Inferno\Support\Value;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;
use SensitiveParameter;

/**
 * Imports bbPress 2.2 and later, the forum plugin of WordPress, and what its
 * members did with BuddyPress beside it: groups with forums of their own,
 * messages, profile fields and what they wrote on their profiles.
 *
 * What differs from other forums:
 *
 *  - Forums, topics and replies are all "posts" of WordPress: rows of one
 *    table, numbered together. A topic's row is its first post as well.
 *  - An account belongs to the whole website. Somebody the forum never knew,
 *    a customer of the website's shop, stays behind.
 *  - Who may read a forum follows from its status, from BuddyPress's group it
 *    belongs to, and from plugins that let only some people in. Of those the
 *    import knows, one with groups of its own (Private Groups); a forum that
 *    another closes is the team's alone here.
 *  - Addresses hold names instead of numbers (see OldAddresses).
 *
 * @phpstan-type Forum array{title: string, slug: string, text: string, parent: int, order: int, status: string, category: bool, closed: bool, restricted: bool, groups: list<int>, meta: array<string, list<string>>}
 */
final class BbpressImporter extends WordPressImporter
{
    /** bbPress 2.2, the first with the roles it has today. */
    private const int OLDEST_VERSION = 220;
    /** bbPress 2.6, which keeps who watches something with what they watch. */
    private const int VERSION_26 = 260;
    private const string KEYMASTER = 'bbp_keymaster';
    private const string MODERATOR = 'bbp_moderator';
    private const string PARTICIPANT = 'bbp_participant';
    private const string SPECTATOR = 'bbp_spectator';
    private const string BLOCKED = 'bbp_blocked';
    private const array ROLES = [self::KEYMASTER, self::MODERATOR, self::PARTICIPANT, self::SPECTATOR, self::BLOCKED];
    /** What the import's map calls the groups that are none of BuddyPress's: those of Private Groups from here on, and one for spectators. */
    private const int PRIVATE_GROUPS = 1_000_000_000;
    private const int SPECTATORS = 1_900_000_000;
    /** Topics that are in no forum are in one here, which the map calls this. */
    private const string EXTRA_FORUM = 'forum-extra';
    /** The states of topics and replies that come along; spam and drafts do not. */
    private const array KEPT = ['publish', 'closed', 'pending', 'trash', 'private', 'future'];
    private const array OPTIONS = [
        'rpg_groups', 'rpg_topic_permissions',
        '_bbp_db_version', '_bbp_default_role', '_bbp_allow_global_access', '_bbp_super_sticky_topics', '_bbp_engagements_strategy', '_bbp_enable_subscriptions', '_bbp_enable_favorites', '_bbp_allow_forum_mods',
        '_bbp_root_slug', '_bbp_include_root', '_bbp_forum_slug', '_bbp_topic_slug', '_bbp_reply_slug', '_bbp_topic_tag_slug', '_bbp_user_slug',
    ];

    private int $version = 0;
    /** @var array<int, Forum>|null */
    private ?array $forums = null;
    /** @var list<list<int>>|null */
    private ?array $moderatorsGroups = null;
    /** Whether the plugin Private Groups kept some of the moderators out of a forum. */
    private bool $moderatorsOut = false;
    /** @var array<int, string|null> forum => where the group it belongs to has its pages */
    private array $groupAddresses = [];

    public function __construct(private readonly ThreadDetailsWriter $details)
    {
    }

    #[Override]
    public static function key(): string
    {
        return 'bbpress';
    }

    #[Override]
    public static function title(): string
    {
        return 'bbPress 2.2 and later';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingOfWebsite(['posts', 'postmeta', 'options', 'terms', 'term_taxonomy', 'term_relationships'], self::OPTIONS);
        if ($missing !== []) {
            return $missing;
        }
        $this->version = (int) $this->option('_bbp_db_version');
        return match (true) {
            $this->version === 0 => ["This WordPress has no bbPress. In a network of websites, give the prefix of the one with the forums (such as {$this->from->prefix}2_)."],
            $this->version < self::OLDEST_VERSION => ['These forums are from before bbPress 2.2, which changed how it keeps them. Update bbPress on the old website first, then import.'],
            default => [],
        };
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Group leaders and requests' => $this->leaders(...),
            'Invited members' => $this->invited(...),
            'Followed members' => $this->followed(...),
            'Forums' => $this->importForums(...),
            'Threads' => $this->topics(...),
            'Posts' => $this->posts(...),
            'Earlier versions of posts' => $this->revisions(...),
            'Likes' => $this->likes(...),
            'Conversations' => $this->messages(...),
            'Profile posts' => $this->updates(...),
            'Bans' => $this->bans(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched threads and forums' => $this->watches(...),
            'Bookmarks' => $this->favourites(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return [
            'Profile fields', 'Group leaders and requests', 'Invited members', 'Followed members', 'Earlier versions of posts', 'Likes', 'Conversations', 'Profile posts', 'Reserved names and domains',
            'Watched threads and forums', 'Bookmarks',
        ];
    }

    // Groups and members

    private function importGroups(): int
    {
        $created = 0;
        foreach ($this->has('groups', 'bp_groups') ? $this->source->select("SELECT * FROM {$this->table('bp_groups')} ORDER BY id") : [] as $row) {
            $id = (int) $row['id'];
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $group = $this->writer->group($id, self::decode(stripslashes((string) $row['name'])), access: match ((string) $row['status']) {
                'public' => GroupAccess::Open,
                'private' => GroupAccess::Request,
                default => GroupAccess::Private,
            });
            $this->writer->name(OldAddresses::GROUP, OldAddresses::name($this->page('groups') . '/' . $row['slug']), $group);
        }
        foreach ($this->privateGroups() as $number => $name) {
            $created += $this->map->get('group', self::PRIVATE_GROUPS + $number) === null ? 1 : 0;
            $this->writer->group(self::PRIVATE_GROUPS + $number, $name);
        }
        return $created;
    }

    /**
     * The groups of the plugin Private Groups, which administrators put members into.
     *
     * @return array<int, string> number => name
     */
    private function privateGroups(): array
    {
        $groups = [];
        foreach ($this->uses('bbp-private-groups') ? SerializedArray::nested($this->option('rpg_groups')) : [] as $key => $name) {
            if (preg_match('/^group(\d{1,6})$/', (string) $key, $m) === 1) {
                $groups[(int) $m[1]] = trim(self::decode(Value::string($name))) ?: "Group {$m[1]}";
            }
        }
        return $groups;
    }

    /** Those who could read but not write have a group here, as everybody with an account may write otherwise. */
    private function spectators(): int
    {
        return $this->map->get('group', self::SPECTATORS) ?? $this->writer->group(self::SPECTATORS, $this->moderation->phrase('moderation.import_spectators', []));
    }

    private function members(): int
    {
        [$count, $left, $renamed, $avatarsLeft] = [0, 0, 0, false];
        foreach ($this->batches('users', 'ID', $this->map->last('user'), '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['ID'], $rows);
            $meta = $this->metaOf($ids, [
                ...$this->avatarNames(), $this->from->prefix . 'capabilities', 'description', 'signature', 'locale', '_bbp_password', '_bbp_class', 'last_activity', 'private_group',
            ]);
            // When they wrote last; bbPress shows it on profiles, and only BuddyPress knows of later visits.
            $wrote = $this->source->intPairs(
                "SELECT post_author, MAX(CASE WHEN post_status <> 'future' THEN post_date_gmt END) FROM {$this->table('posts')} WHERE post_author IN (?) AND post_type IN ('topic', 'reply') AND post_status IN (?) GROUP BY post_author",
                [$ids, self::KEPT],
            );
            $groups = $this->groupsOf($ids, $meta);
            $count += $this->atomically(function () use ($rows, $meta, $wrote, $groups, &$left, &$renamed, &$avatarsLeft): int {
                $done = 0;
                foreach ($rows as $row) {
                    $id = (int) $row['ID'];
                    $own = $meta[$id] ?? [];
                    if (!array_key_exists($id, $wrote) && (!$this->belongs($own) || self::isGone($row))) {
                        $left++;
                        continue;
                    }
                    $member = $this->member($row, $own, $groups[$id] ?? [], self::time($wrote[$id] ?? null));
                    $renamed += mb_strtolower($this->writer->usernameOf($member)) !== mb_strtolower((string) $row['user_login']) ? 1 : 0;
                    $avatarsLeft = $avatarsLeft || ($this->from->path === '' && isset($own['simple_local_avatar']));
                    $done++;
                }
                return $done;
            });
        }
        $this->map->preload('user');
        if ($left > 0) {
            $this->report->count('accounts of the website that never had to do with the forum, left behind', $left);
        }
        if ($renamed > 0) {
            $this->report->note(($renamed === 1 ? '1 member' : "{$renamed} members") . ' signed in to the website with another name than the one the forum showed. Here they sign in with their e-mail address, or with the name members see.');
        }
        if ($avatarsLeft || ($this->from->path === '' && $this->parts !== [])) {
            $this->report->warn("Avatars were not imported: give WordPress's directory (--path) to bring them over.");
        }
        return $count;
    }

    /**
     * Whether an account had to do with the forum: bbPress gives everybody
     * who visits the website signed in a role, or it treats all as if they
     * had one.
     *
     * @param array<string, string> $meta
     */
    private function belongs(array $meta): bool
    {
        $roles = self::rolesIn($meta[$this->from->prefix . 'capabilities'] ?? '');
        return array_intersect($roles, self::ROLES) !== [] || ($roles !== [] && $this->autoRole() === 'dynamic');
    }

    /** What happens to somebody without a role in the forum: it is given, assumed, or stays missing (since bbPress 2.7). */
    private function autoRole(): string
    {
        return match ($this->options['_bbp_allow_global_access'] ?? '1') {
            '2' => 'none',
            '', '0' => 'dynamic',
            default => 'save',
        };
    }

    /**
     * What somebody may in the forum.
     *
     * @param array<string, string> $meta
     */
    private function roleOf(array $meta): string
    {
        $roles = self::rolesIn($meta[$this->from->prefix . 'capabilities'] ?? '');
        $own = array_find($roles, static fn (string $role): bool => in_array($role, self::ROLES, true));
        $usual = $this->option('_bbp_default_role', self::PARTICIPANT);
        return match (true) {
            $own !== null => $own,
            // Without a role they could read what guests read.
            $this->autoRole() === 'none' => self::SPECTATOR,
            in_array('administrator', $roles, true) => self::KEYMASTER,
            default => in_array($usual, self::ROLES, true) ? $usual : self::PARTICIPANT,
        };
    }

    /**
     * The groups here of these members' own groups.
     *
     * @param list<int> $users
     * @param array<int, array<string, string>> $meta
     * @return array<int, list<int>> member => groups
     */
    private function groupsOf(array $users, array $meta): array
    {
        $groups = [];
        foreach ($this->has('groups', 'bp_groups_members') ? $this->source->select(
            "SELECT user_id, group_id FROM {$this->table('bp_groups_members')} WHERE user_id IN (?) AND is_confirmed = 1 AND is_banned = 0 ORDER BY group_id",
            [$users],
        ) : [] as $row) {
            $groups[(int) $row['user_id']][] = $this->map->get('group', (int) $row['group_id']);
        }
        $private = $this->privateGroups();
        foreach ($private === [] ? [] : $meta as $user => $own) {
            // "group1", or "*group1*group2*"
            preg_match_all('/group(\d{1,6})/', $own['private_group'] ?? '', $numbers);
            foreach ($numbers[1] as $number) {
                $groups[$user][] = isset($private[(int) $number]) ? $this->map->get('group', self::PRIVATE_GROUPS + (int) $number) : null;
            }
        }
        return array_map(static fn (array $of): array => array_values(array_unique(array_filter($of, static fn (?int $group): bool => $group !== null))), $groups);
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, string> $meta
     * @param list<int> $groups
     * @param int $wroteAt when they last wrote in the forum
     */
    private function member(array $row, array $meta, array $groups, int $wroteAt): int
    {
        $oldId = (int) $row['ID'];
        $role = $this->roleOf($meta);
        $primary = match ($role) {
            self::KEYMASTER => SystemGroup::Administrator,
            self::MODERATOR => SystemGroup::Moderator,
            default => SystemGroup::Registered,
        };
        $password = isset($meta['_bbp_class']) ? self::earlierPassword($meta['_bbp_class'], $meta['_bbp_password'] ?? '') : LegacyPasswords::wordpress((string) $row['user_pass']);
        if ($password === '') {
            $this->report->count('members who must set a new password');
        }
        $registered = self::time($row['user_registered'] ?? null);
        $id = $this->writer->user(
            oldId: $oldId,
            username: self::shownName($row),
            email: (string) $row['user_email'],
            passwordHash: $password,
            primaryGroupId: $primary->value,
            groupIds: $role === self::SPECTATOR ? [...$groups, $this->spectators()] : $groups,
            createdAt: $registered,
            lastActivityAt: max($wroteAt, self::time($meta['last_activity'] ?? null)),
            state: self::isDeleted($row) ? 'disabled' : 'valid',
            // Only the plugin it belongs to showed it to others.
            signature: $this->uses('gd-bbpress-tools', 'gd-bbpress-toolbox') ? $this->markup()->markdown($meta['signature'] ?? '') : '',
            // Before 2.6, bbPress showed it to nobody.
            website: $this->version >= self::VERSION_26 ? self::decode($row['user_url'] ?? '') : '',
            locale: $this->writer->locale($meta['locale'] ?? $this->option('WPLANG')),
            avatarPath: $this->avatar($oldId, $meta),
            about: $this->markup()->plain($meta['description'] ?? '', lines: true),
        );
        $name = mb_strtolower((string) $row['user_nicename']);
        $this->writer->name('user', $name, $id);
        $this->writer->name(OldAddresses::MEMBER, OldAddresses::name($this->address('_bbp_user_slug', 'users') . '/' . $name), $id);
        if ($this->parts !== []) {
            $this->writer->name(OldAddresses::MEMBER, OldAddresses::name($this->page('members') . '/' . $name), $id);
        }
        return $id;
    }

    /**
     * The password of a forum that had moved to bbPress, for somebody who has
     * not signed in since: bbPress keeps it with how that forum had made it.
     */
    private static function earlierPassword(string $software, #[SensitiveParameter] string $stored): string
    {
        $kept = SerializedArray::nested($stored);
        [$hash, $salt, $name] = [Value::string($kept['hash'] ?? ''), Value::string($kept['salt'] ?? ''), Value::string($kept['username'] ?? '')];
        return match (true) {
            preg_match('/^\$(?:2[axy]|argon2id?|P)\$/', $hash) === 1 => $hash,
            $software === 'phpBB' => LegacyPasswords::forPhpbb($hash),
            // Made alike.
            in_array($software, ['MyBB', 'Invision'], true) && $salt !== '' => LegacyPasswords::mybb($salt, $hash),
            in_array($software, ['vBulletin', 'vBulletin3'], true) && $salt !== '' => LegacyPasswords::vbulletin($salt, $hash),
            $software === 'SMF' && $name !== '' => LegacyPasswords::smf($name, $hash),
            $software === 'XenForo' && $salt !== '' => LegacyPasswords::xenforo($salt, $hash),
            in_array($software, ['FluxBB', 'PunBB'], true) && preg_match('/^[0-9a-f]{40}$/i', $hash) === 1 => $salt !== '' ? LegacyPasswords::punbb($salt, $hash) : LegacyPasswords::sha1($hash),
            in_array($software, ['FluxBB', 'PunBB'], true) && preg_match('/^[0-9a-f]{32}$/i', $hash) === 1 => LegacyPasswords::md5($hash),
            default => '',
        };
    }

    // What BuddyPress knows about members

    /** Who leads BuddyPress's groups, and who waits for an answer; and what the groups are about, now that members can be named in it. */
    private function leaders(): int
    {
        if (!$this->has('groups', 'bp_groups_members')) {
            return 0;
        }
        $this->atomically(function (): void {
            foreach ($this->source->select("SELECT id, description FROM {$this->table('bp_groups')} ORDER BY id") as $row) {
                $group = $this->map->get('group', (int) $row['id']);
                if ($group !== null) {
                    $this->writer->groupDescription($group, $this->markup()->markdown(stripslashes((string) $row['description'])));
                }
            }
        });
        $leaders = (function (): Generator {
            foreach ($this->batches('bp_groups_members', 'id', 0, '(is_admin = 1 OR is_mod = 1) AND is_confirmed = 1 AND is_banned = 0') as $rows) {
                foreach ($rows as $row) {
                    yield [(int) $row['group_id'], (int) $row['user_id']];
                }
            }
        })();
        $waiting = (function (): Generator {
            // Up to BuddyPress 4 among the members, then in a table of their own.
            foreach ($this->batches('bp_groups_members', 'id', 0, 'is_confirmed = 0 AND is_banned = 0 AND (inviter_id = 0 OR invite_sent = 1)') as $rows) {
                foreach ($rows as $row) {
                    yield ['group' => (int) $row['group_id'], 'user' => (int) $row['user_id'], 'note' => self::shown($row['comments']), 'at' => self::time($row['date_modified']), 'invited' => (int) $row['inviter_id'] > 0];
                }
            }
            foreach ($this->hasTable('bp_invitations') ? $this->batches('bp_invitations', 'id', 0, "class = 'BP_Groups_Invitation_Manager' AND accepted = 0 AND user_id > 0 AND (type = 'request' OR invite_sent = 1)") : [] as $rows) {
                foreach ($rows as $row) {
                    yield ['group' => (int) $row['item_id'], 'user' => (int) $row['user_id'], 'note' => self::shown($row['content']), 'at' => self::time($row['date_modified']), 'invited' => $row['type'] !== 'request'];
                }
            }
        })();
        return $this->groupRoles($leaders, $waiting);
    }

    // Forums

    /**
     * @return array<int, Forum>
     */
    private function forums(): array
    {
        if ($this->forums !== null) {
            return $this->forums;
        }
        $rows = $this->source->keyed("SELECT ID, post_title, post_name, post_content, post_parent, menu_order, post_status, post_password FROM {$this->table('posts')} WHERE post_type = 'forum' AND post_status IN ('publish', 'private', 'hidden') ORDER BY ID");
        $meta = $this->postMeta(array_map(intval(...), array_keys($rows)), [
            '_bbp_forum_type', '_bbp_status', '_bbp_sticky_topics', '_bbp_moderator_id', '_bbp_group_ids', '_private_group', '_private_group_nonloggedin', '_members_access_role', 'groups-read', 'um_content_restriction',
            ...array_map(static fn (int $group): string => "_private_group_group{$group}", array_keys($this->privateGroups())),
        ]);
        $paid = $this->uses('paid-memberships-pro') && $this->hasTable('pmpro_memberships_pages') ? array_fill_keys($this->source->ints("SELECT DISTINCT page_id FROM {$this->table('pmpro_memberships_pages')}"), true) : [];
        $forums = [];
        foreach ($rows as $id => $row) {
            $own = $meta[$id] ?? [];
            $forums[(int) $id] = [
                'title' => $this->markup()->plain((string) $row['post_title']),
                'slug' => (string) $row['post_name'],
                'text' => $this->markup()->plain((string) $row['post_content']),
                'parent' => isset($rows[(int) $row['post_parent']]) ? (int) $row['post_parent'] : 0,
                'order' => (int) $row['menu_order'],
                'status' => (string) $row['post_status'],
                'category' => ($own['_bbp_forum_type'][0] ?? '') === 'category',
                'closed' => ($own['_bbp_status'][0] ?? '') === 'closed',
                'restricted' => (string) $row['post_password'] !== '' || isset($paid[(int) $id]) || $this->isKeptClosed($own),
                'groups' => self::numbers($own['_bbp_group_ids'][0] ?? ''),
                'meta' => $own,
            ];
        }
        return $this->forums = $forums;
    }

    /**
     * Whether another plugin lets only some people into a forum.
     *
     * @param array<string, list<string>> $meta
     */
    private function isKeptClosed(array $meta): bool
    {
        $rule = $this->uses('ultimate-member') ? SerializedArray::nested($meta['um_content_restriction'][0] ?? '') : [];
        return ($this->uses('members') && isset($meta['_members_access_role']))
            || ($this->uses('groups') && isset($meta['groups-read']))
            || (Value::bool($rule['_um_custom_access_settings'] ?? false) && Value::string($rule['_um_accessible'] ?? '1') !== '0');
    }

    /**
     * A forum and all above it, from the top.
     *
     * @return list<int>
     */
    private function way(int $forum): array
    {
        $forums = $this->forums();
        $way = [];
        for ($id = $forum; isset($forums[$id]) && !in_array($id, $way, true); $id = $forums[$id]['parent']) {
            $way[] = $id;
        }
        return array_reverse($way);
    }

    /**
     * BuddyPress's groups a forum belongs to: those the topmost one on the way to it names.
     *
     * @return list<int>
     */
    private function groupsAbove(int $forum): array
    {
        $forums = $this->forums();
        $top = array_find($this->way($forum), static fn (int $on): bool => $forums[$on]['groups'] !== []);
        return $top !== null ? $forums[$top]['groups'] : [];
    }

    private function importForums(): int
    {
        $this->writer->removeDefaultForums();
        $forums = $this->forums();
        $depth = array_map(fn (int $id): int => count($this->way($id)), array_combine(array_keys($forums), array_keys($forums)));
        $order = array_keys($forums);
        usort($order, static fn (int $a, int $b): int => [$depth[$a], $forums[$a]['order'], mb_strtolower($forums[$a]['title']), $a] <=> [$depth[$b], $forums[$b]['order'], mb_strtolower($forums[$b]['title']), $b]);
        $used = $this->source->intPairs("SELECT post_parent, COUNT(*) FROM {$this->table('posts')} WHERE post_type = 'topic' AND post_status IN (?) GROUP BY post_parent", [self::KEPT]);
        $access = $this->noMoreThanBefore(
            array_map($this->access(...), array_combine($order, $order)),
            array_map(static fn (array $forum): array => ['name' => $forum['title'], 'parent' => $forum['parent'], 'threads' => !$forum['category']], $forums),
            $this->kindsOfMembers(),
        );
        $created = $this->atomically(function () use ($order, $forums, $depth, $used, $access): int {
            $created = 0;
            foreach ($order as $place => $id) {
                if ($this->map->get('forum', $id) !== null) {
                    continue;
                }
                $forum = $forums[$id];
                $node = $this->writer->node(
                    oldId: $id,
                    type: $forum['category'] && $depth[$id] === 1 && !isset($used[$id]) ? 'category' : 'forum',
                    title: $forum['title'],
                    parentId: $this->map->get('forum', $forum['parent']) ?? 0,
                    displayOrder: ($place + 1) * 10,
                    description: $forum['text'],
                    // Nobody writes in a closed forum, or in one below it.
                    allowPosting: !$forum['category'] && !array_any($this->way($id), static fn (int $above): bool => $forums[$above]['closed']),
                );
                $this->writer->nodeAccess($node, $access[$id]);
                $created++;
            }
            return $created;
        });
        $this->map->preload('forum');
        $this->forumNames();
        $this->reportForums();
        return $created;
    }

    /** The addresses of forums, which hold the names of those above them, too. */
    private function forumNames(): void
    {
        $forums = $this->forums();
        $names = [];
        foreach (array_keys($forums) as $id) {
            $node = $this->map->get('forum', $id);
            if ($node === null) {
                continue;
            }
            $path = implode('/', array_map(static fn (int $on): string => $forums[$on]['slug'], $this->way($id)));
            $names[OldAddresses::name($this->address('_bbp_forum_slug', 'forum') . '/' . $path)] = $node;
            $group = $forums[$id]['groups'] !== [] ? $this->groupAddress($id) : null;
            if ($group !== null) {
                $names[OldAddresses::name("{$group}/forum")] ??= $node;
            }
        }
        $this->writer->names(OldAddresses::FORUM, $names);
        $this->writer->name(OldAddresses::POSTS, OldAddresses::name($this->address('_bbp_reply_slug', 'reply')), 0);
    }

    /** The team of single forums, what other plugins may have kept closed, and what became of forums only the team sees now. */
    private function reportForums(): void
    {
        $forums = $this->forums();
        $moderated = [];
        foreach ($this->isOn('_bbp_allow_forum_mods') ? $forums : [] as $forum) {
            foreach ($forum['meta']['_bbp_moderator_id'] ?? [] as $member) {
                $user = $this->user($member);
                if ($user > 0) {
                    $moderated[$forum['title']][] = $this->writer->usernameOf($user);
                }
            }
        }
        if ($moderated !== []) {
            $this->report->note('Moderators of single forums were not carried over: give them, or a group of theirs, moderation permissions there: ' . self::forumGroups($moderated) . '.');
        }
        if (isset($this->parts['groups']) && array_any($forums, static fn (array $forum): bool => $forum['groups'] !== [])) {
            $this->report->note("Administrators and moderators of BuddyPress's groups could moderate their group's forum. They lead the group here, but moderate nothing: give the group they should be in moderation permissions there.");
        }
        $closed = array_filter($forums, static fn (array $forum): bool => $forum['restricted']);
        if ($this->moderatorsOut) {
            $this->report->note('The plugin Private Groups kept some moderators out of some forums. Here moderators are one group, which does not see those forums: look through its permissions.');
        }
        if ($closed !== []) {
            $this->report->warn('Another plugin, or a password, let only some people into these forums. Here only the team sees them until you say who else may: ' . implode(', ', array_column($closed, 'title')) . '.');
        }
        $this->reportGatekeepers();
    }

    /**
     * Who may read and write in a forum: groups here => what they may.
     *
     * @return array<int, ForumAccess>
     */
    private function access(int $id): array
    {
        $forums = $this->forums();
        $way = $this->way($id);
        $statuses = array_map(static fn (int $on): string => $forums[$on]['status'], $way);
        [$none, $all, $reads] = [ForumAccess::none(), ForumAccess::all(), new ForumAccess(view: true, read: true, start: false, reply: false)];
        [$guests, $members] = [SystemGroup::Guest->value, SystemGroup::Registered->value];
        $nobody = [$guests => $none, $members => $none, SystemGroup::Moderator->value => $all] + $this->spectating($none);
        if (array_any($way, static fn (int $on): bool => $forums[$on]['restricted'])) {
            return $nobody;
        }
        $groups = $this->groupsAbove($id);
        $access = match (true) {
            in_array('hidden', $statuses, true), $groups !== [] && in_array('private', $statuses, true) => $nobody,
            in_array('private', $statuses, true) => [$members => $all] + $nobody,
            default => [$guests => $reads, $members => $groups !== [] && isset($this->parts['groups']) ? $reads : $all] + $this->spectating($reads) + $nobody,
        };
        foreach (isset($this->parts['groups']) ? $this->map->many('group', $groups) : [] as $group) {
            // Its members write in it; the others may join it, or ask to.
            $access[$group] = $all;
        }
        foreach ($way as $on) {
            $access = $this->amongPrivateGroups($forums[$on]['meta'], $access, $nobody);
        }
        return $access;
    }

    /**
     * What spectators may, where there are any. They write nowhere, whatever
     * groups they are in.
     *
     * @return array<int, ForumAccess>
     */
    private function spectating(ForumAccess $may): array
    {
        $spectators = $this->map->get('group', self::SPECTATORS);
        return $spectators === null ? [] : [$spectators => $may->refusing(ForumRight::Start)->refusing(ForumRight::Reply)];
    }

    /**
     * The groups of Private Groups that each moderator is in. One who is in
     * none sees every forum, and any other only those of their groups.
     *
     * @return list<list<int>>
     */
    private function moderatorsGroups(): array
    {
        if ($this->moderatorsGroups === null) {
            $this->moderatorsGroups = [];
            foreach ($this->batches('usermeta', 'umeta_id', 0, 'meta_key = ? AND meta_value LIKE ?', [$this->from->prefix . 'capabilities', '%"' . self::MODERATOR . '"%']) as $rows) {
                foreach ($this->metaOf(array_map(static fn (array $row): int => (int) $row['user_id'], $rows), ['private_group']) as $meta) {
                    preg_match_all('/group(\d{1,6})/', $meta['private_group'] ?? '', $m);
                    $this->moderatorsGroups[] = array_map(intval(...), $m[1]);
                }
            }
        }
        return $this->moderatorsGroups;
    }

    /**
     * What is left of it where the plugin Private Groups lets only its
     * groups into a forum.
     *
     * @param array<string, list<string>> $meta
     * @param array<int, ForumAccess> $access
     * @param array<int, ForumAccess> $nobody
     * @return array<int, ForumAccess>
     */
    private function amongPrivateGroups(array $meta, array $access, array $nobody): array
    {
        $known = $this->privateGroups();
        preg_match_all('/group(\d{1,6})/', implode(' ', $meta['_private_group'] ?? []), $m);
        $allowed = array_values(array_filter(array_unique(array_map(intval(...), $m[1])), static fn (int $number): bool => isset($known[$number])));
        if ($known === [] || ($meta['_private_group'] ?? []) === []) {
            return $access;
        }
        $everybody = $access[SystemGroup::Registered->value];
        $left = $nobody;
        // The moderators are one group here: they see the forum if each of them did.
        if (array_any($this->moderatorsGroups(), static fn (array $groups): bool => $groups !== [] && array_intersect($groups, $allowed) === [])) {
            $left[SystemGroup::Moderator->value] = ForumAccess::none();
            $this->moderatorsOut = true;
        }
        if (($meta['_private_group_nonloggedin'][0] ?? '') !== '') {
            $left[SystemGroup::Guest->value] = $access[SystemGroup::Guest->value];
        }
        $single = Value::bool(SerializedArray::nested($this->option('rpg_topic_permissions'))['activate'] ?? false);
        foreach ($allowed as $number) {
            $group = $this->map->get('group', self::PRIVATE_GROUPS + $number);
            if ($group === null || !$everybody->view) {
                continue;
            }
            $may = (int) ($single ? $meta["_private_group_group{$number}"][0] ?? 4 : 4);
            $left[$group] = new ForumAccess(
                view: true,
                read: true,
                // 1: only read; 2: only start; 3: only reply; 4: both; 5: one's own topics alone.
                others: $may !== 5,
                start: $everybody->start === true && in_array($may, [2, 4, 5], true),
                reply: $everybody->reply === true && in_array($may, [3, 4, 5], true),
            );
        }
        return $left;
    }

    /**
     * Those who could do less than registered members: spectators, with the groups they were in.
     *
     * @return Generator<int, array{list<int>, int}>
     */
    private function kindsOfMembers(): Generator
    {
        $spectators = $this->map->get('group', self::SPECTATORS);
        // Those who are none by a role of theirs, but for want of one, count as well.
        [$kinds, $others] = [$spectators !== null ? [(string) $spectators => 1] : [], 0];
        foreach ($spectators === null ? [] : $this->batches('usermeta', 'umeta_id', 0, 'meta_key = ?', [$this->from->prefix . 'capabilities'], 1000) as $rows) {
            $meta = [];
            foreach ($rows as $row) {
                $user = (int) $row['user_id'];
                if ($this->user($user) > 0) {
                    $meta[$user] = [$this->from->prefix . 'capabilities' => (string) $row['meta_value']];
                }
            }
            $less = array_filter($meta, fn (array $own): bool => $this->roleOf($own) === self::SPECTATOR);
            $others += count($meta) - count($less);
            $groups = $less === [] ? [] : $this->groupsOf(array_keys($less), $this->metaOf(array_keys($less), ['private_group']));
            foreach (array_keys($less) as $user) {
                $key = implode(',', [$spectators, ...$groups[$user] ?? []]);
                $kinds[$key] = ($kinds[$key] ?? 0) + 1;
            }
        }
        foreach ($kinds as $groups => $members) {
            yield [array_map(intval(...), explode(',', (string) $groups)), $members];
        }
        yield [[SystemGroup::Registered->value], max(1, $others)];
    }

    /** Topics can be in no forum; they are in one here, where everybody may what they may in any open one. */
    private function extraForum(): int
    {
        $existing = $this->map->get(self::EXTRA_FORUM, 1);
        if ($existing !== null) {
            return $existing;
        }
        $title = $this->moderation->phrase('moderation.import_no_forum', []);
        $node = $this->writer->node(oldId: 1, type: 'forum', title: $title, parentId: 0, displayOrder: 1_000_000, mapAs: self::EXTRA_FORUM);
        $reads = new ForumAccess(view: true, read: true, start: false, reply: false);
        $this->writer->nodeAccess($node, [SystemGroup::Guest->value => $reads, SystemGroup::Registered->value => ForumAccess::all(), SystemGroup::Moderator->value => ForumAccess::all()] + $this->spectating($reads));
        $this->report->note("Topics that were in no forum are in the forum \"{$title}\".");
        return $node;
    }

    // Topics and replies

    private function topics(): int
    {
        $spam = (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('posts')} WHERE post_type IN ('topic', 'reply') AND post_status = 'spam'");
        if ($spam > 0) {
            $this->report->count('topics and replies marked as spam, left behind', $spam);
        }
        $sticky = [];
        foreach ($this->forums() as $forum) {
            $sticky += array_fill_keys(self::numbers($forum['meta']['_bbp_sticky_topics'][0] ?? ''), true);
        }
        $everywhere = array_fill_keys(self::numbers($this->option('_bbp_super_sticky_topics')), true);
        $count = 0;
        foreach ($this->batches('posts', 'ID', $this->map->last('thread'), "post_type = 'topic' AND post_status IN (?)", [self::KEPT], 250) as $rows) {
            $rows = array_values(array_filter($rows, fn (array $row): bool => match (true) {
                (int) $row['post_parent'] !== 0 && $this->map->get('forum', (int) $row['post_parent']) === null => $this->isLost('threads in forums that no longer exist'),
                // One an earlier run planned may have been published since.
                default => $row['post_status'] !== 'future' || $this->map->get('scheduled', (int) $row['ID']) === null,
            }));
            $ids = array_map(static fn (array $row): int => (int) $row['ID'], $rows);
            $meta = $this->postMeta($ids, ['_bbp_anonymous_name', '_bbp_topic_is_private', '_wp_trash_meta_status', '_wp_trash_meta_time', '_bbp_author_ip']);
            $tags = $this->tagsOf($ids);
            $later = array_values(array_filter($rows, $this->isPlanned(...)));
            $files = $this->files($later, planned: true);
            $count += $this->atomically(function () use ($rows, $meta, $tags, $files, $sticky, $everywhere): int {
                $names = [];
                foreach ($rows as $row) {
                    $id = (int) $row['ID'];
                    if ($this->isPlanned($row)) {
                        $this->planned($row, $meta[$id] ?? [], array_values($tags[$id] ?? []), $files[$id] ?? []);
                        continue;
                    }
                    $thread = $this->topic($row, $meta[$id] ?? [], isset($sticky[$id]) || isset($everywhere[$id]));
                    if (isset($everywhere[$id])) {
                        $this->writer->announce($thread, 0, $this->at($row));
                    }
                    if (isset($tags[$id])) {
                        $this->writer->tags($thread, $this->user($row['post_author']), array_values($tags[$id]), $this->at($row));
                    }
                    foreach ((string) $row['post_name'] !== '' && $row['post_status'] !== 'trash' ? $this->topicAddresses($row) : [] as $name) {
                        $names[$name] = $thread;
                    }
                }
                $this->writer->names(OldAddresses::THREAD, $names);
                return count($rows);
            });
        }
        $this->tagNames();
        $planned = $this->map->count('scheduled');
        if ($planned > 0) {
            $this->report->note(($planned === 1 ? '1 topic to be published later is a scheduled thread' : "{$planned} topics to be published later are scheduled threads") . ' here (/scheduled-threads), which cron publishes at that time.');
        }
        return $count;
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, list<string>> $meta
     */
    private function topic(array $row, array $meta, bool $sticky): int
    {
        $id = (int) $row['ID'];
        $user = $this->user($row['post_author']);
        $private = self::isPrivate($row, $meta, '_bbp_topic_is_private');
        $status = (string) $row['post_status'];
        $thread = $this->writer->thread(
            oldId: $id,
            nodeId: (int) $row['post_parent'] === 0 ? $this->extraForum() : (int) $this->map->get('forum', (int) $row['post_parent']),
            userId: $user,
            username: $this->nameOf($user, $meta['_bbp_anonymous_name'][0] ?? ''),
            title: self::decode(strip_tags((string) $row['post_title'])),
            createdAt: $this->at($row),
            sticky: $sticky,
            locked: ($status === 'trash' ? $meta['_wp_trash_meta_status'][0] ?? '' : $status) === 'closed',
            state: match (true) {
                $private, $status === 'trash' => 'deleted',
                $status === 'pending' => 'moderated',
                default => 'visible',
            },
        );
        if ($private || $status === 'trash') {
            $this->removed('thread', $thread, $private, (int) ($meta['_wp_trash_meta_time'][0] ?? 0) ?: $this->at($row));
        }
        return $thread;
    }

    /**
     * Whether only its author and the team could read it. WordPress knows
     * private posts and passwords, and plugins private replies; here only
     * the team sees what is deleted.
     *
     * @param array<string, scalar|null> $row
     * @param array<string, list<string>> $meta
     */
    private static function isPrivate(array $row, array $meta, string $mark): bool
    {
        return $row['post_status'] === 'private' || (string) $row['post_password'] !== '' || ($meta[$mark][0] ?? '') === '1';
    }

    private function removed(string $kind, int $id, bool $private, int $at): void
    {
        $this->writer->deletion($kind, $id, 0, $at, $private ? $this->moderation->phrase('moderation.import_private', []) : '');
        if ($private) {
            $this->report->count("private {$kind}s, which only the team sees now (they are deleted here)");
        }
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function isPlanned(array $row): bool
    {
        return $row['post_status'] === 'future' && $this->at($row) > $this->writer->now();
    }

    /**
     * A topic WordPress was to publish later.
     *
     * @param array<string, scalar|null> $row
     * @param array<string, list<string>> $meta
     * @param list<string> $tags
     * @param array<string, int> $files
     */
    private function planned(array $row, array $meta, array $tags, array $files): void
    {
        $id = (int) $row['ID'];
        $user = $this->user($row['post_author']);
        if ($user === 0) {
            $this->report->count('topics somebody who is gone was to publish later, left out');
            return;
        }
        $this->writer->scheduledThread(
            oldId: $id,
            nodeId: (int) $row['post_parent'] === 0 ? $this->extraForum() : (int) $this->map->get('forum', (int) $row['post_parent']),
            userId: $user,
            title: self::decode(strip_tags((string) $row['post_title'])),
            message: $this->markup()->markdown((string) $row['post_content'], $files),
            publishAt: $this->at($row),
            attachmentKey: $files === [] ? '' : self::pending($id, planned: true),
            tags: $tags,
            ip: self::ip($meta['_bbp_author_ip'][0] ?? null),
        );
    }

    /**
     * The tags of topics as members read them.
     *
     * @param list<int> $topics
     * @return array<int, array<string, string>> topic => what stands in addresses => tag
     */
    private function tagsOf(array $topics): array
    {
        $tags = [];
        foreach ($topics === [] ? [] : $this->source->select(
            "SELECT r.object_id, t.name, t.slug FROM {$this->table('term_relationships')} r INNER JOIN {$this->table('term_taxonomy')} x ON x.term_taxonomy_id = r.term_taxonomy_id
             INNER JOIN {$this->table('terms')} t ON t.term_id = x.term_id WHERE x.taxonomy = 'topic-tag' AND r.object_id IN (?) ORDER BY t.term_id",
            [$topics],
        ) as $row) {
            $tags[(int) $row['object_id']][(string) $row['slug']] = self::decode($row['name']);
        }
        return $tags;
    }

    /** The addresses of tags, which hold a name of their own. */
    private function tagNames(): void
    {
        $names = [];
        foreach ($this->source->select("SELECT t.name, t.slug FROM {$this->table('terms')} t INNER JOIN {$this->table('term_taxonomy')} x ON x.term_id = t.term_id WHERE x.taxonomy = 'topic-tag'") as $row) {
            $tag = $this->writer->tagId(self::decode($row['name']));
            if ($tag !== null) {
                $names[OldAddresses::name($this->address('_bbp_topic_tag_slug', 'topic-tag') . '/' . $row['slug'])] = $tag;
            }
        }
        $this->writer->names(OldAddresses::TAG, $names);
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->batches('posts', 'ID', $this->map->last('post'), "post_type IN ('topic', 'reply') AND post_status IN (?)", [self::KEPT], 250) as $rows) {
            $topics = array_values(array_unique(array_map(self::topicOf(...), $rows)));
            $threads = $this->map->many('thread', $topics);
            $rows = array_values(array_filter($rows, fn (array $row): bool => match (true) {
                isset($threads[self::topicOf($row)]) => true,
                $row['post_type'] === 'reply' => $this->isLost('posts of threads that were not imported'),
                // A topic that waits to be published, or was left out and counted.
                default => false,
            }));
            $begun = [];
            foreach ($this->source->select("SELECT ID, post_date, post_date_gmt FROM {$this->table('posts')} WHERE ID IN (?)", [$topics]) as $row) {
                $begun[(int) $row['ID']] = $this->at($row);
            }
            $meta = $this->postMeta(array_map(static fn (array $row): int => (int) $row['ID'], $rows), ['_bbp_anonymous_name', '_bbp_author_ip', '_bbp_reply_is_private', '_bbp_revision_log', '_wp_trash_meta_time']);
            // Replies that went to the trash with their topic come back with it.
            $with = [];
            foreach ($this->postMeta($topics, ['_bbp_pre_trashed_replies']) as $of) {
                $with += array_fill_keys(self::numbers($of['_bbp_pre_trashed_replies'][0] ?? ''), true);
            }
            $edits = $this->edits($meta);
            $files = $this->files($rows);
            $count += $this->atomically(function () use ($rows, $threads, $begun, $meta, $with, $edits, $files): int {
                foreach ($rows as $row) {
                    $id = (int) $row['ID'];
                    $topic = self::topicOf($row);
                    $this->post($row, $meta[$id] ?? [], $threads[$topic], $begun[$topic] ?? 0, isset($with[$id]), $edits[$id] ?? [], $files[$id] ?? []);
                }
                return count($rows);
            });
        }
        return $count;
    }

    /**
     * @param array<string, scalar|null> $row a topic or reply
     */
    private static function topicOf(array $row): int
    {
        return (int) ($row['post_type'] === 'topic' ? $row['ID'] : $row['post_parent']);
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, list<string>> $meta
     * @param list<array{user: int, at: int}> $edits
     * @param array<string, int> $files
     */
    private function post(array $row, array $meta, int $thread, int $begun, bool $withTopic, array $edits, array $files): void
    {
        $id = (int) $row['ID'];
        $user = $this->user($row['post_author']);
        $opens = $row['post_type'] === 'topic';
        $private = !$opens && self::isPrivate($row, $meta, '_bbp_reply_is_private');
        $at = $this->at($row);
        // A topic merged into a later one is a reply there, and still comes after its first post.
        $at = $opens || $at > $begun || ($at === $begun && $id > (int) $row['post_parent']) ? $at : $begun + 1;
        $last = $edits[array_key_last($edits) ?? 0] ?? ['user' => 0, 'at' => 0];
        $post = $this->writer->post(
            oldId: $id,
            threadId: $thread,
            userId: $user,
            username: $this->nameOf($user, $meta['_bbp_anonymous_name'][0] ?? ''),
            createdAt: $at,
            message: $this->markup()->markdown((string) $row['post_content'], $files),
            attachments: $this->writer->pendingAttachments(self::pending($id)),
            state: match (true) {
                // Of a topic that waits or is deleted, the thread says so.
                $opens => 'visible',
                $private, $row['post_status'] === 'trash' && !$withTopic => 'deleted',
                $row['post_status'] === 'pending' => 'moderated',
                default => 'visible',
            },
            editCount: count($edits),
            lastEditAt: $last['at'],
            lastEditUserId: $last['user'],
            ip: self::ip($meta['_bbp_author_ip'][0] ?? null),
        );
        if ($private || (!$opens && $row['post_status'] === 'trash' && !$withTopic)) {
            $this->removed('post', $post, $private, (int) ($meta['_wp_trash_meta_time'][0] ?? 0) ?: $at);
        }
    }

    /**
     * The edits that posts name below their text: bbPress logs those whose
     * author did not decide otherwise.
     *
     * @param array<int, array<string, list<string>>> $meta
     * @return array<int, list<array{user: int, at: int}>> post => its edits, oldest first
     */
    private function edits(array $meta): array
    {
        $logs = array_filter(array_map(static fn (array $of): array => SerializedArray::nested($of['_bbp_revision_log'][0] ?? ''), $meta));
        $numbers = array_values(array_unique(array_map(intval(...), array_merge(...array_map(array_keys(...), array_values($logs))))));
        $when = [];
        foreach ($numbers === [] ? [] : $this->source->select("SELECT ID, post_date, post_date_gmt FROM {$this->table('posts')} WHERE ID IN (?)", [$numbers]) as $row) {
            $when[(int) $row['ID']] = $this->at($row);
        }
        $edits = [];
        foreach ($logs as $post => $log) {
            foreach ($log as $number => $edit) {
                if (isset($when[$number])) {
                    $edits[$post][] = ['user' => $this->user(Value::int(Value::array($edit)['author'] ?? 0)), 'at' => $when[$number]];
                }
            }
            if (isset($edits[$post])) {
                usort($edits[$post], static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            }
        }
        return $edits;
    }

    /**
     * What posts said before they were edited. WordPress keeps each text
     * from when it was saved, so the last one is the post as it is.
     */
    private function revisions(): int
    {
        $count = 0;
        $before = null;
        $own = "post_type = 'revision' AND post_parent IN (SELECT ID FROM {$this->table('posts')} WHERE post_type IN ('topic', 'reply'))";
        foreach ($this->pairs('posts', 'post_parent', 'ID', 'ID, post_parent, post_author, post_date, post_date_gmt, post_name, post_content', 250, $own) as $rows) {
            $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['post_parent'], $rows)));
            $posts = $this->map->many('post', $ids);
            $count += $this->atomically(function () use ($rows, $posts, &$before): int {
                $done = 0;
                foreach ($rows as $row) {
                    $of = (int) $row['post_parent'];
                    // Texts somebody had not saved yet are no version.
                    if (!isset($posts[$of]) || str_contains((string) $row['post_name'], 'autosave')) {
                        continue;
                    }
                    if ($before !== null && $before['of'] === $of && $before['text'] !== $row['post_content']) {
                        $done += $this->revision($posts[$of], $before, $this->at($row));
                    }
                    $before = ['id' => (int) $row['ID'], 'of' => $of, 'user' => $row['post_author'], 'at' => $this->at($row), 'text' => (string) $row['post_content']];
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * @param array{id: int, of: int, user: int|float|string|bool|null, at: int, text: string} $was
     */
    private function revision(int $post, array $was, int $replacedAt): int
    {
        if ($this->map->get('revision', $was['id']) !== null) {
            return 0;
        }
        $user = $this->user($was['user']);
        $this->map->set('revision', $was['id'], $this->details->revision($post, $this->markup()->markdown($was['text']), $user, $this->nameOf($user), $was['at'], max($was['at'], $replacedAt)));
        return 1;
    }

    /** Likes of the plugin WP ULike. */
    private function likes(): int
    {
        $like = $this->writer->likeReaction();
        if ($like === null || !$this->uses('wp-ulike', 'wp-ulike-pro') || !$this->hasTable('ulike_forums')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('ulike_forums', 'id', 0, "status = 'like'") as $rows) {
            $posts = $this->map->many('post', array_values(array_unique(array_map(static fn (array $row): int => (int) $row['topic_id'], $rows))));
            $count += $this->atomically(function () use ($rows, $posts, $like): int {
                $done = 0;
                foreach ($rows as $row) {
                    // Guests have a number made of their address.
                    $user = preg_match('/^\d{1,10}$/', (string) $row['user_id']) === 1 ? $this->user($row['user_id']) : 0;
                    $post = $posts[(int) $row['topic_id']] ?? null;
                    $done += $user > 0 && $post !== null && $this->writer->reaction($post, $user, $like, $this->local($row['date_time'])) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    // Texts and files

    #[Override]
    protected function codes(): ?Closure
    {
        return array_any($this->plugins, static fn (string $plugin): bool => preg_match('/^gd-bbpress-tool|bbcode/i', $plugin) === 1) ? CodesInHtml::asHtml(...) : null;
    }

    /** The key under which the files of a text wait until it is written, or until the board publishes it. */
    private static function pending(int $post, bool $planned = false): string
    {
        // Those of the import are removed at its end, if nothing took them.
        return ($planned ? 'bbpress-scheduled-' : 'import:bbpress:') . $post;
    }

    /**
     * Copies the files of posts into the board: those attached to them, and
     * the website's own images they show.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param bool $planned whether they are topics to be published later
     * @return array<int, array<string, int>> post => a file as WordPressMarkup::files() names it => attachment here
     */
    private function files(array $rows, bool $planned = false): array
    {
        if ($rows === []) {
            return [];
        }
        $attached = [];
        $numbers = [];
        foreach ($this->source->select("SELECT ID, post_parent FROM {$this->table('posts')} WHERE post_type = 'attachment' AND post_parent IN (?) ORDER BY ID", [array_map(static fn (array $row): int => (int) $row['ID'], $rows)]) as $file) {
            $attached[(int) $file['post_parent']][] = $numbers[] = (int) $file['ID'];
        }
        $paths = $this->attachedFiles($numbers);
        $files = [];
        foreach ($rows as $row) {
            $id = (int) $row['ID'];
            $own = array_values(array_filter(array_map(static fn (int $file): string => $paths[$file] ?? '', $attached[$id] ?? [])));
            $files[$id] = $this->filesIn((string) $row['post_content'], $own, self::pending($id, $planned), $this->user($row['post_author']), $this->at($row));
        }
        return array_filter($files);
    }

    // What the team decided

    /** Blocked members, and spammers of whom something came along. */
    private function bans(): int
    {
        $count = 0;
        foreach ($this->batches('usermeta', 'umeta_id', 0, 'meta_key = ? AND meta_value LIKE ?', [$this->from->prefix . 'capabilities', '%"' . self::BLOCKED . '"%']) as $rows) {
            foreach ($rows as $row) {
                $user = $this->user($row['user_id']);
                $count += $user > 0 && $this->roleOf([$this->from->prefix . 'capabilities' => (string) $row['meta_value']]) === self::BLOCKED && $this->writer->ban($user, '', 0, 0) ? 1 : 0;
            }
        }
        return $count + $this->spammers();
    }

    // What members keep an eye on

    /** Topics, forums and tags members had e-mails about. */
    private function watches(): int
    {
        if (!$this->isOn('_bbp_enable_subscriptions')) {
            return 0;
        }
        $count = 0;
        foreach ($this->engagements('_bbp_subscription', ['_bbp_subscriptions', '_bbp_forum_subscriptions']) as $rows) {
            $threads = $this->map->many('thread', array_values(array_unique(array_column($rows, 'post'))));
            $silent = $this->withoutMail(array_values(array_unique(array_column($rows, 'user'))));
            $count += $this->atomically(function () use ($rows, $threads, $silent): int {
                $done = 0;
                foreach ($rows as ['user' => $member, 'post' => $post]) {
                    $user = $this->user($member);
                    $thread = $threads[$post] ?? null;
                    $forum = $thread === null ? $this->map->get('forum', $post) : null;
                    if ($user === 0 || ($thread === null && $forum === null)) {
                        continue;
                    }
                    if ($thread !== null) {
                        $this->writer->watchThread($user, $thread, !isset($silent[$member]['topic']));
                    } elseif ($forum !== null) {
                        $this->writer->watchNode($user, $forum, !isset($silent[$member]['forum']));
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count + $this->watchedTags();
    }

    /** Tags members follow, since bbPress 2.7. */
    private function watchedTags(): int
    {
        if (!$this->hasTable('termmeta')) {
            return 0;
        }
        $names = $this->source->pairs("SELECT t.term_id, t.name FROM {$this->table('terms')} t INNER JOIN {$this->table('term_taxonomy')} x ON x.term_id = t.term_id WHERE x.taxonomy = 'topic-tag'");
        $count = 0;
        foreach ($this->batches('termmeta', 'meta_id', 0, "meta_key = '_bbp_subscription'") as $rows) {
            $count += $this->atomically(function () use ($rows, $names): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user($row['meta_value']);
                    $name = $names[(int) $row['term_id']] ?? null;
                    $done += $user > 0 && is_string($name) && $this->writer->watchTag($user, self::decode($name), $this->writer->now()) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Topics members had marked as favourites. */
    private function favourites(): int
    {
        $this->leftBehind();
        if (!$this->isOn('_bbp_enable_favorites')) {
            return 0;
        }
        $count = 0;
        foreach ($this->engagements('_bbp_favorite', ['_bbp_favorites']) as $rows) {
            $threads = $this->map->many('thread', array_values(array_unique(array_column($rows, 'post'))));
            $count += $this->atomically(function () use ($rows, $threads): int {
                $done = 0;
                foreach ($rows as ['user' => $member, 'post' => $post]) {
                    $user = $this->user($member);
                    if ($user > 0 && isset($threads[$post])) {
                        $this->writer->bookmarkThread($user, $threads[$post], $this->writer->now());
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * What members subscribed to, or marked as a favourite. bbPress 2.6 keeps
     * it with the topic or forum, or, where administrators chose so, as terms
     * or with the member; and with the member it was before.
     *
     * @param list<string> $lists how it is called with the member, after the website's prefix
     * @return Generator<int, list<array{user: int, post: int}>>
     */
    private function engagements(string $kind, array $lists): Generator
    {
        $kept = $this->version >= self::VERSION_26 ? $this->option('_bbp_engagements_strategy', 'meta') : 'user';
        // A forum that was updated keeps the old lists until somebody has them converted.
        if ($kept === 'meta' && $this->source->scalar("SELECT 1 FROM {$this->table('postmeta')} WHERE meta_key = ? LIMIT 1", [$kind]) === null) {
            $kept = 'user';
        }
        if ($kept === 'meta') {
            foreach ($this->batches('postmeta', 'meta_id', 0, 'meta_key = ?', [$kind], 1000) as $rows) {
                yield array_map(static fn (array $row): array => ['user' => (int) $row['meta_value'], 'post' => (int) $row['post_id']], $rows);
            }
            return;
        }
        if ($kept === 'term') {
            foreach ($this->source->select("SELECT x.term_taxonomy_id, t.slug FROM {$this->table('terms')} t INNER JOIN {$this->table('term_taxonomy')} x ON x.term_id = t.term_id WHERE x.taxonomy = ? ORDER BY x.term_taxonomy_id", ["{$kind}_post"]) as $term) {
                $user = preg_match('/_user_id_(\d+)$/', (string) $term['slug'], $m) === 1 ? (int) $m[1] : 0;
                yield array_map(static fn (int $post): array => ['user' => $user, 'post' => $post], $this->source->ints("SELECT object_id FROM {$this->table('term_relationships')} WHERE term_taxonomy_id = ? ORDER BY object_id", [(int) $term['term_taxonomy_id']]));
            }
            return;
        }
        foreach ($this->batches('usermeta', 'umeta_id', 0, 'meta_key IN (?)', [array_map(fn (string $list): string => $this->from->prefix . $list, $lists)]) as $rows) {
            $pairs = [];
            foreach ($rows as $row) {
                foreach (self::numbers((string) $row['meta_value']) as $post) {
                    $pairs[] = ['user' => (int) $row['user_id'], 'post' => $post];
                }
            }
            yield $pairs;
        }
    }

    /**
     * Members who wanted no e-mails about what they subscribed to (since bbPress 2.7).
     *
     * @param list<int> $users
     * @return array<int, array<string, true>> member => "topic", "forum"
     */
    private function withoutMail(array $users): array
    {
        $silent = [];
        foreach ($this->metaOf($users, ['_bbp_notification_preferences']) as $user => $meta) {
            foreach (SerializedArray::nested($meta['_bbp_notification_preferences'] ?? '') as $type => $wanted) {
                if ($wanted === false && preg_match('/^subscriptions:post:(topic|forum)$/', (string) $type, $m) === 1) {
                    $silent[$user][$m[1]] = true;
                }
            }
        }
        return $silent;
    }

    // Addresses

    /** How addresses of a kind began ("forums/topic"): administrators could give each part a name of its own. */
    private function address(string $option, string $usual): string
    {
        return ($this->isOn('_bbp_include_root') ? $this->option('_bbp_root_slug', 'forums') . '/' : '') . $this->option($option, $usual);
    }

    /** Where the group a forum belongs to has its pages. */
    private function groupAddress(int $forum): ?string
    {
        if (!array_key_exists($forum, $this->groupAddresses)) {
            $group = isset($this->parts['groups']) ? $this->groupsAbove($forum)[0] ?? 0 : 0;
            $slug = $group > 0 ? $this->source->scalar("SELECT slug FROM {$this->table('bp_groups')} WHERE id = ?", [$group]) : null;
            $this->groupAddresses[$forum] = $slug !== null ? $this->page('groups') . '/' . $slug : null;
        }
        return $this->groupAddresses[$forum];
    }

    /**
     * @param array<string, scalar|null> $row a topic
     * @return list<string> its names, as OldAddresses keeps them
     */
    private function topicAddresses(array $row): array
    {
        $group = $this->groupAddress((int) $row['post_parent']);
        return [
            OldAddresses::name($this->address('_bbp_topic_slug', 'topic') . '/' . $row['post_name']),
            ...($group !== null ? [OldAddresses::name("{$group}/forum/" . $this->option('_bbp_topic_slug', 'topic') . '/' . $row['post_name'])] : []),
        ];
    }

    // Times and numbers

    /**
     * When a post was published. WordPress keeps it in UTC, too, but not for
     * all that came from elsewhere.
     *
     * @param array<string, scalar|null> $row
     */
    private function at(array $row): int
    {
        return self::time($row['post_date_gmt'] ?? null) ?: $this->local($row['post_date'] ?? null);
    }
}
