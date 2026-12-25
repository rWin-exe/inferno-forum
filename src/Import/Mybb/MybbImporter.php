<?php

declare(strict_types=1);

namespace Inferno\Import\Mybb;

use Closure;
use Generator;
use Inferno\Formatter\Formatter;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Import\MessageSubject;
use Inferno\Import\SerializedArray;
use Inferno\Import\Timezones;
use Inferno\Moderation\MacroSteps;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports a MyBB 1.8 board: user groups, members (with their passwords,
 * signatures, avatars and locations), forums and who may read them,
 * thread prefixes, threads, posts with attachments, polls, private
 * messages, bans, subscriptions, and reputation given for posts, which
 * becomes the board's like.
 *
 * MyBB keeps posts as the MyCode members typed. It stores a private
 * message once per member who has it and links no reply to what it
 * answers: messages between the same two members under the same subject
 * ("RE: …" aside) become one conversation. Redirects of moved threads lead
 * to the thread itself. Forums behind a password, and hidden ones, are
 * open only to administrators until they decide who else may see them.
 */
final class MybbImporter extends Importer
{
    private const int GUESTS = 1;
    private const int REGISTERED = 2;
    private const int SUPER_MODERATORS = 3;
    private const int ADMINISTRATORS = 4;
    private const int AWAITING_ACTIVATION = 5;
    /** How members get into a group (usergroups.type); 1 and 2 are for administrators to fill. */
    private const int JOIN_AT_ONCE = 3;
    private const int JOIN_ON_REQUEST = 4;
    private const int JOIN_BY_INVITATION = 5;
    private const string POLL_SEPARATOR = '||~|~||';
    /** The text colour in a snippet of CSS or HTML, not a background-color. */
    private const string CSS_COLOR = '/(?<![\w-])color\s*:\s*([^;"\'<>]+)/i';

    /** @var array<string, string> */
    private array $settings = [];
    /** @var array<int, array<string, scalar|null>> MyBB's groups by id */
    private array $groups = [];
    /** @var list<int> the forums threads can be in and every member may read */
    private array $openForums = [];
    /** @var list<string> the codes MyBB showed as smilies; its own, where no table of them is there */
    private array $smileyCodes = MarkdownWriter::TEXT_SMILIES;

    #[Override]
    public static function key(): string
    {
        return 'mybb';
    }

