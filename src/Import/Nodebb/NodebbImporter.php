<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

use Generator;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportException;
use Inferno\Import\ImportReport;
use Inferno\Import\ImportSource;
use Inferno\Import\ImportWriter;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\ModerationWriter;
use Inferno\Redis\RedisClient;
use Inferno\Redis\RedisException;
use Inferno\Support\Value;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports a NodeBB forum (versions 3 and 4) from any of the databases
 * NodeBB runs on: Redis, PostgreSQL, or MongoDB through a `mongoexport`
 * of its "objects" collection. Brings over groups, members (with their
 * passwords, avatars, profiles and languages), categories and who may
 * read them, topics with their tags, posts with their uploads, polls
 * (nodebb-plugin-poll), upvotes as likes, reactions
 * (nodebb-plugin-reactions) where the board has the same emoji, chats,
 * bans, followed topics, watched categories, bookmarks and blocked
 * members.
 *
 * NodeBB numbers members, categories, topics, posts and chat rooms, and
 * keeps the highest number of each in its "global" object: the import
 * reads them in that order, a batch at a time, and continues after the
 * last one it brought over. Content from other sites that NodeBB received
 * over ActivityPub (ids that are not numbers) is not part of the forum
 * and is left out.
 */
final class NodebbImporter extends Importer
{
    private const int BATCH = 500;
    private const string PRIVILEGE_GROUP = '/^cid:(?:-?\d+|admin):privileges:/';
    /** NodeBB's own groups and what each is here (null: not a group here, as banning is a ban). */
    private const array SYSTEM_GROUPS = [
        'administrators' => SystemGroup::Administrator,
        'Global Moderators' => SystemGroup::Moderator,
        'registered-users' => SystemGroup::Registered,
        'verified-users' => SystemGroup::Registered,
        'unverified-users' => SystemGroup::Registered,
        'guests' => SystemGroup::Guest,
        'banned-users' => null,
        'spiders' => null,
        'fediverse' => null,
    ];
    /** Where NodeBB's sign-in plugins keep the number of a member's account at another service. */
    private const array SIGN_IN_FIELDS = ['githubid' => 'github', 'gplusid' => 'google', 'discordId' => 'discord'];
    private NodebbStore $store;
    private ?Output $output = null;
    /** The SQLite copy of a MongoDB export, removed once the import is done. */
    private ?string $copy = null;
    /** @var array<string, string> NodeBB's "global" object: its counters */
    private array $global = [];
    /** @var array<string, int> NodeBB group name => the number the import knows it by */
    private array $groupIds = [];
    /** @var array<string, ?string> member address name => name here, as far as looked up */
    private array $memberNames = [];
    private ?NodebbMarkdown $markdown = null;
    /** Chat messages that link to uploaded files, which conversations cannot hold. */
    /** Whether posts or chats show uploads that cannot be read without NodeBB's directory. */
    private bool $filesWithoutPath = false;

    #[Override]
    public static function key(): string
    {
        return 'nodebb';
    }

    #[Override]
    public static function title(): string
    {
        return 'NodeBB 3 and 4';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return '';
    }

    #[Override]
    public static function databases(): array
    {
        return ['mongo-export', 'redis', 'pgsql'];
    }

    #[Override]
    public function run(ImportSource $from, ImportWriter $writer, ModerationWriter $moderation, Connection $target, Output $output): ImportReport
    {
        $this->output = $output;
        $done = false;
        try {
            $report = parent::run($from, $writer, $moderation, $target, $output);
            $done = true;
            return $report;
        } finally {
            // The copy of an export is kept when the import stopped part of the way, for the next run to continue
            // without copying again; not when it is done or the export turned out to be no NodeBB forum.
            if ($this->copy !== null && ($done || $this->global === [])) {
                // The copy's connection closes with the store.
                unset($this->store);
                MongoExport::removeCopy($this->copy);
            } elseif ($this->copy !== null) {
                $output->line("The copy of the export stays for the next run: {$this->copy}");
            }
        }
    }

