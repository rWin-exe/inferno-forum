<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Generator;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Import\CharsetRepair;
use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\ModerationWriter;
use Inferno\Import\OldAddresses;
use Inferno\Import\SerializedArray;
use Inferno\Import\ThreadDetailsWriter;
use Inferno\Import\Timezones;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports vBulletin 3.6 to 5: groups with their leaders, members (with their
 * passwords, profile fields and avatars), forums with who may do what in
 * them, threads with their prefixes and tags, posts with their files and
 * earlier versions, polls, private messages, visitor messages,
 * announcements, and what the team knew and decided.
 *
 * vBulletin's code is not public, and none of it was used. What its tables
 * hold is known from open tools for moving forums, that of its own makers
 * among them.
 *
 * Forums, threads and messages are kept in one way up to version 4 and in
 * another since (see VbulletinContent); all else is nearly the same.
 */
final class VbulletinImporter extends Importer
{
    // What groups are, by the numbers every vBulletin has for them.
    private const int GUESTS = 1;
    private const int REGISTERED = 2;
    private const int UNCONFIRMED = 3;
    private const int UNAPPROVED = 4;
    /** From here on, version 5 has roles in single channels, which are no groups. */
    private const int ROLES = 9;

    /** Fields every profile has here, by what administrators called them there. */
    private const array PROFILE_PARTS = [
        'location' => ['location', 'ort', 'wohnort', 'standort'],
        'about' => ['biography', 'biografie', 'about me', 'über mich', 'bio'],
    ];

    /** Smilies vBulletin comes with that mean something else here, or nothing. */
    private const array SMILIES = [':o' => '😳', ':eek:' => '😲', ':mad:' => '😠', ':p' => '😛', ':cool:' => '😎', ':rolleyes:' => '🙄', ':confused:' => '😕'];

    /** @var array<string, string> */
    private array $settings = [];
    /** @var array<int, array<string, scalar|null>> groups there, by number */
    private array $groups = [];
    /** @var array<int, true> those whose members were banned */
    private array $banned = [];
    /** @var array<int, true> members nothing was kept from as administrators, and as moderators of everything */
    private array $administrators = [];
    /** @var array<int, true> */
    private array $moderators = [];
    /** @var array<int, true> members with some of these powers */
    private array $partly = [];
    /** Whether a member's first group says if the others count, too. */
    private bool $othersMayNotCount = false;
    /** @var array<string, int> which of the profile fields is one of PROFILE_PARTS */
    private array $parts = [];
    /** @var array<int, string> files written for the moment, from what the database holds */
    private array $temporary = [];
    /** Whether it is version 5 or later. */
    private bool $keepsNodes = false;
    private ?VbulletinContent $content = null;
    private ?VbulletinMarkup $markup = null;

    public function __construct(private readonly ThreadDetailsWriter $details)
    {
    }

    /** An import that is stopped leaves no files of the old forum's behind. */
    public function __destruct()
    {
        $this->discard();
    }

    #[Override]
    public static function key(): string
    {
        return 'vbulletin';
    }

    #[Override]
    public static function title(): string
    {
        return 'vBulletin 3.6 to 5';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return '';
    }

    #[Override]
    protected function check(): array
    {
        $newer = $this->hasTable('node') && $this->hasTable('channel');
        $missing = $this->missingTables([
            'user', 'usertextfield', 'userfield', 'usergroup', 'setting',
            ...$newer ? ['text', 'contenttype', 'permission'] : ['forum', 'forumpermission', 'thread', 'post'],
        ]);
        if ($missing !== []) {
            return $missing;
        }
        $this->tables()->repair = CharsetRepair::for($this->charset(), $this->samples($newer));
        foreach ($this->tables()->select("SELECT varname, value FROM {$this->table('setting')}") as $row) {
            $this->settings[(string) $row['varname']] = (string) $row['value'];
        }
        $version = $this->setting('templateversion');
        if (!$newer && version_compare($version, '3.6.0', '<')) {
            return ["This is vBulletin \"{$version}\"; the importer reads vBulletin 3.6 to 5."];
        }
        $this->keepsNodes = $newer;
        if ($newer && $this->source->scalar("SELECT nodeid FROM {$this->table('channel')} WHERE guid = ?", [NodeTables::FORUMS]) === null) {
            return ['The channel with the forums was not found; the importer knows it by the number vBulletin 5 gives it.'];
        }
        if ($this->tables()->repair !== null) {
            $this->report->note("The old forum's database took its texts for Western European ones, though the forum wrote \"{$this->charset()}\". They were read as what they are; look at a few names and posts.");
        }
        return [];
    }

    /** The character set of the forum's own language. */
    private function charset(): string
    {
        return $this->hasTable('language') ? (string) $this->source->scalar(
            "SELECT charset FROM {$this->table('language')} ORDER BY CASE WHEN languageid = ? THEN 0 ELSE 1 END, languageid LIMIT 1",
            [(int) $this->source->scalar("SELECT value FROM {$this->table('setting')} WHERE varname = 'languageid'")],
        ) : '';
    }

    /**
     * Some of the forum's texts, to see whether they were read right.
     *
     * @return Generator<string>
     */
    private function samples(bool $newer): Generator
    {
        [$titles, $texts] = $newer ? [['node', 'title', 'nodeid'], ['text', 'rawtext', 'nodeid']] : [['thread', 'title', 'threadid'], ['post', 'pagetext', 'postid']];
        foreach ([['user', 'username', 'userid', 1000], [...$titles, 1000], [...$texts, 300]] as [$table, $column, $id, $many]) {
            foreach ($this->source->select("SELECT {$column} AS sample FROM {$this->table($table)} WHERE {$column} IS NOT NULL ORDER BY {$id} DESC LIMIT {$many}") as $row) {
                yield (string) $row['sample'];
            }
        }
    }

    private function content(): VbulletinContent
    {
        return $this->content ??= $this->keepsNodes ? new NodeTables($this->tables(), $this->writer->now()) : new ThreadTables($this->tables(), $this->writer->now());
    }