    #[Override]
    public static function title(): string
    {
        return 'MyBB 1.8';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'mybb_';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['settings', 'users', 'usergroups', 'forums', 'threads', 'posts']);
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->source->select("SELECT name, value FROM {$this->table('settings')}") as $row) {
            $this->settings[(string) $row['name']] = (string) $row['value'];
        }
        // MyBB records its version in the data cache, serialized.
        $cache = $this->hasTable('datacache') ? (string) ($this->source->scalar("SELECT cache FROM {$this->table('datacache')} WHERE title = 'version'") ?? '') : '';
        if (preg_match('/s:7:"version";s:\d+:"([^"]*)"/', $cache, $m) === 1 && !str_starts_with($m[1], '1.8')) {
            return ["This is MyBB \"{$m[1]}\"; the importer reads MyBB 1.8."];
        }
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Smilies' => $this->ownSmilies(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Ignored members' => $this->ignored(...),
            'Group leaders and requests' => $this->leaders(...),
            'Referrals' => $this->referrals(...),
            'Forums' => $this->forums(...),
            'Thread prefixes' => $this->prefixes(...),
            'Threads' => $this->threads(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Announcements' => $this->announcements(...),
            'Polls' => $this->polls(...),
            'Conversations' => $this->conversations(...),
            'Bans' => $this->bans(...),
            'Members held back' => $this->held(...),
            'Warnings and notes' => $this->warningsAndNotes(...),
            'Open reports' => $this->reported(...),
            'User titles' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched threads and forums' => $this->watches(...),
            'Likes' => $this->likes(...),
            'Moderator tools' => $this->modTools(...),
            'Help documents' => $this->documents(...),
        ];
    }

    /** Smilies of the board's own; those MyBB comes with are mostly emoji here. */
    private function ownSmilies(): int
    {
        if (!$this->hasTable('smilies')) {
            return 0;
        }
        $this->smileyCodes = [];
        $smilies = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('smilies')} ORDER BY disporder, sid") as $row) {
            // One smilie can have several codes, one per line.
            $codes = array_values(array_filter(array_map(trim(...), explode("\n", self::decode($row['find']))), static fn (string $code): bool => $code !== ''));
            $picture = self::relative((string) $row['image']);
            $this->smileyCodes = [...$this->smileyCodes, ...$codes];
            $smilies[] = [
                'id' => (int) $row['sid'],
                'codes' => $codes,
                'picture' => (string) $row['image'],
                'path' => $this->from->file($picture ?? ''),
                'name' => self::decode($row['name']),
                'order' => (int) $row['disporder'],
            ];
        }
        return $this->importSmilies($smilies);
    }

    private function importGroups(): int
    {
        $created = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('usergroups')} ORDER BY gid") as $row) {
            $id = (int) $row['gid'];
            $this->groups[$id] = $row;
            $system = match ($id) {
                self::GUESTS => SystemGroup::Guest,
                self::REGISTERED, self::AWAITING_ACTIVATION => SystemGroup::Registered,
                self::SUPER_MODERATORS => SystemGroup::Moderator,
                self::ADMINISTRATORS => SystemGroup::Administrator,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            if ((int) $row['isbannedgroup'] === 1) {
                // Being banned is a ban here, not a group.
                continue;
            }
            $title = self::html((string) $row['title']);
            $existed = $this->map->get('group', $id) !== null;
            // Names are styled with a snippet of HTML, as in <span style="color: #cc00cc;">{username}</span>.
            $style = preg_match(self::CSS_COLOR, (string) ($row['namestyle'] ?? ''), $m) === 1 ? GroupStyle::fromColor($m[1]) : GroupStyle::None;
            $staff = (int) $row['cancp'] === 1 || (int) $row['issupermod'] === 1 || (int) $row['canmodcp'] === 1;
            $this->writer->group($id, $title, $style, $staff ? GroupAccess::Internal : match ((int) ($row['type'] ?? 0)) {
                self::JOIN_AT_ONCE => GroupAccess::Open,
                self::JOIN_ON_REQUEST => GroupAccess::Request,
                self::JOIN_BY_INVITATION => GroupAccess::Invite,
                default => GroupAccess::Internal,
            }, Formatter::escapeText(self::html((string) ($row['description'] ?? ''))));
            if ($existed) {
                continue;
            }
            $created++;
            if ((int) $row['cancp'] === 1) {
                $this->report->note("Members of \"{$title}\" could use MyBB's admin area; make them administrators here if they still should be.");
            } elseif ((int) $row['issupermod'] === 1 || (int) $row['canmodcp'] === 1) {
                $this->report->note("Members of \"{$title}\" were moderators in MyBB; give the group moderation permissions here if they still should be.");
            }
        }
        $this->map->preload('group');
        return $created;
    }

    private function leaders(): int
    {
        $leaders = $this->hasTable('groupleaders') ? $this->source->select("SELECT gid, uid FROM {$this->table('groupleaders')} ORDER BY gid, uid") : [];
        $waiting = $this->hasTable('joinrequests') ? $this->source->select("SELECT * FROM {$this->table('joinrequests')} ORDER BY rid") : [];
        return $this->groupRoles(
            array_map(static fn (array $row): array => [(int) $row['gid'], (int) $row['uid']], $leaders),
            array_map(static fn (array $row): array => [
                'group' => (int) $row['gid'], 'user' => (int) $row['uid'], 'note' => self::entities((string) ($row['reason'] ?? '')),
                'at' => (int) $row['dateline'], 'invited' => (int) ($row['invite'] ?? 0) === 1,
            ], $waiting),
        );
    }

    /** Whom new members had named as the one who sent them. */
    private function referrals(): int
    {
        if (!$this->hasColumn('users', 'referrer')) {
            return 0;
        }
        return $this->invitedMembers((function (): iterable {
            foreach ($this->batches('users', 'uid', 0, 'referrer > 0') as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['uid'], 'inviter' => (int) $row['referrer'], 'at' => (int) $row['regdate']], $rows);
            }
        })());
    }

    /**
     * MyBB's own fields "Location" and "Bio", which every profile has here.
     *
     * @return array<'location'|'about', int> what it is => the number of its field
     */
    private function profileParts(): array
    {
        $parts = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('profilefields')} ORDER BY fid") as $row) {
            $part = match (mb_strtolower(trim((string) $row['name']))) {
                'location' => 'location',
                'bio' => 'about',
                default => null,
            };
            if ($part !== null && self::fieldType($row)[1] === []) {
                $parts[$part] ??= (int) $row['fid'];
            }
        }
        return $parts;
    }

    /**
     * A field's type and options, which MyBB keeps together, one per line.
     *
     * @param array<string, scalar|null> $row
     * @return array{string, list<string>}
     */
    private static function fieldType(array $row): array
    {
        $lines = array_map(trim(...), explode("\n", trim((string) ($row['type'] ?? 'text'))));
        return [$lines[0], array_values(array_filter(array_slice($lines, 1), static fn (string $line): bool => $line !== ''))];
    }

    /** The other profile fields, MyBB's "Sex" among them, and what members entered. */
    private function ownFields(): int
    {
        if ($this->missingTables(['profilefields', 'userfields']) !== []) {
            return 0;
        }
        $parts = $this->profileParts();
        $fields = [];
        $read = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('profilefields')} ORDER BY disporder, fid") as $row) {
            $id = (int) $row['fid'];
            if (in_array($id, $parts, true)) {
                continue;
            }
            [$type, $choices] = self::fieldType($row);
            $several = $type === 'multiselect' || $type === 'checkbox';
            $groups = trim((string) $row['viewableby']);
            $listed = array_map(intval(...), explode(',', $groups));
            $fields[] = new ImportedField(
                oldId: $id,
                title: self::html((string) $row['name']),
                type: match (true) {
                    $type === 'textarea' => 'textarea',
                    $choices !== [] && !$several => 'choice',
                    default => 'text',
                },
                description: self::html((string) $row['description']),
                choices: $several ? [] : array_map(self::html(...), $choices),
                maxLength: $choices === [] ? (int) $row['maxlength'] : 0,
                isRequired: (int) $row['required'] === 1,
                // Everyone (-1), nobody but administrators (nothing), or some groups.
                audience: match (true) {
                    (int) $row['profile'] !== 1 || $groups === '' => 'staff',
                    $groups === '-1' || in_array(self::GUESTS, $listed, true) => 'everyone',
                    in_array(self::REGISTERED, $listed, true) => 'members',
                    default => 'staff',
                },
                showInPosts: (int) $row['postbit'] === 1,
            );
            $read["fid{$id}"] = [$id, (int) $row['allowmycode'] === 1 && $choices === []];
        }
        return $this->profileFields($fields, (function () use ($read): iterable {
            foreach ($this->batches('userfields', 'ufid', 0) as $rows) {
                $answers = [];
                foreach ($rows as $row) {
                    foreach ($read as $column => [$field, $mycode]) {
                        $stored = (string) ($row[$column] ?? '');
                        if (trim($stored) !== '') {
                            // Several choices stand on lines of their own.
                            $value = $mycode ? implode("\n", array_map($this->plain(...), explode("\n", $stored))) : implode(', ', array_filter(array_map(self::html(...), explode("\n", $stored)), static fn (string $line): bool => $line !== ''));
                            $answers[] = ['member' => (int) $row['ufid'], 'field' => $field, 'value' => $value];
                        }
                    }
                }
                yield $answers;
            }
        })());
    }

    /** The members on a member's ignore list ("5,9"); buddies stay behind, since following somebody here brings alerts. */
    private function ignored(): int
    {
        return $this->ignoredMembers((function (): iterable {
            foreach ($this->batches('users', 'uid', 0, "ignorelist <> ''") as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach (array_filter(array_map(intval(...), explode(',', (string) $row['ignorelist']))) as $ignored) {
                        $batch[] = ['member' => (int) $row['uid'], 'ignored' => $ignored, 'at' => 0];
                    }
                }
                yield $batch;
            }
        })());
    }

    private function members(): int
    {
        $count = 0;
        // Two of MyBB's own fields are parts of every profile here.
        $ofProfile = $this->hasTable('profilefields') && $this->hasTable('userfields') ? $this->profileParts() : [];
        $hasActivation = $this->hasTable('awaitingactivation');
        $hasBanned = $this->hasTable('banned');
        foreach ($this->batches('users', 'uid', $this->map->last('user'), '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['uid'], $rows);
            $parts = [];
            foreach ($ofProfile !== [] ? $this->source->select("SELECT * FROM {$this->table('userfields')} WHERE ufid IN (?)", [$ids]) : [] as $row) {
                foreach ($ofProfile as $part => $field) {
                    $parts[(int) $row['ufid']][$part] = self::html((string) ($row["fid{$field}"] ?? ''));
                }
            }
            $activation = [];
            foreach ($hasActivation ? $this->source->select("SELECT uid, type FROM {$this->table('awaitingactivation')} WHERE uid IN (?)", [$ids]) : [] as $row) {
                $activation[(int) $row['uid']][] = (string) $row['type'];
            }
            // MyBB keeps the groups of banned members with their ban, to give them back when it ends.
            $beforeBan = [];
            foreach ($hasBanned ? $this->source->select("SELECT uid, oldgroup, oldadditionalgroups FROM {$this->table('banned')} WHERE uid IN (?)", [$ids]) : [] as $row) {
                $beforeBan[(int) $row['uid']] = [(int) $row['oldgroup'], (string) $row['oldadditionalgroups']];
            }

            $count += $this->atomically(function () use ($rows, $parts, $activation, $beforeBan): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['uid'];
                    [$primary, $additional] = $this->isBannedGroup((int) $row['usergroup']) && isset($beforeBan[$oldId])
                        ? $beforeBan[$oldId]
                        : [(int) $row['usergroup'], (string) $row['additionalgroups']];
                    $mapped = $this->groupsOf($primary, $additional);
                    $password = self::password((string) $row['password'], (string) $row['salt']);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $this->writer->user(
                        oldId: $oldId,
                        username: self::entities((string) $row['username']),
                        email: (string) $row['email'],
                        passwordHash: $password,
                        primaryGroupId: match (true) {
                            in_array(SystemGroup::Administrator->value, $mapped, true) => SystemGroup::Administrator->value,
                            in_array(SystemGroup::Moderator->value, $mapped, true) => SystemGroup::Moderator->value,
                            default => SystemGroup::Registered->value,
                        },
                        groupIds: array_values(array_diff($mapped, [SystemGroup::Guest->value])),
                        createdAt: (int) $row['regdate'],
                        lastActivityAt: max((int) $row['lastactive'], (int) $row['lastvisit']),
                        state: (int) $row['usergroup'] !== self::AWAITING_ACTIVATION ? 'valid'
                            // Waiting for an administrator (alone or after confirming the address): still so.
                            : (array_intersect($activation[$oldId] ?? [], ['a', 'b']) !== [] ? 'moderated' : 'email_pending'),
                        signature: $this->markdown((string) $row['signature']),
                        website: (string) $row['website'],
                        location: $parts[$oldId]['location'] ?? '',
                        timezone: Timezones::fromOffset((string) $row['timezone']),
                        locale: $this->writer->locale((string) $row['language']),
                        showOnline: (int) $row['invisible'] !== 1,
                        allowConversations: (int) $row['receivepms'] === 1,
                        customTitle: self::entities((string) $row['usertitle']),
                        avatarPath: $this->avatar((string) $row['avatar'], (string) $row['avatartype']),
                        about: $parts[$oldId]['about'] ?? '',
                        // "7-11-1990", the year left out by who liked; members chose whether others saw it, or their age only.
                        birthday: ($row['birthdayprivacy'] ?? '') === 'all' && preg_match('/^(\d+)-(\d+)-(\d*)$/', (string) ($row['birthday'] ?? ''), $born) === 1
                            ? [(int) $born[1], (int) $born[2], (int) $born[3]]
                            : null,
                    );
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        return $count;
    }

    /**
     * What a member's groups are here.
     *
     * @param string $additional their numbers, with commas between them
     * @return list<int>
     */
    private function groupsOf(int $primary, string $additional): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (int $group): ?int => $this->map->get('group', $group),
            [$primary, ...array_map(intval(...), array_filter(explode(',', $additional), is_numeric(...)))],
        ))));
    }

    /** An uploaded or gallery avatar, as a file of the old board ("./uploads/avatars/avatar_3.png?dateline=…"). */
    private function avatar(string $avatar, string $type): ?string
    {
        if (!in_array($type, ['upload', 'gallery'], true)) {
            return null;
        }
        $relative = self::relative(explode('?', $avatar, 2)[0]);
        return $relative !== null ? $this->from->file($relative) : null;
    }

    /** A password hash the board can check, or "" when the member must choose a new one. */
    private static function password(string $hash, string $salt): string
    {
        return match (true) {
            preg_match('/^[a-f0-9]{32}$/i', $hash) === 1 && $salt !== '' => LegacyPasswords::mybb($salt, $hash),
            // Plugins that switch MyBB to PHP's own hashing.
            preg_match('/^\$(?:2[aby]|argon2i|argon2id)\$/', $hash) === 1 => $hash,
            default => '',
        };
    }

    private function forums(): int
    {
        $this->writer->removeDefaultForums();
        $rows = $this->source->select("SELECT * FROM {$this->table('forums')}");
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['fid']] = $row;
        }
        // Parents before their children, each level in MyBB's order.
        usort($rows, static fn (array $a, array $b): int => [substr_count((string) $a['parentlist'], ','), (int) $a['disporder'], (int) $a['fid']]
            <=> [substr_count((string) $b['parentlist'], ','), (int) $b['disporder'], (int) $b['fid']]);
        $access = $this->forumAccess($byId);
        $this->openForums = $this->openForums($byId, $access);
        $created = 0;
        $this->atomically(function () use ($rows, $access, &$created): void {
            foreach ($rows as $row) {
                $oldId = (int) $row['fid'];
                if ($this->map->get('forum', $oldId) !== null) {
                    continue;
                }
                $link = trim((string) $row['linkto']);
                $id = $this->writer->node(
                    oldId: $oldId,
                    type: $row['type'] === 'c' ? 'category' : ($link !== '' ? 'link' : 'forum'),
                    title: self::html((string) $row['name']),
                    parentId: (int) $row['pid'] > 0 ? ($this->map->get('forum', (int) $row['pid']) ?? 0) : 0,
                    displayOrder: (int) $row['disporder'],
                    description: self::html((string) $row['description']),
                    linkUrl: $link,
                    allowPosting: (int) $row['open'] === 1,
                    requirePrefix: (int) ($row['requireprefix'] ?? 0) === 1,
                    countMessages: (int) ($row['usepostcounts'] ?? 1) === 1,
                    sort: match ((string) ($row['defaultsortby'] ?? '')) {
                        'subject' => ThreadSort::Title,
                        'started' => ThreadSort::Created,
                        'replies' => ThreadSort::Replies,
                        'views' => ThreadSort::Views,
                        default => ThreadSort::LastPost,
                    },
                    // Rules MyBB showed (rulestype 1 to 3), with their title.
                    rules: (int) ($row['rulestype'] ?? 0) > 0 && trim((string) ($row['rules'] ?? '')) !== ''
                        ? trim((trim((string) ($row['rulestitle'] ?? '')) !== '' ? '**' . self::html((string) $row['rulestitle']) . "**\n\n" : '') . $this->markdown((string) $row['rules']))
                        : '',
                );
                $this->writer->nodeAccess($id, $access[$oldId] ?? []);
                $created++;
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    /**
     * Who may see each forum (canview) and read its threads (canviewthreads),
     * as MyBB decides it: a group's settings for the forum, else those of the
     * nearest forum above it that has some, else the group's own. Members who
     * could see only their own threads (canonlyviewownthreads) see only theirs
     * here too; forums behind a password, and hidden ones, are for administrators.
     * In the same way who may start threads (canpostthreads) and reply
     * (canpostreplys), and whose waited for approval (modthreads, modposts).
     *
     * @param array<int, array<string, scalar|null>> $forums
     * @return array<int, array<int, ForumAccess>> forum => board group => what it may
     */
    private function forumAccess(array $forums): array
    {
        $settings = [];
        foreach ($this->hasTable('forumpermissions') ? $this->source->select("SELECT * FROM {$this->table('forumpermissions')}") : [] as $row) {
            $settings[(int) $row['fid']][(int) $row['gid']] = $row;
        }
        $access = [];
        $restricted = [];
        $ownOnly = [];
        foreach ($forums as $fid => $forum) {
            $chain = array_values(array_filter(array_map(intval(...), explode(',', (string) $forum['parentlist']))));
            $hidden = false;
            foreach ($chain as $ancestor) {
                $hidden = $hidden || (int) ($forums[$ancestor]['active'] ?? 1) !== 1 || (string) ($forums[$ancestor]['password'] ?? '') !== '';
            }
            if ($hidden) {
                // Nobody but administrators (whom nodeAccess() always lets in).
                foreach (array_unique(array_values($this->map->many('group', array_keys($this->groups)))) as $boardGroup) {
                    $access[$fid][$boardGroup] = ForumAccess::none();
                }
                $restricted[] = self::html((string) $forum['name']);
                continue;
            }
            foreach ($this->groups as $gid => $group) {
                $boardGroup = $this->map->get('group', $gid);
                // Members waiting for activation are registered members here, with their rights, not more.
                if ($boardGroup === null || $gid === self::AWAITING_ACTIVATION) {
                    continue;
                }
                $own = $group;
                foreach ($chain as $ancestor) {
                    $own = $settings[$ancestor][$gid] ?? $own;
                }
                $view = (int) $own['canview'] === 1;
                $read = $view && (int) $own['canviewthreads'] === 1;
                $others = $read && (int) ($own['canonlyviewownthreads'] ?? 0) !== 1;
                $reply = (int) ($own['canpostreplys'] ?? 1) === 1;
                if ($reply && $others && (int) ($own['canonlyreplyownthreads'] ?? 0) === 1) {
                    $reply = false;
                    if ($gid !== self::GUESTS && $forum['type'] !== 'c') {
                        $ownOnly[self::html((string) $forum['name'])][] = self::html((string) $group['title']);
                    }
                }
                // Several of MyBB's groups can be one of the board's: any may.
                $access[$fid][$boardGroup] = new ForumAccess(
                    view: $view,
                    read: $read,
                    others: $others,
                    start: (int) ($own['canpostthreads'] ?? 1) === 1,
                    reply: $reply,
                    threadsHeld: (int) ($own['modthreads'] ?? 0) === 1,
                    repliesHeld: (int) ($own['modposts'] ?? 0) === 1,
                )->with($access[$fid][$boardGroup] ?? null);
            }
        }
        if ($restricted !== []) {
            $this->report->note('Forums behind a password or hidden in MyBB are open only to administrators until you allow others: ' . implode(', ', $restricted) . '.');
        }
        if ($ownOnly !== []) {
            $this->report->note('In these forums members could reply to their own threads only, which the board does not know; they cannot reply there until you allow it: ' . self::forumGroups($ownOnly) . '.');
        }
        if ($this->hasTable('moderators') && (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('moderators')}") > 0) {
            $this->report->note("MyBB's forum moderators were not carried over: give their groups moderation permissions in those forums.");
        }
        return $this->noMoreThanBefore(
            $access,
            array_map(static fn (array $forum): array => [
                'name' => self::html((string) $forum['name']), 'parent' => (int) $forum['pid'], 'threads' => $forum['type'] !== 'c' && trim((string) $forum['linkto']) === '',
            ], $forums),
            array_map(
                fn (array $row): array => [$this->groupsOf((int) $row['usergroup'], (string) $row['additionalgroups']), (int) $row['members']],
                $this->source->select("SELECT usergroup, additionalgroups, COUNT(*) AS members FROM {$this->table('users')} GROUP BY usergroup, additionalgroups"),
            ),
        );
    }

    private function prefixes(): int
    {
        if (!$this->hasTable('threadprefixes')) {
            return 0;
        }
        $forums = array_values($this->map->many('forum', array_map(intval(...), $this->source->column("SELECT fid FROM {$this->table('forums')} WHERE type = 'f'"))));
        $count = 0;
        $order = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('threadprefixes')} ORDER BY pid") as $row) {
            $where = trim((string) $row['forums']);
            $this->writer->prefix(
                oldId: (int) $row['pid'],
                title: self::html((string) $row['prefix']),
                style: preg_match(self::CSS_COLOR, (string) $row['displaystyle'], $m) === 1 ? PrefixStyle::fromColor($m[1]) : PrefixStyle::Neutral,
                nodeIds: $where === '-1' ? $forums : array_values($this->map->many('forum', array_map(intval(...), array_values(array_filter(explode(',', $where), is_numeric(...)))))),
                displayOrder: $order += 10,
            );
            $count++;
        }
        $this->map->preload('prefix');
        return $count;
    }

    private function threads(): int
    {
        $count = 0;
        foreach ($this->batches('threads', 'tid', $this->map->last('thread'), "closed NOT LIKE 'moved|%'") as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $node = $this->map->get('forum', (int) $row['fid']);
                    if ($node === null) {
                        continue;
                    }
                    $user = $this->user((int) $row['uid']);
                    $state = self::state((int) $row['visible']);
                    $id = $this->writer->thread(
                        oldId: (int) $row['tid'],
                        nodeId: $node,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (self::entities((string) $row['username']) ?: 'Guest'),
                        title: self::entities((string) $row['subject']),
                        createdAt: (int) $row['dateline'],
                        viewCount: (int) $row['views'],
                        sticky: (int) $row['sticky'] === 1,
                        locked: (string) $row['closed'] === '1',
                        state: $state,
                        prefixId: (int) $row['prefix'] > 0 ? ($this->map->get('prefix', (int) $row['prefix']) ?? 0) : 0,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, 0, (int) ($row['deletetime'] ?? 0));
                    }
                    $done++;
                }
                return $done;
            });
        }
        // A redirect left where a thread was moved from leads to the thread.
        foreach ($this->source->select("SELECT tid, closed FROM {$this->table('threads')} WHERE closed LIKE 'moved|%'") as $row) {
            $target = $this->map->get('thread', (int) substr((string) $row['closed'], 6));
            if ($target !== null && $this->map->get('thread', (int) $row['tid']) === null) {
                $this->map->set('thread', (int) $row['tid'], $target);
            }
        }
        return $count;
    }

    /**
     * The forums threads can be in and every member may read, in the order the forum showed them.
     *
     * @param array<int, array<string, scalar|null>> $forums
     * @param array<int, array<int, ForumAccess>> $access
     * @return list<int>
     */
    private function openForums(array $forums, array $access): array
    {
        $members = $this->map->get('group', self::REGISTERED) ?? 0;
        $children = [];
        foreach ($forums as $fid => $forum) {
            $children[(int) $forum['pid']][$fid] = [(int) $forum['disporder'], $fid];
        }
        $open = [];
        $below = function (int $parent) use (&$below, &$open, $children, $forums, $access, $members): void {
            $level = $children[$parent] ?? [];
            asort($level);
            foreach (array_keys($level) as $fid) {
                $may = $access[$fid][$members] ?? null;
                if ($forums[$fid]['type'] === 'f' && trim((string) $forums[$fid]['linkto']) === '' && $may?->read === true && $may->others) {
                    $open[] = $fid;
                }
                $below($fid);
            }
        };
        $below(0);
        return $open;
    }

    private function announcements(): int
    {
        if (!$this->hasTable('announcements')) {
            return 0;
        }
        $forums = [];
        foreach ($this->source->select("SELECT fid, parentlist FROM {$this->table('forums')} WHERE type = 'f' AND linkto = ''") as $row) {
            $forums[(int) $row['fid']] = array_map(intval(...), explode(',', (string) $row['parentlist']));
        }
        return $this->announced((function (): Generator {
            foreach ($this->batches('announcements', 'aid', $this->map->last('announcement')) as $rows) {
                yield array_map(function (array $row): array {
                    $text = (string) $row['message'];
                    return [
                        'id' => (int) $row['aid'], 'forum' => max(0, (int) $row['fid']), 'by' => (int) $row['uid'], 'title' => self::entities((string) $row['subject']),
                        'message' => $this->markdown((int) ($row['allowhtml'] ?? 0) === 1 ? self::withoutHtml($text) : $text, (int) ($row['allowsmilies'] ?? 1) === 1),
                        'starts' => (int) $row['startdate'], 'ends' => (int) $row['enddate'],
                    ];
                }, $rows);
            }
        })(), $forums, $this->openForums);
    }

    /** What administrators wrote as HTML in an announcement, as the BBCode MyBB allows beside it. */
    private static function withoutHtml(string $text): string
    {
        $text = preg_replace(
            ['~<br\s*/?>\n?~i', '~</p>\s*~i', '~<li[^>]*>~i', '~<a\s[^>]*href=(["\'])(https?://[^"\']+)\1[^>]*>(.*?)</a>~is', '~<img\s[^>]*src=(["\'])(https?://[^"\']+)\1[^>]*>~i', '~<(?:strong|b)>(.*?)</(?:strong|b)>~is', '~<(?:em|i)>(.*?)</(?:em|i)>~is'],
            ["\n", "\n\n", "\n[*]", '[url=$2]$3[/url]', '[img]$2[/img]', '[b]$1[/b]', '[i]$1[/i]'],
            $text,
        ) ?? $text;
        return trim(self::decode(strip_tags($text)));
    }

    private function attachments(): int
    {
        if (!$this->hasTable('attachments') || (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attachments')} WHERE pid > 0") === 0) {
            return 0;
        }
        if ($this->from->path === '') {
            $this->report->warn("Attachments were not imported: give the old board's directory (--path) to bring them over.");
            return 0;
        }
        $waiting = (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attachments')} WHERE pid > 0 AND visible <> 1");
        if ($waiting > 0) {
            $this->report->warn("{$waiting} attachments were waiting for approval in MyBB and were left out.");
        }
        $directory = self::relative($this->settings['uploadspath'] ?? './uploads') ?? 'uploads';
        $count = 0;
        foreach ($this->batches('attachments', 'aid', $this->map->last('attachment'), 'pid > 0 AND visible = 1', [], 100) as $rows) {
            foreach ($rows as $row) {
                $file = self::relative((string) $row['attachname']);
                if ($file === null) {
                    $this->report->count('attachment files missing');
                    continue;
                }
                $id = $this->writer->attachment(
                    oldId: (int) $row['aid'],
                    path: (string) $this->from->file($directory . '/' . $file),
                    filename: self::entities((string) $row['filename']),
                    userId: $this->user((int) $row['uid']),
                    key: 'import:mybb:' . (int) $row['pid'],
                    createdAt: (int) $row['dateuploaded'],
                    downloads: (int) $row['downloads'],
                );
                $count += $id !== null ? 1 : 0;
            }
        }
        return $count;
    }

    private function posts(): int
    {
        $count = 0;
        $hasAttachments = $this->hasTable('attachments');
        $attachment = function (array $attributes, string $filename): ?int {
            $aid = $attributes['default'] ?? '';
            return ctype_digit($aid) ? $this->map->get('attachment', (int) $aid) : null;
        };
        foreach ($this->batches('posts', 'pid', $this->map->last('post'), '1 = 1', [], 250) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['pid'], $rows);
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['tid'], $rows));
            $withFiles = $hasAttachments ? array_flip(array_map(intval(...), $this->source->column("SELECT DISTINCT pid FROM {$this->table('attachments')} WHERE visible = 1 AND pid IN (?)", [$ids]))) : [];
            $count += $this->atomically(function () use ($rows, $threads, $withFiles, $attachment): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $threads[(int) $row['tid']] ?? null;
                    if ($thread === null) {
                        continue;
                    }
                    $oldId = (int) $row['pid'];
                    $user = $this->user((int) $row['uid']);
                    $state = self::state((int) $row['visible']);
                    $name = $user > 0 ? $this->writer->usernameOf($user) : (self::entities((string) $row['username']) ?: 'Guest');
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $name,
                        createdAt: (int) $row['dateline'],
                        message: $this->markdown((string) $row['message'], (int) $row['smilieoff'] !== 1, self::entities((string) $row['username']) ?: $name, $attachment),
                        attachments: isset($withFiles[$oldId]) ? $this->writer->pendingAttachments('import:mybb:' . $oldId) : [],
                        state: $state,
                        editCount: (int) $row['edittime'] > 0 ? 1 : 0,
                        lastEditAt: (int) $row['edittime'],
                        lastEditUserId: $this->user((int) $row['edituid']),
                        ip: self::ip($row['ipaddress']),
                    );
                    if ($state === 'deleted') {
                        // MyBB does not record when a post was deleted.
                        $this->writer->deletion('post', $id, 0, (int) $row['dateline']);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    private function polls(): int
    {
        if (!$this->hasTable('polls')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('polls', 'pid', 0, '1 = 1', [], 200) as $rows) {
            foreach ($rows as $row) {
                $thread = $this->map->get('thread', (int) $row['tid']);
                if ($thread === null) {
                    continue;
                }
                $options = array_map(fn (string $option): string => $this->plain($option), explode(self::POLL_SEPARATOR, (string) $row['options']));
                $votes = [];
                $lastVote = (int) $row['dateline'];
                foreach ($this->hasTable('pollvotes') ? $this->source->select("SELECT uid, voteoption, dateline FROM {$this->table('pollvotes')} WHERE pid = ?", [(int) $row['pid']]) : [] as $vote) {
                    $user = $this->user((int) $vote['uid']);
                    // MyBB counts options from 1.
                    if ($user > 0 && isset($options[(int) $vote['voteoption'] - 1])) {
                        $votes[] = ['user' => $user, 'option' => (int) $vote['voteoption'] - 1, 'at' => (int) $vote['dateline']];
                        $lastVote = max($lastVote, (int) $vote['dateline']);
                    }
                }
                $this->writer->poll(
                    threadId: $thread,
                    question: $this->plain((string) $row['question']),
                    options: $options,
                    votes: $votes,
                    maxChoices: (int) $row['multiple'] === 1 ? max(0, (int) $row['maxoptions']) : 1,
                    changeVote: false,
                    // A poll closed by hand ended, as far as anyone can tell, with its last vote.
                    closeAt: (int) $row['closed'] === 1 ? $lastVote : ((int) $row['timeout'] > 0 ? (int) $row['dateline'] + (int) $row['timeout'] * 86400 : 0),
                    createdAt: (int) $row['dateline'],
                );
                $count++;
            }
        }
        return $count;
    }

    /**
     * MyBB keeps a copy of each private message for every recipient, and one
     * in the sender's sent items. Copies are grouped by the two members they
     * are between and the subject without its "RE:", so a message, its
     * replies and the copies of all of them become one conversation. A
     * message to several members becomes a conversation with each, as each
     * of them saw it (blind copies stay blind).
     */
    private function conversations(): int
    {
        if (!$this->hasTable('privatemessages')) {
            return 0;
        }
        // Which copies belong together: only ids are kept, so large boards fit in memory. Each conversation
        // is known by the first copy that is its alone (a sender's copy to several members is in several).
        $groups = [];
        $first = [];
        $last = 0;
        while (true) {
            $rows = $this->source->select(
                "SELECT pmid, uid, toid, fromid, recipients, subject FROM {$this->table('privatemessages')} WHERE pmid > ? AND folder <> 3 AND fromid > 0 ORDER BY pmid LIMIT 2000",
                [$last],
            );
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $last = (int) $row['pmid'];
                $from = (int) $row['fromid'];
                $owner = (int) $row['uid'];
                $others = match (true) {
                    $owner !== $from => [$owner],
                    (int) $row['toid'] > 0 => [(int) $row['toid']],
                    default => self::recipients((string) $row['recipients']),
                };
                $topic = substr(md5(MessageSubject::bare((string) $row['subject'])), 0, 12);
                foreach ($others as $other) {
                    if ($other > 0 && $other !== $from) {
                        $key = min($from, $other) . ':' . max($from, $other) . ':' . $topic;
                        $groups[$key] = ($groups[$key] ?? '') . pack('N', $last);
                        if (count($others) === 1) {
                            $first[$key] ??= $last;
                        }
                    }
                }
            }
        }
        // Copies to several members that the others all deleted are not a conversation of their own.
        asort($first);
        $done = $this->map->many('conversation', array_values($first));
        $count = 0;
        foreach (array_chunk(array_keys(array_filter($first, static fn (int $id): bool => !isset($done[$id]))), 50) as $keys) {
            $ids = [];
            foreach ($keys as $key) {
                array_push($ids, ...Value::ints(unpack('N*', $groups[$key])));
            }
            $copies = [];
            foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
                foreach ($this->source->select("SELECT pmid, uid, fromid, folder, subject, message, dateline, status, smilieoff, ipaddress FROM {$this->table('privatemessages')} WHERE pmid IN (?)", [$chunk]) as $row) {
                    $copies[(int) $row['pmid']] = $row;
                }
            }
            foreach ($keys as $key) {
                $count += $this->conversation($first[$key], $key, array_values(array_filter(array_map(
                    static fn (int $id): ?array => $copies[$id] ?? null,
                    Value::ints(unpack('N*', $groups[$key])),
                )))) ? 1 : 0;
            }
        }
        return $count;
    }

    /**
     * @param list<array<string, scalar|null>> $copies every copy of the conversation's messages
     */
    private function conversation(int $oldId, string $key, array $copies): bool
    {
        [$a, $b] = array_map(intval(...), explode(':', $key));
        $participants = [];
        foreach ([$a, $b] as $member) {
            $user = $this->user($member);
            if ($user > 0) {
                $participants[$member] = $user;
            }
        }
        if (count($participants) < 2) {
            return false;
        }
        $read = [$participants[$a] => true, $participants[$b] => true];
        $messages = [];
        $folders = [];
        foreach ($copies as $copy) {
            $from = (int) $copy['fromid'];
            if ((int) $copy['uid'] !== $from && isset($participants[(int) $copy['uid']])) {
                // A copy a recipient had: read, replied to or forwarded unless MyBB says unread.
                $read[$participants[(int) $copy['uid']]] = $read[$participants[(int) $copy['uid']]] && (int) $copy['status'] !== 0;
            }
            // MyBB's own folders are 0 to 4; each member's own come after them.
            if ((int) $copy['folder'] > 4 && isset($participants[(int) $copy['uid']])) {
                $folders[(int) $copy['uid']] = (int) $copy['folder'];
            }
            // The sender's copy and the recipient's are one message.
            $messages[$from . ':' . (int) $copy['dateline'] . ':' . md5((string) $copy['subject'])] ??= $copy;
        }
        if ($messages === []) {
            return false;
        }
        usort($messages, static fn (array $x, array $y): int => [(int) $x['dateline'], (int) $x['pmid']] <=> [(int) $y['dateline'], (int) $y['pmid']]);
        $rows = array_map(function (array $message) use ($participants): array {
            $user = $participants[(int) $message['fromid']] ?? 0;
            return [
                'user' => $user,
                'username' => $this->writer->usernameOf($user),
                'at' => (int) $message['dateline'],
                'message' => $this->markdown((string) $message['message'], (int) $message['smilieoff'] !== 1, $this->writer->usernameOf($user)),
                'ip' => self::ip($message['ipaddress']),
            ];
        }, $messages);
        $id = $this->atomically(function () use ($oldId, $messages, $read, $rows, $folders, $participants): ?int {
            $id = $this->writer->conversation($oldId, self::entities((string) $messages[0]['subject']), $read, $rows);
            foreach ($id === null ? [] : $folders as $member => $folder) {
                $this->writer->fileConversation((int) $id, $participants[$member], $this->folderName($member, $folder));
            }
            return $id;
        });
        return $id !== null;
    }

    /** The name a member gave a folder; MyBB lists them all in one column ("1**$%%$2**$%%$5**Work"). */
    private function folderName(int $member, int $folder): string
    {
        foreach (explode('$%%$', (string) $this->source->scalar("SELECT pmfolders FROM {$this->table('users')} WHERE uid = ?", [$member])) as $entry) {
            [$id, $name] = array_pad(explode('**', $entry, 2), 2, '');
            if ((int) $id === $folder) {
                return self::entities($name);
            }
        }
        return '';
    }

    /**
     * The members a message was sent to, from MyBB's serialized list
     * (["to" => [ids], "bcc" => [ids]]). Read without unserialize(), as it is data of the old board.
     *
     * @return list<int>
     */
    private static function recipients(string $serialized): array
    {
        preg_match_all('/i:\d+;(?:i:(\d+)|s:\d+:"(\d+)");/', $serialized, $m);
        return array_values(array_unique(array_map(intval(...), array_filter([...$m[1], ...$m[2]], static fn (string $id): bool => $id !== ''))));
    }

    /**
     * MyBB's custom tools for moderating threads become moderation macros:
     * moving, the prefix, sticking and closing, and a reply. Tools for posts,
     * and tools with steps the board's macros do not have (deleting, merging,
     * copying, approving, a new subject, a private message, switching back
     * and forth), are left out: without those steps they would do something
     * else than their name says.
     */
    private function modTools(): int
    {
        if (!$this->hasTable('modtools')) {
            return 0;
        }
        $count = 0;
        $order = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('modtools')} ORDER BY tid") as $row) {
            $name = self::html((string) $row['name']);
            if ((string) $row['type'] !== 't') {
                $this->report->note("Moderator tool \"{$name}\" works on posts; macros here work on threads, so it was left out.");
                continue;
            }
            $steps = $this->macroSteps(SerializedArray::flat((string) $row['threadoptions']));
            $where = trim((string) $row['forums']);
            $nodeIds = $where === '' || $where === '-1' ? [] : array_values($this->map->many('forum', array_map(intval(...), array_values(array_filter(explode(',', $where), is_numeric(...))))));
            if ($steps === null || ($nodeIds === [] && $where !== '' && $where !== '-1')) {
                $this->report->note("Moderator tool \"{$name}\" was left out: macros here cannot do all it did, or its forums are gone.");
                continue;
            }
            $this->writer->macro((int) $row['tid'], $name, self::html((string) $row['description']), $nodeIds, $steps, $order += 10);
            $count++;
        }
        return $count;
    }

    /**
     * What a MyBB thread tool does, as a macro's steps; null when it does
     * something macros here cannot.
     *
     * @param array<array-key, string|int> $options
     */
    private function macroSteps(array $options): ?MacroSteps
    {
        $flag = static fn (string $key): bool => (int) ($options[$key] ?? 0) === 1;
        $choice = static fn (string $key): string => strtolower(trim((string) ($options[$key] ?? '')));
        $subject = trim((string) ($options['newsubject'] ?? '{subject}'));
        if ($flag('deletethread') || $flag('mergethreads') || $flag('deletepoll') || $flag('removeredirects') || (int) ($options['copythread'] ?? 0) > 0
            || $choice('approvethread') !== '' || $choice('softdeletethread') !== '' || ($subject !== '' && $subject !== '{subject}')
            || trim((string) ($options['pm_subject'] ?? '')) !== '' || in_array('toggle', [$choice('openthread'), $choice('stickthread')], true)) {
            return null;
        }
        $move = (int) ($options['movethread'] ?? 0);
        $moveTo = $move > 0 ? $this->map->get('forum', $move) : 0;
        $prefix = (int) ($options['threadprefix'] ?? -1);
        $prefixId = $prefix > 0 ? $this->map->get('prefix', $prefix) : ($prefix === 0 ? 0 : null);
        if ($moveTo === null || ($prefix > 0 && $prefixId === null)) {
            return null;
        }
        // MyBB put the moderator's name and the thread's subject in for {username} and {subject}.
        $reply = strtr($this->markdown((string) ($options['addreply'] ?? '')), [
            '{username}' => '{moderator}', '\\{username\\}' => '{moderator}', '{subject}' => '{thread}', '\\{subject\\}' => '{thread}',
        ]);
        $steps = new MacroSteps(
            moveTo: $moveTo,
            prefixId: $prefixId,
            sticky: match ($choice('stickthread')) { 'stick' => true, 'unstick' => false, default => null },
            reply: trim($reply),
            locked: match ($choice('openthread')) { 'close' => true, 'open' => false, default => null },
        );
        return $steps->isEmpty() ? null : $steps;
    }

    private function bans(): int
    {
        $bannedGroups = array_keys(array_filter($this->groups, static fn (array $group): bool => (int) $group['isbannedgroup'] === 1));
        if ($bannedGroups === []) {
            return 0;
        }
        $bans = [];
        foreach ($this->hasTable('banned') ? $this->source->select("SELECT uid, dateline, lifted, reason FROM {$this->table('banned')}") : [] as $row) {
            $bans[(int) $row['uid']] = $row;
        }
        $count = 0;
        foreach ($this->source->column("SELECT uid FROM {$this->table('users')} WHERE usergroup IN (?)", [$bannedGroups]) as $oldId) {
            $user = $this->user((int) $oldId);
            if ($user === 0) {
                continue;
            }
            $ban = $bans[(int) $oldId] ?? ['dateline' => 0, 'lifted' => 0, 'reason' => ''];
            $this->writer->ban($user, self::entities((string) $ban['reason']), (int) $ban['dateline'], (int) $ban['lifted']);
            $count++;
        }
        return $count;
    }

    /** Members who could not post, or only with approval; the longer of the two counts. */
    private function held(): int
    {
        if (!$this->hasColumn('users', 'moderateposts')) {
            return 0;
        }
        return $this->heldMembers((function (): iterable {
            foreach ($this->batches('users', 'uid', 0, 'moderateposts = 1 OR suspendposting = 1') as $rows) {
                foreach ($rows as $row) {
                    $ends = [...((int) $row['moderateposts'] === 1 ? [(int) $row['moderationtime']] : []), ...((int) $row['suspendposting'] === 1 ? [(int) $row['suspensiontime']] : [])];
                    yield ['member' => (int) $row['uid'], 'ends' => in_array(0, $ends, true) ? 0 : max([1, ...$ends]), 'reason' => ''];
                }
            }
        })());
    }

    /** Help documents the administrators had written; MyBB's own are for MyBB. */
    private function documents(): int
    {
        if (!$this->hasTable('helpdocs')) {
            return 0;
        }
        $pages = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('helpdocs')} WHERE usetranslation = 0 ORDER BY sid, disporder, hid") as $row) {
            $pages[] = [
                'id' => (int) $row['hid'], 'slug' => '', 'title' => self::entities((string) $row['name']), 'published' => (int) $row['enabled'] === 1,
                'body' => new MarkdownWriter()->write(new HtmlParser(breaks: false)->parse(self::entities((string) $row['document']))),
            ];
        }
        return $this->ownPages($pages);
    }

    /** Warnings, and what moderators had noted about members. */
    private function warningsAndNotes(): int
    {
        $types = $this->hasTable('warningtypes') ? array_column($this->source->select("SELECT tid, title FROM {$this->table('warningtypes')}"), 'title', 'tid') : [];
        $warnings = function () use ($types): iterable {
            foreach ($this->hasTable('warnings') ? $this->batches('warnings', 'wid', 0) : [] as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['uid'], 'by' => (int) $row['issuedby'], 'at' => (int) $row['dateline'], 'ends' => (int) $row['expires'], 'post' => (int) $row['pid'],
                    'reason' => self::entities(trim((string) $row['title']) !== '' ? (string) $row['title'] : (string) ($types[(int) $row['tid']] ?? '')),
                    'note' => implode("\n", array_filter([
                        $this->moderation->phrase('warnings.import_points', ['software' => 'MyBB', 'points' => (int) $row['points']]),
                        trim(self::entities((string) $row['notes'])), trim(self::entities((string) $row['revokereason'])),
                    ], static fn (string $line): bool => $line !== '')),
                    'withdrawn' => (int) $row['daterevoked'], 'withdrawnBy' => (int) $row['revokedby'],
                ], $rows);
            }
        };
        // One text for each member, which any moderator could change.
        $notes = function (): iterable {
            foreach ($this->batches('users', 'uid', 0, "usernotes <> ''") as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['uid'], 'by' => 0, 'name' => 'MyBB', 'body' => self::entities((string) $row['usernotes']), 'at' => 0], $rows);
            }
        };
        return $this->warnings($warnings()) + $this->memberNotes($notes());
    }

    /** Reports no moderator had marked as read. */
    private function reported(): int
    {
        if (!$this->hasTable('reportedcontent')) {
            return 0;
        }
        $reasons = [];
        foreach ($this->hasTable('reportreasons') ? $this->source->select("SELECT rid, title FROM {$this->table('reportreasons')}") : [] as $row) {
            // MyBB's own are names of phrases.
            $reasons[(int) $row['rid']] = match ((string) $row['title']) {
                '<lang:report_reason_rules>' => $this->moderation->reason('rules'),
                '<lang:report_reason_bad>' => $this->moderation->reason('inappropriate'),
                '<lang:report_reason_spam>' => $this->moderation->reason('spam'),
                '<lang:report_reason_wrong>' => $this->moderation->reason('wrong_forum'),
                '<lang:report_reason_other>' => '',
                default => self::entities((string) $row['title']),
            };
        }
        $cases = function () use ($reasons): iterable {
            foreach ($this->batches('reportedcontent', 'rid', 0, 'reportstatus = 0') as $rows) {
                foreach ($rows as $row) {
                    $type = (string) $row['type'];
                    if ($type !== 'post' && $type !== 'profile') {
                        $this->report->count('open reports of reputation, left out');
                        continue;
                    }
                    $first = (int) $row['uid'];
                    $reports = [['by' => $first, 'reason' => trim(($reasons[(int) ($row['reasonid'] ?? 0)] ?? '') . "\n" . self::entities((string) $row['reason'])), 'at' => (int) $row['dateline']]];
                    // Of the others who reported the same, MyBB keeps no words.
                    foreach (array_unique(array_map(intval(...), SerializedArray::flat((string) $row['reporters']))) as $other) {
                        if ($other !== $first) {
                            $reports[] = ['by' => $other, 'reason' => '', 'at' => max((int) $row['lastreport'], (int) $row['dateline'])];
                        }
                    }
                    yield [$type === 'post' ? 'post' : 'member' => (int) $row['id'], 'reports' => $reports];
                }
            }
        };
        return $this->openReports($cases());
    }

    /** Titles members got by their posts. */
    private function titles(): int
    {
        $titles = [];
        foreach ($this->hasTable('usertitles') ? $this->source->select("SELECT title, posts FROM {$this->table('usertitles')}") : [] as $row) {
            $titles[(int) $row['posts']] = self::html((string) $row['title']);
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    /** Names and mail addresses nobody could register with. */
    private function refused(): int
    {
        $filters = $this->hasTable('banfilters') ? $this->source->select("SELECT filter, type FROM {$this->table('banfilters')} WHERE type IN (2, 3) ORDER BY fid") : [];
        $of = static fn (int $type): array => array_values(array_map(
            static fn (array $row): string => self::entities((string) $row['filter']),
            array_filter($filters, static fn (array $row): bool => (int) $row['type'] === $type),
        ));
        return $this->registrationRules($of(2), $of(3));
    }

    private function watches(): int
    {
        $count = 0;
        foreach ($this->hasTable('threadsubscriptions') ? $this->batches('threadsubscriptions', 'sid', 0, '1 = 1', [], 1000) : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['uid']);
                    $thread = $this->map->get('thread', (int) $row['tid']);
                    if ($user > 0 && $thread !== null) {
                        // MyBB tells subscribers by e-mail (1), private message (2) or not at all (0).
                        $this->writer->watchThread($user, $thread, (int) $row['notification'] === 1);
                        $done++;
                    }
                }
                return $done;
            });
        }
        foreach ($this->hasTable('forumsubscriptions') ? $this->batches('forumsubscriptions', 'fsid', 0, '1 = 1', [], 1000) : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['uid']);
                    $node = $this->map->get('forum', (int) $row['fid']);
                    if ($user > 0 && $node !== null) {
                        $this->writer->watchNode($user, $node, true);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** Reputation given for a post, which is MyBB's way to say "good post": a like here. */
    private function likes(): int
    {
        $like = $this->hasTable('reputation') ? $this->writer->likeReaction() : null;
        if ($like === null) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('reputation', 'rid', 0, 'pid > 0 AND reputation > 0', [], 500) as $rows) {
            $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['pid'], $rows));
            $count += $this->atomically(function () use ($rows, $posts, $like): int {
                $done = 0;
                foreach ($rows as $row) {
                    $post = $posts[(int) $row['pid']] ?? null;
                    $user = $this->user((int) $row['adduid']);
                    if ($post !== null && $user > 0 && $this->writer->reaction($post, $user, $like, (int) $row['dateline'])) {
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** The board's id of a MyBB member, or 0 for guests and members not imported. */
    private function user(int $oldId): int
    {
        return $oldId > 0 ? ($this->map->get('user', $oldId) ?? 0) : 0;
    }

    private function isBannedGroup(int $gid): bool
    {
        return (int) ($this->groups[$gid]['isbannedgroup'] ?? 0) === 1;
    }

    /** MyBB's visibility (1 visible, 0 waiting for approval, -1 deleted). */
    private static function state(int $visible): string
    {
        return match ($visible) {
            1 => 'visible',
            -1 => 'deleted',
            default => 'moderated',
        };
    }

    /**
     * MyCode as the board's Markdown. "/me" at the start of a line names the author, as MyBB showed it.
     *
     * @param (Closure(array<string, string>, string): ?int)|null $attachment
     */
    private function markdown(string $message, bool $smilies = true, string $author = '', ?Closure $attachment = null): string
    {
        if (trim($message) === '') {
            return '';
        }
        if ($author !== '') {
            $name = str_replace(['"', '[', ']'], '', $author);
            $message = preg_replace_callback('~(^|\n)/me ([^\r\n]*)~i', static fn (array $m): string => $m[1] . '[me="' . $name . '"]' . $m[2] . '[/me]', $message) ?? $message;
        }
        return new MarkdownWriter(fn (int $post): ?int => $this->map->get('post', $post), $attachment, $smilies ? $this->smileyCodes : [], ownSmilies: $this->smilies)->write($this->tree($message));
    }

    /** The words of MyCode without any formatting (poll questions and options). */
    private function plain(string $message): string
    {
        return trim(preg_replace('/\s+/u', ' ', $this->tree($message)->text()) ?? '');
    }

    private function tree(string $message): MarkupNode
    {
        $tree = new BbCodeParser()->parse($message);
        self::decodeEntities($tree);
        return $tree;
    }

    /** Character references ("&#9829;") in the text, which MyBB showed as the character; not in code. */
    private static function decodeEntities(MarkupNode $node): void
    {
        if (in_array($node->tag, ['code', 'php'], true)) {
            return;
        }
        foreach ($node->children as $index => $child) {
            if (is_string($child)) {
                $node->children[$index] = self::entities($child);
            } else {
                self::decodeEntities($child);
            }
        }
    }

    /** Decimal character references, the only ones MyBB lets through. */
    private static function entities(string $text): string
    {
        return str_contains($text, '&#') ? (preg_replace_callback('/&#(\d{1,7});/', static function (array $m): string {
            $code = (int) $m[1];
            return $code > 0 && $code <= 0x10FFFF && ($code < 0xD800 || $code > 0xDFFF) ? mb_chr($code, 'UTF-8') : $m[0];
        }, $text) ?? $text) : $text;
    }

    /** Text MyBB keeps as HTML (forum names and descriptions, group titles, prefixes): the words alone. */
    private static function html(string $text): string
    {
        return trim(self::decode(strip_tags(preg_replace('~<br\s*/?>~i', ' ', $text) ?? $text)));
    }
}
