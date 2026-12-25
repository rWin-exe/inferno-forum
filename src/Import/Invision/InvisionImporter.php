<?php

declare(strict_types=1);

namespace Inferno\Import\Invision;

use Generator;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\ModerationWriter;
use Inferno\Import\SerializedArray;
use Inferno\Import\ThreadDetailsWriter;
use Inferno\Import\Timezones;
use Inferno\Moderation\MacroSteps;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports Invision Community 4 and 5, and IP.Board 3 before it: groups and
 * clubs, members (with their passwords, profile fields and connected
 * accounts), forums with who may do what in them, topics with their
 * prefixes and tags, posts with their files and earlier versions, also the
 * archived ones, questions, polls, reactions, conversations, status
 * updates, and what the team knew and decided.
 *
 * Invision's code is not public, and none of it was used. What its tables
 * hold is known from open tools for moving forums, and what was not from
 * using it.
 *
 * Version 4 put the name of the application before that of each table
 * ("core_members", "forums_topics") and keeps names of forums and groups
 * with the words of each language. IP.Board 3 has them where they belong,
 * and lists serialized by PHP, which are JSON since.
 */
final class InvisionImporter extends Importer
{
    /** What a club's number is among the groups here, for its old address. */
    public const int CLUB = InvisionAccess::CLUB;

    /** Tables that are not the core's: their name since version 4, and before. */
    private const array TABLES = [
        'forums' => 'forums_forums', 'topics' => 'forums_topics', 'posts' => 'forums_posts', 'topic_mmod' => 'forums_topic_mmod', 'answer_ratings' => 'forums_answer_ratings', 'question_ratings' => 'forums_question_ratings',
    ];

    /** What a reaction stands for here, by its name and that of its picture; the five Invision comes with are among them. */
    private const array REACTIONS = [
        'like' => '👍', 'upvote' => '👍', 'thanks' => '👍', 'thank you' => '👍', 'agree' => '👍', 'love' => '❤️', 'heart' => '❤️', 'haha' => '😂', 'laugh' => '😂', 'funny' => '😂', 'confused' => '😕', 'sad' => '😢', 'cry' => '😢',
        'wow' => '😮', 'surprised' => '😮', 'angry' => '😡', 'mad' => '😡',
    ];
    private const array FIRST_REACTIONS = [1 => 'like', 2 => 'thanks', 3 => 'haha', 4 => 'confused', 5 => 'sad'];

    /** Fields every profile has here, by what administrators called them there, or by the key IP.Board 3 gave them. */
    private const array PROFILE_PARTS = [
        'location' => ['location', 'ort', 'wohnort', 'standort'],
        'website' => ['website', 'website url', 'web site', 'homepage', 'webseite', 'url'],
        'about' => ['about me', 'about', 'aboutme', 'über mich', 'bio', 'biography'],
    ];
    /** Services that are gone, which IP.Board 3 had fields for. */
    private const array GONE = ['aim', 'msn', 'yahoo', 'icq', 'jabber', 'skype', 'gender'];

    /** The most prefixes that come along as such: members could make up their own. */
    private const int PREFIXES = 50;

    /** Whether it is IP.Board 3. */
    private bool $first = false;
    /** @var array<string, string> */
    private array $settings = [];
    /** @var array<int, array<string, scalar|null>> groups there, by number */
    private array $groups = [];
    /** @var array<int, true> administrators nothing was kept from, and moderators of everything, where they are not so by a group */
    private array $administrators = [];
    /** @var array<int, true> */
    private array $moderators = [];
    /** @var array<int, true> members some of the powers of administrators were kept from (IP.Board 3) */
    private array $restricted = [];
    /** @var array<int, true> members and groups with some of the powers of the team: the numbers of groups are below zero */
    private array $partly = [];
    /** @var array<int, array<string, scalar|null>> clubs, by number */
    private array $clubs = [];
    /** @var array<int, list<string>> permission sets of single members, by the number of their group here */
    private array $sets = [];
    /** @var array<int, int> forum => the one it is in; clubs' forums are in a category of the club's */
    private array $parents = [];
    /** @var array<string, int> prefix, in small letters => its number */
    private array $prefixes = [];
    /** @var array<string, int> which of the profile fields is one of PROFILE_PARTS */
    private array $parts = [];
    /** @var list<string>|null */
    private ?array $uploads = null;
    private ?InvisionMarkup $markup = null;
    /** @var array<string, int> members by name, for who edited a post */
    private array $byName = [];

    public function __construct(private readonly ThreadDetailsWriter $details)
    {
    }

    #[Override]
    public static function key(): string
    {
        return 'invision';
    }

    #[Override]
    public static function title(): string
    {
        return 'Invision Community 4 and 5, or IP.Board 3';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return '';
    }