    private function setting(string $name): string
    {
        return $this->settings[$name] ?? '';
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Smilies' => $this->ownSmilies(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Group leaders' => $this->leaders(...),
            'Ignored members' => $this->ignored(...),
            'Followed members' => $this->followed(...),
            'Sign-in accounts' => $this->accounts(...),
            'Invitations' => $this->referrals(...),
            'Categories and forums' => $this->nodes(...),
            'Thread prefixes' => $this->prefixes(...),
            'Threads' => $this->threads(...),
            'Tags' => $this->tags(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Scheduled threads' => $this->scheduled(...),
            'Earlier versions of posts' => $this->revisions(...),
            'Polls' => $this->polls(...),
            'Thanks' => $this->thanks(...),
            'Conversations' => $this->conversations(...),
            'Visitor messages' => $this->visitorMessages(...),
            'Announcements' => $this->announcements(...),
            'Bans' => $this->bans(...),
            'Warnings' => $this->warned(...),
            'Notes about members' => $this->notes(...),
            'User titles' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched threads and forums' => $this->watches(...),
            'What stays behind' => $this->others(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return [
            'Profile fields', 'Group leaders', 'Ignored members', 'Followed members', 'Sign-in accounts', 'Invitations', 'Tags', 'Scheduled threads', 'Earlier versions of posts', 'Polls', 'Thanks', 'Conversations', 'Visitor messages',
            'Announcements', 'Warnings', 'Notes about members', 'User titles', 'Reserved names and domains', 'Watched threads and forums', 'What stays behind',
        ];
    }

    /**
     * Texts vBulletin keeps as phrases: in the forum's own language, else as
     * administrators or vBulletin itself wrote them.
     *
     * @param string $pattern for the names, with the part asked for in brackets
     * @return array<array-key, string> that part => text
     */
    private function phrases(string $like, string $pattern): array
    {
        $texts = [];
        foreach ($this->hasTable('phrase') ? $this->tables()->select(
            "SELECT varname, text FROM {$this->table('phrase')} WHERE varname LIKE ? AND languageid IN (-1, 0, ?) ORDER BY languageid",
            [$like, (int) $this->setting('languageid')],
        ) : [] as $row) {
            if (preg_match($pattern, (string) $row['varname'], $m) === 1 && trim((string) $row['text']) !== '') {
                $texts[$m[1]] = (string) $row['text'];
            }
        }
        return $texts;
    }

    private static function line(int|float|string|bool|null $html): string
    {
        return VbulletinTables::line($html);
    }

    /**
     * Which of the groups every vBulletin has one is, or 0; ROLES and above are none.
     *
     * @param array<string, scalar|null> $group
     */
    private static function kind(array $group): int
    {
        // Version 5 says so, others by the number.
        return isset($group['systemgroupid']) ? (int) $group['systemgroupid'] : ((int) $group['usergroupid'] < self::ROLES ? (int) $group['usergroupid'] : 0);
    }

    private function importGroups(): int
    {
        foreach ($this->tables()->select("SELECT * FROM {$this->table('usergroup')} ORDER BY usergroupid") as $row) {
            if (self::kind($row) < self::ROLES) {
                $this->groups[(int) $row['usergroupid']] = $row;
            }
        }
        $says = fn (int $bit): bool => array_any($this->groups, static fn (array $row): bool => ((int) $row['genericoptions'] & $bit) !== 0);
        $saysBanned = $says(VbulletinBits::NOT_BANNED);
        $this->othersMayNotCount = $says(VbulletinBits::HAS_OTHERS);
        foreach ($this->groups as $id => $row) {
            if ($saysBanned ? ((int) $row['genericoptions'] & VbulletinBits::NOT_BANNED) === 0 : self::kind($row) === 8) {
                $this->banned[$id] = true;
            }
        }
        $team = $this->team();
        $leaders = $this->hasTable('usergroupleader') ? array_fill_keys($this->source->ints("SELECT DISTINCT usergroupid FROM {$this->table('usergroupleader')}"), true) : [];
        $created = 0;
        foreach ($this->groups as $id => $row) {
            $system = match (self::kind($row)) {
                self::GUESTS => SystemGroup::Guest,
                self::REGISTERED, self::UNCONFIRMED, self::UNAPPROVED => SystemGroup::Registered,
                default => $team[$id] ?? null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            // Being banned is a ban here, not a group.
            if (isset($this->banned[$id])) {
                continue;
            }
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $powers = (int) $row['adminpermissions'] & (VbulletinBits::MODERATES | VbulletinBits::CONTROL_PANEL);
            $this->writer->group(
                $id,
                self::line($row['title']) ?: "Group {$id}",
                preg_match('/(?<![\w-])color\s*[:=]\s*["\']?([^;"\'<>]+)/i', (string) $row['opentag'], $m) === 1 ? GroupStyle::fromColor($m[1]) : GroupStyle::None,
                match (true) {
                    // The team's are filled by administrators.
                    (int) $row['ispublicgroup'] !== 1 || $powers !== 0 => GroupAccess::Internal,
                    // Without anybody to ask, members let themselves in.
                    isset($leaders[$id]) => GroupAccess::Request,
                    default => GroupAccess::Open,
                },
                (string) $row['description'],
            );
        }
        $this->map->preload('group');
        return $created;
    }

    /**
     * Who could do everything administrators or moderators can. Whoever
     * could do some of it, or moderated single forums, gets none of it here;
     * the report says who. If that is all of a group, it is the board's own.
     *
     * @return array<int, SystemGroup>
     */
    private function team(): array
    {
        $with = fn (int $power): array => array_keys(array_filter($this->groups, static fn (array $row): bool => ((int) $row['adminpermissions'] & $power) !== 0));
        $administrating = $this->membersOf($with(VbulletinBits::CONTROL_PANEL));
        $rights = $this->hasTable('administrator') ? array_map(intval(...), array_column($this->source->select("SELECT userid, adminpermissions FROM {$this->table('administrator')}"), 'adminpermissions', 'userid')) : null;
        $all = array_reduce($rights ?? [], static fn (int $bits, int $own): int => $bits | $own, VbulletinBits::ADMINISTRATOR);
        $super = $this->superAdministrators();
        foreach ($administrating as $member => $groups) {
            if (isset($super[$member]) || $rights === null || (($rights[$member] ?? 0) & $all) === $all) {
                $this->administrators[$member] = true;
            }
        }
        $moderating = $this->membersOf($with(VbulletinBits::MODERATES));
        $limited = [];
        $place = $this->keepsNodes ? 'nodeid' : 'forumid';
        // What they may everywhere is about no forum in particular, or about what all forums are in.
        $top = $this->keepsNodes ? $this->source->ints(
            "SELECT n.nodeid FROM {$this->table('node')} n INNER JOIN {$this->table('channel')} c ON c.nodeid = n.nodeid WHERE n.parentid = 0 OR c.guid = ?",
            [NodeTables::FORUMS],
        ) : [];
        foreach ($this->hasTable('moderator') ? $this->source->select("SELECT userid, permissions FROM {$this->table('moderator')} WHERE {$place} IS NULL OR {$place} <= 0 OR {$place} IN (?)", [$top ?: [0]]) : [] as $row) {
            if (((int) $row['permissions'] & VbulletinBits::MODERATOR) !== VbulletinBits::MODERATOR) {
                $limited[(int) $row['userid']] = true;
            }
        }
        foreach ($moderating as $member => $groups) {
            if (!isset($limited[$member]) && !isset($this->administrators[$member])) {
                $this->moderators[$member] = true;
            }
        }
        $team = [];
        foreach ([[$moderating, $this->moderators + $this->administrators, SystemGroup::Moderator], [$administrating, $this->administrators, SystemGroup::Administrator]] as [$members, $full, $as]) {
            foreach ($members as $member => $groups) {
                if (!isset($full[$member])) {
                    $this->partly[$member] = true;
                }
            }
            foreach ($with($as === SystemGroup::Administrator ? VbulletinBits::CONTROL_PANEL : VbulletinBits::MODERATES) as $group) {
                if (!array_any($members, static fn (array $groups, int $member): bool => in_array($group, $groups, true) && !isset($full[$member]))) {
                    $team[$group] = $as;
                }
            }
        }
        // One that administrates and moderates is the administrators'; if not all of its members do all of the first, it is neither.
        foreach ($with(VbulletinBits::CONTROL_PANEL) as $group) {
            if (($team[$group] ?? null) === SystemGroup::Moderator) {
                unset($team[$group]);
            }
        }
        return $team;
    }

    /**
     * @param list<int> $groups
     * @return array<int, list<int>> member => which of these they had their rights from
     */
    private function membersOf(array $groups): array
    {
        $members = [];
        foreach ($groups as $group) {
            foreach ($this->source->select(
                "SELECT userid, usergroupid, membergroupids FROM {$this->table('user')} WHERE usergroupid = ? OR membergroupids = ? OR membergroupids LIKE ? OR membergroupids LIKE ? OR membergroupids LIKE ?",
                [$group, (string) $group, "{$group},%", "%,{$group}", "%,{$group},%"],
            ) as $row) {
                if (in_array($group, $this->groupsOf((int) $row['usergroupid'], (string) $row['membergroupids']), true)) {
                    $members[(int) $row['userid']][] = $group;
                }
            }
        }
        return $members;
    }

    /** @return array<int, true> those the forum's file of settings names, whom nothing is kept from */
    private function superAdministrators(): array
    {
        $members = [];
        foreach (['includes/config.php', 'core/includes/config.php'] as $name) {
            $file = $this->from->file($name);
            $settings = $file !== null && is_file($file) ? (string) file_get_contents($file, length: 100_000) : '';
            if (preg_match('/^\s*\$config\s*\[\s*[\'"]SpecialUsers[\'"]\s*\]\s*\[\s*[\'"]superadministrators[\'"]\s*\]\s*=\s*[\'"]([\d,\s]*)[\'"]/m', $settings, $m) === 1) {
                $members += array_fill_keys(array_map(intval(...), explode(',', $m[1])), true);
            }
        }
        unset($members[0]);
        return $members;
    }

    /**
     * The groups a member had their rights from, by their numbers there.
     *
     * @return non-empty-list<int>
     */
    private function groupsOf(int $first, string $others): array
    {
        $counts = !$this->othersMayNotCount || ((int) ($this->groups[$first]['genericoptions'] ?? 0) & VbulletinBits::HAS_OTHERS) !== 0;
        return [$first, ...$counts ? array_values(array_filter(array_unique(array_map(intval(...), explode(',', $others))), static fn (int $group): bool => $group > 0 && $group !== $first)) : []];
    }

    /** Those with a picture of their own; vBulletin's are emoji here. */
    private function ownSmilies(): int
    {
        $smilies = [];
        foreach ($this->hasTable('smilie') ? $this->tables()->select("SELECT * FROM {$this->table('smilie')} ORDER BY displayorder, smilieid") : [] as $order => $row) {
            $code = trim(self::decode($row['smilietext']));
            if ($code === '') {
                continue;
            }
            if (isset(self::SMILIES[$code])) {
                $this->smilies[$code] = self::SMILIES[$code];
                continue;
            }
            $image = self::relative((string) $row['smiliepath']);
            $smilies[] = [
                'id' => (int) $row['smilieid'], 'codes' => [$code], 'picture' => (string) $row['smiliepath'], 'path' => $this->from->path === '' ? null : ($image === null ? '' : (string) $this->from->existing([$image, "core/{$image}"])),
                'name' => self::line($row['title']), 'order' => $order,
            ];
        }
        return $this->importSmilies($smilies);
    }

    /**
     * Where files of a kind may lie below the forum's directory: as the
     * setting says, or, if that is a place on the old server, in a directory
     * of that name.
     *
     * @return list<string>
     */
    private function places(string $setting, string $usual): array
    {
        $said = trim(str_replace('\\', '/', $this->setting($setting)), " \t");
        $parts = array_values(array_filter(explode('/', $said), static fn (string $part): bool => $part !== '' && $part !== '.' && $part !== '..'));
        $places = [self::relative($said), ...array_map(static fn (int $last): string => implode('/', array_slice($parts, -$last)), $parts === [] ? [] : range(min(3, count($parts)), 1)), $usual, "core/{$usual}"];
        return array_values(array_unique(array_map(static fn (string $place): string => rtrim($place, '/'), array_filter($places, static fn (?string $place): bool => $place !== null && $place !== ''))));
    }

    /**
     * What the database holds as a file, for the moment; see discard().
     *
     * @param string $column that of its number in the table
     */
    private function unpacked(string $table, string $column, int $id): ?string
    {
        $size = (int) $this->source->scalar("SELECT LENGTH(filedata) FROM {$this->table($table)} WHERE {$column} = ?", [$id]);
        $path = $size > 0 ? tempnam(sys_get_temp_dir(), 'inferno-file-') : false;
        if ($path === false) {
            return null;
        }
        $this->temporary[] = $path;
        // In parts, and as text, so that neither memory nor a character set gets in the way.
        for ($at = 1; $at <= $size; $at += 2_000_000) {
            $part = hex2bin((string) $this->source->scalar("SELECT HEX(SUBSTR(filedata, {$at}, 2000000)) FROM {$this->table($table)} WHERE {$column} = ?", [$id]));
            if ($part === false || file_put_contents($path, $part, FILE_APPEND) === false) {
                return null;
            }
        }
        return $path;
    }

    private function discard(): void
    {
        foreach ($this->temporary as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        $this->temporary = [];
    }

    /**
     * Who saw members' profiles: guests as well, members alone, or only some
     * of them (null), so that they stay behind. Where guests see profiles
     * here, what only members saw there becomes a field for members.
     *
     * @return 'everyone'|'members'|null
     */
    private function audience(): ?string
    {
        $sees = fn (int $kind): bool => array_any($this->groups, static fn (array $row): bool => self::kind($row) === $kind && ((int) $row['genericpermissions'] & VbulletinBits::SEES_PROFILES) !== 0);
        return match (true) {
            !$sees(self::REGISTERED) => null,
            $sees(self::GUESTS) || !$this->writer->guestsSeeProfiles() => 'everyone',
            default => 'members',
        };
    }

    /**
     * Members who had let only some see a part of their profile. Where
     * guests see profiles here, what was for members only is among it.
     *
     * @param list<int> $members
     * @return array<int, true>
     */
    private function hiding(array $members, string ...$parts): array
    {
        return $members === [] || !$this->hasTable('profileblockprivacy') || !$this->hasColumn('profileblockprivacy', 'requirement') ? [] : array_fill_keys($this->source->ints(
            "SELECT userid FROM {$this->table('profileblockprivacy')} WHERE userid IN (?) AND blockid IN (?) AND requirement > ?",
            [$members, array_values($parts), $this->writer->guestsSeeProfiles() ? 0 : 1],
        ), true);
    }

    private function members(): int
    {
        $languages = $this->hasTable('language') ? array_column($this->source->select("SELECT languageid, languagecode FROM {$this->table('language')}"), 'languagecode', 'languageid') : [];
        $own = (string) ($languages[(int) $this->setting('languageid')] ?? '');
        $isOpen = $this->audience() === 'everyone';
        // Before version 3.7 there were no visitor messages to switch off.
        $hasMessages = $this->keepsNodes || $this->hasTable('visitormessage');
        $this->parts = $this->profileParts();
        $partly = [];
        $count = 0;
        foreach ($this->batches('user', 'userid', $this->map->last('user'), "username <> ''", [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['userid'], $rows);
            $texts = array_column($this->tables()->select("SELECT userid, signature FROM {$this->table('usertextfield')} WHERE userid IN (?)", [$ids]), 'signature', 'userid');
            $said = $this->parts !== [] ? array_column($this->tables()->select("SELECT * FROM {$this->table('userfield')} WHERE userid IN (?)", [$ids]), null, 'userid') : [];
            $before = $this->hasTable('userban') ? array_column($this->source->select("SELECT userid, usergroupid FROM {$this->table('userban')} WHERE userid IN (?)", [$ids]), 'usergroupid', 'userid') : [];
            $pictures = $this->hasTable('customavatar') ? array_fill_keys($this->source->ints("SELECT userid FROM {$this->table('customavatar')} WHERE userid IN (?) AND visible = 1", [$ids]), true) : [];
            $hiding = $this->hiding($ids, 'aboutme', 'contactinfo');
            $count += $this->atomically(function () use ($rows, $texts, $said, $before, $pictures, $hiding, $languages, $own, $isOpen, $hasMessages, &$partly): int {
                foreach ($rows as $row) {
                    $id = (int) $row['userid'];
                    $password = self::password($row);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    // Whoever is banned is in the group they had before once the ban is over.
                    $first = isset($this->banned[(int) $row['usergroupid']]) ? (int) ($before[$id] ?? 0) : (int) $row['usergroupid'];
                    $kind = self::kind($this->groups[$first] ?? ['usergroupid' => 0]);
                    $primary = match (true) {
                        isset($this->administrators[$id]) => SystemGroup::Administrator->value,
                        isset($this->moderators[$id]) => SystemGroup::Moderator->value,
                        default => SystemGroup::Registered->value,
                    };
                    if (isset($this->partly[$id])) {
                        $partly[] = self::line($row['username']);
                    }
                    $isHiding = isset($hiding[$id]);
                    if ($isHiding) {
                        $this->report->count('profiles not everybody could see, left empty');
                    }
                    $part = fn (string $name): string => !$isHiding && isset($this->parts[$name]) ? (string) ($said[$id]["field{$this->parts[$name]}"] ?? '') : '';
                    $options = (int) $row['options'];
                    $this->writer->user(
                        oldId: $id,
                        username: self::line($row['username']),
                        email: self::decode($row['email']),
                        passwordHash: $password,
                        primaryGroupId: $primary,
                        groupIds: array_values(array_unique([$primary, ...array_diff($this->map->many('group', $this->groupsOf($first, (string) $row['membergroupids'])), array_column(SystemGroup::cases(), 'value'))])),
                        createdAt: (int) $row['joindate'],
                        lastActivityAt: max((int) $row['lastactivity'], (int) $row['lastvisit']),
                        state: match (true) {
                            // Whoever is banned has confirmed their address, or never will.
                            isset($this->banned[(int) $row['usergroupid']]) => 'valid',
                            $kind === self::UNCONFIRMED => 'email_pending',
                            $kind === self::UNAPPROVED => 'moderated',
                            default => 'valid',
                        },
                        signature: $this->markup()->markdown((string) ($texts[$id] ?? '')),
                        website: $isOpen && !$isHiding ? self::website((string) ($row['homepage'] ?? '')) : '',
                        location: self::line($part('location')),
                        timezone: Timezones::fromOffset((string) $row['timezoneoffset']),
                        locale: $this->writer->locale((string) ($languages[(int) $row['languageid']] ?? '') ?: $own),
                        showOnline: ($options & VbulletinBits::INVISIBLE) === 0,
                        allowConversations: ($options & VbulletinBits::TAKES_MESSAGES) !== 0 && ($options & VbulletinBits::MESSAGES_FROM_CONTACTS) === 0,
                        customTitle: (int) $row['customtitle'] > 0 ? self::line($row['usertitle']) : '',
                        avatarPath: $this->avatar($row, isset($pictures[$id])),
                        about: $this->markup()->plain(self::decode($part('about'))),
                        birthday: $isOpen && !$isHiding ? self::birthday($row) : null,
                        profilePostsFrom: match (true) {
                            !$hasMessages => 'members',
                            ($options & VbulletinBits::VISITOR_MESSAGES) === 0 => 'nobody',
                            ($options & VbulletinBits::VISITOR_MESSAGES_FROM_CONTACTS) !== 0 => 'followed',
                            default => 'members',
                        },
                    );
                }
                return count($rows);
            });
            $this->discard();
        }
        if ($partly !== []) {
            $this->report->note('These members had some of the powers of administrators or moderators and have none here: ' . implode(', ', array_slice($partly, 0, 20)) . (count($partly) > 20 ? ' …' : '') . '. Give them, or the groups they came along with, the permissions they need.');
        }
        $this->map->preload('user');
        return $count;
    }

    private static function website(string $address): string
    {
        $address = self::line($address);
        return $address === '' || $address === 'http://' ? '' : (preg_match('~^https?://~i', $address) === 1 ? $address : "https://{$address}");
    }

    /**
     * A password hash the board can check, or "" when the member must choose a new one.
     *
     * @param array<string, scalar|null> $row
     */
    private static function password(array $row): string
    {
        $scheme = strtolower((string) ($row['scheme'] ?? ''));
        // Since version 5 with how it was made; one from before is "hash salt".
        [$hash, $salt] = $scheme === 'legacy' ? [...explode(' ', (string) $row['token'], 2), ''] : [(string) ($row['token'] ?? $row['password'] ?? ''), (string) ($row['salt'] ?? '')];
        return match (true) {
            $scheme !== '' && $scheme !== 'legacy' => LegacyPasswords::vbulletin5($hash),
            preg_match('/^[0-9a-f]{32}$/i', $hash) === 1 => LegacyPasswords::vbulletin($salt, $hash),
            default => '',
        };
    }

    /**
     * "07-14-1990"; members say what others see of it: nothing, their age, all of it, or the day alone.
     *
     * @param array<string, scalar|null> $row
     * @return array{int, int, int}|null
     */
    private static function birthday(array $row): ?array
    {
        $shows = (int) ($row['showbirthday'] ?? 0);
        return $shows >= 2 && preg_match('/^(\d\d)-(\d\d)-(\d{4})$/', (string) $row['birthday'], $m) === 1 ? [(int) $m[2], (int) $m[1], $shows === 2 ? (int) $m[3] : 0] : null;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function avatar(array $row, bool $isOwn): ?string
    {
        $id = (int) $row['userid'];
        if ($isOwn) {
            // Some forums kept them as files, whatever the setting says now.
            $files = array_map(static fn (string $place): string => "{$place}/avatar{$id}_" . (int) $row['avatarrevision'] . '.gif', $this->places('avatarpath', 'customavatars'));
            return $this->from->existing($files) ?? $this->unpacked('customavatar', 'userid', $id);
        }
        // One of those the forum offered.
        $path = (int) $row['avatarid'] > 0 && $this->hasTable('avatar') ? self::relative((string) $this->source->scalar("SELECT avatarpath FROM {$this->table('avatar')} WHERE avatarid = ?", [(int) $row['avatarid']])) : null;
        return $path === null ? null : $this->from->existing([$path, "core/{$path}"]);
    }

    /**
     * The forum's profile fields, by number, with their names.
     *
     * @return array<int, array{string, array<string, scalar|null>}>
     */
    private function fields(): array
    {
        $names = $this->phrases('field%_title', '/^field(\d+)_title$/');
        $fields = [];
        foreach ($this->hasTable('profilefield') ? $this->tables()->select("SELECT * FROM {$this->table('profilefield')} ORDER BY displayorder, profilefieldid") : [] as $row) {
            $id = (int) $row['profilefieldid'];
            $fields[$id] = [self::line($names[$id] ?? $row['title'] ?? '') ?: "Field {$id}", $row];
        }
        return $fields;
    }

    /**
     * Which of them every profile has here. One that only some saw stays a field.
     *
     * @return array<string, int>
     */
    private function profileParts(): array
    {
        $parts = [];
        foreach ($this->audience() === 'everyone' ? $this->fields() : [] as $id => [$name, $row]) {
            foreach (self::PROFILE_PARTS as $part => $names) {
                if ((int) $row['hidden'] === 0 && in_array((string) $row['type'], ['input', 'textarea'], true) && in_array(mb_strtolower($name), $names, true)) {
                    $parts[$part] ??= $id;
                }
            }
        }
        return $parts;
    }

    private function ownFields(): int
    {
        $descriptions = $this->phrases('field%_desc', '/^field(\d+)_desc$/');
        $audience = $this->audience() ?? 'staff';
        $fields = [];
        $kinds = [];
        foreach ($this->fields() as $id => [$name, $row]) {
            if (in_array($id, $this->parts, true)) {
                continue;
            }
            $type = (string) $row['type'];
            $choices = in_array($type, ['radio', 'select', 'select_multiple', 'checkbox'], true)
                ? array_map(static fn (mixed $text): string => self::line(Value::string($text)), SerializedArray::recoded((string) $row['data'])) : [];
            $kinds[$id] = [$type, $choices];
            // Where members could write something else as well, it is text.
            $isChoice = in_array($type, ['radio', 'select'], true) && (int) $row['optional'] === 0 && $choices !== [];
            $fields[] = new ImportedField(
                oldId: $id,
                title: $name,
                type: $isChoice ? 'choice' : ($type === 'textarea' ? 'textarea' : 'text'),
                description: self::line($descriptions[$id] ?? $row['description'] ?? ''),
                choices: $isChoice ? array_values($choices) : [],
                maxLength: $choices === [] ? (int) $row['maxlength'] : 0,
                isRequired: in_array((int) $row['required'], [1, 3], true),
                audience: (int) $row['hidden'] === 0 ? $audience : 'staff',
            );
        }
        return $this->profileFields($fields, (function () use ($kinds): Generator {
            foreach ($kinds === [] ? [] : $this->batches('userfield', 'userid', 0) as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach ($kinds as $id => [$type, $choices]) {
                        $value = trim((string) ($row["field{$id}"] ?? ''));
                        if ($value !== '') {
                            $batch[] = ['member' => (int) $row['userid'], 'field' => $id, 'value' => match (true) {
                                // Several at once are the bits of a number.
                                in_array($type, ['select_multiple', 'checkbox'], true) => implode(', ', array_filter($choices, static fn (int|string $bit): bool => ((int) $value & (1 << (int) $bit)) !== 0, ARRAY_FILTER_USE_KEY)),
                                $type === 'textarea' => self::decode($value),
                                default => self::line($value),
                            }];
                        }
                    }
                }
                yield $batch;
            }
        })(), fn (array $members): array => $this->hiding($members, 'aboutme'));
    }

    private function leaders(): int
    {
        return $this->groupRoles(
            $this->hasTable('usergroupleader') ? array_map(static fn (array $row): array => [(int) $row['usergroupid'], (int) $row['userid']], $this->source->select("SELECT usergroupid, userid FROM {$this->table('usergroupleader')} ORDER BY usergroupid, userid")) : [],
            $this->hasTable('usergrouprequest') ? array_map(static fn (array $row): array => ['group' => (int) $row['usergroupid'], 'user' => (int) $row['userid'], 'note' => self::line($row['reason']), 'at' => (int) $row['dateline']], $this->tables()->select("SELECT * FROM {$this->table('usergrouprequest')} ORDER BY usergrouprequestid")) : [],
        );
    }

    private function ignored(): int
    {
        return $this->ignoredMembers((function (): Generator {
            if ($this->hasTable('userlist')) {
                foreach ($this->pairs('userlist', 'userid', 'relationid', 'userid, relationid', condition: "type = 'ignore'") as $rows) {
                    yield array_map(static fn (array $row): array => ['member' => (int) $row['userid'], 'ignored' => (int) $row['relationid'], 'at' => 0], $rows);
                }
                return;
            }
            // Before version 3.7, one after the other in a text.
            foreach ($this->batches('usertextfield', 'userid', 0, "ignorelist IS NOT NULL AND ignorelist <> ''") as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach (array_filter(array_map(intval(...), explode(' ', (string) $row['ignorelist']))) as $other) {
                        $batch[] = ['member' => (int) $row['userid'], 'ignored' => $other, 'at' => 0];
                    }
                }
                yield $batch;
            }
        })());
    }

    /** Since version 5 members follow each other. Contacts and friends were something else. */
    private function followed(): int
    {
        $count = 0;
        foreach ($this->hasTable('userlist') ? $this->pairs('userlist', 'userid', 'relationid', 'userid, relationid', condition: "type = 'follow' AND friend = 'yes'") : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $other] = [$this->user((int) $row['userid']), $this->user((int) $row['relationid'])];
                    $done += $user > 0 && $other > 0 && $this->writer->follow($user, $other, 0) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Only Facebook's, whose accounts cannot come over; the report says how many. */
    private function accounts(): int
    {
        return !$this->hasColumn('user', 'fbuserid') ? 0 : $this->signInAccounts((function (): Generator {
            foreach ($this->batches('user', 'userid', 0, "fbuserid IS NOT NULL AND fbuserid NOT IN ('', '0')") as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['userid'], 'service' => 'Facebook', 'subject' => (string) $row['fbuserid'], 'at' => 0], $rows);
            }
        })());
    }

    private function referrals(): int
    {
        return !$this->hasColumn('user', 'referrerid') ? 0 : $this->invitedMembers((function (): Generator {
            foreach ($this->batches('user', 'userid', 0, 'referrerid > 0') as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['userid'], 'inviter' => (int) $row['referrerid'], 'at' => (int) $row['joindate']], $rows);
            }
        })());
    }

    private function nodes(): int
    {
        $this->writer->removeDefaultForums();
        $forums = $this->content()->forums();
        $access = $this->access($forums);
        $created = 0;
        $this->atomically(function () use ($forums, $access, &$created): void {
            $left = $forums;
            // Those above first; what is in a forum that is gone, or in a circle, is at the top.
            while ($left !== []) {
                $next = array_filter($left, static fn (VbulletinForum $forum): bool => !isset($left[$forum->parent]));
                foreach ($next ?: $left as $id => $forum) {
                    if ($this->map->get('forum', $id) === null) {
                        $this->writer->nodeAccess($this->node($forum), $access[$id] ?? []);
                        $created++;
                    }
                    unset($left[$id]);
                }
            }
            // Threads have their number behind the address of a forum.
            foreach ($this->content() instanceof NodeTables ? $this->content()->addresses() : [] as $address => $forum) {
                $this->writer->name(OldAddresses::FORUM, OldAddresses::name($address), (int) $this->map->get('forum', $forum));
                $this->writer->name(OldAddresses::THREADS, OldAddresses::name($address), 0);
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    private function node(VbulletinForum $forum): int
    {
        return $this->writer->node(
            oldId: $forum->id,
            type: $forum->kind(),
            title: $forum->title,
            parentId: $this->map->get('forum', $forum->parent) ?? 0,
            displayOrder: $forum->order,
            description: $forum->description,
            linkUrl: $forum->link !== '' ? self::website($forum->link) : '',
            allowPosting: $forum->kind() !== 'forum' || $forum->is(VbulletinBits::OPEN),
            requirePrefix: $forum->is(VbulletinBits::NEEDS_PREFIX),
            countMessages: $forum->is(VbulletinBits::COUNTS_POSTS),
            sort: match ($forum->sort) {
                'dateline', 'created' => ThreadSort::Created,
                'title' => ThreadSort::Title,
                'replycount' => ThreadSort::Replies,
                'views' => ThreadSort::Views,
                default => ThreadSort::LastPost,
            },
        );
    }

    /**
     * @param array<int, VbulletinForum> $forums
     * @return array<int, array<int, ForumAccess>> forum => group here => what it may
     */
    private function access(array $forums): array
    {
        // Whoever waits is a registered member here, with their rights, not more; and who is banned has none.
        $counting = array_filter($this->groups, fn (array $row, int $id): bool => !in_array(self::kind($row), [self::UNCONFIRMED, self::UNAPPROVED], true) && !isset($this->banned[$id]), ARRAY_FILTER_USE_BOTH);
        $rights = new VbulletinAccess(array_map(static fn (array $row): int => (int) $row['forumpermissions'], $counting), $this->content()->permissions(), $forums);
        $access = [];
        $places = [];
        [$hidden, $locked, $own] = [[], [], []];
        foreach ($forums as $id => $forum) {
            $places[$id] = ['name' => $forum->title, 'parent' => $forum->parent, 'threads' => $forum->kind() === 'forum'];
            foreach ($rights->in($forum) as $group => $may) {
                $board = $this->map->get('group', $group) ?? -$group;
                $access[$id][$board] = $may->with($access[$id][$board] ?? null);
            }
            if ($rights->isHidden($forum)) {
                $hidden[] = $forum->title;
            } elseif ($forum->hasPassword()) {
                $locked[] = $forum->title;
            } elseif ($forum->kind() === 'forum') {
                $names = array_map(fn (int $group): string => self::line($this->groups[$group]['title']), $rights->onlyInTheirOwn($forum));
                $own += $names !== [] ? [$forum->title => $names] : [];
            }
        }
        foreach ([
            'These forums were switched off or left out of the lists of forums; they are open only to administrators until you allow others' => $hidden,
            'Forums behind a password are open only to administrators until you allow others' => $locked,
        ] as $what => $names) {
            if ($names !== []) {
                $this->report->note("{$what}: " . implode(', ', $names) . '.');
            }
        }
        if ($own !== []) {
            $this->report->note('These groups could reply in some forums, but only in threads of their own, which the board does not tell apart; they cannot reply there: ' . self::forumGroups($own) . '.');
        }
        $this->tellOfSingleMembers($forums);
        return $this->noMoreThanBefore($access, $places, array_map(
            fn (array $row): array => [
                array_values(array_unique(array_map(fn (int $group): int => $this->map->get('group', $group) ?? -$group, $this->groupsOf((int) $row['usergroupid'], (string) $row['membergroupids'])))),
                (int) $row['members'],
            ],
            array_values(array_filter(
                $this->source->select("SELECT usergroupid, membergroupids, COUNT(*) AS members FROM {$this->table('user')} GROUP BY usergroupid, membergroupids"),
                fn (array $row): bool => !isset($this->banned[(int) $row['usergroupid']]),
            )),
        ));
    }

    /**
     * Single members could moderate a forum, or see others than their groups.
     *
     * @param array<int, VbulletinForum> $forums
     */
    private function tellOfSingleMembers(array $forums): void
    {
        $forum = $this->keepsNodes ? 'nodeid' : 'forumid';
        $moderated = [];
        foreach ($this->hasTable('moderator') ? $this->tables()->select(
            "SELECT m.{$forum} AS forum, u.username FROM {$this->table('moderator')} m INNER JOIN {$this->table('user')} u ON u.userid = m.userid WHERE m.{$forum} > 0 ORDER BY m.{$forum}, u.username",
        ) : [] as $row) {
            if (isset($forums[(int) $row['forum']])) {
                $moderated[$forums[(int) $row['forum']]->title][] = self::line($row['username']);
            }
        }
        if ($moderated !== []) {
            $this->report->note('Moderators of single forums were not carried over: give them, or a group of theirs, moderation permissions there: ' . self::forumGroups($moderated) . '.');
        }
        $masked = $this->hasTable('access') && $this->hasColumn('access', 'accessmask') ? array_map(static fn (array $row): string => self::line($row['username']), $this->tables()->select(
            "SELECT username FROM {$this->table('user')} WHERE userid IN (SELECT userid FROM {$this->table('access')}) ORDER BY userid LIMIT 21",
        )) : [];
        if ($masked !== []) {
            $this->report->note('Access single members had to forums, or were refused, was not carried over; look at these members: ' . implode(', ', array_slice($masked, 0, 20)) . (count($masked) > 20 ? ' …' : '') . '.');
        }
    }

    private function prefixes(): int
    {
        $of = $this->content()->prefixForums();
        if (!$this->hasTable('prefix')) {
            return 0;
        }
        $titles = $this->phrases('prefix%_title_plain', '/^prefix_(.+)_title_plain$/');
        $looks = $this->phrases('prefix%_title_rich', '/^prefix_(.+)_title_rich$/');
        $created = 0;
        $this->atomically(function () use ($of, $titles, $looks, &$created): void {
            foreach ($this->tables()->select("SELECT * FROM {$this->table('prefix')} ORDER BY displayorder, prefixid") as $order => $row) {
                $name = (string) $row['prefixid'];
                $known = $this->writer->named('prefix', $name);
                if ($known !== null) {
                    continue;
                }
                $id = $this->writer->prefix(
                    $order + 1,
                    self::line($titles[$name] ?? $name),
                    preg_match('/(?<![\w-])(?:background-)?color\s*[:=]\s*["\']?([^;"\'<>]+)/i', $looks[$name] ?? '', $m) === 1 ? PrefixStyle::fromColor($m[1]) : PrefixStyle::Neutral,
                    array_values($this->map->many('forum', $of[$name] ?? [])),
                    ($order + 1) * 10,
                );
                $this->writer->name('prefix', $name, $id);
                $created++;
            }
        });
        return $created;
    }

    private function threads(): int
    {
        $count = 0;
        foreach ($this->content()->threads($this->map->last('thread')) as $threads) {
            $count += $this->atomically(function () use ($threads): int {
                $done = 0;
                foreach ($threads as $thread) {
                    $node = $this->map->get('forum', $thread->forum);
                    if ($node === null) {
                        continue;
                    }
                    [$user, $name] = $this->author($thread->user, $thread->username);
                    $id = $this->writer->thread(
                        oldId: $thread->id,
                        nodeId: $node,
                        userId: $user,
                        username: $name,
                        title: $thread->title,
                        createdAt: $thread->createdAt,
                        viewCount: $thread->views,
                        sticky: $thread->isSticky,
                        locked: $thread->isClosed,
                        state: $thread->state,
                        prefixId: $thread->prefix !== '' ? $this->writer->named('prefix', $thread->prefix) ?? 0 : 0,
                    );
                    $this->deleted('thread', $id, $thread->state, $thread->deletion, $thread->createdAt);
                    $done++;
                }
                return $done;
            });
        }
        $this->atomically(function (): void {
            foreach ($this->content()->redirects() as [$from, $to]) {
                $target = $this->map->get('thread', $to);
                if ($target !== null && $this->map->get('thread', $from) === null) {
                    $this->map->set('thread', $from, $target);
                }
            }
        });
        return $count;
    }

    /**
     * Who wrote something, by the name they have here; a guest by the one they gave.
     *
     * @return array{int, string}
     */
    private function author(int $member, string $name): array
    {
        $user = $this->user($member);
        return [$user, $user > 0 ? $this->writer->usernameOf($user) : ($name !== '' ? $name : ModerationWriter::FORMER)];
    }

    private function user(int $oldId): int
    {
        return $oldId > 0 ? $this->map->get('user', $oldId) ?? 0 : 0;
    }

    /**
     * @param 'thread'|'post' $type
     * @param array{int, int, string}|null $deletion
     */
    private function deleted(string $type, int $id, string $state, ?array $deletion, int $writtenAt): void
    {
        if ($state === 'deleted') {
            [$by, $at, $why] = $deletion ?? [0, 0, ''];
            $this->writer->deletion($type, $id, $this->user($by), $at > 0 ? $at : $writtenAt, $why);
        }
    }

    private function tags(): int
    {
        $count = 0;
        foreach ($this->content()->tags() as $tags) {
            $threads = $this->map->many('thread', array_column($tags, 'thread'));
            $count += $this->atomically(function () use ($tags, $threads): int {
                $done = 0;
                foreach ($tags as ['thread' => $thread, 'user' => $user, 'name' => $name, 'at' => $at]) {
                    $done += isset($threads[$thread]) && $name !== '' ? $this->writer->tags($threads[$thread], $this->user($user), [$name], $at) : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function attachments(): int
    {
        [$table, $column] = $this->content()->fileTable();
        // 0: in the database, 1: in a directory for each member, 2: the same, with one for each digit of their number.
        $inDatabase = (int) $this->setting('attachfile') === 0;
        $places = $this->places('attachpath', 'attachments');
        $count = 0;
        foreach ($this->content()->files($this->map->last('attachment')) as $files) {
            if (!$inDatabase && $this->from->path === '') {
                $this->report->warn("Attachments were not imported: give the old forum's directory (--path) to bring them over.");
                return $count;
            }
            foreach ($files as $file) {
                $names = [];
                foreach ($places as $place) {
                    $names[] = "{$place}/" . implode('/', str_split((string) $file->storedBy)) . "/{$file->stored}.attach";
                    $names[] = "{$place}/{$file->storedBy}/{$file->stored}.attach";
                }
                // Files keep where they are when administrators change the setting, unless they have them moved.
                $path = $inDatabase ? $this->unpacked($table, $column, $file->stored) ?? $this->from->existing($names) : $this->from->existing($names) ?? $this->unpacked($table, $column, $file->stored);
                $id = $this->writer->attachment(
                    oldId: $file->id,
                    path: (string) $path,
                    filename: $file->name,
                    userId: $this->user($file->user),
                    key: self::fileKey($file->ofPost, $file->owner),
                    createdAt: $file->createdAt,
                    downloads: $file->downloads,
                );
                $count += $id !== null ? 1 : 0;
                $this->discard();
            }
        }
        return $count;
    }

    private static function fileKey(bool $ofPost, int $id): string
    {
        return 'import:vbulletin:' . ($ofPost ? 'post' : 'message') . "-{$id}";
    }

    /**
     * The files of some posts or messages that came along.
     *
     * @param list<int> $ids
     * @return array<int, array<int, int>> post or message => number in its text => here
     */
    private function filesOf(bool $posts, array $ids): array
    {
        $of = $this->content()->filesOf($posts, $ids);
        $here = $of === [] ? [] : $this->map->many('attachment', array_values(array_unique(array_merge(...array_map(array_values(...), array_values($of))))));
        return array_filter(array_map(static fn (array $names): array => array_filter(array_map(static fn (int $file): int => $here[$file] ?? 0, $names)), $of));
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->content()->posts($this->map->last('post')) as $posts) {
            $threads = $this->map->many('thread', array_map(static fn (VbulletinPost $post): int => $post->thread, $posts));
            $posts = array_values(array_filter($posts, static fn (VbulletinPost $post): bool => isset($threads[$post->thread])));
            $files = $this->filesOf(true, array_map(static fn (VbulletinPost $post): int => $post->id, $posts));
            $count += $this->atomically(function () use ($posts, $threads, $files): int {
                foreach ($posts as $post) {
                    [$user, $name] = $this->author($post->user, $post->username);
                    $id = $this->writer->post(
                        oldId: $post->id,
                        threadId: $threads[$post->thread],
                        userId: $user,
                        username: $name,
                        createdAt: $post->createdAt,
                        message: $this->markup()->markdown($post->text, $files[$post->id] ?? [], $post->hasSmilies, $post->html),
                        attachments: isset($files[$post->id]) ? $this->writer->pendingAttachments(self::fileKey(true, $post->id)) : [],
                        state: $post->state,
                        editCount: $post->edit !== null ? 1 : 0,
                        lastEditAt: $post->edit[1] ?? 0,
                        lastEditUserId: $this->user($post->edit[0] ?? 0),
                        ip: self::ip($post->ip),
                    );
                    $this->deleted('post', $id, $post->state, $post->deletion, $post->createdAt);
                }
                return count($posts);
            });
        }
        return $count;
    }

    private function scheduled(): int
    {
        $count = 0;
        foreach ($this->content()->scheduled() as $batch) {
            $files = $this->filesOf(true, array_map(static fn (array $one): int => $one['post']->id, $batch));
            $count += $this->atomically(function () use ($batch, $files): int {
                $done = 0;
                foreach ($batch as ['thread' => $thread, 'post' => $post]) {
                    [$forum, $user] = [$this->map->get('forum', $thread->forum), $this->user($thread->user)];
                    if ($forum === null || $user === 0 || $this->map->get('scheduled', $thread->id) !== null) {
                        continue;
                    }
                    // Its files wait for the thread under this key, as those of a thread scheduled here do.
                    $key = "vbulletin-scheduled-{$thread->id}";
                    $waiting = isset($files[$post->id]) ? $this->writer->keepFor(self::fileKey(true, $post->id), $key) : 0;
                    $this->writer->scheduledThread($thread->id, $forum, $user, $thread->title, $this->markup()->markdown($post->text, $files[$post->id] ?? [], html: $post->html), $thread->createdAt, $waiting > 0 ? $key : '', ip: self::ip($post->ip));
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    private function revisions(): int
    {
        $count = 0;
        foreach ($this->content()->versions() as $versions) {
            $posts = $this->map->many('post', array_column($versions, 'post'));
            $count += $this->atomically(function () use ($versions, $posts): int {
                $done = 0;
                foreach ($versions as $version) {
                    $post = $posts[$version['post']] ?? null;
                    if ($post === null || trim($version['text']) === '' || $this->map->get('revision', $version['id']) !== null) {
                        continue;
                    }
                    [$user, $name] = $this->author($version['user'], $version['username']);
                    $this->map->set('revision', $version['id'], $this->details->revision($post, $this->markup()->markdown($version['text']), $user, $name, $version['since'], $version['until']));
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    private function polls(): int
    {
        $count = 0;
        foreach ($this->content()->polls() as $polls) {
            $count += $this->atomically(function () use ($polls): int {
                $done = 0;
                foreach ($polls as $poll) {
                    $thread = $this->map->get('thread', $poll->thread);
                    $votes = [];
                    foreach ($poll->votes as $vote) {
                        $user = $this->user($vote['user']);
                        if ($user > 0 && isset($poll->options[$vote['option']])) {
                            $votes[] = ['user' => $user, 'option' => $vote['option'], 'at' => $vote['at']];
                        }
                    }
                    $done += $thread !== null && $this->writer->poll(
                        threadId: $thread,
                        question: $poll->question,
                        options: $poll->options,
                        votes: $votes,
                        // 0: as many as one likes.
                        maxChoices: $poll->takesSeveral ? 0 : 1,
                        changeVote: false,
                        closeAt: $poll->closesAt,
                        createdAt: $poll->createdAt,
                    ) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** An add-on many forums had, which named below a post who had thanked for it. */
    private function thanks(): int
    {
        $like = $this->writer->likeReaction();
        if ($like === null || !$this->hasTable('post_thanks')) {
            return 0;
        }
        $count = 0;
        foreach ($this->pairs('post_thanks', 'postid', 'userid', 'postid, userid, date') as $rows) {
            $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['postid'], $rows));
            $count += $this->atomically(function () use ($rows, $posts, $like): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$post, $user] = [$posts[(int) $row['postid']] ?? null, $this->user((int) $row['userid'])];
                    $done += $post !== null && $user > 0 && $this->writer->reaction($post, $user, $like, (int) $row['date']) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function conversations(): int
    {
        $count = 0;
        foreach ($this->content()->conversations(fn (array $ids): array => $this->map->many('conversation', $ids)) as $batch) {
            $files = $this->filesOf(false, array_merge(...array_map(static fn (VbulletinConversation $one): array => array_map(static fn (VbulletinPost $post): int => $post->id, $one->messages), $batch)));
            $folders = $this->folders(array_values(array_unique(array_merge(...array_map(static fn (VbulletinConversation $one): array => array_keys(array_filter($one->people, static fn (array $in): bool => $in['folder'] > 0)), $batch)))));
            $count += $this->atomically(function () use ($batch, $files, $folders): int {
                $done = 0;
                foreach ($batch as $one) {
                    [$people, $left, $in] = [[], [], []];
                    foreach ($one->people as $member => $has) {
                        $user = $this->user($member);
                        if ($user > 0) {
                            $people[$user] = $has['read'];
                            $left = $has['left'] ? [...$left, $user] : $left;
                            $in[$user] = $folders[$member][$has['folder']] ?? '';
                        }
                    }
                    if ($people === [] || count($left) === count($people)) {
                        continue;
                    }
                    $messages = array_map(function (VbulletinPost $post) use ($files): array {
                        [$user, $name] = $this->author($post->user, $post->username);
                        $of = $files[$post->id] ?? [];
                        return [
                            'user' => $user, 'username' => $name, 'at' => $post->createdAt, 'message' => $this->markup()->markdown($post->text, $of, $post->hasSmilies, $post->html, conversation: true),
                            'ip' => self::ip($post->ip), 'files' => $of !== [] ? self::fileKey(false, $post->id) : '',
                        ];
                    }, $one->messages);
                    $id = $this->writer->conversation($one->id, $one->title !== '' ? $one->title : self::titleFrom($messages[0]['message']), $people, $messages, $left);
                    if ($id === null) {
                        continue;
                    }
                    foreach (array_filter(array_diff_key($in, array_flip($left)), static fn (string $folder): bool => $folder !== '') as $user => $folder) {
                        $this->writer->fileConversation($id, $user, $folder);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Folders members had made for their messages.
     *
     * @param list<int> $members
     * @return array<int, array<array-key, string>> member => folder => its name
     */
    private function folders(array $members): array
    {
        $folders = [];
        foreach ($members !== [] && $this->hasColumn('usertextfield', 'pmfolders') ? $this->tables()->select("SELECT userid, pmfolders FROM {$this->table('usertextfield')} WHERE userid IN (?) AND pmfolders IS NOT NULL", [$members]) : [] as $row) {
            $folders[(int) $row['userid']] = array_map(static fn (mixed $name): string => self::line(Value::string($name)), SerializedArray::recoded((string) $row['pmfolders']));
        }
        return $folders;
    }

    /** What members wrote on each other's profiles, up to version 4. */
    private function visitorMessages(): int
    {
        if (!$this->hasTable('visitormessage')) {
            return 0;
        }
        $isOpen = $this->audience() === 'everyone';
        $count = 0;
        foreach ($this->batches('visitormessage', 'vmid', $this->map->last('profile_post'), "state = 'visible'") as $rows) {
            $profiles = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['userid'], $rows)));
            // Whoever had switched them off, or left them to their contacts, showed nobody else those there were.
            $hiding = $this->hiding($profiles, 'visitor_messaging') + array_fill_keys($this->source->ints(
                "SELECT userid FROM {$this->table('user')} WHERE userid IN (?) AND (options & ?) <> ?",
                [$profiles, VbulletinBits::VISITOR_MESSAGES | VbulletinBits::VISITOR_MESSAGES_FROM_CONTACTS, VbulletinBits::VISITOR_MESSAGES],
            ), true);
            $count += $this->atomically(function () use ($rows, $hiding, $isOpen): int {
                $done = 0;
                foreach ($rows as $row) {
                    $profile = $this->user((int) $row['userid']);
                    if (!$isOpen || isset($hiding[(int) $row['userid']])) {
                        $this->report->count('messages on profiles not everybody could see, left behind');
                    } elseif ($profile > 0) {
                        [$user, $name] = $this->author((int) $row['postuserid'], self::line($row['postusername']));
                        $this->writer->profilePost((int) $row['vmid'], $profile, $user, $name, $this->markup()->markdown((string) $row['pagetext'], smilies: (int) $row['allowsmilie'] === 1), (int) $row['dateline'], self::ip(is_numeric($row['ipaddress']) ? long2ip((int) $row['ipaddress']) : $row['ipaddress']));
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function announcements(): int
    {
        if (!$this->hasTable('announcement') || !$this->hasColumn('announcement', 'forumid')) {
            return 0;
        }
        $forums = $this->content()->forums();
        $chains = [];
        foreach (array_filter($forums, static fn (VbulletinForum $forum): bool => $forum->kind() === 'forum') as $id => $forum) {
            $chains[$id] = [$id];
            for ($at = $forum->parent; $at > 0 && !in_array($at, $chains[$id], true); $at = $forums[$at]->parent ?? 0) {
                $chains[$id][] = $at;
            }
        }
        return $this->announced((function (): Generator {
            foreach ($this->batches('announcement', 'announcementid', $this->map->last('announcement')) as $rows) {
                yield array_map(fn (array $row): array => [
                    'id' => (int) $row['announcementid'], 'forum' => max(0, (int) $row['forumid']), 'by' => (int) $row['userid'], 'title' => self::line($row['title']), 'message' => $this->markup()->markdown((string) $row['pagetext']),
                    'starts' => (int) $row['startdate'], 'ends' => (int) $row['enddate'],
                ], $rows);
            }
        })(), $chains, $this->openForums($forums));
    }

    /**
     * Forums every member reads, in the order of the list of forums.
     *
     * @param array<int, VbulletinForum> $forums
     * @return list<int>
     */
    private function openForums(array $forums): array
    {
        $rights = new VbulletinAccess(
            [self::REGISTERED => (int) (array_find($this->groups, static fn (array $row): bool => self::kind($row) === self::REGISTERED)['forumpermissions'] ?? 0)],
            $this->content()->permissions(),
            $forums,
        );
        $open = [];
        $below = static function (int $parent) use (&$below, &$open, $forums, $rights): void {
            foreach (array_filter($forums, static fn (VbulletinForum $forum): bool => $forum->parent === $parent) as $id => $forum) {
                if ($forum->kind() === 'forum' && $rights->in($forum)[self::REGISTERED]->may(ForumRight::Others)) {
                    $open[] = $id;
                }
                $below($id);
            }
        };
        $below(0);
        return $open;
    }

    private function bans(): int
    {
        $lifted = $this->hasTable('userban') ? 'b.liftdate, b.bandate, b.reason FROM ' . $this->table('user') . ' u LEFT JOIN ' . $this->table('userban') . ' b ON b.userid = u.userid' : 'NULL AS liftdate, NULL AS bandate, NULL AS reason FROM ' . $this->table('user') . ' u';
        $groups = array_keys($this->banned) ?: [0];
        $count = 0;
        $last = 0;
        while (true) {
            $rows = $this->tables()->select("SELECT u.userid, u.joindate, {$lifted} WHERE u.usergroupid IN (?) AND u.userid > ? ORDER BY u.userid LIMIT 500", [$groups, $last]);
            if ($rows === []) {
                return $count;
            }
            $last = (int) $rows[count($rows) - 1]['userid'];
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['userid']);
                    $ends = (int) $row['liftdate'];
                    // Those whose time is over, the forum would have let in on its next round.
                    $done += $user > 0 && ($ends === 0 || $ends > $this->writer->now()) && $this->writer->ban($user, self::line($row['reason']), (int) $row['bandate'] ?: (int) $row['joindate'], $ends) ? 1 : 0;
                }
                return $done;
            });
        }
    }

    private function warned(): int
    {
        if (!$this->hasTable('infraction')) {
            return 0;
        }
        $reasons = $this->phrases('infractionlevel%_title', '/^infractionlevel(\d+)_title$/');
        return $this->warnings((function () use ($reasons): Generator {
            foreach ($this->batches('infraction', $this->hasColumn('infraction', 'infractionid') ? 'infractionid' : 'nodeid', 0) as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) ($row['infracteduserid'] ?? $row['userid']),
                    'by' => (int) $row['whoadded'],
                    'reason' => self::line($row['customreason'] ?? '') ?: self::line($reasons[(int) $row['infractionlevelid']] ?? '') ?: $this->moderation->reason('rules'),
                    'at' => (int) $row['dateline'],
                    'ends' => (int) $row['expires'],
                    // Since version 5 it is a node of its own, and names the one it is about.
                    'post' => (int) ($row['infractednodeid'] ?? $row['postid'] ?? 0),
                    'note' => trim($this->moderation->phrase('warnings.import_points', ['software' => 'vBulletin', 'points' => (int) $row['points']]) . "\n" . self::line($row['note'])),
                    // 0: active, 1: over, 2: taken back.
                    'withdrawn' => (int) $row['action'] === 2 ? max(1, (int) $row['actiondateline']) : 0,
                    'withdrawnBy' => (int) $row['actionuserid'],
                ], $rows);
            }
        })());
    }

    private function notes(): int
    {
        return !$this->hasTable('usernote') ? 0 : $this->memberNotes((function (): Generator {
            foreach ($this->batches('usernote', 'usernoteid', 0) as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['userid'], 'by' => (int) $row['posterid'], 'name' => self::line($row['username'] ?? ''),
                    'body' => trim(self::line($row['title']) . "\n\n" . $this->markup()->plain((string) $row['message'])), 'at' => (int) $row['dateline'],
                ], $rows);
            }
        })());
    }

    private function titles(): int
    {
        $titles = [];
        foreach ($this->hasTable('usertitle') ? $this->tables()->select("SELECT minposts, title FROM {$this->table('usertitle')} ORDER BY minposts") : [] as $row) {
            $titles[(int) $row['minposts']] = self::line($row['title']);
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    /** Names and addresses nobody could register with, one after the other in a text. */
    private function refused(): int
    {
        $list = static fn (string $text): array => array_values(array_filter(preg_split('/\s+/', $text) ?: [], static fn (string $one): bool => $one !== ''));
        $addresses = $this->hasTable('datastore') ? (string) $this->source->scalar("SELECT data FROM {$this->table('datastore')} WHERE title = 'banemail'") : '';
        return $this->registrationRules($list(self::decode($this->setting('illegalusernames'))), $list($addresses));
    }

    private function watches(): int
    {
        $count = 0;
        foreach ($this->content()->watches() as $watches) {
            $threads = $this->map->many('thread', array_column($watches, 'thread'));
            $count += $this->atomically(function () use ($watches, $threads): int {
                $done = 0;
                foreach ($watches as $watch) {
                    $user = $this->user($watch['member']);
                    [$thread, $node] = [$threads[$watch['thread']] ?? null, $this->map->get('forum', $watch['forum'])];
                    if ($user > 0 && $watch['thread'] > 0 && $thread !== null) {
                        $this->writer->watchThread($user, $thread, $watch['email']);
                        $done++;
                    } elseif ($user > 0 && $watch['forum'] > 0 && $node !== null) {
                        $this->writer->watchNode($user, $node, $watch['email']);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function others(): int
    {
        foreach (array_filter($this->content()->leftBehind()) as $what => $many) {
            $this->report->count($what, $many);
        }
        return 0;
    }

    private function markup(): VbulletinMarkup
    {
        return $this->markup ??= new VbulletinMarkup(
            fn (int $post): ?int => $this->map->get('post', $post),
            function (int $member): ?string {
                $user = $this->user($member);
                return $user > 0 ? $this->writer->usernameOf($user) : null;
            },
            rtrim($this->setting('bburl') ?: $this->setting('frontendurl'), '/'),
            $this->smilies,
            $this->hasTable('bbcode') && $this->hasColumn('bbcode', 'bbcodetag') ? array_map(static fn (int|float|string|bool|null $tag): string => strtolower((string) $tag), $this->source->column("SELECT bbcodetag FROM {$this->table('bbcode')}")) : [],
        );
    }
}