    #[Override]
    protected function open(ImportSource $from): void
    {
        $settings = $from->database;
        $driver = $settings['driver'] ?? '';
        if ($driver === 'redis') {
            $this->store = new RedisStore(RedisClient::fromConfig(['timeout' => 30.0, ...$settings]));
            return;
        }
        if ($driver === 'mongo-export') {
            $file = is_string($settings['file'] ?? null) ? $settings['file'] : '';
            $this->output?->info('Copying the MongoDB export into a database the import can read');
            $started = hrtime(true);
            $this->copy = MongoExport::convert($file, function (int $documents, bool $done) use ($started): void {
                $this->output?->line($done
                    ? sprintf('  %s documents copied (%.1f s)', number_format($documents), (hrtime(true) - $started) / 1e9)
                    : sprintf('  %s documents…', number_format($documents)));
            }, $reused);
            if ($reused) {
                $this->output?->line('  The copy made from this export before is used.');
            }
            $this->store = new SqlStore(Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->copy]), 'The MongoDB export ' . basename($file));
            return;
        }
        if ($driver === 'pgsql') {
            $this->store = new SqlStore($from->connect(), 'The PostgreSQL database');
            return;
        }
        throw new ImportException('NodeBB keeps its data in MongoDB, Redis or PostgreSQL: use --db=mongo-export, --db=redis or --db=pgsql.');
    }

    #[Override]
    protected function check(): array
    {
        try {
            $global = $this->store->hashes(['global'])['global'] ?? null;
        } catch (RedisException $e) {
            return [$e->getMessage()];
        } catch (\Throwable $e) {
            return [$this->store->describe() . ' cannot be read as NodeBB\'s database: ' . $e->getMessage()];
        }
        if ($global === null || !isset($global['nextUid'])) {
            return [$this->store->describe() . ' holds no NodeBB forum: its "global" object is missing (for Redis: is the database number right?).'];
        }
        $this->global = $global;
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Emoji' => $this->customEmoji(...),
            'Groups' => $this->groups(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Invited members' => $this->invited(...),
            'Group owners and requests' => $this->owners(...),
            'Categories' => $this->categories(...),
            'Topics' => $this->topics(...),
            'Posts' => $this->posts(...),
            'Questions' => $this->questions(...),
            'Polls' => $this->polls(...),
            'Upvotes' => $this->upvotes(...),
            'Reactions' => $this->reactions(...),
            'Chats' => $this->chats(...),
            'Followed topics and categories' => $this->follows(...),
            'Followed tags' => $this->followedTags(...),
            'Ignored categories' => $this->ignoredCategories(...),
            'Bookmarks' => $this->bookmarks(...),
            'Blocked members' => $this->blocks(...),
            'Followed members' => $this->followed(...),
            'Muted members' => $this->muted(...),
            'Notes about members' => $this->notes(...),
            'Open flags' => $this->reported(...),
        ];
    }

    /**
     * NodeBB knows groups by name; the import numbers them by a checksum of
     * the name, the same in every run. Groups NodeBB makes for category
     * privileges are not groups here.
     */
    private function groups(): int
    {
        $names = array_map(static fn (array $entry): string => $entry[0], $this->store->sorted(['groups:createtime'])['groups:createtime'] ?? []);
        $names = array_values(array_unique([...array_keys(self::SYSTEM_GROUPS), ...$names]));
        $names = array_values(array_filter($names, static fn (string $name): bool => $name !== '' && preg_match(self::PRIVILEGE_GROUP, $name) !== 1));
        sort($names, SORT_STRING);
        $taken = [];
        foreach ($names as $name) {
            $id = (int) (hexdec(hash('crc32b', $name)) % 2_000_000_000) + 1;
            while (isset($taken[$id])) {
                $id = $id % 2_000_000_000 + 1;
            }
            $taken[$id] = true;
            $this->groupIds[$name] = $id;
        }

        $created = 0;
        $objects = $this->store->hashes(array_map(static fn (string $name): string => "group:{$name}", $names));
        foreach ($this->groupIds as $name => $id) {
            if (array_key_exists($name, self::SYSTEM_GROUPS)) {
                $system = self::SYSTEM_GROUPS[$name];
                if ($system !== null) {
                    $this->writer->systemGroup($id, $system);
                }
                continue;
            }
            if ($this->map->get('group', $id) !== null) {
                continue;
            }
            $object = $objects["group:{$name}"] ?? [];
            $group = $this->writer->group($id, self::decode($object['name'] ?? $name), access: match (true) {
                ($object['hidden'] ?? '0') === '1' => GroupAccess::Private,
                // A group is private unless it says otherwise.
                ($object['private'] ?? '1') === '0' => GroupAccess::Open,
                ($object['disableJoinRequests'] ?? '0') === '1' => GroupAccess::Invite,
                default => GroupAccess::Request,
            });
            // NodeBB's group address: /groups/<slug>.
            $this->writer->name('group', mb_strtolower($object['slug'] ?? ''), $group);
            $created++;
        }
        $this->map->preload('group');
        return $created;
    }

    private function owners(): int
    {
        $ids = array_diff_key($this->groupIds, self::SYSTEM_GROUPS);
        $sets = [];
        foreach ($ids as $name => $id) {
            $sets += ["group:{$name}:owners" => $id, "group:{$name}:pending" => $id, "group:{$name}:invited" => $id];
        }
        $objects = $this->store->hashes(array_map(static fn (string $name): string => "group:{$name}", array_keys($ids)));
        foreach ($ids as $name => $id) {
            $group = $this->map->get('group', $id);
            if ($group !== null) {
                $this->writer->groupDescription($group, $this->markdown()->convert($objects["group:{$name}"]['description'] ?? ''));
            }
        }
        $owners = [];
        $waiting = [];
        foreach ($this->store->members(array_keys($sets)) as $key => $uids) {
            foreach (array_filter(array_map(Values::id(...), $uids)) as $uid) {
                if (str_ends_with($key, ':owners')) {
                    $owners[] = [$sets[$key], $uid];
                } else {
                    $waiting[] = ['group' => $sets[$key], 'user' => $uid, 'invited' => str_ends_with($key, ':invited')];
                }
            }
        }
        return $this->groupRoles($owners, $waiting);
    }

    private function members(): int
    {
        // Members of the groups that are groups here, by member.
        $memberships = [];
        $groupKeys = [];
        foreach ($this->groupIds as $name => $id) {
            if (!array_key_exists($name, self::SYSTEM_GROUPS) || in_array($name, ['administrators', 'Global Moderators'], true)) {
                $groupKeys["group:{$name}:members"] = $id;
            }
        }
        foreach ($this->store->members(array_keys($groupKeys)) as $key => $uids) {
            $boardGroup = $this->map->get('group', $groupKeys[$key]);
            foreach ($uids as $uid) {
                if ($boardGroup !== null && ($id = Values::id($uid)) !== null) {
                    $memberships[$id][] = $boardGroup;
                }
            }
        }
        $now = time() * 1000;

        $count = 0;
        $unconfirmed = 0;
        foreach ($this->objects('user', 'nextUid', $this->map->last('user')) as $users) {
            $ids = array_keys($users);
            $settings = $this->store->hashes(array_map(static fn (int $uid): string => "user:{$uid}:settings", $ids));
            // Since NodeBB 3 an address is the member's only once confirmed; until then it waits in "confirm:…".
            $pending = [];
            $codes = [];
            foreach ($users as $uid => $user) {
                if (($user['email'] ?? '') === '' && ($code = $this->store->value("confirm:byUid:{$uid}")) !== null) {
                    $codes["confirm:{$code}"] = $uid;
                }
            }
            foreach ($this->store->hashes(array_keys($codes)) as $key => $confirm) {
                if (($confirm['email'] ?? '') !== '' && (int) ($confirm['expires'] ?? $now) >= $now) {
                    $pending[$codes[$key]] = $confirm['email'];
                }
            }
            $bans = $this->banRecords(array_keys(array_filter($users, static fn (array $user): bool => ($user['banned'] ?? '') === '1')));

            $count += $this->atomically(function () use ($users, $settings, $pending, $memberships, $bans, &$unconfirmed): int {
                foreach ($users as $uid => $user) {
                    $groups = array_values(array_unique([...$memberships[$uid] ?? [], ...$this->groupsBeforeBan($user)]));
                    $email = $user['email'] ?? '';
                    $confirmed = $email !== '' && ($user['email:confirmed'] ?? '1') === '1';
                    if (!$confirmed && ($email !== '' || isset($pending[$uid]))) {
                        $unconfirmed++;
                    }
                    $password = self::password($user);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $id = $this->writer->user(
                        oldId: $uid,
                        username: (string) ($user['username'] ?? ''),
                        email: $email !== '' ? $email : ($pending[$uid] ?? ''),
                        passwordHash: $password,
                        primaryGroupId: match (true) {
                            in_array(SystemGroup::Administrator->value, $groups, true) => SystemGroup::Administrator->value,
                            in_array(SystemGroup::Moderator->value, $groups, true) => SystemGroup::Moderator->value,
                            default => SystemGroup::Registered->value,
                        },
                        groupIds: $groups,
                        createdAt: Values::seconds($user['joindate'] ?? ''),
                        lastActivityAt: Values::seconds($user['lastonline'] ?? ''),
                        state: $confirmed || ($email === '' && !isset($pending[$uid])) ? 'valid' : 'email_pending',
                        signature: $this->markdown()->convert($user['signature'] ?? ''),
                        website: $user['website'] ?? '',
                        location: $user['location'] ?? '',
                        locale: $this->writer->locale($settings["user:{$uid}:settings"]['userLang'] ?? ''),
                        showOnline: ($user['status'] ?? '') !== 'offline',
                        allowConversations: ($settings["user:{$uid}:settings"]['disableIncomingChats'] ?? '0') !== '1',
                        avatarPath: $this->upload($user['uploadedpicture'] ?? '') ?? $this->upload($user['picture'] ?? ''),
                        about: $user['aboutme'] ?? '',
                    );
                    $this->writer->name('user', mb_strtolower($user['userslug'] ?? ''), $id);
                    foreach (self::SIGN_IN_FIELDS as $field => $service) {
                        if (($user[$field] ?? '') !== '') {
                            $this->signInAccount($id, $service, $user[$field], Values::seconds($user['joindate'] ?? ''));
                        }
                    }
                    if (($user['banned'] ?? '') === '1') {
                        $ban = $bans[$uid] ?? ['reason' => '', 'at' => 0];
                        $this->writer->ban($id, $ban['reason'], $ban['at'], Values::seconds($user['banned:expire'] ?? '0'));
                    }
                }
                return count($users);
            });
        }
        if ($unconfirmed > 0) {
            $this->report->note("{$unconfirmed} members had not confirmed their e-mail address in NodeBB; they must confirm it here (signed in, they can ask for the e-mail again).");
        }
        // Signatures mention members not imported yet when they were looked up; now all are.
        $this->memberNames = [];
        $this->map->preload('user');
        return $count;
    }

    /**
     * The groups NodeBB took a member out of when it banned them, to give
     * back when the ban ends; here they keep them, as the ban is a ban.
     *
     * @param array<string, string> $user
     * @return list<int> the board's groups
     */
    private function groupsBeforeBan(array $user): array
    {
        $names = json_decode($user['groupMembershipOnBan'] ?? '', true);
        $groups = [];
        foreach (is_array($names) ? $names : [] as $name) {
            $id = is_string($name) && !array_key_exists($name, self::SYSTEM_GROUPS) ? ($this->groupIds[$name] ?? null) : null;
            if ($id !== null && ($group = $this->map->get('group', $id)) !== null) {
                $groups[] = $group;
            }
        }
        return $groups;
    }

    /**
     * Why and since when members were banned: the latest of NodeBB's ban records of each.
     *
     * @param list<int> $uids
     * @return array<int, array{reason: string, at: int}>
     */
    private function banRecords(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $latest = [];
        foreach ($this->store->sorted(array_map(static fn (int $uid): string => "uid:{$uid}:bans:timestamp", $uids)) as $key => $entries) {
            $last = $entries[count($entries) - 1] ?? null;
            if ($last !== null && preg_match('/^uid:(\d+):/', $key, $m) === 1) {
                $latest[(int) $m[1]] = $last[0];
            }
        }
        $records = [];
        $objects = $this->store->hashes(array_values($latest));
        foreach ($latest as $uid => $key) {
            $records[$uid] = [
                'reason' => self::decode($objects[$key]['reason'] ?? ''),
                'at' => Values::seconds($objects[$key]['timestamp'] ?? ''),
            ];
        }
        return $records;
    }

    /**
     * A password hash the board can check, or "" when the member must choose a new one (who signed
     * in only through another site).
     *
     * @param array<string, string> $user
     */
    private static function password(array $user): string
    {
        $hash = $user['password'] ?? '';
        return match (true) {
            preg_match('/^\$2[aby]\$\d\d\$[.\/A-Za-z0-9]{53}$/', $hash) !== 1 => '',
            ($user['password:shaWrapped'] ?? '') === '1' => LegacyPasswords::nodebb($hash),
            default => $hash,
        };
    }

    private function categories(): int
    {
        $this->writer->removeDefaultForums();
        $categories = [];
        foreach ($this->objects('category', 'nextCid', 0) as $batch) {
            $categories += $batch;
        }
        // Parents before their children, each level in NodeBB's order.
        $depth = static function (int $cid) use ($categories): int {
            $seen = [];
            for ($d = 0; ($parent = (int) ($categories[$cid]['parentCid'] ?? 0)) > 0 && !isset($seen[$parent]); $d++) {
                $seen[$cid] = true;
                $cid = $parent;
            }
            return $d;
        };
        $order = array_keys($categories);
        usort($order, static fn (int $a, int $b): int => [$depth($a), (int) ($categories[$a]['order'] ?? 0), $a] <=> [$depth($b), (int) ($categories[$b]['order'] ?? 0), $b]);

        $access = $this->categoryAccess(array_keys($categories));
        $created = 0;
        $this->atomically(function () use ($order, $categories, $depth, $access, &$created): void {
            foreach ($order as $cid) {
                if ($this->map->get('forum', $cid) !== null) {
                    continue;
                }
                $category = $categories[$cid];
                $parent = (int) ($category['parentCid'] ?? 0);
                $link = trim($category['link'] ?? '');
                $id = $this->writer->node(
                    oldId: $cid,
                    type: match (true) {
                        $link !== '' => 'link',
                        ($category['isSection'] ?? '') === '1' && $depth($cid) === 0 => 'category',
                        default => 'forum',
                    },
                    title: self::decode($category['name'] ?? ''),
                    parentId: $parent > 0 ? ($this->map->get('forum', $parent) ?? 0) : 0,
                    displayOrder: (int) ($category['order'] ?? 0),
                    description: self::decode($category['description'] ?? ''),
                    linkUrl: $link,
                    // A section in a category is a heading NodeBB posts nothing under.
                    allowPosting: ($category['isSection'] ?? '') !== '1',
                );
                $this->writer->nodeAccess($id, ($category['disabled'] ?? '') === '1' ? $this->nobody() : ($access[$cid] ?? []));
                $created++;
            }
        });
        $disabled = array_filter($categories, static fn (array $category): bool => ($category['disabled'] ?? '') === '1');
        if ($disabled !== []) {
            $this->report->note('Categories that were disabled in NodeBB are open only to administrators: ' . implode(', ', array_map(static fn (array $category): string => self::decode($category['name'] ?? ''), $disabled)) . '.');
        }
        $this->map->preload('forum');
        return $created;
    }

    /**
     * Who may see each category (NodeBB's "read" privilege), read its
     * topics ("topics:read"), start some ("topics:create") and reply
     * ("topics:reply"), by group. NodeBB can also give these to single
     * members; the board gives them to groups only.
     *
     * @param list<int> $cids
     * @return array<int, array<int, ForumAccess>> category => board group => what it may
     */
    private function categoryAccess(array $cids): array
    {
        $keys = [];
        foreach ($cids as $cid) {
            foreach (['read', 'topics:read', 'topics:create', 'topics:reply'] as $privilege) {
                $keys[] = "group:cid:{$cid}:privileges:groups:{$privilege}:members";
            }
        }
        $granted = $this->store->members($keys);
        $boardGroups = [];
        foreach ($this->groupIds as $name => $id) {
            $group = $this->map->get('group', $id);
            if ($group !== null && $name !== 'banned-users') {
                $boardGroups[$name] = $group;
            }
        }
        $access = [];
        foreach ($cids as $cid) {
            $may = static fn (string $name, string $privilege): bool => in_array($name, $granted["group:cid:{$cid}:privileges:groups:{$privilege}:members"] ?? [], true);
            foreach ($boardGroups as $name => $group) {
                $view = $may($name, 'read');
                // NodeBB's registered, verified and unverified members are all members here: any may.
                $access[$cid][$group] = new ForumAccess(
                    view: $view,
                    read: $view && $may($name, 'topics:read'),
                    start: $may($name, 'topics:create'),
                    reply: $may($name, 'topics:reply'),
                )->with($access[$cid][$group] ?? null);
            }
        }
        $single = $this->store->members(array_map(static fn (int $cid): string => "group:cid:{$cid}:privileges:read:members", $cids));
        if (array_filter($single) !== []) {
            $this->report->note('Some categories were open to single members in NodeBB; the board opens forums to groups: put those members in a group that may read them.');
        }
        $moderators = $this->store->members(array_map(static fn (int $cid): string => "group:cid:{$cid}:privileges:moderate:members", $cids));
        if (array_filter($moderators) !== []) {
            $this->report->note("NodeBB's category moderators were not carried over: give them moderation permissions in those forums.");
        }
        return $access;
    }

    /** @return array<int, ForumAccess> no group may (administrators always can) */
    private function nobody(): array
    {
        $access = [];
        foreach ($this->groupIds as $id) {
            $group = $this->map->get('group', $id);
            if ($group !== null) {
                $access[$group] = ForumAccess::none();
            }
        }
        return $access;
    }

    private function topics(): int
    {
        $count = 0;
        $now = $this->writer->now();
        $waiting = 0;
        foreach ($this->objects('topic', 'nextTid', $this->map->last('thread')) as $topics) {
            [$topics, $later] = $this->withoutScheduled($topics);
            $count += $later;
            // Topics by guests and by members of other sites name their author in the first post.
            $authors = $this->store->hashes(array_values(array_map(
                static fn (array $topic): string => 'post:' . ($topic['mainPid'] ?? '0'),
                array_filter($topics, static fn (array $topic): bool => Values::id($topic['uid'] ?? '') === null),
            )));
            $tagSets = $this->store->members(array_map(
                static fn (int $tid): string => "topic:{$tid}:tags",
                array_keys(array_filter($topics, static fn (array $topic): bool => !array_key_exists('tags', $topic))),
            ));
            $count += $this->atomically(function () use ($topics, $authors, $tagSets, $now, &$waiting): int {
                $done = 0;
                foreach ($topics as $tid => $topic) {
                    $node = ($cid = Values::id($topic['cid'] ?? '')) !== null ? $this->map->get('forum', $cid) : null;
                    if ($node === null) {
                        continue;
                    }
                    $user = $this->user($topic['uid'] ?? '');
                    $createdAt = Values::seconds($topic['timestamp'] ?? '');
                    $state = match (true) {
                        ($topic['deleted'] ?? '') === '1' => 'deleted',
                        // To be published later, by somebody who is no member here: a moderator has to.
                        $createdAt > $now => 'moderated',
                        default => 'visible',
                    };
                    $waiting += $state === 'moderated' ? 1 : 0;
                    $pinExpiry = Values::seconds($topic['pinExpiry'] ?? '');
                    $id = $this->writer->thread(
                        oldId: $tid,
                        nodeId: $node,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : $this->guestName($authors['post:' . ($topic['mainPid'] ?? '0')] ?? []),
                        title: self::decode($topic['title'] ?? ''),
                        createdAt: $createdAt,
                        viewCount: (int) ($topic['viewcount'] ?? 0),
                        sticky: ($topic['pinned'] ?? '') === '1' && ($pinExpiry === 0 || $pinExpiry > $now),
                        locked: ($topic['locked'] ?? '') === '1',
                        state: $state,
                        stickyUntil: $pinExpiry,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, $this->user($topic['deleterUid'] ?? ''), Values::seconds($topic['deletedTimestamp'] ?? '') ?: $createdAt);
                    }
                    $this->writer->tags($id, $user, self::tagsOf($topic, $tagSets["topic:{$tid}:tags"] ?? []), $createdAt);
                    $done++;
                }
                return $done;
            });
        }
        if ($waiting > 0) {
            $this->report->note("{$waiting} topics were scheduled for later in NodeBB by somebody who is no member here; they wait for approval.");
        }
        return $count;
    }

    /**
     * @param array<string, string> $topic
     * @param array<string> $set its tags where NodeBB 3 kept them apart from the topic
     * @return list<string>
     */
    private static function tagsOf(array $topic, array $set): array
    {
        return array_values(array_filter(array_key_exists('tags', $topic) ? explode(',', $topic['tags']) : $set, static fn (string $tag): bool => trim($tag) !== ''));
    }

    /**
     * Topics NodeBB was to publish later are scheduled threads here, without
     * the replies some may have in advance. Those of somebody who is no
     * member here stay among the others.
     *
     * @param array<int, array<string, string>> $topics
     * @return array{array<int, array<string, string>>, int} the others, and how many were scheduled
     */
    private function withoutScheduled(array $topics): array
    {
        $now = $this->writer->now();
        // Also those an earlier run scheduled, whose time may have come since.
        $later = array_filter($topics, fn (array $topic, int $tid): bool => $this->map->get('scheduled', $tid) !== null
            || (($topic['deleted'] ?? '') !== '1' && Values::seconds($topic['timestamp'] ?? '') > $now && $this->user($topic['uid'] ?? '') > 0), ARRAY_FILTER_USE_BOTH);
        if ($later === []) {
            return [$topics, 0];
        }
        $posts = $this->store->hashes(array_values(array_map(static fn (array $topic): string => 'post:' . ($topic['mainPid'] ?? '0'), $later)));
        $sets = $this->store->members(array_map(static fn (int $tid): string => "topic:{$tid}:tags", array_keys($later)));
        $count = 0;
        foreach ($later as $tid => $topic) {
            $node = $this->map->get('forum', Values::id($topic['cid'] ?? '') ?? 0);
            if ($node === null || $this->map->get('scheduled', $tid) !== null) {
                continue;
            }
            $user = $this->user($topic['uid'] ?? '');
            $post = $posts['post:' . ($topic['mainPid'] ?? '0')] ?? [];
            // Its files wait for the thread under this key, as those of a thread scheduled here do.
            $key = "nodebb-scheduled-{$tid}";
            $files = $this->files($key, $post['content'] ?? '', $user, $now);
            $this->atomically(fn () => $this->writer->scheduledThread(
                oldId: $tid,
                nodeId: $node,
                userId: $user,
                title: self::decode($topic['title'] ?? ''),
                message: $this->markdown()->convert($post['content'] ?? '', $files),
                publishAt: Values::seconds($topic['timestamp'] ?? ''),
                attachmentKey: $files === [] ? '' : $key,
                tags: self::tagsOf($topic, $sets["topic:{$tid}:tags"] ?? []),
                isQuestion: ($topic['isQuestion'] ?? '') === '1',
            ));
            $count++;
        }
        if ($count > 0) {
            $this->report->note(($count === 1 ? '1 topic NodeBB was to publish later is a scheduled thread' : "{$count} topics NodeBB was to publish later are scheduled threads") . ' here (/scheduled-threads), which cron publishes at that time.');
        }
        return [array_diff_key($topics, $later), $count];
    }

    /** Topics that were questions, with the reply that solved them (nodebb-plugin-question-and-answer). */
    private function questions(): int
    {
        $count = 0;
        foreach ($this->objects('topic', 'nextTid', 0) as $topics) {
            $questions = array_filter($topics, static fn (array $topic): bool => ($topic['isQuestion'] ?? '') === '1');
            $count += $questions === [] ? 0 : $this->atomically(function () use ($questions): int {
                $done = 0;
                foreach ($questions as $tid => $topic) {
                    $thread = $this->map->get('thread', $tid);
                    if ($thread !== null) {
                        $this->writer->question($thread, ($topic['isSolved'] ?? '') === '1' ? $this->map->get('post', Values::id($topic['solvedPid'] ?? '') ?? 0) ?? 0 : 0);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function followedTags(): int
    {
        $count = 0;
        foreach ($this->ids('nextUid', 0) as $uids) {
            $users = $this->map->many('user', $uids);
            $lists = $users === [] ? [] : $this->store->sorted(array_map(static fn (int $uid): string => "uid:{$uid}:followed_tags", array_keys($users)));
            $count += $this->atomically(function () use ($lists, $users): int {
                $done = 0;
                foreach ($lists as $key => $tags) {
                    $user = $users[(int) explode(':', $key)[1]] ?? 0;
                    foreach ($user > 0 ? $tags : [] as [$tag, $at]) {
                        $done += $this->writer->watchTag($user, $tag, intdiv((int) $at, 1000)) ? 1 : 0;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->objects('post', 'nextPid', $this->map->last('post')) as $posts) {
            $threads = $this->map->many('thread', array_values(array_filter(array_map(static fn (array $post): ?int => Values::id($post['tid'] ?? ''), $posts))));
            $remote = $this->store->hashes(array_values(array_map(
                static fn (array $post): string => 'userRemote:' . $post['uid'],
                array_filter($posts, static fn (array $post): bool => isset($post['uid']) && $post['uid'] !== '' && $post['uid'] !== '0' && Values::id($post['uid']) === null),
            )));

            // Files first, outside the transaction: a post claims them by its key when it is written.
            $attachments = [];
            foreach ($posts as $pid => $post) {
                $files = isset($threads[(int) ($post['tid'] ?? 0)])
                    ? $this->files("import:nodebb:{$pid}", $post['content'] ?? '', $this->user($post['uid'] ?? ''), Values::seconds($post['timestamp'] ?? ''))
                    : [];
                if ($files !== []) {
                    $attachments[$pid] = $files;
                }
            }

            $count += $this->atomically(function () use ($posts, $threads, $remote, $attachments): int {
                $done = 0;
                foreach ($posts as $pid => $post) {
                    $thread = $threads[(int) ($post['tid'] ?? 0)] ?? null;
                    if ($thread === null) {
                        continue;
                    }
                    $user = $this->user($post['uid'] ?? '');
                    $createdAt = Values::seconds($post['timestamp'] ?? '');
                    $state = ($post['deleted'] ?? '') === '1' ? 'deleted' : 'visible';
                    $edited = Values::seconds($post['edited'] ?? '');
                    $id = $this->writer->post(
                        oldId: $pid,
                        threadId: $thread,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : $this->guestName($post, $remote['userRemote:' . ($post['uid'] ?? '')] ?? []),
                        createdAt: $createdAt,
                        message: $this->markdown()->convert($post['content'] ?? '', $attachments[$pid] ?? []),
                        attachments: isset($attachments[$pid]) ? $this->writer->pendingAttachments("import:nodebb:{$pid}") : [],
                        state: $state,
                        editCount: $edited > 0 ? 1 : 0,
                        lastEditAt: $edited,
                        lastEditUserId: $edited > 0 ? $this->user($post['editor'] ?? '') : 0,
                        ip: filter_var($post['ip'] ?? '', FILTER_VALIDATE_IP) !== false ? $post['ip'] : '',
                    );
                    if ($state === 'deleted') {
                        // NodeBB does not record when a post was deleted.
                        $this->writer->deletion('post', $id, $this->user($post['deleterUid'] ?? ''), $edited ?: $createdAt);
                    }
                    $done++;
                }
                return $done;
            });
        }
        $this->warnAboutFiles();
        return $count;
    }

    /**
     * Copies the files a post or a chat message shows, for it to claim them
     * by $key when it is written.
     *
     * @return array<string, int> path below NodeBB's uploads => attachment here
     */
    private function files(string $key, string $content, int $userId, int $createdAt): array
    {
        $uploads = $this->markdown()->uploads($content);
        if ($uploads === []) {
            return [];
        }
        if ($this->from->path === '') {
            $this->filesWithoutPath = true;
            return [];
        }
        $this->writer->discardPending($key);
        $files = [];
        foreach ($uploads as $path) {
            $file = $this->upload('/assets/uploads/' . $path);
            if ($file === null) {
                $this->report->count('attachment files missing');
                continue;
            }
            $id = $this->writer->attachment(
                oldId: null,
                path: $file,
                filename: preg_replace('/^\d{10,}-/', '', basename($path)) ?? basename($path),
                userId: $userId,
                key: $key,
                createdAt: $createdAt,
            );
            if ($id !== null) {
                $files[$path] = $id;
            }
        }
        return $files;
    }

    /** Says once that uploads stayed where they were: posts or chats show some. */
    private function warnAboutFiles(): void
    {
        if ($this->filesWithoutPath) {
            $this->filesWithoutPath = false;
            $this->report->warn("Uploaded files were not imported: give NodeBB's directory (--path) to bring them over. What shows them links to where they were.");
        }
    }

    /**
     * Polls of nodebb-plugin-poll: since its version 4 a poll keeps its options itself; before, in
     * "poll:<id>:settings" and "poll:<id>:options". A thread here has one poll: the first of its posts'.
     */
    private function polls(): int
    {
        $count = 0;
        foreach ($this->objects('poll', 'nextPollId', 0) as $polls) {
            $polls = array_filter($polls, static fn (array $poll): bool => ($poll['deleted'] ?? '') !== '1');
            $settings = $this->store->hashes(array_map(static fn (int $id): string => "poll:{$id}:settings", array_keys($polls)));
            $optionSets = $this->store->members(array_map(static fn (int $id): string => "poll:{$id}:options", array_keys($polls)));
            foreach ($polls as $pollId => $poll) {
                $post = ($pid = Values::id($poll['pid'] ?? '')) !== null ? $this->map->get('post', $pid) : null;
                $info = $post !== null ? $this->writer->postInfo($post) : null;
                if ($info === null) {
                    continue;
                }
                $old = $settings["poll:{$pollId}:settings"] ?? [];
                $options = self::pollOptions($poll['options'] ?? '');
                if ($options === [] && isset($optionSets["poll:{$pollId}:options"])) {
                    $optionIds = $optionSets["poll:{$pollId}:options"];
                    sort($optionIds, SORT_NATURAL);
                    $objects = $this->store->hashes(array_map(static fn (string $option): string => "poll:{$pollId}:options:{$option}", $optionIds));
                    foreach ($optionIds as $option) {
                        $options[$option] = trim($objects["poll:{$pollId}:options:{$option}"]['title'] ?? '');
                    }
                }
                if ($options === []) {
                    continue;
                }
                $voteKeys = array_map(static fn (string $option): string => "poll:{$pollId}:options:{$option}:votes", array_map(strval(...), array_keys($options)));
                $sorted = $this->store->sorted($voteKeys);
                $sets = $this->store->members(array_values(array_diff($voteKeys, array_keys($sorted))));
                $createdAt = Values::seconds($poll['timestamp'] ?? '');
                $votes = [];
                foreach (array_keys($options) as $index => $option) {
                    $key = "poll:{$pollId}:options:{$option}:votes";
                    $voters = isset($sorted[$key]) ? $sorted[$key] : array_map(static fn (string $uid): array => [$uid, 0.0], $sets[$key] ?? []);
                    foreach ($voters as [$uid, $at]) {
                        $user = $this->user($uid);
                        if ($user > 0) {
                            $votes[] = ['user' => $user, 'option' => $index, 'at' => $at > 0 ? intdiv((int) $at, 1000) : $createdAt];
                        }
                    }
                }
                $this->atomically(function () use ($info, $poll, $old, $options, $votes, $createdAt): void {
                    $this->writer->poll(
                        threadId: $info['thread'],
                        question: trim($poll['title'] ?? ($old['title'] ?? '')),
                        options: array_values($options),
                        votes: $votes,
                        maxChoices: max(1, (int) ($poll['maximumVotesPerUser'] ?? ($old['maxvotes'] ?? '1'))),
                        changeVote: ($poll['disallowVoteUpdate'] ?? ($old['disallowVoteUpdate'] ?? '0')) !== '1',
                        closeAt: Values::seconds($poll['end'] ?? ($old['end'] ?? '0')),
                        createdAt: $createdAt,
                    );
                });
                $count++;
            }
        }
        return $count;
    }

    /**
     * A poll's options as nodebb-plugin-poll 4 keeps them, JSON: [{"id": "…", "title": "…"}, …].
     *
     * @return array<string, string> option id => text
     */
    private static function pollOptions(string $json): array
    {
        $decoded = json_decode($json, true);
        $options = [];
        foreach (is_array($decoded) ? $decoded : [] as $option) {
            if (is_array($option) && isset($option['id']) && (is_string($option['id']) || is_int($option['id']))) {
                $options[(string) $option['id']] = trim(Values::text($option['title'] ?? ''));
            }
        }
        return $options;
    }

    /** An upvote, NodeBB's "good post": a like here. Down votes have no counterpart. */
    private function upvotes(): int
    {
        $like = $this->writer->likeReaction();
        if ($like === null) {
            return 0;
        }
        return $this->perMember('upvote', function (int $user, array $entries) use ($like): int {
            $posts = $this->map->many('post', array_values(array_filter(array_map(static fn (array $entry): ?int => Values::id($entry[0]), $entries))));
            $done = 0;
            foreach ($entries as [$pid, $at]) {
                $post = ($id = Values::id($pid)) !== null ? ($posts[$id] ?? null) : null;
                if ($post !== null && $this->writer->reaction($post, $user, $like, intdiv((int) $at, 1000))) {
                    $done++;
                }
            }
            return $done;
        });
    }

    /**
     * Reactions of nodebb-plugin-reactions, where the board has a reaction
     * with the same emoji (or one close to it). NodeBB does not record when.
     */
    private function reactions(): int
    {
        $active = $this->store->members(['plugins:active'])['plugins:active'] ?? [];
        if (!in_array('nodebb-plugin-reactions', $active, true)) {
            return 0;
        }
        $reactions = [];
        $unmatched = [];
        $count = 0;
        foreach ($this->ids('nextPid', 0) as $pids) {
            $posts = $this->map->many('post', $pids);
            if ($posts === []) {
                continue;
            }
            $names = $this->store->members(array_map(static fn (int $pid): string => "pid:{$pid}:reactions", array_keys($posts)));
            $keys = [];
            foreach ($names as $key => $list) {
                $pid = (int) substr($key, 4, -10);
                foreach ($list as $name) {
                    $keys["pid:{$pid}:reaction:{$name}"] = [$pid, $name];
                }
            }
            $members = $this->store->members(array_keys($keys));
            $count += $this->atomically(function () use ($keys, $members, $posts, &$reactions, &$unmatched): int {
                $done = 0;
                foreach ($keys as $key => [$pid, $name]) {
                    $reaction = $reactions[$name] ??= $this->writer->reactionByName($name) ?? 0;
                    if ($reaction === 0) {
                        $unmatched[$name] = true;
                        continue;
                    }
                    foreach ($members[$key] ?? [] as $uid) {
                        $user = $this->user($uid);
                        if ($user > 0 && $this->writer->reaction($posts[$pid], $user, $reaction, 0)) {
                            $done++;
                        }
                    }
                }
                return $done;
            });
        }
        if ($unmatched !== []) {
            $this->report->note('Reactions the board has no emoji for were left out: ' . implode(', ', array_keys($unmatched)) . '. Add them as reactions and import again to bring them over.');
        }
        return $count;
    }

    /**
     * Chat rooms become conversations among their members, with the
     * messages that were not deleted. NodeBB 3.3 moved each room's messages
     * from one list per member into the room; both are read. Public rooms,
     * which anyone could join, have no counterpart and are left out.
     */
    private function chats(): int
    {
        $count = 0;
        $public = 0;
        foreach ($this->ids('nextChatRoomId', $this->map->last('conversation'), 100) as $roomIds) {
            $rooms = $this->store->hashes(array_map(static fn (int $id): string => "chat:room:{$id}", $roomIds));
            foreach ($roomIds as $roomId) {
                $room = $rooms["chat:room:{$roomId}"] ?? null;
                if ($room === null) {
                    continue;
                }
                if (($room['public'] ?? '') === '1') {
                    $public++;
                    continue;
                }
                $count += $this->chat($roomId, $room) ? 1 : 0;
            }
        }
        if ($public > 0) {
            $this->report->note("{$public} public chat rooms were left out: the board has conversations among the members they are for, not rooms anyone can join.");
        }
        $this->warnAboutFiles();
        return $count;
    }

    /**
     * @param array<string, string> $room
     */
    private function chat(int $roomId, array $room): bool
    {
        $uids = $this->store->members(["chat:room:{$roomId}:uids"])["chat:room:{$roomId}:uids"] ?? [];
        $mids = [];
        foreach ($this->store->sorted(["chat:room:{$roomId}:mids"])["chat:room:{$roomId}:mids"] ?? [] as [$mid, $at]) {
            $mids[$mid] = $at;
        }
        if ($mids === [] && $uids !== []) {
            foreach ($this->store->sorted(array_map(static fn (string $uid): string => "uid:{$uid}:chat:room:{$roomId}:mids", $uids)) as $entries) {
                foreach ($entries as [$mid, $at]) {
                    $mids[$mid] ??= $at;
                }
            }
        }
        $stored = [];
        foreach (array_chunk(array_keys($mids), self::BATCH) as $chunk) {
            $objects = $this->store->hashes(array_map(static fn (int|string $mid): string => "message:{$mid}", $chunk));
            foreach ($chunk as $mid) {
                $message = $objects["message:{$mid}"] ?? null;
                $content = $message['content'] ?? '';
                if ($message === null || ($message['system'] ?? '') === '1' || ($message['deleted'] ?? '') === '1' || trim($content) === '') {
                    continue;
                }
                $user = $this->user($message['fromuid'] ?? '');
                if ($user === 0) {
                    continue;
                }
                $stored[] = [
                    'user' => $user,
                    'at' => Values::seconds($message['timestamp'] ?? '') ?: intdiv((int) $mids[$mid], 1000),
                    'content' => $content,
                    'ip' => filter_var($message['ip'] ?? '', FILTER_VALIDATE_IP) !== false ? (string) $message['ip'] : '',
                    'files' => "import:nodebb:m{$mid}",
                ];
            }
        }
        usort($stored, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $members = array_values(array_unique(array_filter(array_map($this->user(...), $uids))));
        $authors = array_values(array_unique(array_column($stored, 'user')));
        $everyone = array_values(array_unique([...$members, ...$authors]));
        if ($stored === [] || count($everyone) < 2) {
            return false;
        }
        $messages = array_map(function (array $message): array {
            $files = $this->files($message['files'], $message['content'], $message['user'], $message['at']);
            return [
                'user' => $message['user'],
                'username' => $this->writer->usernameOf($message['user']),
                'at' => $message['at'],
                'message' => $this->markdown()->convert($message['content'], $files),
                'ip' => $message['ip'],
                'files' => $files !== [] ? $message['files'] : '',
            ];
        }, $stored);
        $unread = [];
        foreach ($this->store->members(array_map(static fn (string $uid): string => "uid:{$uid}:chat:rooms:unread", $uids)) as $key => $roomsUnread) {
            if (in_array((string) $roomId, $roomsUnread, true) && preg_match('/^uid:(\d+):/', $key, $m) === 1) {
                $unread[$this->user($m[1])] = true;
            }
        }
        $participants = [];
        foreach ($everyone as $user) {
            $participants[$user] = !isset($unread[$user]);
        }
        $title = trim(self::decode($room['roomName'] ?? ''));
        if ($title === '') {
            $title = self::titleFrom($messages[0]['message']);
        }
        return $this->atomically(fn (): ?int => $this->writer->conversation(
            $roomId,
            $title,
            $participants,
            $messages,
            // Who wrote in the room but left it: it is out of their list until someone writes again.
            array_values(array_diff($authors, $members)),
        )) !== null;
    }

    /**
     * Topics members follow (a reply notifies them; by e-mail where they
     * chose e-mails for replies) and categories they watch (a new topic
     * notifies them).
     */
    private function follows(): int
    {
        $count = $this->perMember('followed_tids', function (int $user, array $entries, array $settings): int {
            $threads = $this->map->many('thread', array_values(array_filter(array_map(static fn (array $entry): ?int => Values::id($entry[0]), $entries))));
            $email = in_array($settings['notificationType_new-reply'] ?? '', ['email', 'notificationemail'], true);
            foreach ($threads as $thread) {
                $this->writer->watchThread($user, $thread, $email);
            }
            return count($threads);
        }, withSettings: true);

        $forums = [];
        foreach ($this->objects('category', 'nextCid', 0) as $categories) {
            foreach (array_keys($categories) as $cid) {
                if (($node = $this->map->get('forum', $cid)) !== null) {
                    $forums["cid:{$cid}:uid:watch:state"] = $node;
                }
            }
        }
        foreach ($this->store->sorted(array_keys($forums)) as $key => $states) {
            // 4: watching; NodeBB's other states (tracking, not watching, ignoring) notify of nothing new.
            $watching = array_values(array_filter(array_map(static fn (array $state): ?int => $state[1] >= 4 ? Values::id($state[0]) : null, $states)));
            foreach (array_chunk($watching, self::BATCH) as $uids) {
                $settings = $this->store->hashes(array_map(static fn (int $uid): string => "user:{$uid}:settings", $uids));
                $count += $this->atomically(function () use ($uids, $settings, $forums, $key): int {
                    $done = 0;
                    foreach ($uids as $uid) {
                        $user = $this->map->get('user', $uid) ?? 0;
                        if ($user > 0) {
                            $this->writer->watchNode($user, $forums[$key], in_array($settings["user:{$uid}:settings"]['notificationType_new-topic'] ?? '', ['email', 'notificationemail'], true));
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        return $count;
    }

    /** Categories members ignore (watch state 1): their topics leave the unread and recent lists, as ignored forums do here. */
    private function ignoredCategories(): int
    {
        $forums = [];
        foreach ($this->objects('category', 'nextCid', 0) as $categories) {
            foreach (array_keys($categories) as $cid) {
                if (($node = $this->map->get('forum', $cid)) !== null) {
                    $forums["cid:{$cid}:uid:watch:state"] = $node;
                }
            }
        }
        $count = 0;
        foreach ($this->store->sorted(array_keys($forums)) as $key => $states) {
            $ignoring = array_values(array_filter(array_map(static fn (array $state): ?int => (int) $state[1] === 1 ? Values::id($state[0]) : null, $states)));
            foreach (array_chunk($ignoring, self::BATCH) as $uids) {
                $count += $this->atomically(function () use ($uids, $forums, $key): int {
                    $done = 0;
                    foreach ($uids as $uid) {
                        $user = $this->map->get('user', $uid) ?? 0;
                        if ($user > 0) {
                            $this->writer->ignoreNode($user, $forums[$key]);
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        return $count;
    }

    private function bookmarks(): int
    {
        return $this->perMember('bookmarks', function (int $user, array $entries): int {
            $posts = $this->map->many('post', array_values(array_filter(array_map(static fn (array $entry): ?int => Values::id($entry[0]), $entries))));
            $done = 0;
            foreach ($entries as [$pid, $at]) {
                if (($id = Values::id($pid)) !== null && isset($posts[$id])) {
                    $this->writer->bookmark($user, $posts[$id], intdiv((int) $at, 1000));
                    $done++;
                }
            }
            return $done;
        });
    }

    /** Members a member follows on NodeBB, who are followed here as well. */
    private function followed(): int
    {
        $count = 0;
        foreach ($this->ids('nextUid', 0) as $uids) {
            $users = $this->map->many('user', $uids);
            $lists = $users === [] ? [] : $this->store->sorted(array_map(static fn (int $uid): string => "following:{$uid}", array_keys($users)));
            $count += $this->atomically(function () use ($lists, $users): int {
                $done = 0;
                foreach ($lists as $key => $entries) {
                    $follower = $users[(int) substr($key, strlen('following:'))] ?? 0;
                    foreach ($entries as [$uid, $at]) {
                        $member = $this->user($uid);
                        if ($follower > 0 && $member > 0 && $this->writer->follow($follower, $member, intdiv((int) $at, 1000))) {
                            $done++;
                        }
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** By whose invitation members had come. */
    private function invited(): int
    {
        return $this->invitedMembers((function (): iterable {
            foreach ($this->objects('user', 'nextUid', 0) as $users) {
                $batch = [];
                foreach ($users as $uid => $user) {
                    $inviter = Values::id($user['invitedBy'] ?? '');
                    if ($inviter !== null) {
                        $batch[] = ['member' => $uid, 'inviter' => $inviter, 'at' => Values::seconds($user['joindate'] ?? '')];
                    }
                }
                yield $batch;
            }
        })());
    }

    /** Members moderators had muted: they could read, but not write. */
    private function muted(): int
    {
        return $this->heldMembers((function (): iterable {
            foreach ($this->objects('user', 'nextUid', 0) as $users) {
                foreach ($users as $uid => $user) {
                    $until = Values::seconds($user['mutedUntil'] ?? '');
                    if ($until > $this->writer->now() || (($user['muted'] ?? '') === '1' && $until === 0)) {
                        yield ['member' => $uid, 'ends' => $until, 'reason' => str_starts_with($user['mutedReason'] ?? '', '[[') ? '' : $user['mutedReason'] ?? ''];
                    }
                }
            }
        })());
    }

    /** Emoji the community had added (nodebb-plugin-emoji), each stored as JSON with its number. */
    private function customEmoji(): int
    {
        $emoji = [];
        foreach ($this->store->sorted(['emoji:customizations:emojis'])['emoji:customizations:emojis'] ?? [] as [$json, $id]) {
            $item = Value::map(json_decode($json, true));
            $names = array_filter([Value::string($item['name'] ?? ''), ...Value::strings($item['aliases'] ?? [])], static fn (string $name): bool => $name !== '');
            $image = self::relative(Value::string($item['image'] ?? '')) ?? '';
            $emoji[] = [
                'id' => (int) $id,
                'codes' => array_values(array_map(static fn (string $name): string => ":{$name}:", $names)),
                'picture' => $image !== '' ? $image : "#{$id}",
                'path' => $this->from->path === '' ? null : $this->upload('/assets/uploads/emoji/' . $image) ?? '',
                'order' => (int) $id,
            ];
        }
        return $this->importSmilies($emoji);
    }

    /** What moderators had noted about members. */
    private function notes(): int
    {
        return $this->memberNotes((function (): iterable {
            foreach ($this->ids('nextUid', 0) as $uids) {
                $members = [];
                foreach (array_keys($this->map->many('user', $uids)) as $uid) {
                    $members["uid:{$uid}:moderation:note"] = $uid;
                }
                $notes = [];
                foreach ($members === [] ? [] : $this->store->sorted(array_map(static fn (string $key): string => "{$key}s", array_keys($members))) as $list => $entries) {
                    $key = substr($list, 0, -1);
                    foreach ($entries as [$id]) {
                        $notes["{$key}:{$id}"] = $members[$key] ?? 0;
                    }
                }
                $batch = [];
                foreach ($notes === [] ? [] : $this->store->hashes(array_keys($notes)) as $key => $note) {
                    $batch[] = ['member' => $notes[$key] ?? 0, 'by' => Values::id($note['uid'] ?? '') ?? 0, 'body' => $note['note'] ?? '', 'at' => intdiv((int) ($note['timestamp'] ?? 0), 1000)];
                }
                yield $batch;
            }
        })());
    }

    /** Flags of posts and members nobody had resolved or rejected. */
    private function reported(): int
    {
        return $this->openReports((function (): iterable {
            foreach (array_chunk(array_column($this->store->sorted(['flags:datetime'])['flags:datetime'] ?? [], 0), self::BATCH) as $ids) {
                $keys = array_map(static fn (string $id): string => "flag:{$id}", $ids);
                $said = $this->store->sorted(array_map(static fn (string $key): string => "{$key}:reports", $keys));
                foreach ($this->store->hashes($keys) as $key => $flag) {
                    $reports = [];
                    foreach (in_array($flag['state'] ?? 'open', ['open', 'wip'], true) ? $said["{$key}:reports"] ?? [] : [] as [$entry, $at]) {
                        // "12;Spam"
                        [$uid, $reason] = [...explode(';', $entry, 2), ''];
                        $reports[] = ['by' => Values::id($uid) ?? 0, 'reason' => $reason, 'at' => intdiv((int) $at, 1000)];
                    }
                    if ($reports !== []) {
                        yield [($flag['type'] ?? '') === 'user' ? 'member' : 'post' => Values::id($flag['targetId'] ?? '') ?? 0, 'reports' => $reports];
                    }
                }
            }
        })());
    }

    /**
     * The profile fields administrators added (NodeBB 3.11 and later). Since
     * then "website" and "location" are such fields too; here every profile
     * has them.
     */
    private function ownFields(): int
    {
        $names = array_column($this->store->sorted(['user-custom-fields'])['user-custom-fields'] ?? [], 0);
        $definitions = $this->store->hashes(array_map(static fn (string $name): string => "user-custom-field:{$name}", $names));
        $fields = [];
        $read = [];
        foreach ($names as $place => $name) {
            $row = $definitions["user-custom-field:{$name}"] ?? [];
            if ($row === [] || $name === 'website' || $name === 'location') {
                continue;
            }
            $type = $row['type'] ?? '';
            $fields[] = new ImportedField(
                oldId: $place + 1,
                title: self::decode(($row['name'] ?? '') !== '' ? $row['name'] : $name),
                type: match ($type) {
                    'input-link' => 'url',
                    'select' => 'choice',
                    default => 'text',
                },
                choices: $type === 'select' ? array_map(self::decode(...), explode("\n", $row['select-options'] ?? '')) : [],
                audience: match ($row['visibility'] ?? 'all') {
                    '', 'all' => 'everyone',
                    'loggedin' => 'members',
                    default => 'staff',
                },
            );
            $read[$name] = [$place + 1, $type === 'select-multi'];
        }
        return $this->profileFields($fields, (function () use ($read): iterable {
            foreach ($this->objects('user', 'nextUid', 0) as $users) {
                $answers = [];
                foreach ($users as $uid => $user) {
                    foreach ($read as $name => [$field, $several]) {
                        $value = $user[$name] ?? '';
                        if ($value !== '') {
                            // Several choices are a JSON list.
                            $chosen = $several ? json_decode($value, true) : null;
                            $answers[] = ['member' => $uid, 'field' => $field, 'value' => self::decode(is_array($chosen) ? implode(', ', array_filter($chosen, is_string(...))) : $value)];
                        }
                    }
                }
                yield $answers;
            }
        })());
    }

    /** Members a member blocked: ignored here, which hides what they write. */
    private function blocks(): int
    {
        return $this->perMember('blocked_uids', function (int $user, array $entries): int {
            $done = 0;
            foreach ($entries as [$uid, $at]) {
                $ignored = $this->user($uid);
                if ($ignored > 0 && $this->writer->ignore($user, $ignored, intdiv((int) $at, 1000))) {
                    $done++;
                }
            }
            return $done;
        });
    }

    /**
     * Goes through every member's sorted set "uid:<uid>:<name>" (what they
     * upvoted, bookmarked, …), a batch of members at a time.
     *
     * @param \Closure(int, list<array{string, float}>, array<string, string>): int $write the member here, the
     *        set's members with their scores, and (withSettings) the member's NodeBB settings
     */
    private function perMember(string $name, \Closure $write, bool $withSettings = false): int
    {
        $count = 0;
        foreach ($this->ids('nextUid', 0) as $uids) {
            $users = $this->map->many('user', $uids);
            if ($users === []) {
                continue;
            }
            $sets = [];
            foreach ($this->store->sorted(array_map(static fn (int $uid): string => "uid:{$uid}:{$name}", array_keys($users))) as $key => $entries) {
                $sets[(int) substr($key, 4, -strlen(":{$name}"))] = $entries;
            }
            if ($sets === []) {
                continue;
            }
            $settings = $withSettings ? $this->store->hashes(array_map(static fn (int $uid): string => "user:{$uid}:settings", array_keys($sets))) : [];
            $count += $this->atomically(function () use ($sets, $users, $settings, $write): int {
                $done = 0;
                foreach ($sets as $uid => $entries) {
                    $done += $write($users[$uid], $entries, $settings["user:{$uid}:settings"] ?? []);
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * NodeBB's objects of one kind ("user:1", "user:2", …) up to the highest
     * number it gave out, a batch at a time; those that no longer exist are
     * left out.
     *
     * @return Generator<int, array<int, array<string, string>>> number => object
     */
    private function objects(string $prefix, string $counter, int $after): Generator
    {
        foreach ($this->ids($counter, $after) as $ids) {
            $objects = $this->store->hashes(array_map(static fn (int $id): string => "{$prefix}:{$id}", $ids));
            $batch = [];
            foreach ($ids as $id) {
                if (isset($objects["{$prefix}:{$id}"])) {
                    $batch[$id] = $objects["{$prefix}:{$id}"];
                }
            }
            if ($batch !== []) {
                yield $batch;
            }
        }
    }

    /**
     * @return Generator<int, list<int>>
     */
    private function ids(string $counter, int $after, int $size = self::BATCH): Generator
    {
        $last = (int) ($this->global[$counter] ?? 0);
        for ($from = max(0, $after) + 1; $from <= $last; $from += $size) {
            yield range($from, min($last, $from + $size - 1));
        }
    }

    /** The board's id of a NodeBB member, or 0 for guests, members of other sites and members not imported. */
    private function user(string $uid): int
    {
        $id = Values::id($uid);
        return $id !== null ? ($this->map->get('user', $id) ?? 0) : 0;
    }

    /**
     * The name a guest gave (NodeBB's "handle"), or a member of another
     * site's address ("jane@social.example").
     *
     * @param array<string, string> $post
     * @param array<string, string> $remote
     */
    private function guestName(array $post, array $remote = []): string
    {
        $name = trim($post['handle'] ?? '') ?: trim($remote['username'] ?? '');
        return mb_substr($name !== '' ? $name : 'Guest', 0, 50);
    }

    /**
     * A file NodeBB serves from its upload directory, by the address it
     * links to ("/assets/uploads/files/…", also below the forum's own path
     * or on its domain), in the directory given with --path: NodeBB's own
     * (public/uploads below it) or its upload directory itself.
     */
    private function upload(string $address): ?string
    {
        if ($this->from->path === '' || preg_match('~^(?:https?://[^/\s]+)?(?:/[^\s?#]*?)?/(?:assets/)?uploads/([^\s?#]+)~', trim($address), $m) !== 1) {
            return null;
        }
        $relative = self::relative(rawurldecode($m[1]));
        if ($relative === null) {
            return null;
        }
        foreach (['public/uploads/' . $relative, $relative] as $candidate) {
            $file = $this->from->file($candidate);
            if ($file !== null && is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    private function markdown(): NodebbMarkdown
    {
        return $this->markdown ??= new NodebbMarkdown(
            function (int $pid): ?array {
                $post = $this->map->get('post', $pid);
                $info = $post !== null ? $this->writer->postInfo($post) : null;
                return $post !== null && $info !== null ? ['id' => $post, 'username' => $info['username']] : null;
            },
            function (string $slug): ?string {
                if (!array_key_exists($slug, $this->memberNames)) {
                    if (count($this->memberNames) > 50_000) {
                        $this->memberNames = [];
                    }
                    $user = $this->writer->named('user', $slug);
                    $this->memberNames[$slug] = $user !== null ? $this->writer->usernameOf($user) : null;
                }
                return $this->memberNames[$slug];
            },
            array_filter($this->smilies, static fn (string $here, string $there): bool => $here !== $there && str_starts_with($here, ':'), ARRAY_FILTER_USE_BOTH),
        );
    }
}