    #[Override]
    protected function check(): array
    {
        $this->first = !$this->hasTable('core_members') && $this->hasTable('members');
        $missing = $this->missingTables($this->first
            ? ['members', 'profile_portal', 'groups', 'forums', 'topics', 'posts', 'permission_index']
            : ['core_members', 'core_groups', 'core_sys_lang', 'core_sys_lang_words', 'core_permission_index', 'forums_forums', 'forums_topics', 'forums_posts']);
        if ($this->first && !$this->hasColumn('members', 'member_group_id')) {
            return ['This is IP.Board 2 or older; the importer reads IP.Board 3 and Invision Community 4 and 5.'];
        }
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->hasTable('core_sys_conf_settings') ? $this->source->select("SELECT * FROM {$this->table('core_sys_conf_settings')}") : [] as $row) {
            $this->settings[(string) $row['conf_key']] = (string) $row['conf_value'] !== '' ? (string) $row['conf_value'] : (string) ($row['conf_default'] ?? '');
        }
        $version = $this->hasTable('core_applications') ? (string) $this->source->scalar("SELECT app_version FROM {$this->table('core_applications')} WHERE app_directory = 'core'") : '';
        if (preg_match('/^(\d+)\./', $version, $m) === 1 && (int) $m[1] >= 5) {
            $this->report->warn("This is Invision Community {$version}, whose tables the import knows less well than those of version 4. Look closely at what came along.");
        }
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Clubs' => $this->importClubs(...),
            'Smilies' => $this->ownSmilies(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Leaders of clubs' => $this->clubRoles(...),
            'Former names' => $this->formerNames(...),
            'Ignored members' => $this->ignored(...),
            'Followed members' => $this->followed(...),
            'Sign-in accounts' => $this->accounts(...),
            'Invitations' => $this->referrals(...),
            'Categories and forums' => $this->nodes(...),
            'Topic prefixes' => $this->topicPrefixes(...),
            'Topics' => $this->topics(...),
            'Tags' => $this->tags(...),
            'Attachments' => $this->attachments(...),
            'Posts' => fn (): int => $this->posts('posts'),
            'Archived posts' => fn (): int => $this->hasTable('forums_archive_posts') ? $this->posts('archive') : 0,
            'Scheduled topics' => $this->scheduled(...),
            'Earlier versions of posts' => $this->revisions(...),
            'Questions' => $this->questions(...),
            'Votes for answers' => $this->votes(...),
            'Polls' => $this->polls(...),
            'Reactions' => $this->reactions(...),
            'Conversations' => $this->conversations(...),
            'Status updates' => $this->statusUpdates(...),
            'Bans' => $this->bans(...),
            'Members kept from posting' => $this->held(...),
            'Warnings' => $this->warned(...),
            'Open reports' => $this->reported(...),
            'Ranks' => $this->ranks(...),
            'Reserved names and domains' => $this->refused(...),
            'Followed topics and forums' => $this->watches(...),
            'Featured topics' => $this->featured(...),
            'Moderation macros' => $this->macros(...),
            'What stays behind' => $this->others(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return [
            'Profile fields', 'Leaders of clubs', 'Former names', 'Ignored members', 'Followed members', 'Sign-in accounts', 'Invitations', 'Tags', 'Scheduled topics', 'Earlier versions of posts', 'Questions', 'Votes for answers',
            'Polls', 'Reactions', 'Conversations', 'Status updates', 'Members kept from posting', 'Warnings', 'Open reports', 'Ranks', 'Reserved names and domains', 'Followed topics and forums', 'Featured topics', 'Moderation macros', 'What stays behind',
        ];
    }

    /** A table by the name IP.Board 3 gave it, without the prefix of the forum's own. */
    private function named(string $table): string
    {
        return $this->first || str_starts_with($table, 'core_') ? $table : (self::TABLES[$table] ?? "core_{$table}");
    }

    /** The same as SQL takes it; "groups" is a word of its own in some databases. */
    private function of(string $table): string
    {
        return $this->quotedTable($this->named($table));
    }

    private function has(string $table): bool
    {
        return $this->named($table) === 'groups' || $this->hasTable($this->named($table));
    }

    private function setting(string $name, string $otherwise): string
    {
        return ($this->settings[$name] ?? '') !== '' ? $this->settings[$name] : $otherwise;
    }

    /** One of the groups every forum has, whose numbers are settings since version 4. */
    private function groupOf(string $setting, int $otherwise): int
    {
        return max(1, (int) $this->setting($setting, (string) $otherwise));
    }

    /**
     * Names and texts kept with the words of the forum's languages: those of
     * its default language, or of any other where that has none.
     *
     * @return array<array-key, string> the rest of the key => text
     */
    private function words(string $start): array
    {
        $texts = [];
        foreach ($this->first ? [] : $this->source->select(
            "SELECT w.word_key, w.word_default, w.word_custom FROM {$this->table('core_sys_lang_words')} w LEFT JOIN {$this->table('core_sys_lang')} l ON l.lang_id = w.lang_id WHERE w.word_key LIKE ? ORDER BY l.lang_default, w.lang_id DESC",
            // Here "_" stands for any character; what only looks alike is left out below.
            [$start . '%'],
        ) as $row) {
            $key = (string) $row['word_key'];
            $text = (string) $row['word_custom'] !== '' ? (string) $row['word_custom'] : (string) $row['word_default'];
            if (str_starts_with($key, $start) && $text !== '') {
                $texts[substr($key, strlen($start))] = $text;
            }
        }
        return $texts;
    }

    /**
     * A list or map as Invision stores it: JSON, or serialized by PHP before version 4.
     *
     * @return array<array-key, mixed>
     */
    private static function stored(int|float|string|bool|null $value): array
    {
        $value = (string) $value;
        if (preg_match('/^a:\d+:/', $value) !== 1) {
            return Value::array(json_decode($value, true));
        }
        $stored = SerializedArray::nested($value);
        // Some versions wrote a backslash before each quotation mark.
        return $stored !== [] ? $stored : SerializedArray::nested(str_replace('\\"', '"', $value));
    }

    /** Text without its HTML, on one line. */
    private static function line(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', self::decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i', ' ', $html) ?? $html))) ?? '');
    }

    private function importGroups(): int
    {
        [$guests, $members, $waiting, $banned] = [$this->groupOf('guest_group', 2), $this->groupOf('member_group', 3), $this->groupOf('auth_group', 1), $this->groupOf('banned_group', 5)];
        $names = $this->words('core_group_');
        foreach ($this->source->select("SELECT * FROM {$this->of('groups')} ORDER BY g_id") as $row) {
            $this->groups[(int) $row['g_id']] = $row;
        }
        $team = $this->team();
        $created = 0;
        foreach ($this->groups as $id => $row) {
            $title = self::decode($names[$id] ?? $row['g_title'] ?? "Group {$id}");
            $system = match (true) {
                $id === $guests => SystemGroup::Guest,
                $id === $members, $id === $waiting => SystemGroup::Registered,
                default => $team[$id] ?? null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            // Being banned is a ban here, not a group.
            if ($id === $banned) {
                continue;
            }
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $this->writer->group($id, $title, preg_match('/(?<![\w-])color\s*[:=]\s*["\']?([^;"\'<>]+)/i', (string) $row['prefix'], $m) === 1 ? GroupStyle::fromColor($m[1]) : GroupStyle::None);
        }
        $created += $this->first ? $this->permissionSets() : 0;
        $this->map->preload('group');
        return $created;
    }

    /**
     * Who could do everything administrators or moderators can. Whoever
     * could do some of it, or moderated single forums, gets none of it here;
     * the report says who.
     *
     * @return array<int, SystemGroup> group => what it is here
     */
    private function team(): array
    {
        $team = [];
        $rows = $this->hasTable($this->first ? 'admin_permission_rows' : 'core_admin_permission_rows')
            ? $this->source->select("SELECT row_id, row_id_type, row_perm_cache FROM {$this->of('admin_permission_rows')}") : [];
        if ($this->first) {
            // There a group lets its members in, and such a row keeps something from them.
            $limited = [];
            foreach ($rows as $row) {
                (string) $row['row_id_type'] === 'member' ? $this->restricted[(int) $row['row_id']] = true : $limited[(int) $row['row_id']] = true;
            }
            foreach ($this->groups as $id => $group) {
                match (true) {
                    (int) $group['g_access_cp'] === 1 && !isset($limited[$id]) => $team[$id] = SystemGroup::Administrator,
                    (int) $group['g_access_cp'] === 1 => $this->partly[-$id] = true,
                    (int) $group['g_is_supmod'] === 1 => $team[$id] = SystemGroup::Moderator,
                    default => null,
                };
            }
            foreach ($this->hasTable('moderators') ? $this->source->select("SELECT member_id, group_id, is_group FROM {$this->table('moderators')}") : [] as $row) {
                $this->partly[(int) $row['is_group'] === 1 ? -(int) $row['group_id'] : (int) $row['member_id']] = true;
            }
            return $team;
        }
        foreach ($rows as $row) {
            $this->powers($team, (string) $row['row_id_type'] === 'group', (int) $row['row_id'], trim((string) $row['row_perm_cache']) === '*', SystemGroup::Administrator);
        }
        foreach ($this->hasTable('core_moderators') ? $this->source->select("SELECT type, id, perms FROM {$this->table('core_moderators')}") : [] as $row) {
            $this->powers($team, (string) $row['type'] === 'g', (int) $row['id'], trim((string) $row['perms']) === '*', SystemGroup::Moderator);
        }
        return $team;
    }

    /**
     * @param array<int, SystemGroup> $team
     */
    private function powers(array &$team, bool $isGroup, int $id, bool $all, SystemGroup $as): void
    {
        if (!$all) {
            $this->partly[$isGroup ? -$id : $id] = true;
        } elseif ($isGroup) {
            $team[$id] ??= $as;
        } elseif ($as === SystemGroup::Administrator) {
            $this->administrators[$id] = true;
        } else {
            $this->moderators[$id] = true;
        }
    }

    /**
     * IP.Board 3 could give a member permissions in place of those of their
     * groups. Whoever had the same are in a group here, instead of theirs.
     */
    private function permissionSets(): int
    {
        if (!$this->hasColumn('members', 'org_perm_id')) {
            return 0;
        }
        $names = $this->hasTable('forum_perms') ? array_column($this->source->select("SELECT perm_id, perm_name FROM {$this->table('forum_perms')}"), 'perm_name', 'perm_id') : [];
        $created = 0;
        foreach ($this->source->column("SELECT DISTINCT org_perm_id FROM {$this->table('members')} WHERE org_perm_id IS NOT NULL AND org_perm_id NOT IN ('', '0')") as $value) {
            $numbers = InvisionAccess::numbers($value);
            sort($numbers);
            $number = self::setNumber($numbers);
            if ($numbers === [] || isset($this->sets[$number])) {
                continue;
            }
            $this->sets[$number] = $numbers;
            $created += $this->map->get('group', $number) === null ? 1 : 0;
            $this->writer->group($number, implode(', ', array_map(static fn (string $id): string => self::decode($names[$id] ?? $id), $numbers)));
        }
        if ($this->sets !== []) {
            $this->report->note('Single members had permissions in place of those of their groups. They are in groups with the names of these permissions here, and in none of their former ones.');
        }
        return $created;
    }

    /**
     * @param list<string> $numbers in order
     */
    private static function setNumber(array $numbers): int
    {
        return InvisionAccess::SET + crc32(implode(',', $numbers)) % 100_000_000;
    }

    /**
     * The groups of a member who rights came from, by their numbers there.
     *
     * @param array<string, scalar|null> $member
     * @return list<int>
     */
    private function groupsOf(array $member): array
    {
        $own = InvisionAccess::numbers($member['org_perm_id'] ?? '');
        sort($own);
        if ($this->first && $own !== [] && $own !== ['0']) {
            return [self::setNumber($own)];
        }
        return array_values(array_unique([(int) $member['member_group_id'], ...array_map(intval(...), InvisionAccess::numbers($member['mgroup_others']))]));
    }

    /** Clubs are groups members join here; their forums follow with the others. */
    private function importClubs(): int
    {
        if (!$this->hasTable('core_clubs')) {
            return 0;
        }
        $created = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('core_clubs')} ORDER BY id") as $row) {
            if ((int) ($row['approved'] ?? 1) !== 1) {
                $this->report->count('clubs that waited for approval, left behind');
                continue;
            }
            $id = (int) $row['id'];
            $this->clubs[$id] = $row;
            $created += $this->map->get('group', self::CLUB + $id) === null ? 1 : 0;
            $this->writer->group(self::CLUB + $id, self::decode($row['name']), GroupStyle::None, match ((string) $row['type']) {
                'open' => GroupAccess::Open,
                'closed' => GroupAccess::Request,
                // Everybody took part in a public one; who belongs to one others only read, its leaders decide.
                'public', 'readonly' => GroupAccess::Invite,
                default => GroupAccess::Private,
            }, $this->markup()->markdown((string) ($row['about'] ?? '')));
        }
        if ($this->clubs !== []) {
            $this->report->note((count($this->clubs) === 1 ? 'A club is a group here, which its members find' : count($this->clubs) . ' clubs are groups here, which members find') . ' under /groups. The forums of each are in a category of its name; what else they had (pictures, events, pages) stays behind.');
        }
        $this->map->preload('group');
        return $created;
    }

    /**
     * The groups some members are in here by their clubs.
     *
     * @param list<int> $members
     * @return array<int, list<int>>
     */
    private function clubsOf(array $members): array
    {
        $groups = [];
        foreach ($this->clubs !== [] && $this->hasTable('core_clubs_memberships') ? $this->source->select(
            "SELECT club_id, member_id FROM {$this->table('core_clubs_memberships')} WHERE member_id IN (?) AND status IN ('member', 'leader', 'moderator') ORDER BY club_id",
            [$members],
        ) : [] as $row) {
            $group = $this->map->get('group', self::CLUB + (int) $row['club_id']);
            if ($group !== null) {
                $groups[(int) $row['member_id']][] = $group;
            }
        }
        return $groups;
    }

    /** Who leads clubs, asked to be let in or is invited. */
    private function clubRoles(): int
    {
        if ($this->clubs === [] || !$this->hasTable('core_clubs_memberships')) {
            return 0;
        }
        $rows = $this->source->select("SELECT club_id, member_id, joined, status FROM {$this->table('core_clubs_memberships')} WHERE status IN ('leader', 'moderator', 'requested', 'invited') ORDER BY club_id, member_id");
        $leaders = array_filter($rows, static fn (array $row): bool => in_array($row['status'], ['leader', 'moderator'], true));
        return $this->groupRoles(
            array_values(array_map(static fn (array $row): array => [self::CLUB + (int) $row['club_id'], (int) $row['member_id']], $leaders)),
            array_values(array_map(static fn (array $row): array => ['group' => self::CLUB + (int) $row['club_id'], 'user' => (int) $row['member_id'], 'at' => (int) $row['joined'], 'invited' => $row['status'] === 'invited'], array_diff_key($rows, $leaders))),
        );
    }

    /** Those with a picture of their own; the others are emoji here. */
    private function ownSmilies(): int
    {
        $smilies = [];
        foreach ($this->has('emoticons') ? $this->source->select("SELECT * FROM {$this->of('emoticons')} ORDER BY emo_set, id") : [] as $order => $row) {
            $image = self::relative((string) $row['image']);
            $code = trim(self::decode($row['typed']));
            if ($code === '' || isset($smilies[$code])) {
                continue;
            }
            $places = $image === null ? [] : ($this->first
                ? ["public/style_emoticons/{$row['emo_set']}/{$image}"]
                : array_map(static fn (string $directory): string => "{$directory}/" . (str_contains($image, '/') ? '' : 'emoticons/') . $image, $this->uploads()));
            $smilies[$code] = [
                'id' => (int) $row['id'], 'codes' => [$code], 'picture' => (string) $row['image'], 'path' => $this->from->path === '' ? null : (string) $this->from->existing($places), 'order' => $order,
            ];
        }
        return $this->importSmilies(array_values($smilies));
    }

    /**
     * Where the forum keeps files, below its directory. Since version 4
     * administrators may have named other places, on other servers too.
     *
     * @return non-empty-list<string>
     */
    private function uploads(): array
    {
        if ($this->uploads !== null && $this->uploads !== []) {
            return $this->uploads;
        }
        $directories = ['uploads' => true];
        $elsewhere = false;
        foreach ($this->hasTable('core_file_storage') ? $this->source->select("SELECT method, configuration FROM {$this->table('core_file_storage')}") : [] as $row) {
            $directory = Value::string(self::stored($row['configuration'])['dir'] ?? '');
            $elsewhere = $elsewhere || (string) $row['method'] === 'Amazon';
            $place = str_starts_with($directory, '{root}') ? self::relative(trim(substr($directory, 6), '/\\')) : null;
            $directories += $place !== null ? [$place => true] : [];
        }
        if ($elsewhere) {
            $this->report->warn('The old forum kept files at a storage service (Amazon S3 or one like it). Those come along only if you copy them into the "uploads" directory below --path before the import.');
        }
        return $this->uploads = array_map(strval(...), array_keys($directories));
    }

    /** A file below one of the forum's upload directories. */
    private function upload(string $path): ?string
    {
        $path = self::relative($path);
        return $path === null || $this->from->path === '' ? null : $this->from->existing(array_map(static fn (string $directory): string => "{$directory}/{$path}", $this->uploads()));
    }

    /**
     * Who saw members' profiles: guests as well, members alone, or only some
     * of them (null), so that they stay behind. Where guests see profiles
     * here, what only members saw there becomes a field for members.
     *
     * @return 'everyone'|'members'|null
     */
    private function audience(string $right = 'g_mem_info'): ?string
    {
        $sees = fn (int $group): bool => ($right === 'g_mem_info' || (int) ($this->groups[$group][$right] ?? 0) === 1) && (int) ($this->groups[$group]['g_mem_info'] ?? 1) === 1 && (int) ($this->groups[$group]['g_view_board'] ?? 1) === 1;
        return match (true) {
            !$sees($this->groupOf('member_group', 3)) => null,
            $sees($this->groupOf('guest_group', 2)) || !$this->writer->guestsSeeProfiles() => 'everyone',
            default => 'members',
        };
    }

    private function members(): int
    {
        [$waiting, $banned] = [$this->groupOf('auth_group', 1), $this->groupOf('banned_group', 5)];
        $languages = $this->hasTable('core_sys_lang') ? array_column($this->source->select("SELECT lang_id, lang_short FROM {$this->table('core_sys_lang')}"), 'lang_short', 'lang_id') : [];
        $default = $this->hasTable('core_sys_lang') ? (int) $this->source->scalar("SELECT lang_id FROM {$this->table('core_sys_lang')} WHERE lang_default = 1") : 0;
        $showsBirthdays = $this->audience() === 'everyone' && $this->setting('profile_birthday_type', '') === 'public';
        $this->parts = $this->profileParts();
        $partly = [];
        $count = 0;
        $table = $this->named('members');
        foreach ($this->batches($table, 'member_id', $this->map->last('user'), "name IS NOT NULL AND name <> '' AND email IS NOT NULL AND email <> ''", [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['member_id'], $rows);
            $profiles = $this->first ? array_column($this->source->select("SELECT * FROM {$this->table('profile_portal')} WHERE pp_member_id IN (?)", [$ids]), null, 'pp_member_id') : [];
            $said = $this->parts !== [] ? array_column($this->source->select("SELECT * FROM {$this->of('pfields_content')} WHERE member_id IN (?)", [$ids]), null, 'member_id') : [];
            $unconfirmed = $this->has('validating') ? array_column($this->source->select("SELECT member_id, user_verified FROM {$this->of('validating')} WHERE member_id IN (?) AND new_reg = 1", [$ids]), 'user_verified', 'member_id') : [];
            $clubs = $this->clubsOf($ids);
            $count += $this->atomically(function () use ($rows, $profiles, $said, $unconfirmed, $clubs, $languages, $default, $showsBirthdays, $waiting, $banned, &$partly): int {
                foreach ($rows as $row) {
                    $id = (int) $row['member_id'];
                    $profile = $profiles[$id] ?? $row;
                    $password = self::password($row);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $of = $this->groupsOf($row);
                    $groups = array_values($this->map->many('group', $of));
                    if (isset($this->restricted[$id])) {
                        $groups = array_values(array_diff($groups, [SystemGroup::Administrator->value]));
                    }
                    $primary = match (true) {
                        isset($this->administrators[$id]), in_array(SystemGroup::Administrator->value, $groups, true) => SystemGroup::Administrator->value,
                        isset($this->moderators[$id]), in_array(SystemGroup::Moderator->value, $groups, true) => SystemGroup::Moderator->value,
                        default => SystemGroup::Registered->value,
                    };
                    if ($primary !== SystemGroup::Administrator->value && (isset($this->partly[$id]) || isset($this->restricted[$id]))) {
                        $partly[] = self::shownName($row);
                    }
                    $part = fn (string $name): string => isset($this->parts[$name]) ? (string) ($said[$id]["field_{$this->parts[$name]}"] ?? '') : '';
                    $about = $part('about') ?: ($this->first && $this->audience() === 'everyone' ? (string) ($profile['pp_about_me'] ?? '') : '');
                    $this->writer->user(
                        oldId: $id,
                        username: self::shownName($row),
                        email: (string) $row['email'],
                        passwordHash: $password,
                        primaryGroupId: $primary,
                        groupIds: array_values(array_unique([$primary, ...array_diff($groups, array_column(SystemGroup::cases(), 'value')), ...$clubs[$id] ?? []])),
                        createdAt: (int) $row['joined'],
                        lastActivityAt: max((int) $row['last_activity'], (int) $row['last_visit']),
                        state: match (true) {
                            // Whoever is banned has confirmed their address, or never will.
                            in_array($banned, $of, true) => 'valid',
                            isset($unconfirmed[$id]) => (int) $unconfirmed[$id] === 1 ? 'moderated' : 'email_pending',
                            in_array($waiting, $of, true) => 'email_pending',
                            default => 'valid',
                        },
                        signature: $this->markup()->markdown((string) ($profile['signature'] ?? '')),
                        website: self::website($part('website')),
                        location: self::line($part('location')),
                        timezone: $this->first ? Timezones::fromOffset((string) ($row['time_offset'] ?? '')) : (string) ($row['timezone'] ?? ''),
                        locale: $this->writer->locale((string) ($languages[(int) $row['language']] ?? $languages[$default] ?? '')),
                        allowConversations: (int) ($row['members_disable_pm'] ?? 0) === 0,
                        customTitle: self::decode($row['member_title'] ?? $row['title'] ?? ''),
                        avatarPath: $this->avatar($profile),
                        about: $this->markup()->plain($about),
                        birthday: $showsBirthdays ? [(int) $row['bday_day'], (int) $row['bday_month'], (int) $row['bday_year']] : null,
                        // Whether others may write on one's profile was a choice of its own.
                        profilePostsFrom: (int) ($profile['pp_setting_count_comments'] ?? 1) === 0 ? 'nobody' : 'members',
                    );
                }
                return count($rows);
            });
        }
        $this->leave("SELECT COUNT(*) FROM {$this->table($table)} WHERE name IS NULL OR name = '' OR email IS NULL OR email = ''", 'accounts without a name or an e-mail address, left behind');
        $names = array_map(fn (int $group): string => $this->map->get('group', -$group) !== null ? 'everybody in "' . $this->writer->groupTitle((int) $this->map->get('group', -$group)) . '"' : '', array_filter(array_keys($this->partly), static fn (int $id): bool => $id < 0));
        $partly = [...array_values(array_filter($names, static fn (string $name): bool => $name !== '')), ...$partly];
        if ($partly !== []) {
            $this->report->note('These members had some of the powers of administrators or moderators, or had them in some forums, and have none here: ' . implode(', ', array_slice($partly, 0, 20)) . (count($partly) > 20 ? ' …' : '') . '. Give them, or a group of theirs, the permissions they need.');
        }
        $this->map->preload('user');
        return $count;
    }

    /**
     * The name others saw. IP.Board 3 let members sign in with another one.
     *
     * @param array<string, scalar|null> $member
     */
    private static function shownName(array $member): string
    {
        return self::decode(trim((string) ($member['members_display_name'] ?? '')) !== '' ? $member['members_display_name'] : $member['name']);
    }

    private static function website(string $address): string
    {
        $address = self::line($address);
        return $address === '' || $address === 'http://' ? '' : (preg_match('~^https?://~i', $address) === 1 ? $address : "https://{$address}");
    }

    /**
     * A password hash the board can check, or "" when the member must choose
     * a new one: bcrypt since version 4, or whatever PHP takes for best.
     *
     * @param array<string, scalar|null> $member
     */
    private static function password(array $member): string
    {
        [$hash, $salt] = [(string) $member['members_pass_hash'], (string) ($member['members_pass_salt'] ?? '')];
        return match (true) {
            preg_match('/^\$(?:2[axy]|argon2id?)\$/', $hash) === 1 => $hash,
            preg_match('/^[0-9a-f]{32}$/i', $hash) === 1 && $salt !== '' => LegacyPasswords::invision($salt, $hash),
            default => '',
        };
    }

    /**
     * The picture a member had chosen; a letter in a circle, or one from
     * another service, is none of the forum's files.
     *
     * @param array<string, scalar|null> $profile
     */
    private function avatar(array $profile): ?string
    {
        $photo = (string) ($profile['pp_main_photo'] ?? '');
        if ($photo !== '' && !in_array((string) ($profile['pp_photo_type'] ?? ''), ['none', 'letter', 'gravatar'], true)) {
            return $this->upload($photo);
        }
        // Before IP.Board 3.2 there were avatars beside photos.
        return (string) ($profile['avatar_type'] ?? '') === 'upload' ? $this->upload(preg_replace('/^upload:/', '', (string) $profile['avatar_location']) ?? '') : null;
    }

    /**
     * Which of the forum's profile fields every profile has here. One that
     * only members saw stays a field, for members.
     *
     * @return array<string, int>
     */
    private function profileParts(): array
    {
        $parts = [];
        foreach ($this->audience() === 'everyone' && $this->has('pfields_content') ? $this->fields() : [] as $id => $field) {
            foreach (self::PROFILE_PARTS as $part => $names) {
                if ($field['audience'] === 'everyone' && array_intersect($names, [mb_strtolower($field['name']), $field['key']]) !== [] && !in_array($field['type'], ['select', 'radio', 'drop', 'cbox', 'checkboxset'], true)) {
                    $parts[$part] ??= $id;
                }
            }
        }
        return $parts;
    }

    /**
     * The forum's profile fields.
     *
     * @return array<int, array{name: string, about: string, key: string, type: string, audience: 'everyone'|'members'|'staff', row: array<string, scalar|null>}>
     */
    private function fields(): array
    {
        $names = $this->words('core_pfield_');
        $fields = [];
        foreach ($this->has('pfields_data') ? $this->source->select("SELECT * FROM {$this->of('pfields_data')} ORDER BY pf_group_id, pf_position, pf_id") : [] as $row) {
            $id = (int) $row['pf_id'];
            // "all", or who else sees it; whether it is hidden from others, before version 4.3.
            $hidden = strtolower((string) $row['pf_member_hide']);
            $fields[$id] = [
                'name' => self::line((string) ($names[$id] ?? $row['pf_title'] ?? "Field {$id}")),
                'about' => self::line((string) ($names["{$id}_desc"] ?? $row['pf_desc'] ?? '')),
                'key' => strtolower((string) ($row['pf_key'] ?? '')),
                'type' => strtolower((string) $row['pf_type']),
                'audience' => !in_array($hidden, ['', '0', 'all'], true) || (int) ($row['pf_admin_only'] ?? 0) === 1 ? 'staff' : ($this->audience() ?? 'staff'),
                'row' => $row,
            ];
        }
        return $fields;
    }

    private function ownFields(): int
    {
        if (!$this->has('pfields_content')) {
            return 0;
        }
        $fields = [];
        $kinds = [];
        foreach ($this->fields() as $id => $field) {
            ['name' => $name, 'type' => $type, 'row' => $row] = $field;
            if (in_array($id, $this->parts, true) || in_array($field['key'], self::GONE, true)) {
                continue;
            }
            // Files, passwords and polls are nothing a field here could hold.
            if (in_array($type, ['upload', 'password', 'poll', 'item', 'custom'], true)) {
                $this->report->note("The profile field \"{$name}\" was left out: fields here hold no such thing.");
                continue;
            }
            $choices = $this->choices((string) $row['pf_content']);
            $kinds[$id] = [$type, $choices];
            $one = in_array($type, ['select', 'radio', 'drop'], true) && (int) ($row['pf_multiple'] ?? 0) !== 1 && $choices !== [];
            $fields[] = new ImportedField(
                oldId: $id,
                title: $name,
                type: match (true) {
                    $one, in_array($type, ['yesno', 'checkbox'], true) => 'choice',
                    in_array($type, ['textarea', 'editor', 'codemirror', 'address'], true) => 'textarea',
                    $type === 'url' => 'url',
                    default => 'text',
                },
                description: $field['about'],
                choices: $one ? array_values($choices) : (in_array($type, ['yesno', 'checkbox'], true) ? $this->writer->yesAndNo() : []),
                maxLength: max(0, (int) $row['pf_max_input']),
                isRequired: (int) $row['pf_not_null'] === 1,
                audience: $field['audience'],
                showInPosts: (string) ($row['pf_topic_hide'] ?? '') === 'all',
            );
        }
        $table = $this->named('pfields_content');
        return $this->profileFields($fields, (function () use ($kinds, $table): Generator {
            foreach ($kinds === [] ? [] : $this->batches($table, 'member_id', 0) as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach ($kinds as $id => [$type, $choices]) {
                        $value = trim((string) ($row["field_{$id}"] ?? ''));
                        if ($value !== '') {
                            $batch[] = ['member' => (int) $row['member_id'], 'field' => $id, 'value' => $this->answer($type, $choices, $value)];
                        }
                    }
                }
                yield $batch;
            }
        })());
    }

    /**
     * What can be chosen in a field: a list or map since version 4, before it "m=Male|f=Female".
     *
     * @return array<array-key, string>
     */
    private function choices(string $content): array
    {
        if (!$this->first) {
            return array_map(static fn (mixed $text): string => self::line(Value::string($text)), self::stored($content));
        }
        $choices = [];
        foreach (array_filter(explode('|', $content), static fn (string $pair): bool => str_contains($pair, '=')) as $pair) {
            [$key, $text] = explode('=', $pair, 2);
            $choices[trim($key)] = self::line($text);
        }
        return $choices;
    }

    /**
     * What somebody entered in a field, in words.
     *
     * @param array<array-key, string> $choices
     */
    private function answer(string $type, array $choices, string $value): string
    {
        $chosen = static fn (string $key): string => in_array($key, $choices, true) ? $key : ($choices[$key] ?? '');
        return match ($type) {
            'select', 'radio', 'drop', 'cbox', 'checkboxset' => implode(', ', array_filter(array_map(
                static fn (mixed $one): string => $chosen(self::line(Value::string($one))),
                $chosen($value) !== '' ? [$value] : (self::stored($value) ?: preg_split('/[|,]/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            ), static fn (string $text): bool => $text !== '')),
            'yesno', 'checkbox' => $value === '1' ? $this->writer->yesAndNo()[0] : '',
            'editor' => $this->markup()->plain($value),
            'date' => preg_match('/^-?\d{5,}$/', $value) === 1 ? gmdate('Y-m-d', (int) $value) : $value,
            'address' => implode("\n", self::texts(self::stored($value))),
            'member' => implode(', ', array_filter(array_map(
                fn (string $id): string => $this->user((int) $id) > 0 ? $this->writer->usernameOf($this->user((int) $id)) : '',
                preg_split('/\D+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ), static fn (string $name): bool => $name !== '')),
            default => trim(self::decode(strip_tags(preg_replace('~<br\s*/?>~i', "\n", $value) ?? $value))),
        };
    }

    /**
     * The texts in a map, and in the lists it holds.
     *
     * @param array<array-key, mixed> $map
     * @return list<string>
     */
    private static function texts(array $map): array
    {
        $texts = [];
        foreach ($map as $value) {
            $texts = [...$texts, ...(is_array($value) ? self::texts($value) : [Value::string($value)])];
        }
        return array_values(array_filter($texts, static fn (string $text): bool => trim($text) !== ''));
    }

    /** IP.Board 3 and versions before 4.3 have a table for names members had before; later ones a history with much else. */
    private function formerNames(): int
    {
        // Here they are for everybody to see for a while.
        if ($this->audience('g_view_displaynamehistory') !== 'everyone') {
            return 0;
        }
        $count = 0;
        $table = $this->named('dnames_change');
        foreach ($this->hasTable($table) ? $this->batches($table, 'dname_id', 0) : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $done += $this->formerName((int) $row['dname_member_id'], (string) $row['dname_previous'], (string) $row['dname_current'], (int) $row['dname_date'], 0) ? 1 : 0;
                }
                return $done;
            });
        }
        foreach ($this->hasTable('core_member_history') ? $this->batches('core_member_history', 'log_id', 0, "log_app = 'core' AND log_type = 'display_name'") : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $names = self::stored($row['log_data']);
                    $done += $this->formerName((int) $row['log_member'], Value::string($names['old'] ?? ''), Value::string($names['new'] ?? ''), (int) $row['log_date'], (int) $row['log_by']) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function formerName(int $member, string $old, string $new, int $at, int $by): bool
    {
        $user = $this->user($member);
        return $user > 0 && trim($old) !== '' && $this->writer->formerName($user, self::decode($old), self::decode($new), $at, $this->user($by));
    }

    private function ignored(): int
    {
        $table = $this->named('ignored_users');
        return $this->ignoredMembers((function () use ($table): Generator {
            foreach ($this->hasTable($table) ? $this->batches($table, 'ignore_id', 0, 'ignore_topics = 1 OR ignore_messages = 1') : [] as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['ignore_owner_id'], 'ignored' => (int) $row['ignore_ignore_id'], 'at' => 0], $rows);
            }
        })());
    }

    /** IP.Board 3 had friends, who had to agree; nobody followed anybody. */
    private function followed(): int
    {
        $count = 0;
        foreach ($this->hasTable('core_follow') ? $this->pairs('core_follow', 'follow_rel_id', 'follow_member_id', 'follow_rel_id, follow_member_id, follow_added', condition: "follow_app = 'core' AND follow_area = 'member'") : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $other] = [$this->user((int) $row['follow_member_id']), $this->user((int) $row['follow_rel_id'])];
                    $done += $user > 0 && $other > 0 && $this->writer->follow($user, $other, (int) $row['follow_added']) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function accounts(): int
    {
        if ($this->hasTable('core_login_links') && $this->hasTable('core_login_methods')) {
            // "IPS\Login\Handler\OAuth2\Google"
            $services = array_map(
                static fn (int|float|string|bool|null $class): string => (string) preg_replace('/^.*\\\\/', '', (string) $class),
                array_column($this->source->select("SELECT login_id, login_classname FROM {$this->table('core_login_methods')}"), 'login_classname', 'login_id'),
            );
            return $this->signInAccounts((function () use ($services): Generator {
                foreach ($this->pairs('core_login_links', 'token_member', 'token_login_method', 'token_member, token_login_method, token_identifier', condition: 'token_linked = 1') as $rows) {
                    yield array_map(static fn (array $row): array => [
                        'member' => (int) $row['token_member'], 'service' => $services[(int) $row['token_login_method']] ?? '?', 'subject' => (string) $row['token_identifier'], 'at' => 0,
                    ], $rows);
                }
            })());
        }
        // Before version 4.3 each had a column of its own.
        $columns = array_filter(
            ['google_id' => 'google', 'fb_uid' => 'facebook', 'twitter_id' => 'twitter', 'linkedin_id' => 'linkedin', 'live_id' => 'microsoft'],
            fn (string $column): bool => $this->hasColumn($this->named('members'), $column),
            ARRAY_FILTER_USE_KEY,
        );
        return $columns === [] ? 0 : $this->signInAccounts((function () use ($columns): Generator {
            foreach ($this->batches($this->named('members'), 'member_id', 0, implode(' OR ', array_map(static fn (string $column): string => "({$column} IS NOT NULL AND {$column} NOT IN ('', '0'))", array_keys($columns)))) as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach ($columns as $column => $service) {
                        if (!in_array((string) $row[$column], ['', '0'], true)) {
                            $batch[] = ['member' => (int) $row['member_id'], 'service' => $service, 'subject' => (string) $row[$column], 'at' => (int) $row['joined']];
                        }
                    }
                }
                yield $batch;
            }
        })());
    }

    private function referrals(): int
    {
        return !$this->hasTable('core_referrals') ? 0 : $this->invitedMembers((function (): Generator {
            foreach ($this->pairs('core_referrals', 'member_id', 'referred_by', 'member_id, referred_by') as $rows) {
                $joined = array_column($this->source->select("SELECT member_id, joined FROM {$this->table('core_members')} WHERE member_id IN (?)", [array_map(static fn (array $row): int => (int) $row['member_id'], $rows)]), 'joined', 'member_id');
                yield array_map(static fn (array $row): array => ['member' => (int) $row['member_id'], 'inviter' => (int) $row['referred_by'], 'at' => (int) ($joined[(int) $row['member_id']] ?? 0)], $rows);
            }
        })());
    }

    private function nodes(): int
    {
        $this->writer->removeDefaultForums();
        $names = $this->words('forums_forum_');
        $forums = [];
        foreach ($this->source->select("SELECT * FROM {$this->of('forums')} ORDER BY position, id") as $row) {
            $forums[(int) $row['id']] = $row;
        }
        $titles = [];
        foreach ($forums as $id => $row) {
            $titles[$id] = self::line((string) ($names[$id] ?? $row['name'] ?? $row['name_seo'] ?? "Forum {$id}"));
        }
        // The forums of a club are in a category of its own, below those of everybody.
        $clubs = [];
        foreach ($forums as $id => $row) {
            $club = (int) ($row['club_id'] ?? 0);
            $this->parents[$id] = max(0, (int) $row['parent_id']);
            if ($club > 0) {
                if (!isset($this->clubs[$club])) {
                    // What nobody can tell who was in, only administrators see.
                    $this->report->count('forums of clubs that are gone, which only administrators see');
                } elseif (!isset($forums[$this->parents[$id]]) || (int) ($forums[$this->parents[$id]]['club_id'] ?? 0) !== $club) {
                    $this->parents[$id] = self::CLUB + $club;
                    $clubs[$club] = true;
                }
            }
        }
        $access = $this->access($forums, $titles, array_keys($clubs));
        $created = 0;
        $this->atomically(function () use ($forums, $names, $titles, $clubs, $access, &$created): void {
            foreach (array_keys($clubs) as $order => $club) {
                if ($this->map->get('forum', self::CLUB + $club) === null) {
                    $id = $this->writer->node(self::CLUB + $club, 'category', self::decode($this->clubs[$club]['name']), 0, 100_000 + $order);
                    $this->writer->nodeAccess($id, $access[self::CLUB + $club] ?? []);
                    $created++;
                }
            }
            $left = $forums;
            // Those above first; what is in a forum that is gone, or in a circle, is at the top.
            while ($left !== []) {
                $next = array_filter($left, fn (array $row): bool => !isset($left[$this->parents[(int) $row['id']]]));
                foreach ($next ?: $left as $id => $row) {
                    $created += $this->node($row, $titles[$id], $names, $access[$id] ?? []) ? 1 : 0;
                    unset($left[$id]);
                }
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    /**
     * What a forum is: it leads elsewhere, holds only other forums, or topics.
     *
     * @param array<string, scalar|null> $row
     */
    private static function kind(array $row): string
    {
        return match (true) {
            (int) $row['redirect_on'] === 1 && trim((string) $row['redirect_url']) !== '' => 'link',
            (int) $row['sub_can_post'] !== 1 => 'category',
            default => 'forum',
        };
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<array-key, string> $names
     * @param array<int, ForumAccess> $access
     */
    private function node(array $row, string $title, array $names, array $access): bool
    {
        $oldId = (int) $row['id'];
        if ($this->map->get('forum', $oldId) !== null) {
            return false;
        }
        $kind = self::kind($row);
        // Not shown, in a window of their own, or above the forum.
        $rules = (int) ($row['show_rules'] ?? 0) > 0 ? $this->markup()->markdown((string) ($names["{$oldId}_rules"] ?? $row['rules_text'] ?? '')) : '';
        $heading = self::line((string) ($names["{$oldId}_rulestitle"] ?? $row['rules_title'] ?? ''));
        $id = $this->writer->node(
            oldId: $oldId,
            type: $kind,
            title: $title,
            parentId: $this->map->get('forum', $this->parents[$oldId]) ?? 0,
            displayOrder: (int) $row['position'],
            description: self::line((string) ($names["{$oldId}_desc"] ?? $row['description'] ?? '')),
            linkUrl: $kind === 'link' ? self::website((string) $row['redirect_url']) : '',
            rules: $rules !== '' && $heading !== '' ? "## {$heading}\n\n{$rules}" : $rules,
            countMessages: (int) $row['inc_postcount'] === 1,
            sort: match ((string) $row['sort_key']) {
                'start_date' => ThreadSort::Created,
                'title' => ThreadSort::Title,
                'posts' => ThreadSort::Replies,
                'views' => ThreadSort::Views,
                default => ThreadSort::LastPost,
            },
        );
        $this->writer->nodeAccess($id, $access);
        return true;
    }

    /**
     * @param array<int, array<string, scalar|null>> $forums
     * @param array<int, string> $titles
     * @param list<int> $clubs those with forums
     * @return array<int, array<int, ForumAccess>> forum => group here => what it may
     */
    private function access(array $forums, array $titles, array $clubs): array
    {
        [$waiting, $banned] = [$this->groupOf('auth_group', 1), $this->groupOf('banned_group', 5)];
        $lists = array_column($this->source->select("SELECT * FROM {$this->of('permission_index')} WHERE app = 'forums' AND perm_type = 'forum'"), null, 'perm_type_id');
        // Whoever waits is a registered member here, with their rights, not more; and who is banned has none.
        $rights = new InvisionAccess(
            $this->first,
            array_diff_key($this->groups, [$waiting => true, $banned => true]),
            array_map(static fn (array $club): string => (string) $club['type'], $this->clubs),
            $this->sets,
        );
        $access = [];
        $places = [];
        $noted = ['password' => [], 'min_posts_view' => [], 'min_posts_post' => []];
        foreach ($forums as $id => $row) {
            $places[$id] = ['name' => $titles[$id], 'parent' => $this->parents[$id], 'threads' => self::kind($row) === 'forum'];
            foreach ($rights->in($row, $lists[$id] ?? []) as $group => $may) {
                $board = $this->map->get('group', $group);
                // Several groups there can be one here: any may.
                $access[$id][$board ?? -$group] = $may->with($access[$id][$board ?? -$group] ?? null);
            }
            foreach (array_keys($noted) as $why) {
                if (!in_array(trim((string) ($row[$why] ?? '')), ['', '0'], true)) {
                    $noted[$why][] = $titles[$id];
                }
            }
        }
        $single = array_filter($forums, static fn (int $id): bool => !array_all(['perm_view', 'perm_2', 'perm_3', 'perm_4'], static fn (string $list): bool => preg_match('/(?:^|,)[ms]\d/', (string) ($lists[$id][$list] ?? '')) !== 1), ARRAY_FILTER_USE_KEY);
        if ($single !== []) {
            $this->report->note('Single members could do more in these forums, which was not carried over; give them to a group these members are in: ' . implode(', ', array_intersect_key($titles, $single)) . '.');
        }
        foreach ($clubs as $club) {
            $places[self::CLUB + $club] = ['name' => self::decode($this->clubs[$club]['name']), 'parent' => 0, 'threads' => false];
            foreach (array_keys($this->parents, self::CLUB + $club, true) as $forum) {
                foreach ($access[$forum] as $group => $may) {
                    $access[self::CLUB + $club][$group] = $may->with($access[self::CLUB + $club][$group] ?? null)->silent();
                }
            }
        }
        foreach ([
            'password' => 'Forums behind a password are open only to administrators, and to groups that needed none, until you allow others',
            'min_posts_view' => 'Only members with enough posts saw these forums, which the board cannot ask for; they are open only to administrators until you allow others',
            'min_posts_post' => 'Only members with enough posts could write in these forums, which the board cannot ask for; nobody but administrators can until you allow others',
        ] as $why => $what) {
            if ($noted[$why] !== []) {
                $this->report->note("{$what}: " . implode(', ', $noted[$why]) . '.');
            }
        }
        $own = $this->first && $this->hasColumn('members', 'org_perm_id') ? ', org_perm_id' : '';
        return $this->noMoreThanBefore($access, $places, array_map(
            fn (array $row): array => [
                array_values(array_unique(array_map(fn (int $group): int => $this->map->get('group', $group) ?? -$group, $this->groupsOf($row)))),
                (int) $row['members'],
            ],
            array_values(array_filter(
                $this->source->select("SELECT member_group_id, mgroup_others{$own}, COUNT(*) AS members FROM {$this->of('members')} GROUP BY member_group_id, mgroup_others{$own}"),
                static fn (array $row): bool => (int) $row['member_group_id'] !== $banned,
            )),
        ));
    }

    /** A tag may stand before the title of a topic there, which a prefix does here. */
    private function topicPrefixes(): int
    {
        if (!$this->hasTable('core_tags')) {
            return 0;
        }
        $found = [];
        foreach ($this->source->select(
            "SELECT tag_text, tag_meta_parent_id, MIN(tag_id) AS id, COUNT(*) AS topics FROM {$this->table('core_tags')} WHERE tag_meta_app = 'forums' AND tag_prefix = 1 GROUP BY tag_text, tag_meta_parent_id ORDER BY id",
        ) as $row) {
            $title = self::line((string) $row['tag_text']);
            $key = mb_strtolower($title);
            $found[$key] ??= ['title' => $title, 'id' => (int) $row['id'], 'topics' => 0, 'forums' => []];
            $found[$key]['topics'] += (int) $row['topics'];
            $found[$key]['forums'][] = (int) $row['tag_meta_parent_id'];
        }
        // Members could make up their own: of very many, the rest are tags like the others.
        uasort($found, static fn (array $a, array $b): int => $b['topics'] <=> $a['topics'] ?: $a['id'] <=> $b['id']);
        $order = 0;
        foreach (array_slice($found, 0, self::PREFIXES, true) as $key => $prefix) {
            $this->writer->prefix($prefix['id'], $prefix['title'], PrefixStyle::Neutral, array_values($this->map->many('forum', array_values(array_unique($prefix['forums'])))), $order += 10);
            $this->prefixes[(string) $key] = $prefix['id'];
        }
        $this->map->preload('prefix');
        return count($this->prefixes);
    }

    private function topics(): int
    {
        $count = 0;
        // What waits for its time, the board publishes itself.
        $condition = "(moved_to IS NULL OR moved_to IN ('', '0')) AND (state IS NULL OR state <> 'link')" . ($this->first || !$this->hasColumn('forums_topics', 'is_future_entry') ? '' : ' AND is_future_entry = 0');
        foreach ($this->batches($this->named('topics'), 'tid', $this->map->last('thread'), $condition) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['tid'], $rows);
            $prefixes = [];
            foreach ($this->prefixes !== [] ? $this->source->select("SELECT tag_meta_id, tag_text FROM {$this->table('core_tags')} WHERE tag_meta_app = 'forums' AND tag_prefix = 1 AND tag_meta_id IN (?)", [$ids]) : [] as $row) {
                $prefixes[(int) $row['tag_meta_id']] = $this->prefixes[mb_strtolower(self::line((string) $row['tag_text']))] ?? 0;
            }
            $hidden = $this->deletions('topic', array_values(array_map(static fn (array $row): int => (int) $row['tid'], array_filter($rows, static fn (array $row): bool => self::topicState($row) === 'deleted'))));
            $unnamed = $this->unnamed('Topic', $ids);
            $count += $this->atomically(function () use ($rows, $prefixes, $hidden, $unnamed): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['tid'];
                    $forum = $this->map->get('forum', (int) $row['forum_id']);
                    $state = self::topicState($row);
                    if ($forum === null || $state === null) {
                        continue;
                    }
                    [$user, $name] = isset($unnamed[$oldId]) || (int) ($row['is_anon'] ?? 0) === 1 ? [0, $this->anonymous()] : $this->author((int) $row['starter_id'], (string) $row['starter_name']);
                    $closed = (string) $row['state'] === 'closed';
                    $id = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: $forum,
                        userId: $user,
                        username: $name,
                        title: self::decode($row['title']),
                        createdAt: (int) $row['start_date'],
                        viewCount: (int) $row['views'],
                        sticky: (int) $row['pinned'] === 1,
                        locked: $closed,
                        state: $state,
                        prefixId: $this->map->get('prefix', $prefixes[$oldId] ?? 0) ?? 0,
                        locksAt: $closed ? 0 : (int) ($row['topic_close_time'] ?? 0),
                        unlocksAt: $closed ? (int) ($row['topic_open_time'] ?? 0) : 0,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, ...$hidden[$oldId] ?? [0, (int) $row['start_date'], '']);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * 1 is a topic everybody sees, 0 one that waits for approval, -1 a
     * hidden one, and what is less than that is deleted, or waits for a
     * guest to register.
     *
     * @param array<string, scalar|null> $row
     */
    private static function topicState(array $row): ?string
    {
        return match (true) {
            (int) ($row['tdelete_time'] ?? 0) > 0 => 'deleted',
            (int) $row['approved'] === 1 => 'visible',
            (int) $row['approved'] === 0 => 'moderated',
            (int) $row['approved'] === -3 => null,
            default => 'deleted',
        };
    }

    /**
     * The same for a post: 0 is one everybody sees, 1 one that waits.
     *
     * @return 'visible'|'moderated'|'deleted'|null
     */
    private static function postState(int $queued, int $deletedAt): ?string
    {
        return match (true) {
            $queued === -3 => null,
            $deletedAt > 0 => 'deleted',
            $queued === 0 => 'visible',
            $queued === 1 => 'moderated',
            default => 'deleted',
        };
    }

    /**
     * Who wrote something, by the name they have here; a guest by the one they gave.
     *
     * @return array{int, string}
     */
    private function author(int $member, string $name): array
    {
        $user = $this->user($member);
        return [$user, $user > 0 ? $this->writer->usernameOf($user) : (trim(self::decode($name)) ?: ModerationWriter::FORMER)];
    }

    private function anonymous(): string
    {
        return $this->moderation->phrase('moderation.import_anonymous', []);
    }

    /**
     * What members wrote without their name, which nobody learns here either.
     *
     * @param 'Topic'|'Post' $kind
     * @param list<int> $ids
     * @return array<int, true>
     */
    private function unnamed(string $kind, array $ids): array
    {
        $found = [];
        foreach ($ids !== [] && $this->hasTable('core_anonymous_posts') ? $this->source->select("SELECT anonymous_object_class, anonymous_object_id FROM {$this->table('core_anonymous_posts')} WHERE anonymous_object_id IN (?)", [$ids]) : [] as $row) {
            if (self::isOf((string) $row['anonymous_object_class'], $kind)) {
                $found[(int) $row['anonymous_object_id']] = true;
            }
        }
        return $found;
    }

    /** Whether something is about topics ("IPS\forums\Topic") or posts of the forums ("IPS\forums\Topic\Post"). */
    private static function isOf(string $class, string $kind): bool
    {
        $class = trim(str_replace('\\', '/', $class), '/');
        return $class === ($kind === 'Post' ? 'IPS/forums/Topic/Post' : 'IPS/forums/Topic');
    }

    /**
     * Who hid or deleted something, when, and why.
     *
     * @param 'topic'|'post' $kind
     * @param list<int> $ids
     * @return array<int, array{int, int, string}>
     */
    private function deletions(string $kind, array $ids): array
    {
        $deletions = [];
        foreach ($ids !== [] && $this->hasTable('core_soft_delete_log') ? $this->source->select("SELECT * FROM {$this->table('core_soft_delete_log')} WHERE sdl_obj_id IN (?) ORDER BY sdl_obj_date", [$ids]) : [] as $row) {
            if (preg_match("/(?:^|-){$kind}$/", (string) $row['sdl_obj_key']) === 1) {
                $deletions[(int) $row['sdl_obj_id']] = [$this->user((int) $row['sdl_obj_member_id']), (int) $row['sdl_obj_date'], self::decode($row['sdl_obj_reason'])];
            }
        }
        foreach ($ids !== [] && $this->hasTable('core_deletion_log') ? $this->source->select("SELECT * FROM {$this->table('core_deletion_log')} WHERE dellog_content_id IN (?)", [$ids]) : [] as $row) {
            if (self::isOf((string) $row['dellog_content_class'], ucfirst($kind))) {
                $deletions[(int) $row['dellog_content_id']] = [$this->user((int) $row['dellog_deleted_by']), (int) $row['dellog_deleted_date'], ''];
            }
        }
        return $deletions;
    }

    private function tags(): int
    {
        if (!$this->hasTable('core_tags')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('core_tags', 'tag_id', 0, "tag_meta_app = 'forums'") as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['tag_meta_id'], $rows));
            $count += $this->atomically(function () use ($rows, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $threads[(int) $row['tag_meta_id']] ?? null;
                    $name = self::line((string) $row['tag_text']);
                    if ($thread === null || ((int) $row['tag_prefix'] === 1 && isset($this->prefixes[mb_strtolower($name)]))) {
                        continue;
                    }
                    $done += $this->writer->tags($thread, $this->user((int) $row['tag_member_id']), [$name], (int) $row['tag_added']);
                    $tag = $this->writer->tagId($name);
                    if ($tag !== null && mb_strlen($name) <= 150) {
                        $this->writer->name('tag', mb_strtolower($name), $tag);
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Files of posts and conversations. Since version 4 several may have the
     * same, as whoever quotes a post quotes its pictures; here each has its own.
     */
    private function attachments(): int
    {
        $table = $this->named('attachments');
        if (!$this->hasTable($table) || ($this->first ? false : !$this->hasTable('core_attachments_map'))) {
            return 0;
        }
        $condition = $this->first
            ? "attach_rel_module IN ('post', 'msg') AND attach_rel_id > 0"
            : "attach_id IN (SELECT attachment_id FROM {$this->table('core_attachments_map')} WHERE location_key IN ('forums_Forums', 'core_Messaging') AND id2 IS NOT NULL)";
        if ($this->from->path === '') {
            if ($this->source->scalar("SELECT 1 FROM {$this->table($table)} WHERE {$condition} LIMIT 1") !== null) {
                $this->report->warn("Attachments were not imported: give the old forum's directory (--path) to bring them over.");
            }
            return 0;
        }
        $count = 0;
        foreach ($this->batches($table, 'attach_id', $this->map->last('attachment'), $condition, [], 100) as $rows) {
            /** @var array<int, non-empty-list<array{bool, int}>> $owners */
            $owners = [];
            foreach ($this->first ? [] : $this->source->select(
                "SELECT attachment_id, location_key, id2 FROM {$this->table('core_attachments_map')} WHERE attachment_id IN (?) AND location_key IN ('forums_Forums', 'core_Messaging') AND id2 IS NOT NULL ORDER BY location_key DESC, id2",
                [array_map(static fn (array $row): int => (int) $row['attach_id'], $rows)],
            ) as $row) {
                $owners[(int) $row['attachment_id']][] = [(string) $row['location_key'] === 'forums_Forums', (int) $row['id2']];
            }
            foreach ($rows as $row) {
                $number = (int) $row['attach_id'];
                $path = (string) $this->upload((string) $row['attach_location']);
                $bring = fn (?int $oldId, bool $ofPost, int $owner): ?int => $this->writer->attachment(
                    oldId: $oldId,
                    path: $path,
                    filename: self::decode($row['attach_file']),
                    userId: $this->user((int) $row['attach_member_id']),
                    key: self::fileKey($ofPost, $owner),
                    createdAt: (int) $row['attach_date'],
                    downloads: $oldId !== null ? (int) $row['attach_hits'] : 0,
                );
                $of = $owners[$number] ?? [[(string) ($row['attach_rel_module'] ?? '') === 'post', (int) ($row['attach_rel_id'] ?? 0)]];
                // The first last: a run that goes on begins after it.
                foreach ($path === '' ? [] : array_slice($of, 1) as [$ofPost, $owner]) {
                    [$kind, $copy] = [self::copyKind($ofPost), self::copyNumber($number, $owner)];
                    $id = $this->map->get($kind, $copy) === null ? $bring(null, $ofPost, $owner) : null;
                    if ($id !== null) {
                        $this->map->set($kind, $copy, $id);
                    }
                }
                $count += $bring($number, ...$of[0]) !== null ? 1 : 0;
            }
        }
        return $count;
    }

    /** What the import remembers a copy of a file by that another post or message had, too. */
    private static function copyKind(bool $ofPost): string
    {
        return $ofPost ? 'post_file' : 'message_file';
    }

    private static function copyNumber(int $file, int $owner): int
    {
        return $file * 10_000_000_000 + $owner;
    }

    private static function fileKey(bool $ofPost, int $id): string
    {
        return 'import:invision:' . ($ofPost ? 'post' : 'message') . "-{$id}";
    }

    /**
     * The files some posts or messages have.
     *
     * @param list<int> $in the topics or conversations they are in
     * @param list<int> $ids
     * @return array<int, array<array-key, int>> post or message => number there, and where it lies below the uploads => here
     */
    private function filesOf(bool $posts, array $in, array $ids): array
    {
        $table = $this->named('attachments');
        if ($this->from->path === '' || $ids === [] || !$this->hasTable($table) || (!$this->first && !$this->hasTable('core_attachments_map'))) {
            return [];
        }
        $rows = $this->first
            ? $this->source->select("SELECT attach_rel_id AS owner, attach_id, attach_location, attach_thumb_location FROM {$this->table($table)} WHERE attach_rel_module = ? AND attach_rel_id IN (?)", [$posts ? 'post' : 'msg', $ids])
            : $this->source->select(
                "SELECT m.id2 AS owner, a.attach_id, a.attach_location, a.attach_thumb_location FROM {$this->table('core_attachments_map')} m INNER JOIN {$this->table($table)} a ON a.attach_id = m.attachment_id WHERE m.location_key = ? AND m.id1 IN (?) AND m.id2 IN (?)",
                [$posts ? 'forums_Forums' : 'core_Messaging', $in, $ids],
            );
        $here = $this->map->many('attachment', array_map(static fn (array $row): int => (int) $row['attach_id'], $rows));
        $copies = $this->map->many(self::copyKind($posts), array_map(static fn (array $row): int => self::copyNumber((int) $row['attach_id'], (int) $row['owner']), $rows));
        $files = [];
        foreach ($rows as $row) {
            [$owner, $number] = [(int) $row['owner'], (int) $row['attach_id']];
            $file = $copies[self::copyNumber($number, $owner)] ?? $here[$number] ?? null;
            if ($file !== null) {
                $files[$owner] = [$number => $file, (string) $row['attach_location'] => $file, (string) $row['attach_thumb_location'] => $file] + ($files[$owner] ?? []);
            }
        }
        return $files;
    }

    /**
     * Posts, or those of topics nobody had answered for long, which the
     * forum may have put into a table of their own.
     *
     * @param 'posts'|'archive' $from
     */
    private function posts(string $from): int
    {
        $archived = $from === 'archive';
        [$table, $id] = $archived ? ['forums_archive_posts', 'archive_id'] : [$this->named('posts'), 'pid'];
        $count = 0;
        // An earlier run may have stopped among the posts, or among those of the archive, whose numbers are of the same count.
        foreach ($this->batches($table, $id, $archived ? 0 : $this->map->last('post')) as $rows) {
            $posts = array_map(static fn (array $row): array => $archived ? [
                'pid' => (int) $row['archive_id'], 'topic_id' => (int) $row['archive_topic_id'], 'author_id' => (int) $row['archive_author_id'], 'author_name' => (string) $row['archive_author_name'],
                'post' => (string) $row['archive_content'], 'post_date' => (int) $row['archive_content_date'], 'edit_time' => (int) $row['archive_edit_time'], 'edit_name' => (string) $row['archive_edit_name'],
                'ip_address' => (string) $row['archive_ip_address'], 'queued' => (int) $row['archive_queued'], 'state' => self::postState((int) $row['archive_queued'], 0),
            ] : [
                'pid' => (int) $row['pid'], 'topic_id' => (int) $row['topic_id'], 'author_id' => (int) $row['author_id'], 'author_name' => (string) $row['author_name'],
                'post' => (string) $row['post'], 'post_date' => (int) $row['post_date'], 'edit_time' => (int) $row['edit_time'], 'edit_name' => (string) $row['edit_name'],
                'ip_address' => (string) $row['ip_address'], 'queued' => (int) $row['queued'], 'state' => self::postState((int) $row['queued'], (int) ($row['pdelete_time'] ?? 0)),
            ], $rows);
            $ids = array_column($posts, 'pid');
            $topics = array_values(array_unique(array_column($posts, 'topic_id')));
            $posts = $this->first ? $posts : $this->asTheirTopics($posts, $topics);
            $threads = $this->map->many('thread', $topics);
            $known = $archived ? $this->map->many('post', $ids) : [];
            $hidden = $this->deletions('post', array_column(array_filter($posts, static fn (array $post): bool => $post['state'] === 'deleted'), 'pid'));
            $unnamed = $this->unnamed('Post', $ids);
            $files = $this->filesOf(true, $topics, $ids);
            $count += $this->atomically(function () use ($posts, $threads, $known, $hidden, $unnamed, $files): int {
                $done = 0;
                foreach ($posts as $post) {
                    $oldId = $post['pid'];
                    $thread = $threads[$post['topic_id']] ?? null;
                    if ($thread === null || $post['state'] === null || isset($known[$oldId])) {
                        continue;
                    }
                    [$user, $name] = isset($unnamed[$oldId]) ? [0, $this->anonymous()] : $this->author($post['author_id'], $post['author_name']);
                    $edited = $post['edit_time'] > 0;
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $name,
                        createdAt: $post['post_date'],
                        message: $this->markup()->markdown($post['post'], $files[$oldId] ?? []),
                        attachments: isset($files[$oldId]) ? $this->writer->pendingAttachments(self::fileKey(true, $oldId)) : [],
                        state: $post['state'],
                        editCount: $edited ? 1 : 0,
                        lastEditAt: $post['edit_time'],
                        lastEditUserId: $edited && !isset($unnamed[$oldId]) ? ($post['edit_name'] === $post['author_name'] ? $user : $this->memberNamed($post['edit_name'])) : 0,
                        ip: isset($unnamed[$oldId]) ? '' : self::ip($post['ip_address']),
                    );
                    if ($post['state'] === 'deleted') {
                        $this->writer->deletion('post', $id, ...$hidden[$oldId] ?? [0, $post['post_date'], '']);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Since version 4 what hides a topic marks its posts (2), too. They are
     * hidden by their thread here, and seen again with it.
     *
     * @param list<array{pid: int, topic_id: int, author_id: int, author_name: string, post: string, post_date: int, edit_time: int, edit_name: string, ip_address: string, queued: int, state: 'visible'|'moderated'|'deleted'|null}> $posts
     * @param list<int> $topics
     * @return list<array{pid: int, topic_id: int, author_id: int, author_name: string, post: string, post_date: int, edit_time: int, edit_name: string, ip_address: string, queued: int, state: 'visible'|'moderated'|'deleted'|null}>
     */
    private function asTheirTopics(array $posts, array $topics): array
    {
        if (!in_array(2, array_column($posts, 'queued'), true)) {
            return $posts;
        }
        $hidden = array_fill_keys($this->source->ints("SELECT tid FROM {$this->table('forums_topics')} WHERE tid IN (?) AND approved <> 1", [$topics]), true);
        return array_map(static function (array $post) use ($hidden): array {
            $post['state'] = $post['queued'] === 2 && isset($hidden[$post['topic_id']]) ? 'visible' : $post['state'];
            return $post;
        }, $posts);
    }

    /** Somebody of whom only the name was kept; 0 for one who is gone, or called otherwise since. */
    private function memberNamed(string $name): int
    {
        if (!isset($this->byName[$name])) {
            // The team edits most; what does not fit is asked for again.
            $this->byName = count($this->byName) < 1000 ? $this->byName : [];
            $shown = $this->first ? 'members_display_name' : 'name';
            $this->byName[$name] = trim($name) === '' ? 0 : $this->user((int) $this->source->scalar("SELECT member_id FROM {$this->of('members')} WHERE {$shown} = ? LIMIT 1", [$name]));
        }
        return $this->byName[$name];
    }

    /** Topics that were to appear later. */
    private function scheduled(): int
    {
        if ($this->first || !$this->hasColumn('forums_topics', 'is_future_entry')) {
            return 0;
        }
        $count = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('forums_topics')} WHERE is_future_entry = 1 AND publish_date > ? ORDER BY tid", [$this->writer->now()]) as $row) {
            $oldId = (int) $row['tid'];
            [$forum, $user] = [$this->map->get('forum', (int) $row['forum_id']), $this->user((int) $row['starter_id'])];
            $post = $this->source->first("SELECT pid, post, ip_address FROM {$this->table('forums_posts')} WHERE topic_id = ? ORDER BY new_topic DESC, pid LIMIT 1", [$oldId]);
            if ($forum === null || $user === 0 || $post === null || $this->map->get('scheduled', $oldId) !== null) {
                continue;
            }
            // Its files wait for the thread under this key, as those of a thread scheduled here do.
            $key = "invision-scheduled-{$oldId}";
            $files = $this->filesOf(true, [$oldId], [(int) $post['pid']])[(int) $post['pid']] ?? [];
            $this->atomically(function () use ($row, $oldId, $forum, $user, $post, $key, $files): void {
                $waiting = $files === [] ? 0 : $this->writer->keepFor(self::fileKey(true, (int) $post['pid']), $key);
                $this->writer->scheduledThread(
                    oldId: $oldId,
                    nodeId: $forum,
                    userId: $user,
                    title: self::decode($row['title']),
                    message: $this->markup()->markdown((string) $post['post'], $files),
                    publishAt: (int) $row['publish_date'],
                    attachmentKey: $waiting > 0 ? $key : '',
                    tags: !$this->hasTable('core_tags') ? [] : array_map(
                        static fn (int|float|string|bool|null $tag): string => self::line((string) $tag),
                        $this->source->column("SELECT tag_text FROM {$this->table('core_tags')} WHERE tag_meta_app = 'forums' AND tag_meta_id = ? ORDER BY tag_id", [$oldId]),
                    ),
                    ip: self::ip($post['ip_address']),
                );
            });
            $count++;
        }
        return $count;
    }

    /**
     * What posts said before each edit, where the forum kept that. It has
     * the text before and after, by whom and when; who had written the one
     * before, and since when, says the edit before.
     */
    private function revisions(): int
    {
        if (!$this->hasTable('core_edit_history')) {
            return 0;
        }
        $about = $this->hasColumn('core_edit_history', 'comment_id') ? 'comment_id' : 'content_id';
        $count = 0;
        // Whose text a post had, and since when, after the last edit seen: a page may end within a post's edits.
        $current = [];
        foreach ($this->pairs('core_edit_history', $about, 'id', '*', 250, "class LIKE 'IPS%forums%Topic%Post'") as $rows) {
            $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row[$about], $rows)));
            $posts = $this->map->many('post', $ids);
            $written = array_column($this->source->select("SELECT pid, author_id, author_name, post_date FROM {$this->table('forums_posts')} WHERE pid IN (?)", [$ids]), null, 'pid');
            $unnamed = $this->unnamed('Post', $ids);
            $current = array_intersect_key($current, array_flip($ids));
            $count += $this->atomically(function () use ($rows, $about, $posts, $written, $unnamed, &$current): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldPost = (int) $row[$about];
                    $post = $posts[$oldPost] ?? null;
                    $first = $written[$oldPost] ?? null;
                    if ($post === null || $first === null || trim((string) $row['old']) === '') {
                        continue;
                    }
                    [$author, $name, $since] = $current[$oldPost] ?? [(int) $first['author_id'], (string) $first['author_name'], (int) $first['post_date']];
                    $at = (int) $row['time'];
                    $current[$oldPost] = [(int) $row['member'], '', $at];
                    if ($this->map->get('revision', (int) $row['id']) !== null) {
                        continue;
                    }
                    [$user, $username] = isset($unnamed[$oldPost]) ? [0, $this->anonymous()] : $this->author($author, $name);
                    $this->map->set('revision', (int) $row['id'], $this->details->revision($post, $this->markup()->markdown((string) $row['old']), $user, $username, $since, $at));
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Topics with an answer that solved them, and those of forums for questions, which others voted for. */
    private function questions(): int
    {
        $table = $this->named('topics');
        if (!$this->hasColumn($table, 'topic_answered_pid')) {
            return 0;
        }
        $count = 0;
        $rated = $this->hasColumn($table, 'question_rating') ? ' OR question_rating IS NOT NULL' : '';
        foreach ($this->batches($table, 'tid', 0, "topic_answered_pid > 0{$rated}") as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['tid'], $rows));
            $answers = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['topic_answered_pid'], $rows));
            $count += $this->atomically(function () use ($rows, $threads, $answers): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $threads[(int) $row['tid']] ?? null;
                    if ($thread !== null) {
                        $this->writer->question($thread, $answers[(int) $row['topic_answered_pid']] ?? 0);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** Votes for answers, which are helpful ones here; those against one have no place. */
    private function votes(): int
    {
        if (!$this->has('answer_ratings') || $this->first) {
            return 0;
        }
        $this->leave("SELECT COUNT(*) FROM {$this->table('forums_answer_ratings')} WHERE rating < 0", 'votes against answers, left out');
        $count = 0;
        $last = 0;
        while (true) {
            $ids = $this->source->ints("SELECT DISTINCT post FROM {$this->table('forums_answer_ratings')} WHERE rating > 0 AND post > ? ORDER BY post LIMIT 500", [$last]);
            if ($ids === []) {
                return $count;
            }
            $last = $ids[count($ids) - 1];
            $posts = $this->map->many('post', $ids);
            $votes = [];
            foreach ($this->source->select("SELECT post, member, date FROM {$this->table('forums_answer_ratings')} WHERE rating > 0 AND post IN (?)", [$ids]) as $row) {
                $user = $this->user((int) $row['member']);
                if ($user > 0) {
                    $votes[(int) $row['post']][$user] = (int) $row['date'];
                }
            }
            $count += $this->atomically(function () use ($posts, $votes): int {
                $done = 0;
                foreach ($votes as $post => $of) {
                    $done += isset($posts[$post]) ? $this->details->helpful($posts[$post], $of) : 0;
                }
                return $done;
            });
        }
    }

    /** A poll there may ask several things; here a thread asks one. */
    private function polls(): int
    {
        if (!$this->has('polls') || !$this->has('voters')) {
            return 0;
        }
        // IP.Board 3 says which topic a poll is in, later versions which poll a topic has.
        [$poll, $voter] = $this->first ? ['tid', 'tid'] : ['pid', 'poll'];
        $count = 0;
        foreach ($this->batches($this->named('topics'), 'tid', 0, "poll_state IS NOT NULL AND poll_state NOT IN ('', '0')") as $rows) {
            $topics = [];
            foreach ($rows as $row) {
                $topics[(int) ($this->first ? $row['tid'] : $row['poll_state'])] = (int) $row['tid'];
            }
            $given = [];
            foreach ($this->source->select("SELECT {$voter} AS poll, member_id, member_choices, vote_date FROM {$this->of('voters')} WHERE {$voter} IN (?)", [array_keys($topics)]) as $row) {
                $given[(int) $row['poll']][] = $row;
            }
            $polls = $this->source->select("SELECT * FROM {$this->of('polls')} WHERE {$poll} IN (?) ORDER BY pid", [array_keys($topics)]);
            $count += $this->atomically(function () use ($polls, $poll, $topics, $given): int {
                $done = 0;
                foreach ($polls as $row) {
                    $thread = $this->map->get('thread', $topics[(int) $row[$poll]] ?? 0);
                    $done += $thread !== null && $this->poll($thread, $row, $given[(int) $row[$poll]] ?? []) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * @param array<string, scalar|null> $row
     * @param list<array<string, scalar|null>> $given
     */
    private function poll(int $thread, array $row, array $given): bool
    {
        $questions = self::stored($row['choices']);
        $first = array_key_first($questions);
        $question = $first !== null ? Value::array($questions[$first]) : [];
        $options = array_map(static fn (mixed $text): string => self::line(Value::string($text)), Value::array($question['choice'] ?? null));
        if ($first === null || $options === []) {
            return false;
        }
        if (count($questions) > 1) {
            $this->report->count('further questions of polls, left out', count($questions) - 1);
        }
        $places = array_flip(array_map(strval(...), array_keys($options)));
        $votes = [];
        foreach ($given as $vote) {
            $user = $this->user((int) $vote['member_id']);
            foreach ($user > 0 ? (array) (self::stored($vote['member_choices'])[$first] ?? []) : [] as $chosen) {
                $place = $places[Value::string($chosen)] ?? null;
                if ($place !== null) {
                    $votes[] = ['user' => $user, 'option' => $place, 'at' => (int) $vote['vote_date']];
                }
            }
        }
        $closes = (int) ($row['poll_close_date'] ?? 0);
        $closed = (int) ($row['poll_closed'] ?? 0) !== 0;
        return $this->writer->poll(
            threadId: $thread,
            question: self::line(Value::string($question['question'] ?? '')) ?: self::line((string) ($row['poll_question'] ?? '')),
            options: array_values($options),
            votes: $votes,
            // 0: as many as one likes.
            maxChoices: Value::int($question['multi'] ?? 0) === 1 ? 0 : 1,
            changeVote: false,
            closeAt: $closed && ($closes <= 0 || $closes > $this->writer->now()) ? max((int) $row['start_date'], 1, ...array_column($votes, 'at')) : max(0, $closes),
            createdAt: (int) $row['start_date'],
        );
    }

    /** Reactions since version 4.2, votes for or against a post before. */
    private function reactions(): int
    {
        $table = $this->named('reputation_index');
        if (!$this->hasTable($table)) {
            return 0;
        }
        $this->leave("SELECT COUNT(*) FROM {$this->table($table)} WHERE app <> 'forums' OR type <> 'pid'", 'reactions to other things than posts, left behind');
        $kinds = $this->hasTable('core_reactions') ? $this->reactionKinds() : [];
        $like = $this->writer->likeReaction();
        $count = 0;
        foreach ($this->batches($table, 'id', 0, "app = 'forums' AND type = 'pid'") as $rows) {
            $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['type_id'], $rows));
            $count += $this->atomically(function () use ($rows, $posts, $kinds, $like): int {
                $done = 0;
                foreach ($rows as $row) {
                    $kind = (int) ($row['reaction'] ?? 0);
                    if ($kind === 0 && (int) $row['rep_rating'] < 0) {
                        $this->report->count('votes against posts, left out');
                        continue;
                    }
                    $reaction = $kind === 0 ? $like : ($kinds[$kind][0] ?? null);
                    if ($reaction === null) {
                        $this->report->count('reactions "' . ($kinds[$kind][1] ?? $kind) . '" the board does not have');
                        continue;
                    }
                    [$post, $user] = [$posts[(int) $row['type_id']] ?? null, $this->user((int) $row['member_id'])];
                    $done += $post !== null && $user > 0 && $this->writer->reaction($post, $user, $reaction, (int) $row['rep_date']) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * What stands for the forum's reactions here, by their names and those of their pictures ("reactions/react_haha.png").
     *
     * @return array<int, array{?int, string}> reaction here, and its name there
     */
    private function reactionKinds(): array
    {
        $names = $this->words('reaction_title_');
        $kinds = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('core_reactions')} ORDER BY reaction_id") as $row) {
            $id = (int) $row['reaction_id'];
            $name = self::line($names[$id] ?? ucfirst(self::FIRST_REACTIONS[$id] ?? (string) $id));
            $picture = preg_match('/react_([a-z]+)/', strtolower((string) $row['reaction_icon']), $m) === 1 ? $m[1] : '';
            $emoji = self::REACTIONS[mb_strtolower($name)] ?? self::REACTIONS[$picture] ?? null;
            $kinds[$id] = [match (true) {
                $emoji === '👍' => $this->writer->likeReaction(),
                $emoji !== null => $this->writer->reactionByEmoji($emoji),
                default => $this->writer->reactionByName(mb_strtolower($name)),
            }, $name];
        }
        return $kinds;
    }

    private function conversations(): int
    {
        if (!$this->has('message_topics') || !$this->has('message_topic_user_map')) {
            return 0;
        }
        $count = 0;
        // One nobody sent yet, and what the forum itself wrote, are none.
        foreach ($this->batches($this->named('message_topics'), 'mt_id', $this->map->last('conversation'), 'mt_is_draft = 0 AND mt_is_deleted = 0 AND mt_is_system = 0', [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['mt_id'], $rows);
            $messages = [];
            foreach ($this->source->select("SELECT * FROM {$this->of('message_posts')} WHERE msg_topic_id IN (?) ORDER BY msg_date, msg_id", [$ids]) as $row) {
                $messages[(int) $row['msg_topic_id']][] = $row;
            }
            $people = [];
            foreach ($this->source->select("SELECT * FROM {$this->of('message_topic_user_map')} WHERE map_topic_id IN (?) ORDER BY map_id", [$ids]) as $row) {
                $people[(int) $row['map_topic_id']][] = $row;
            }
            $files = $this->filesOf(false, $ids, array_map(static fn (array $row): int => (int) $row['msg_id'], array_merge(...array_values($messages))));
            $folders = $this->folders(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['map_user_id'], array_merge(...array_values($people))))));
            $count += $this->atomically(function () use ($rows, $messages, $people, $files, $folders): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['mt_id'];
                    $written = $messages[$oldId] ?? [];
                    $last = $written === [] ? 0 : (int) $written[count($written) - 1]['msg_date'];
                    [$participants, $left, $in] = [[], [], []];
                    foreach ($people[$oldId] ?? [] as $person) {
                        $user = $this->user((int) $person['map_user_id']);
                        if ($user > 0) {
                            $participants[$user] = (int) $person['map_has_unread'] === 0 || (int) $person['map_read_time'] >= $last;
                            // Whoever went, or was taken out.
                            $left = (int) $person['map_user_active'] === 1 && (int) $person['map_user_banned'] === 0 ? $left : [...$left, $user];
                            $in[$user] = $folders[(int) $person['map_user_id']][(string) $person['map_folder_id']] ?? '';
                        }
                    }
                    if ($written === [] || $participants === [] || count($left) === count($participants)) {
                        continue;
                    }
                    $id = $this->writer->conversation($oldId, self::decode($row['mt_title']), $participants, array_map(function (array $message) use ($files): array {
                        [$user, $name] = $this->author((int) $message['msg_author_id'], '');
                        $of = $files[(int) $message['msg_id']] ?? [];
                        return [
                            'user' => $user, 'username' => $name, 'at' => (int) $message['msg_date'], 'message' => $this->markup()->markdown((string) $message['msg_post'], $of, conversation: true),
                            'ip' => self::ip($message['msg_ip_address']), 'files' => $of !== [] ? self::fileKey(false, (int) $message['msg_id']) : '',
                        ];
                    }, $written), $left);
                    if ($id === null) {
                        continue;
                    }
                    foreach (array_diff_key($in, array_flip($left)) as $user => $folder) {
                        if ($folder !== '') {
                            $this->writer->fileConversation($id, $user, $folder);
                        }
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Folders members had made for their conversations.
     *
     * @param list<int> $members
     * @return array<int, array<array-key, string>> member => folder => its name
     */
    private function folders(array $members): array
    {
        $table = $this->named('members');
        if ($members === [] || !$this->hasColumn($table, 'pconversation_filters')) {
            return [];
        }
        $folders = [];
        foreach ($this->source->select("SELECT member_id, pconversation_filters FROM {$this->table($table)} WHERE member_id IN (?) AND pconversation_filters IS NOT NULL", [$members]) as $row) {
            foreach (self::stored($row['pconversation_filters']) as $key => $folder) {
                // The name alone; in IP.Board 3 with how many are in it, and with those every member has.
                $name = is_array($folder) ? Value::string($folder['real'] ?? '') : Value::string($folder);
                if ($name !== '' && !in_array($key, ['new', 'myconvo', 'drafts', 'sent', 'finished'], true)) {
                    $folders[(int) $row['member_id']][$key] = self::line($name);
                }
            }
        }
        return $folders;
    }

    /** What members wrote on their profiles, or on others'. */
    private function statusUpdates(): int
    {
        $table = $this->named('member_status_updates');
        if (!$this->hasTable($table)) {
            return 0;
        }
        if ($this->audience() !== 'everyone') {
            $this->leave("SELECT COUNT(*) FROM {$this->table($table)}", 'status updates on profiles not everybody could see, left behind');
            return 0;
        }
        $count = 0;
        foreach ($this->batches($table, 'status_id', $this->map->last('profile_post'), 'status_approved = 1') as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $profile = $this->user((int) $row['status_member_id']);
                    if ($profile === 0) {
                        continue;
                    }
                    [$user, $name] = $this->author((int) $row['status_author_id'], '');
                    $this->writer->profilePost((int) $row['status_id'], $profile, $user, $name, $this->markup()->markdown((string) $row['status_content']), (int) $row['status_date'], self::ip($row['status_author_ip']));
                    $done++;
                }
                return $done;
            });
        }
        $replies = $this->named('member_status_replies');
        if ($this->hasTable($replies)) {
            $this->leave("SELECT COUNT(*) FROM {$this->table($replies)}", 'replies to status updates, left behind');
        }
        return $count;
    }

    /**
     * Until when something holds that Invision keeps with a member: a moment,
     * or -1 for good (0 here). IP.Board 3 has 1 for good, or when it began
     * and when it ends, "1300000000:1300086400:1:d".
     */
    private function until(int|float|string|bool|null $value): ?int
    {
        $value = trim((string) $value);
        if (preg_match('/^\d+:(\d+):/', $value, $m) === 1) {
            $value = $m[1];
        }
        return match (true) {
            $value === '-1' || $value === '1' => 0,
            (int) $value > $this->writer->now() => (int) $value,
            default => null,
        };
    }

    private function bans(): int
    {
        $table = $this->named('members');
        $banned = $this->groupOf('banned_group', 5);
        $count = 0;
        foreach ($this->batches($table, 'member_id', 0, "temp_ban NOT IN ('0', '') OR member_group_id = {$banned}" . ($this->first ? ' OR member_banned = 1' : '')) as $rows) {
            $count += $this->atomically(function () use ($rows, $banned): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['member_id']);
                    $ends = (int) $row['member_group_id'] === $banned || (int) ($row['member_banned'] ?? 0) === 1 ? 0 : $this->until($row['temp_ban']);
                    // It does not say since when; not before the member was last there.
                    $done += $user > 0 && $ends !== null && $this->writer->ban($user, '', max((int) $row['last_activity'], (int) $row['joined']), $ends) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Members who could not post, or only with approval; the longer of the two counts. */
    private function held(): int
    {
        return $this->heldMembers((function (): Generator {
            foreach ($this->batches($this->named('members'), 'member_id', 0, "mod_posts NOT IN ('0', '') OR restrict_post NOT IN ('0', '')") as $rows) {
                foreach ($rows as $row) {
                    $ends = array_filter([$this->until($row['mod_posts']), $this->until($row['restrict_post'])], static fn (?int $end): bool => $end !== null);
                    if ($ends !== []) {
                        yield ['member' => (int) $row['member_id'], 'ends' => in_array(0, $ends, true) ? 0 : max($ends), 'reason' => ''];
                    }
                }
            }
        })());
    }

    private function warned(): int
    {
        $table = $this->named('members_warn_logs');
        if (!$this->hasTable($table)) {
            return 0;
        }
        $reasons = $this->words('core_warn_reason_');
        foreach ($this->first && $this->hasTable('members_warn_reasons') ? $this->source->select("SELECT wr_id, wr_name FROM {$this->table('members_warn_reasons')}") : [] as $row) {
            $reasons[(int) $row['wr_id']] = (string) $row['wr_name'];
        }
        return $this->warnings((function () use ($table, $reasons): Generator {
            foreach ($this->batches($table, 'wl_id', 0) as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['wl_member'], 'by' => (int) $row['wl_moderator'], 'reason' => self::line($reasons[(int) $row['wl_reason']] ?? '') ?: $this->moderation->reason('rules'),
                    'at' => (int) $row['wl_date'], 'ends' => max(0, (int) $row['wl_expire_date']),
                    'post' => (string) $row['wl_content_app'] === 'forums' ? (int) $row['wl_content_id2'] : 0,
                    'message' => $this->markup()->markdown((string) $row['wl_note_member']),
                    'note' => trim($this->moderation->phrase('warnings.import_points', ['software' => 'Invision', 'points' => (int) $row['wl_points']]) . "\n" . $this->markup()->plain((string) $row['wl_note_mods'])),
                ], $rows);
            }
        })());
    }

    /** Reports that are new, or that the team was looking at. */
    private function reported(): int
    {
        if (!$this->hasTable('core_rc_index') || !$this->hasTable('core_rc_reports')) {
            if ($this->first && $this->hasTable('rc_reports_index')) {
                $this->leave("SELECT COUNT(*) FROM {$this->table('rc_reports_index')}", 'reports, left behind');
            }
            return 0;
        }
        return $this->openReports((function (): Generator {
            foreach ($this->batches('core_rc_index', 'id', 0, "status IN ('1', '2')") as $rows) {
                $said = [];
                foreach ($this->source->select("SELECT * FROM {$this->table('core_rc_reports')} WHERE rid IN (?) ORDER BY date_reported, id", [array_map(static fn (array $row): int => (int) $row['id'], $rows)]) as $row) {
                    $said[(int) $row['rid']][] = ['by' => (int) $row['report_by'], 'name' => (string) ($row['guest_name'] ?? ''), 'reason' => $this->markup()->plain((string) $row['report']), 'at' => (int) $row['date_reported']];
                }
                foreach ($rows as $row) {
                    if (!self::isOf((string) $row['class'], 'Post')) {
                        $this->report->count('open reports of other things than posts, left out');
                        continue;
                    }
                    yield ['post' => (int) $row['content_id'], 'reports' => $said[(int) $row['id']] ?? [['by' => (int) $row['first_report_by'], 'reason' => '', 'at' => (int) $row['first_report_date']]]];
                }
            }
        })());
    }

    /** Titles members got by their posts; since version 4.5 by points for much else. */
    private function ranks(): int
    {
        $table = $this->first ? 'titles' : 'core_member_ranks';
        if (!$this->hasTable($table)) {
            return 0;
        }
        if (!$this->hasColumn($table, 'posts')) {
            $names = array_map(static fn (int|float|string|bool|null $title): string => self::line((string) $title), $this->source->column("SELECT title FROM {$this->table($table)} WHERE title IS NOT NULL AND title <> '' ORDER BY points"));
            if ($names !== []) {
                $this->report->note('Ranks did not go by the number of posts there, as titles do here, and were not carried over: ' . implode(', ', $names) . '.');
            }
            return 0;
        }
        $titles = [];
        foreach ($this->source->select("SELECT posts, title FROM {$this->table($table)} ORDER BY posts") as $row) {
            $titles[(int) $row['posts']] = self::line((string) $row['title']);
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    private function refused(): int
    {
        $table = $this->named('banfilters');
        $of = fn (string $type): array => !$this->hasTable($table) ? [] : array_map(static fn (int|float|string|bool|null $what): string => self::decode($what), $this->source->column("SELECT ban_content FROM {$this->table($table)} WHERE ban_type = ? ORDER BY ban_id", [$type]));
        return $this->registrationRules($of('name'), $of('email'));
    }

    /** Topics and forums members followed. How often they wanted to hear of them was theirs to say; by mail, once a day or week. */
    private function watches(): int
    {
        $from = $this->first ? ['core_like', 'like', ['topics', 'forums']] : ['core_follow', 'follow', ['topic', 'forum']];
        [$table, $name, [$topics, $forums]] = $from;
        if (!$this->hasTable($table)) {
            return 0;
        }
        $columns = "{$name}_rel_id AS thing, {$name}_member_id AS member, {$name}_notify_freq AS frequency";
        $count = 0;
        foreach ($this->pairs($table, "{$name}_rel_id", "{$name}_member_id", "{$columns}, {$name}_rel_id, {$name}_member_id", condition: "{$name}_app = 'forums' AND {$name}_area = '{$topics}'") as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['thing'], $rows));
            $count += $this->atomically(function () use ($rows, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $thread] = [$this->user((int) $row['member']), $threads[(int) $row['thing']] ?? null];
                    if ($user > 0 && $thread !== null && (string) $row['frequency'] !== 'none') {
                        $this->writer->watchThread($user, $thread, in_array($row['frequency'], ['daily', 'weekly'], true));
                        $done++;
                    }
                }
                return $done;
            });
        }
        foreach ($this->pairs($table, "{$name}_rel_id", "{$name}_member_id", "{$columns}, {$name}_rel_id, {$name}_member_id", condition: "{$name}_app = 'forums' AND {$name}_area = '{$forums}'") as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $node] = [$this->user((int) $row['member']), $this->map->get('forum', (int) $row['thing'])];
                    if ($user > 0 && $node !== null && (string) $row['frequency'] !== 'none') {
                        $this->writer->watchNode($user, $node, in_array($row['frequency'], ['daily', 'weekly'], true));
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function featured(): int
    {
        if ($this->first || !$this->hasColumn('forums_topics', 'featured')) {
            return 0;
        }
        $since = [];
        foreach ($this->hasTable('core_content_featured') ? $this->source->select("SELECT feature_content_id, feature_content_class, feature_date FROM {$this->table('core_content_featured')}") : [] as $row) {
            $since += self::isOf((string) $row['feature_content_class'], 'Topic') ? [(int) $row['feature_content_id'] => (int) $row['feature_date']] : [];
        }
        $count = 0;
        foreach ($this->batches('forums_topics', 'tid', 0, 'featured = 1') as $rows) {
            $count += $this->atomically(function () use ($rows, $since): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $this->map->get('thread', (int) $row['tid']);
                    $done += $thread !== null && $this->details->feature($thread, 0, $since[(int) $row['tid']] ?? (int) $row['start_date'], '') ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Several changes to a topic at once, which the team could choose there. */
    private function macros(): int
    {
        if (!$this->has('topic_mmod')) {
            return 0;
        }
        $names = $this->words('forums_mmod_');
        $count = 0;
        $order = 0;
        foreach ($this->source->select("SELECT * FROM {$this->of('topic_mmod')} WHERE mm_enabled = 1 ORDER BY mm_id") as $row) {
            $id = (int) $row['mm_id'];
            if ($this->map->get('macro', $id) !== null) {
                continue;
            }
            $name = self::line((string) ($names[$id] ?? $row['mm_title'] ?? "Tool {$id}"));
            $where = trim((string) $row['mm_forums'], ', ');
            $nodes = in_array($where, ['', '*'], true) ? [] : array_values($this->map->many('forum', array_map(intval(...), InvisionAccess::numbers($where))));
            $to = (int) $row['topic_move'];
            $moveTo = $to > 0 ? $this->map->get('forum', $to) : 0;
            $steps = new MacroSteps(
                moveTo: $moveTo ?? 0,
                sticky: match ((string) $row['topic_pin']) { 'pin' => true, 'unpin' => false, default => null },
                reply: (int) $row['topic_reply'] === 1 ? $this->markup()->markdown((string) $row['topic_reply_content']) : '',
                locked: match ((string) $row['topic_state']) { 'close' => true, 'open' => false, default => null },
            );
            // Without a step the tool had, a macro would do something else than its name says.
            if ($moveTo === null || $steps->isEmpty() || trim((string) $row['topic_title_st']) !== '' || trim((string) $row['topic_title_end']) !== '' || (int) $row['topic_approve'] > 0 || ($nodes === [] && !in_array($where, ['', '*'], true))) {
                $this->report->note("Moderator tool \"{$name}\" was left out: macros here cannot do all it did, or its forums are gone.");
                continue;
            }
            $this->writer->macro($id, $name, '', $nodes, $steps, $order += 10);
            $count++;
        }
        return $count;
    }

    /** What Invision's other applications hold, for which the board has no place. */
    private function others(): int
    {
        foreach ([
            'gallery_images' => 'pictures of the Gallery', 'blog_entries' => 'blog entries', 'downloads_files' => 'files of Downloads', 'calendar_events' => 'events of the Calendar', 'cms_pages' => 'pages of Pages',
            'cms_databases' => 'databases of Pages', 'nexus_invoices' => 'invoices of Commerce', 'core_member_badges' => 'badges members had earned', 'core_announcements' => 'announcements, which are notices here',
        ] as $table => $what) {
            if ($this->hasTable($table)) {
                $this->leave("SELECT COUNT(*) FROM {$this->table($table)}", "{$what}, left behind");
            }
        }
        if (!$this->first && $this->has('question_ratings')) {
            $this->leave("SELECT COUNT(*) FROM {$this->table('forums_question_ratings')}", 'votes for questions, left behind');
        }
        return 0;
    }

    /** Something the board has no place for, for the report. */
    private function leave(string $count, string $what): void
    {
        $left = (int) $this->source->scalar($count);
        if ($left > 0) {
            $this->report->count($what, $left);
        }
    }

    private function user(int $oldId): int
    {
        return $oldId > 0 ? $this->map->get('user', $oldId) ?? 0 : 0;
    }

    /** Where the forum was, which its file of settings says; its texts do not. */
    private function address(): string
    {
        $file = $this->from->file('conf_global.php');
        $settings = $file !== null && is_file($file) ? (string) file_get_contents($file, length: 100_000) : '';
        return preg_match('~\b(?:board_url|base_url)[\'"]\s*(?:\]\s*=|=>)\s*[\'"](https?://[^\'"]+)[\'"]~', $settings, $m) === 1 ? rtrim($m[1], '/') : '';
    }

    private function markup(): InvisionMarkup
    {
        return $this->markup ??= new InvisionMarkup(
            fn (int $post): ?int => $this->map->get('post', $post),
            function (int $member): ?string {
                $user = $this->user($member);
                return $user > 0 ? $this->writer->usernameOf($user) : null;
            },
            $this->address(),
            $this->first,
            $this->smilies,
        );
    }
}
