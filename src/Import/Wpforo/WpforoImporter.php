<?php

declare(strict_types=1);

namespace Inferno\Import\Wpforo;

use Closure;
use Generator;
use Inferno\Backup\TableCatalog;
use Inferno\Forum\ForumMode;
use Inferno\Forum\PrefixStyle;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\OldAddresses;
use Inferno\Import\SerializedArray;
use Inferno\Import\ThreadDetailsWriter;
use Inferno\Import\Timezones;
use Inferno\Import\WordPress\WordPressImporter;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports wpForo 1.5 and later, a forum plugin of WordPress with tables of
 * its own, and what its members did with BuddyPress beside it.
 *
 * What differs from other forums:
 *
 *  - One website can hold several boards, each with tables of its own that
 *    all count from one. Here each becomes a category, and the import knows
 *    what is in them by numbers that say the board, too (see BOARD).
 *  - Everybody with an account on the website has a profile in the forum,
 *    also those who never looked at it, a shop's customers; they stay behind.
 *  - Members are in one group, and may be in more; what any of them may in a
 *    forum, they may. Groups are the whole website's, what they may is each
 *    forum's.
 *  - Topics can be private: for their author and the team. In a forum for
 *    tickets (since version 3) all are, which a forum here can do as well.
 *  - Addresses hold names instead of numbers (see OldAddresses).
 *
 * @phpstan-type Forum array{board: int, title: string, slug: string, text: string, parent: int, order: int, category: bool, questions: bool, tickets: bool, language: string, permissions: array<array-key, mixed>}
 */
final class WpforoImporter extends WordPressImporter
{
    /** What the import adds to the numbers of a board for each before it; the last of these is the board itself. */
    private const int BOARD = 10_000_000_000;
    private const int ITSELF = self::BOARD - 1;
    private const int ADMINISTRATORS = 1;
    private const int MODERATORS = 2;
    private const int REGISTERED = 3;
    private const int GUESTS = 4;
    /** The layout of forums for questions and answers. */
    private const int QUESTIONS = 3;
    /** What administrators may, and moderators may in a forum. Somebody with less of it has no such power here. */
    private const array ADMINISTERS = ['mf', 'ms', 'vm', 'vmg'];
    private const array MODERATES = ['et', 'dt', 'er', 'dr', 'mt', 'cot', 's', 'au', 'vp'];
    /** The import's numbers for the profile fields wpForo has, after those of BuddyPress. */
    private const int FIELDS = 1_000_000;
    private const array NETWORKS = [
        'facebook' => 'Facebook', 'twitter' => 'X (Twitter)', 'youtube' => 'YouTube', 'vkontakte' => 'VK', 'linkedin' => 'LinkedIn', 'telegram' => 'Telegram', 'instagram' => 'Instagram', 'skype' => 'Skype',
        'icq' => 'ICQ', 'aim' => 'AIM', 'yahoo' => 'Yahoo! Messenger', 'msn' => 'MSN', 'gtalk' => 'Google Talk',
    ];
    private const array OPTIONS = [
        'wpforo_version', 'wpforo_profiles', 'wpforo_member_options', 'wpforo_slugs', 'wpforo_base_slugs', 'wpforo_tpl_slugs', 'wpforo_permastruct', 'wpforo_use_home_url', 'wpforo_general_options',
    ];
    /** Its tables, and those of its own that hold nothing members or the team wrote. */
    private const array TABLES = [
        'boards', 'usergroups', 'profiles', 'follows', 'bookmarks', 'forums', 'topics', 'posts', 'postmeta', 'accesses', 'subscribes', 'activity', 'tags', 'reactions', 'likes', 'votes', 'attachments',
        'languages', 'phrases', 'logs', 'views', 'visits', 'post_revisions', 'email_queue', 'mg2wpforo',
    ];

    /** Whether the forum keeps a list of its boards, as it does since version 2. */
    private bool $hasBoards = false;
    /** The board whose tables are being read. */
    private int $board = 0;
    /** @var array<int, array{title: string, text: string, path: string, language: string, open: bool}>|null */
    private ?array $boards = null;
    /** @var array<int, Forum>|null */
    private ?array $forums = null;
    /** @var array<int, array{name: string, may: array<array-key, mixed>, color: string, text: string}>|null */
    private ?array $groups = null;
    /** @var array<int, array<array-key, array<array-key, mixed>>> board => name of a set of rights => the rights */
    private array $sets = [];
    /** @var array<string, 'everyone'|'members'|null> a right to see something on profiles => who had it */
    private array $audiences = [];
    private ?int $registered = null;
    /** @var array<int, true> attachments posts name, but the forum no longer has */
    private array $gone = [];

    public function __construct(private readonly ThreadDetailsWriter $details)
    {
    }

    #[Override]
    public static function key(): string
    {
        return 'wpforo';
    }

    #[Override]
    public static function title(): string
    {
        return 'wpForo 1.5 and later';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingOfWebsite(['options', 'postmeta'], self::OPTIONS);
        if ($missing !== []) {
            return $missing;
        }
        if (!$this->hasTable('wpforo_usergroups') || !$this->hasTable('wpforo_profiles')) {
            return ["This WordPress has no wpForo: there is no table {$this->from->prefix}wpforo_usergroups or {$this->from->prefix}wpforo_profiles. In a network of websites, give the prefix of the one with the forum (such as {$this->from->prefix}2_)."];
        }
        $this->hasBoards = $this->hasTable('wpforo_boards');
        if ($this->boards() === []) {
            return ["wpForo's forums are missing: there is no table {$this->from->prefix}wpforo_forums."];
        }
        return $this->hasColumn('wpforo_profiles', 'online_time') ? [] : ['This forum is from before wpForo 1.5. Update wpForo on the old website first, then import.'];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Invited members' => $this->invited(...),
            'Followed members' => $this->followed(...),
            'Forums' => $this->importForums(...),
            'Thread prefixes' => $this->prefixes(...),
            'Threads' => $this->topics(...),
            'Posts' => $this->posts(...),
            'Solutions' => $this->solutions(...),
            'Likes and votes' => $this->likes(...),
            'Conversations' => $this->messages(...),
            'Profile posts' => $this->updates(...),
            'Bans' => $this->bans(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched threads and forums' => $this->watches(...),
            'Bookmarks' => $this->bookmarks(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return ['Profile fields', 'Invited members', 'Followed members', 'Thread prefixes', 'Solutions', 'Likes and votes', 'Conversations', 'Profile posts', 'Reserved names and domains', 'Watched threads and forums', 'Bookmarks'];
    }

    // Boards and settings

    /** One of the current board's tables. */
    private function own(string $name): string
    {
        return 'wpforo_' . ($this->board > 0 ? $this->board . '_' : '') . $name;
    }

    /**
     * What the import calls something of the current board: with several
     * boards there are several topics 12.
     */
    private function numbered(int|float|string|bool|null $number): int
    {
        return (int) $number > 0 ? $this->board * self::BOARD + (int) $number : 0;
    }

    /**
     * @return list<int>
     */
    private function allNumbered(int|float|string|bool|null ...$numbers): array
    {
        return array_map($this->numbered(...), array_values(array_unique($numbers)));
    }

    /** Where an interrupted import goes on with the current board; it takes them in their order. */
    private function after(string $kind): int
    {
        $last = $this->map->last($kind);
        return match (intdiv($last, self::BOARD) <=> $this->board) {
            1 => self::BOARD,
            0 => $last % self::BOARD,
            default => 0,
        };
    }

    /**
     * Does something with each board, and adds up what it counts.
     *
     * @param Closure(): int $work
     */
    private function each(Closure $work): int
    {
        $count = 0;
        foreach (array_keys($this->boards()) as $board) {
            $this->board = $board;
            $count += $work();
        }
        $this->board = 0;
        return $count;
    }

    /**
     * The boards with their tables, by their numbers; the only one of
     * versions 1, which know no others, is 0 as the first one still is.
     *
     * @return array<int, array{title: string, text: string, path: string, language: string, open: bool}>
     */
    private function boards(): array
    {
        if ($this->boards !== null) {
            return $this->boards;
        }
        if (!$this->hasBoards) {
            if (!$this->hasTable('wpforo_forums')) {
                return $this->boards = [];
            }
            $about = SerializedArray::nested($this->option('wpforo_general_options'));
            $path = $this->option('wpforo_use_home_url', '0') === '0' ? $this->option('wpforo_permastruct', 'community') : '';
            return $this->boards = [0 => ['title' => self::decode(Value::string($about['title'] ?? 'Forum')), 'text' => '', 'path' => self::path($path), 'language' => '', 'open' => true]];
        }
        $boards = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('wpforo_boards')} ORDER BY boardid") as $row) {
            $this->board = (int) $row['boardid'];
            if (!$this->hasTable($this->own('forums'))) {
                continue;
            }
            $about = self::json((string) $row['settings']);
            $boards[$this->board] = [
                'title' => trim(self::decode($row['title'])),
                'text' => $this->markup()->plain(Value::string($about['desc'] ?? '')),
                'path' => (int) $row['is_standalone'] === 1 ? '' : self::path((string) $row['slug']),
                'language' => trim((string) $row['locale']),
                'open' => (int) $row['status'] === 1,
            ];
        }
        $this->board = 0;
        if (!isset($boards[0]) && $this->hasTable('wpforo_forums') && $this->source->scalar("SELECT 1 FROM {$this->table('wpforo_forums')} LIMIT 1") !== null) {
            // The first board is on the list no more, which nobody could open since; its forums are still there.
            $boards = [0 => ['title' => 'Forum', 'text' => '', 'path' => '', 'language' => '', 'open' => false]] + $boards;
        }
        return $this->boards = $boards;
    }

    /** The path of a board, as it stands in addresses. */
    private static function path(string $path): string
    {
        return trim(preg_replace('~^/?index\.php/?~i', '', $path) ?? $path, '/');
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function json(string $value): array
    {
        return $value !== '' ? Value::array(json_decode($value, true)) : [];
    }

    /** A setting for members, which versions 1 kept under another name. */
    private function setting(string $name, string $usual): string
    {
        foreach (['wpforo_profiles', 'wpforo_member_options'] as $option) {
            $value = SerializedArray::nested($this->option($option))[$name] ?? null;
            if (is_scalar($value)) {
                return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }
        return $usual;
    }

    /** What a part of addresses is called, which administrators could change. */
    private function slug(string $name, string $usual): string
    {
        foreach (['wpforo_slugs', 'wpforo_base_slugs', 'wpforo_tpl_slugs'] as $option) {
            $own = trim(Value::string(SerializedArray::nested($this->option($option))[$name] ?? ''), '/ ');
            if ($own !== '') {
                return $own;
            }
        }
        return $usual;
    }

    // Groups

    /**
     * @return array<int, array{name: string, may: array<array-key, mixed>, color: string, text: string}>
     */
    private function groups(): array
    {
        if ($this->groups === null) {
            $this->groups = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('wpforo_usergroups')} ORDER BY groupid") as $row) {
                $this->groups[(int) $row['groupid']] = [
                    'name' => trim(self::decode($row['name'])), 'may' => SerializedArray::nested((string) $row['cans']), 'color' => (string) ($row['color'] ?? ''), 'text' => (string) ($row['description'] ?? ''),
                ];
            }
        }
        return $this->groups;
    }

    /** Whether a group may something that is no forum's. */
    private function may(int $group, string ...$rights): bool
    {
        $may = $this->groups()[$group]['may'] ?? [];
        return array_all($rights, static fn (string $right): bool => Value::bool($may[$right] ?? false));
    }

    /** The group of everybody who registers. */
    private function registered(): int
    {
        if ($this->registered !== null) {
            return $this->registered;
        }
        $usual = $this->hasColumn('wpforo_usergroups', 'is_default') ? (int) $this->source->scalar("SELECT MAX(groupid) FROM {$this->table('wpforo_usergroups')} WHERE is_default = 1") : 0;
        return $this->registered = $usual > 0 && !in_array($usual, [self::ADMINISTRATORS, self::GUESTS], true) ? $usual : self::REGISTERED;
    }

    private function importGroups(): int
    {
        $created = 0;
        $registered = $this->registered();
        [$less, $more] = [[], []];
        foreach ($this->groups() as $id => $group) {
            $system = match ($id) {
                self::ADMINISTRATORS => $this->may($id, ...self::ADMINISTERS) ? SystemGroup::Administrator : null,
                self::GUESTS => SystemGroup::Guest,
                $registered => SystemGroup::Registered,
                self::MODERATORS => $this->may($id, 'aum') && $this->moderates($id) === true ? SystemGroup::Moderator : null,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            if (in_array($id, [self::ADMINISTRATORS, self::MODERATORS], true)) {
                $less[] = $group['name'];
            } elseif ($this->may($id, 'aum') || $this->moderates($id) !== false || array_any(self::ADMINISTERS, fn (string $right): bool => $this->may($id, $right))) {
                $more[] = $group['name'];
            }
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $this->writer->group($id, $group['name'], GroupStyle::fromColor($group['color']), description: $this->markup()->plain($group['text']));
        }
        if ($less !== []) {
            $this->report->warn('These groups could do only part of what administrators or moderators can here, so they are ordinary groups now, without any such power: ' . implode(', ', $less) . '. Give them the permissions they should have.');
        }
        if ($more !== []) {
            $this->report->note('These groups could moderate or administer something. That was not carried over: give them permissions for it, in the forums where they should have them: ' . implode(', ', $more) . '.');
        }
        return $created;
    }

    /**
     * Whether a group moderates every forum it sees (true), none (false),
     * or something between (null).
     */
    private function moderates(int $group): ?bool
    {
        [$all, $any] = [true, false];
        foreach ($this->forums() as $forum) {
            if ($forum['category']) {
                continue;
            }
            $may = $this->rights($forum, $group);
            if (Value::bool($may['vf'] ?? false)) {
                $has = array_filter(self::MODERATES, static fn (string $right): bool => Value::bool($may[$right] ?? false));
                $all = $all && count($has) === count(self::MODERATES);
                $any = $any || $has !== [];
            }
        }
        return $any ? ($all ? true : null) : false;
    }

    /**
     * What a group may in a forum, by the names wpForo has for it.
     *
     * @param Forum $forum
     * @return array<array-key, mixed>
     */
    private function rights(array $forum, int $group): array
    {
        if (!isset($this->sets[$forum['board']])) {
            [$before, $this->board] = [$this->board, $forum['board']];
            $this->sets[$forum['board']] = array_map(
                static fn (int|float|string|bool|null $rights): array => SerializedArray::nested((string) $rights),
                $this->source->pairs("SELECT access, cans FROM {$this->table($this->own('accesses'))}"),
            );
            $this->board = $before;
        }
        return $this->sets[$forum['board']][Value::string($forum['permissions'][$group] ?? '')] ?? [];
    }

    // Members

    private function members(): int
    {
        [$count, $left, $renamed, $avatarsLeft] = [0, 0, 0, false];
        foreach ($this->batches('users', 'ID', $this->map->last('user'), size: 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['ID'], $rows);
            $meta = $this->metaOf($ids, [...$this->avatarNames(), $this->from->prefix . 'capabilities', 'description', 'locale']);
            $profiles = $this->source->keyed("SELECT userid, p.* FROM {$this->table('wpforo_profiles')} p WHERE userid IN (?)", [$ids]);
            $wrote = $this->wrote($ids);
            $count += $this->atomically(function () use ($rows, $meta, $profiles, $wrote, &$left, &$renamed, &$avatarsLeft): int {
                $done = 0;
                foreach ($rows as $row) {
                    $id = (int) $row['ID'];
                    $profile = $profiles[$id] ?? [];
                    if (!isset($wrote[$id]) && (!self::belongs($profile) || self::isGone($row))) {
                        $left++;
                        continue;
                    }
                    $member = $this->member($row, $profile, $meta[$id] ?? [], $wrote[$id] ?? 0);
                    $renamed += mb_strtolower($this->writer->usernameOf($member)) !== mb_strtolower((string) $row['user_login']) ? 1 : 0;
                    $avatarsLeft = $avatarsLeft || ($this->from->path === '' && trim((string) ($profile['avatar'] ?? '')) !== '');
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
        $unseen = array_filter(['va' => 'avatars', 'vms' => 'signatures', 'vmt' => 'titles'], fn (string $right): bool => !$this->besidePosts($right), ARRAY_FILTER_USE_KEY);
        if ($unseen !== []) {
            $this->report->note('Not everybody could see ' . implode(' and ', $unseen) . ' of members in the old forum. They were left behind, as here whoever reads a post sees them.');
        }
        if ($avatarsLeft && !isset($unseen['va'])) {
            $this->report->warn("Avatars were not imported: give WordPress's directory (--path) to bring them over.");
        }
        return $count;
    }

    /**
     * When these members wrote last, for those who did.
     *
     * @param list<int> $users
     * @return array<int, int>
     */
    private function wrote(array $users): array
    {
        $wrote = [];
        $this->each(function () use ($users, &$wrote): int {
            foreach ($this->source->pairs("SELECT userid, MAX(created) FROM {$this->table($this->own('posts'))} WHERE userid IN (?) GROUP BY userid", [$users]) as $user => $at) {
                $wrote[(int) $user] = max($wrote[(int) $user] ?? 0, self::time($at));
            }
            return 0;
        });
        return $wrote;
    }

    /**
     * Whether an account had to do with the forum: somebody looked at it
     * signed in, belongs to its team, or waits for the team to let them in.
     *
     * @param array<string, scalar|null> $profile
     */
    private static function belongs(array $profile): bool
    {
        return (int) ($profile['online_time'] ?? 0) > 0
            || in_array((int) ($profile['groupid'] ?? 0), [self::ADMINISTRATORS, self::MODERATORS], true)
            || (($profile['status'] ?? '') === 'inactive' && (int) ($profile['is_email_confirmed'] ?? 0) === 1);
    }

    /**
     * The groups somebody was in, by their numbers there.
     *
     * @return list<int>
     */
    private static function groupsOf(int|float|string|bool|null $first, int|float|string|bool|null $others): array
    {
        return array_values(array_filter(array_unique([(int) $first, ...self::numbers((string) $others)]), static fn (int $group): bool => $group > 0 && $group !== self::GUESTS));
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, scalar|null> $profile
     * @param array<string, string> $meta
     * @param int $wroteAt when they last wrote in the forum
     */
    private function member(array $row, array $profile, array $meta, int $wroteAt): int
    {
        $oldId = (int) $row['ID'];
        $groups = array_values($this->map->many('group', self::groupsOf($profile['groupid'] ?? 0, $profile['secondary_groupids'] ?? $profile['secondary_groups'] ?? '')));
        // Who administers the website may do everything in the forum.
        $administers = in_array(SystemGroup::Administrator->value, $groups, true) || in_array('administrator', self::rolesIn($meta[$this->from->prefix . 'capabilities'] ?? ''), true);
        $password = LegacyPasswords::wordpress((string) $row['user_pass']);
        if ($password === '') {
            $this->report->count('members who must set a new password');
        }
        $title = trim(self::decode($profile['title'] ?? ''));
        $isUsual = in_array(mb_strtolower($title), ['member', mb_strtolower($this->setting('default_title', 'Member'))], true);
        $about = (string) ($profile['about'] ?? '') ?: ($meta['description'] ?? '');
        $id = $this->writer->user(
            oldId: $oldId,
            username: self::shownName($row),
            email: (string) $row['user_email'],
            passwordHash: $password,
            primaryGroupId: match (true) {
                $administers => SystemGroup::Administrator->value,
                in_array(SystemGroup::Moderator->value, $groups, true) => SystemGroup::Moderator->value,
                default => SystemGroup::Registered->value,
            },
            groupIds: $groups,
            createdAt: self::time($row['user_registered'] ?? null),
            lastActivityAt: max($wroteAt, (int) ($profile['online_time'] ?? 0)),
            state: match (true) {
                self::isDeleted($row), ($profile['status'] ?? '') === 'trashed' => 'disabled',
                ($profile['status'] ?? '') !== 'inactive' => 'valid',
                (int) ($profile['is_email_confirmed'] ?? 0) === 1 => 'moderated',
                default => 'email_pending',
            },
            signature: $this->setting('signature', '1') !== '0' && $this->besidePosts('vms') ? $this->markup()->markdown((string) ($profile['signature'] ?? '')) : '',
            website: $this->audience('vmw') === 'everyone' ? self::website($row, $profile) : '',
            location: $this->audience('vml') === 'everyone' ? trim(self::decode($profile['location'] ?? '')) : '',
            timezone: self::zoneOf((string) ($profile['timezone'] ?? '')),
            locale: $this->writer->locale($meta['locale'] ?? $this->option('WPLANG')),
            customTitle: $isUsual || $this->setting('custom_title_is_on', '1') === '0' || !$this->besidePosts('vmt') ? '' : $title,
            avatarPath: !$this->besidePosts('va') ? null : $this->picture($oldId, (string) ($profile['avatar'] ?? ''), $meta),
            about: $this->audience('vmam') === 'everyone' ? $this->markup()->plain($about, lines: true) : '',
        );
        $name = mb_strtolower((string) $row['user_nicename']);
        $this->writer->name('user', $name, $id);
        $inAddress = $this->setting('url_structure', 'nicename') === 'id' ? (string) $oldId : $name;
        foreach ($this->profileAddresses() as $address) {
            $this->writer->name(OldAddresses::MEMBER, OldAddresses::name("{$address}/{$inAddress}"), $id);
        }
        return $id;
    }

    /**
     * How the addresses of profiles began: the website's since version 2, each board's before.
     *
     * @return list<string>
     */
    private function profileAddresses(): array
    {
        return $this->hasBoards ? [$this->slug('member', 'participant')] : [trim($this->boards()[0]['path'] . '/' . $this->slug('profile', 'profile'), '/')];
    }

    /** Whether a group saw this of members. Rights that came with later versions are missing in older groups, who saw everything. */
    private function sees(int $group, string $right): bool
    {
        return Value::bool($this->groups()[$group]['may'][$right] ?? true);
    }

    /**
     * Who saw this on profiles: guests as well, members alone, or only some
     * of them (null), so it stays behind.
     *
     * @return 'everyone'|'members'|null
     */
    private function audience(string $right): ?string
    {
        return $this->audiences[$right] ??= match (true) {
            !$this->sees($this->registered(), $right) => null,
            ($this->sees(self::GUESTS, $right) && $this->sees(self::GUESTS, 'vprf')) || !$this->writer->guestsSeeProfiles() => 'everyone',
            default => 'members',
        };
    }

    /** Whether everybody saw what stands beside posts here, which whoever reads them sees. */
    private function besidePosts(string $right): bool
    {
        return $this->sees($this->registered(), $right) && $this->sees(self::GUESTS, $right);
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array<string, scalar|null> $profile
     */
    private static function website(array $row, array $profile): string
    {
        return trim(self::decode($profile['site'] ?? '')) ?: trim(self::decode($row['user_url'] ?? ''));
    }

    /** "Europe/Berlin", or "UTC+2"; what everybody had until they chose one says nothing. */
    private static function zoneOf(string $zone): string
    {
        $zone = trim($zone);
        return preg_match('/^UTC([+-][\d.:]+)$/', $zone, $m) === 1
            ? ((float) $m[1] === 0.0 ? '' : Timezones::fromOffset(str_replace([':30', ':45', ':15'], ['.5', '.75', '.25'], $m[1])))
            : Timezones::fromOffset($zone);
    }

    /**
     * @param array<string, string> $meta
     */
    private function picture(int $user, string $address, array $meta): ?string
    {
        $file = $address !== '' && $this->setting('custom_avatars', '1') !== '0' ? $this->markup()->file(self::decode($address)) : null;
        $path = $file !== null ? $this->uploaded($file) : null;
        return $path !== null && is_file($path) ? $path : $this->avatar($user, $meta);
    }

    /** What profiles say, apart from what the board has a place of its own for. */
    #[Override]
    protected function ownFields(): int
    {
        $phrase = fn (string $key): string => $this->moderation->phrase($key, []);
        // What guests did not see is no part of the profile everybody sees here, but a field for members.
        $forMembers = fn (string $right): ?string => $this->audience($right) === 'members' ? 'members' : null;
        $own = [
            ['occupation', $phrase('moderation.import_occupation'), 'text', $this->audience('vmo')],
            ['site', $phrase('account.website'), 'url', $forMembers('vmw')],
            ['location', $phrase('account.location'), 'text', $forMembers('vml')],
            ['about', $phrase('moderation.import_about'), 'textarea', $forMembers('vmam')],
        ];
        foreach (self::NETWORKS as $key => $title) {
            $own[] = [$key, $title, 'text', $this->audience('vmsn')];
        }
        [$fields, $keys] = [[], []];
        foreach ($own as $index => [$key, $title, $type, $audience]) {
            if ($audience !== null) {
                $keys[$key] = self::FIELDS + $index;
                $fields[] = new ImportedField(oldId: $keys[$key], title: $title, type: $type, audience: $audience, onlyIfUsed: true);
            }
        }
        $unknown = [];
        $answers = (function () use ($keys, &$unknown): Generator {
            foreach ($this->batches('wpforo_profiles', 'userid', 0) as $rows) {
                $websites = $this->source->keyed("SELECT ID, user_url FROM {$this->table('users')} WHERE ID IN (?)", [array_map(static fn (array $row): int => (int) $row['userid'], $rows)]);
                $answers = [];
                foreach ($rows as $row) {
                    $user = (int) $row['userid'];
                    $more = self::json((string) ($row['fields'] ?? ''));
                    foreach ($keys as $key => $field) {
                        $value = $key === 'site' ? self::website($websites[$user] ?? [], $row) : ((string) ($row[$key] ?? '') ?: self::entered($more[$key] ?? ''));
                        $answers[] = ['member' => $user, 'field' => $field, 'value' => $this->markup()->plain($value, lines: $key === 'about')];
                    }
                    foreach (array_diff_key($more, self::NETWORKS, array_flip(['occupation', 'site', 'location', 'about', 'html_soc_net'])) as $key => $value) {
                        if (self::entered($value) !== '' && $this->user($user) > 0) {
                            $unknown[(string) $key] = true;
                        }
                    }
                }
                yield $answers;
            }
        })();
        $count = parent::ownFields() + $this->profileFields($fields, $answers);
        if ($unknown !== []) {
            $this->report->note('Answers in profile fields that administrators had added were left behind, as the add-on User Custom Fields does not say in a known place what the fields were: ' . implode(', ', array_slice(array_keys($unknown), 0, 20)) . '.');
        }
        return $count;
    }

    /** What somebody entered in a field: a text, or several choices. */
    private static function entered(mixed $value): string
    {
        return is_array($value) ? implode(', ', Value::strings(array_filter($value, is_scalar(...)))) : trim(Value::string($value));
    }

    #[Override]
    protected function followed(): int
    {
        $count = parent::followed();
        foreach ($this->hasTable('wpforo_follows') ? $this->batches('wpforo_follows', 'followid', 0, "active = 1 AND itemtype = 'user'") : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $leader] = [$this->user($row['userid']), $this->user($row['itemid'])];
                    $done += $user > 0 && $leader > 0 && $this->writer->follow($user, $leader, $this->writer->now()) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    // Forums

    /**
     * The forums of all boards, as the import numbers them; and above them
     * the boards, if there are several.
     *
     * @return array<int, Forum>
     */
    private function forums(): array
    {
        if ($this->forums !== null) {
            return $this->forums;
        }
        $boards = $this->boards();
        $several = count($boards) > 1;
        $languages = array_map(fn (array $board): string => $this->languageOf($board['language']), $boards);
        // Boards in one language are for everybody; several can be the same forum for people of different ones.
        $languages = count(array_unique($languages)) > 1 ? $languages : [];
        $forums = [];
        $this->each(function () use ($boards, $several, $languages, &$forums): int {
            $top = $several ? $this->board * self::BOARD + self::ITSELF : 0;
            if ($several) {
                $board = $boards[$this->board];
                $forums[$top] = [
                    'board' => $this->board, 'title' => $board['title'], 'slug' => '', 'text' => $board['text'], 'parent' => 0, 'order' => $this->board, 'category' => true, 'questions' => false, 'tickets' => false,
                    'language' => $languages[$this->board] ?? '', 'permissions' => [],
                ];
            }
            $rows = $this->source->keyed("SELECT forumid, f.* FROM {$this->table($this->own('forums'))} f ORDER BY forumid");
            foreach ($rows as $id => $row) {
                $parent = isset($rows[(int) $row['parentid']]) ? $this->numbered($row['parentid']) : $top;
                $forums[$this->numbered($id)] = [
                    'board' => $this->board,
                    'title' => $this->markup()->plain((string) $row['title']),
                    'slug' => (string) $row['slug'],
                    'text' => $this->markup()->plain((string) ($row['description'] ?? '')),
                    'parent' => $parent,
                    'order' => (int) $row['order'],
                    'category' => (int) $row['is_cat'] === 1,
                    'questions' => (int) ($row['layout'] ?? $row['cat_layout'] ?? 0) === self::QUESTIONS,
                    'tickets' => ($row['type'] ?? '') === 'ticket_forum',
                    'language' => '',
                    'permissions' => SerializedArray::nested((string) ($row['permissions'] ?? '')),
                ];
            }
            return 0;
        });
        return $this->forums = $forums;
    }

    /** A language of the board, if it has the one of this code ("de_DE"). */
    private function languageOf(string $code): string
    {
        $language = $this->writer->locale($code);
        return $code !== '' && str_starts_with(strtolower($code), $language) ? $language : '';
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

    private function importForums(): int
    {
        $this->writer->removeDefaultForums();
        $forums = $this->forums();
        $depth = array_map(fn (int $id): int => count($this->way($id)), array_combine(array_keys($forums), array_keys($forums)));
        $order = array_keys($forums);
        usort($order, static fn (int $a, int $b): int => [$depth[$a], $forums[$a]['board'], $forums[$a]['order'], $a] <=> [$depth[$b], $forums[$b]['board'], $forums[$b]['order'], $b]);
        $used = [];
        $this->each(function () use (&$used): int {
            foreach ($this->source->ints("SELECT DISTINCT forumid FROM {$this->table($this->own('topics'))}") as $forum) {
                $used[$this->numbered($forum)] = true;
            }
            return 0;
        });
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
                    allowPosting: !$forum['category'],
                    language: $forum['language'],
                );
                $this->writer->nodeAccess($node, $access[$id]);
                if ($forum['questions'] && !$forum['category']) {
                    $this->writer->forumMode($node, ForumMode::Questions);
                }
                $created++;
            }
            return $created;
        });
        $this->map->preload('forum');
        $languages = array_filter(array_column($forums, 'language', 'title'), static fn (string $language): bool => $language !== '');
        if ($languages !== []) {
            $this->report->note('The boards of the website were in different languages. Here they are for those who read them, who find others in their preferences: ' . implode(', ', array_map(static fn (string $title, string $language): string => "{$title} ({$language})", array_keys($languages), $languages)) . '. To show all to everybody, take the language from the category.');
        }
        $this->addresses();
        $this->reportForums();
        return $created;
    }

    /** The addresses of forums, and how those of posts and topics begin that hold their numbers. */
    private function addresses(): void
    {
        $forums = $this->forums();
        $boards = $this->boards();
        $names = [];
        foreach ($forums as $id => $forum) {
            $node = $this->map->get('forum', $id);
            $path = trim($boards[$forum['board']]['path'] . '/' . $forum['slug'], '/');
            if ($node !== null && $path !== '') {
                $names[OldAddresses::name($path)] = $node;
            }
        }
        $this->writer->names(OldAddresses::FORUM, $names);
        foreach ([[OldAddresses::POSTS, 'postid'], [OldAddresses::THREADS, 'topicid']] as [$kind, $word]) {
            $this->writer->names($kind, array_combine(
                array_map(fn (array $board): string => OldAddresses::name(trim($board['path'] . '/' . $this->slug($word, $word), '/')), $boards),
                array_map(static fn (int $board): int => $board * self::BOARD, array_keys($boards)),
            ));
        }
    }

    private function reportForums(): void
    {
        $closed = array_filter($this->boards(), static fn (array $board): bool => !$board['open']);
        if ($closed !== []) {
            $this->report->warn('Nobody could open these boards of the website, as they were switched off. Here only administrators see them until you say who else may: ' . implode(', ', array_column($closed, 'title')) . '.');
        }
        $some = [];
        foreach ($this->forums() as $forum) {
            foreach ($forum['category'] ? [] : $this->groups() as $id => $group) {
                $may = $this->rights($forum, $id);
                $has = static fn (string $right): bool => Value::bool($may[$right] ?? false);
                if ($id !== self::GUESTS && $has('vf') && (($has('vt') && !$has('vr')) || ($has('ocr') && !$has('cr')))) {
                    $some[$forum['title']][] = $group['name'];
                }
            }
        }
        if ($some !== []) {
            $this->report->warn('These groups could read topics without their replies, or reply only in topics of their own. A forum here knows neither, so they may do less there than before: ' . self::forumGroups($some) . '.');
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
        $forum = $forums[$id];
        $isOpen = $this->boards()[$forum['board']]['open'];
        $access = [];
        foreach (array_keys($this->groups()) as $group) {
            $here = $this->map->get('group', $group);
            if ($here === null) {
                continue;
            }
            $may = ForumAccess::none();
            if ($isOpen && $id % self::BOARD === self::ITSELF) {
                // A board is seen by whom any of its forums is.
                foreach ($forums as $below => $one) {
                    $may = $one['board'] === $forum['board'] && $below !== $id ? $may->with($this->accessOf($one, $group)->silent()) : $may;
                }
            } elseif ($isOpen) {
                $may = $this->accessOf($forum, $group);
            }
            $access[$here] = $may->with($access[$here] ?? null);
        }
        return $access + [SystemGroup::Guest->value => ForumAccess::none(), SystemGroup::Registered->value => ForumAccess::none(), SystemGroup::Moderator->value => ForumAccess::none()];
    }

    /**
     * @param Forum $forum
     */
    private function accessOf(array $forum, int $group): ForumAccess
    {
        $may = $this->rights($forum, $group);
        $has = static fn (string $right): bool => Value::bool($may[$right] ?? false);
        // Nobody asks for "enter forum" and "enter topic" there.
        $reads = $has('vf') && $has('vt') && $has('vr');
        $held = !$this->may($group, 'aup') && !$this->may($group, 'aum');
        if ($forum['category']) {
            return new ForumAccess(view: $has('vf'), read: $has('vf'), start: false, reply: false);
        }
        return new ForumAccess(
            view: $has('vf'),
            read: $reads,
            others: !$forum['tickets'] || $has('vp'),
            start: $reads && $has('ct'),
            reply: $reads && $has('cr'),
            threadsHeld: $held,
            repliesHeld: $held,
        );
    }

    /**
     * The groups members were in, and how many were in just these.
     *
     * @return Generator<int, array{list<int>, int}>
     */
    private function kindsOfMembers(): Generator
    {
        $others = $this->hasColumn('wpforo_profiles', 'secondary_groupids') ? 'secondary_groupids' : ($this->hasColumn('wpforo_profiles', 'secondary_groups') ? 'secondary_groups' : "''");
        foreach ($this->source->select("SELECT groupid, {$others} AS others, COUNT(*) AS members FROM {$this->table('wpforo_profiles')} WHERE online_time > 0 OR posts > 0 GROUP BY groupid, {$others}") as $row) {
            yield [array_values($this->map->many('group', self::groupsOf($row['groupid'], $row['others']))), (int) $row['members']];
        }
    }

    /**
     * The prefixes of the add-on Topic Prefix, which are among the tags with
     * a mark that says so. It does not say in which forums they were
     * offered: here they are where topics have them.
     */
    private function prefixes(): int
    {
        return $this->each(function (): int {
            if (!$this->hasTable($this->own('tags')) || !$this->hasColumn($this->own('topics'), 'prefix')) {
                return 0;
            }
            $where = [];
            foreach ($this->source->select("SELECT DISTINCT forumid, prefix FROM {$this->table($this->own('topics'))} WHERE prefix <> ''") as $row) {
                foreach (self::numbers((string) $row['prefix']) as $prefix) {
                    $where[$prefix][] = $this->numbered($row['forumid']);
                }
            }
            $count = 0;
            foreach ($where === [] ? [] : $this->source->select("SELECT tagid, tag FROM {$this->table($this->own('tags'))} WHERE prefix = 1 AND tagid IN (?) ORDER BY tagid", [array_keys($where)]) as $row) {
                $this->writer->prefix($this->numbered($row['tagid']), self::decode($row['tag']), PrefixStyle::Neutral, array_values($this->map->many('forum', array_values(array_unique($where[(int) $row['tagid']])))), ++$count * 10);
            }
            return $count;
        });
    }

    // Topics and posts

    private function topics(): int
    {
        $count = $this->each(function (): int {
            $count = 0;
            foreach ($this->batches($this->own('topics'), 'topicid', $this->after('thread'), size: 250) as $rows) {
                $rows = array_values(array_filter($rows, fn (array $row): bool => $this->map->get('forum', $this->numbered($row['forumid'])) !== null || $this->isLost('threads in forums that no longer exist')));
                $count += $this->atomically(function () use ($rows): int {
                    $names = [];
                    foreach ($rows as $row) {
                        $thread = $this->topic($row);
                        $forum = $this->forums()[$this->numbered($row['forumid'])];
                        if ((string) $row['slug'] !== '') {
                            $names[OldAddresses::name(trim($this->boards()[$this->board]['path'] . '/' . $forum['slug'] . '/' . $row['slug'], '/'))] = $thread;
                        }
                    }
                    $this->writer->names(OldAddresses::THREAD, $names);
                    return count($rows);
                });
            }
            return $count;
        });
        $solved = $this->each(fn (): int => $this->hasColumn($this->own('topics'), 'solved')
            ? (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table($this->own('topics'))} t WHERE t.solved = 1 AND NOT EXISTS (SELECT 1 FROM {$this->table($this->own('posts'))} p WHERE p.topicid = t.topicid AND p.is_answer = 1)")
            : 0);
        if ($solved > 0) {
            $this->report->count('topics marked as solved without naming the answer, which is what solves a question here', $solved);
        }
        return $count;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function topic(array $row): int
    {
        $forum = $this->forums()[$this->numbered($row['forumid'])];
        $user = $this->user($row['userid']);
        $at = self::time($row['created']);
        $private = (int) ($row['private'] ?? 0) === 1 && !$forum['tickets'];
        $wanted = self::numbers((string) ($row['prefix'] ?? ''));
        $prefixes = $this->map->many('prefix', $this->allNumbered(...$wanted));
        if ($wanted !== [] && $prefixes === []) {
            $this->report->count('threads whose prefix has no name any more');
        }
        $thread = $this->writer->thread(
            oldId: $this->numbered($row['topicid']),
            nodeId: (int) $this->map->get('forum', $this->numbered($row['forumid'])),
            userId: $user,
            username: $this->nameOf($user, (string) ($row['name'] ?? '')),
            title: self::decode(strip_tags((string) $row['title'])),
            createdAt: $at,
            viewCount: (int) $row['views'],
            sticky: (int) $row['type'] === 1,
            locked: (int) $row['closed'] === 1,
            state: match (true) {
                $private => 'deleted',
                (int) ($row['status'] ?? 0) === 1 => 'moderated',
                default => 'visible',
            },
            prefixId: array_first($prefixes) ?? 0,
        );
        if ($private) {
            $this->hidden('thread', $thread, $at);
        }
        if ($forum['questions']) {
            $this->writer->question($thread);
        }
        // A comma in Arabic parted them as well.
        $tags = array_values(array_filter(array_map(static fn (string $tag): string => trim(self::decode($tag)), preg_split('/[,،]/u', (string) ($row['tags'] ?? '')) ?: []), static fn (string $tag): bool => $tag !== ''));
        if ($tags !== []) {
            $this->writer->tags($thread, $user, $tags, $at);
        }
        return $thread;
    }

    /** Only the author and the team could read it; here only the team sees what is deleted. */
    private function hidden(string $kind, int $id, int $at): void
    {
        $this->writer->deletion($kind, $id, 0, $at, $this->moderation->phrase('moderation.import_private', []));
        $this->report->count("private {$kind}s, which only the team sees now (they are deleted here)");
    }

    private function posts(): int
    {
        return $this->each(function (): int {
            $count = 0;
            foreach ($this->batches($this->own('posts'), 'postid', $this->after('post'), size: 250) as $rows) {
                $threads = $this->map->many('thread', $this->allNumbered(...array_column($rows, 'topicid')));
                $rows = array_values(array_filter($rows, fn (array $row): bool => isset($threads[$this->numbered($row['topicid'])]) || $this->isLost('posts of threads that were not imported')));
                $topics = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['topicid'], $rows)));
                $begun = [];
                foreach ($topics === [] ? [] : $this->source->select("SELECT topicid, postid, created FROM {$this->table($this->own('posts'))} WHERE topicid IN (?) AND is_first_post = 1", [$topics]) as $row) {
                    $begun[(int) $row['topicid']] = [self::time($row['created']), (int) $row['postid']];
                }
                // All posts of a private topic say so as well.
                $open = $topics === [] ? [] : array_fill_keys($this->source->ints("SELECT topicid FROM {$this->table($this->own('topics'))} WHERE topicid IN (?) AND private = 0", [$topics]), true);
                $edits = $this->edits($rows);
                $files = [];
                foreach ($rows as $row) {
                    $files[(int) $row['postid']] = $this->filesIn((string) $row['body'], [], $this->pending($row), $this->user($row['userid']), self::time($row['created']));
                }
                $count += $this->atomically(function () use ($rows, $threads, $begun, $open, $edits, $files): int {
                    foreach ($rows as $row) {
                        $id = (int) $row['postid'];
                        $this->post($row, $threads[$this->numbered($row['topicid'])], $begun[(int) $row['topicid']] ?? [0, 0], isset($open[(int) $row['topicid']]), $edits[$id] ?? [], $files[$id]);
                    }
                    return count($rows);
                });
            }
            return $count;
        });
    }

    /**
     * The key under which the files of a post wait until it is written.
     *
     * @param array<string, scalar|null> $row
     */
    private function pending(array $row): string
    {
        return 'import:wpforo:' . $this->numbered($row['postid']);
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array{int, int} $begun when the topic's first post was written, and its number
     * @param bool $inOpenTopic whether others than its author could read the topic
     * @param list<array{user: int, at: int}> $edits
     * @param array<string, int> $files
     */
    private function post(array $row, int $thread, array $begun, bool $inOpenTopic, array $edits, array $files): void
    {
        $user = $this->user($row['userid']);
        $opens = (int) $row['is_first_post'] === 1;
        $at = self::time($row['created']);
        // The first post comes first there, also in a topic with older ones from another it was merged with.
        $at = $opens || $at > $begun[0] || ($at === $begun[0] && (int) $row['postid'] > $begun[1]) ? $at : $begun[0] + 1;
        $private = !$opens && $inOpenTopic && (int) ($row['private'] ?? 0) === 1;
        $last = $edits[array_key_last($edits) ?? 0] ?? ['user' => 0, 'at' => 0];
        $post = $this->writer->post(
            oldId: $this->numbered($row['postid']),
            threadId: $thread,
            userId: $user,
            username: $this->nameOf($user, (string) ($row['name'] ?? '')),
            createdAt: $at,
            message: $this->markup()->markdown((string) $row['body'], $files),
            attachments: $this->writer->pendingAttachments($this->pending($row)),
            state: match (true) {
                // Of a topic that waits or is private, the thread says so.
                $opens => 'visible',
                $private => 'deleted',
                (int) ($row['status'] ?? 0) === 1 => 'moderated',
                default => 'visible',
            },
            editCount: count($edits),
            lastEditAt: $last['at'],
            lastEditUserId: $last['user'],
        );
        if ($private) {
            $this->hidden('post', $post, $at);
        }
    }

    /**
     * The edits that posts name below their text.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, list<array{user: int, at: int}>> post => its edits, oldest first
     */
    private function edits(array $rows): array
    {
        if ($rows === [] || !$this->hasTable($this->own('activity'))) {
            return [];
        }
        [$posts, $topics] = [[], []];
        foreach ($rows as $row) {
            if ((int) $row['is_first_post'] === 1) {
                $topics[(int) $row['topicid']] = (int) $row['postid'];
            } else {
                $posts[(int) $row['postid']] = (int) $row['postid'];
            }
        }
        $edits = [];
        foreach ([['edit_post', 'post', $posts], ['edit_topic', 'topic', $topics]] as [$type, $of, $wanted]) {
            foreach ($wanted === [] ? [] : $this->source->select(
                "SELECT itemid, userid, date FROM {$this->table($this->own('activity'))} WHERE type = ? AND itemtype = ? AND itemid IN (?) ORDER BY date, id",
                [$type, $of, array_keys($wanted)],
            ) as $row) {
                $edits[$wanted[(int) $row['itemid']]][] = ['user' => $this->user($row['userid']), 'at' => (int) $row['date']];
            }
        }
        return $edits;
    }

    /** The answers that solved a question; several can there, and one does here: the one with the most votes, or the first. */
    private function solutions(): int
    {
        return $this->each(function (): int {
            [$best, $more] = [[], 0];
            foreach ($this->pairs($this->own('posts'), 'topicid', 'postid', 'topicid, postid, votes', 1000, 'is_answer = 1 AND is_first_post = 0') as $rows) {
                foreach ($rows as $row) {
                    $topic = (int) $row['topicid'];
                    $more += isset($best[$topic]) ? 1 : 0;
                    if (!isset($best[$topic]) || (int) $row['votes'] > $best[$topic][1]) {
                        $best[$topic] = [(int) $row['postid'], (int) $row['votes']];
                    }
                }
            }
            if ($more > 0) {
                $this->report->count('further answers marked as the solution of a question, which has one here', $more);
            }
            $count = 0;
            foreach (array_chunk($best, 500, preserve_keys: true) as $some) {
                $threads = $this->map->many('thread', $this->allNumbered(...array_keys($some)));
                $posts = $this->map->many('post', $this->allNumbered(...array_column($some, 0)));
                $count += $this->atomically(function () use ($some, $threads, $posts): int {
                    $done = 0;
                    foreach ($some as $topic => [$post]) {
                        [$thread, $answer] = [$threads[$this->numbered($topic)] ?? null, $posts[$this->numbered($post)] ?? null];
                        if ($thread !== null && $answer !== null) {
                            $this->writer->question($thread, $answer);
                            $done++;
                        }
                    }
                    return $done;
                });
            }
            return $count;
        });
    }

    /** Likes, and votes for answers to questions. Dislikes have no place here. */
    private function likes(): int
    {
        $against = 0;
        $count = $this->each(function () use (&$against): int {
            $count = 0;
            // Versions 1 kept them apart.
            foreach ($this->hasTable($this->own('reactions')) ? [['reactions', 'reactionid']] : [['likes', 'likeid'], ['votes', 'voteid']] as [$table, $id]) {
                foreach ($this->hasTable($this->own($table)) ? $this->batches($this->own($table), $id, 0, 'userid > 0') : [] as $rows) {
                    $for = array_values(array_filter($rows, static fn (array $row): bool => (int) ($row['reaction'] ?? 1) > 0));
                    $against += count($rows) - count($for);
                    $count += $for !== [] ? $this->atomically(fn (): int => $this->liked($for)) : 0;
                }
            }
            return $count;
        });
        if ($against > 0) {
            $this->report->count('dislikes and votes against posts, left behind', $against);
        }
        return $count;
    }

    /**
     * @param non-empty-list<array<string, scalar|null>> $rows
     */
    private function liked(array $rows): int
    {
        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['postid'], $rows)));
        $about = $this->source->keyed("SELECT postid, forumid, parentid, is_first_post, created FROM {$this->table($this->own('posts'))} WHERE postid IN (?)", [$ids]);
        $posts = $this->map->many('post', $this->allNumbered(...$ids));
        $like = $this->writer->likeReaction();
        [$count, $votes] = [0, []];
        foreach ($rows as $row) {
            $old = $about[(int) $row['postid']] ?? null;
            $post = $posts[$this->numbered($row['postid'])] ?? null;
            $user = $this->user($row['userid']);
            if ($old === null || $post === null || $user === 0) {
                continue;
            }
            $type = (string) ($row['type'] ?? 'up');
            // Comments on an answer name the post they are about.
            $isAnswer = (int) $old['is_first_post'] === 0 && (int) $old['parentid'] === 0 && ($this->forums()[$this->numbered($old['forumid'])]['questions'] ?? false);
            if ($isAnswer && $type === 'up') {
                $votes[$post][$user] = self::time($old['created']);
                continue;
            }
            $reaction = ($type !== 'up' ? $this->writer->reactionByName($type) : null) ?? $like;
            $count += $reaction !== null && $this->writer->reaction($post, $user, $reaction, 0) ? 1 : 0;
        }
        foreach ($votes as $post => $of) {
            $count += $this->details->helpful($post, $of);
        }
        return $count;
    }

    // Texts

    #[Override]
    protected function quoted(int $post): ?int
    {
        return $this->map->get('post', $this->numbered($post));
    }

    #[Override]
    protected function codes(): Closure
    {
        return new WpforoCodes(
            member: function (int $member): string {
                $user = $this->user($member);
                return $user > 0 ? $this->writer->usernameOf($user) : '';
            },
            file: function (int $file): ?array {
                $row = $this->hasTable($this->own('attachments')) ? $this->source->first("SELECT * FROM {$this->table($this->own('attachments'))} WHERE attachid = ?", [$file]) : null;
                $address = (string) ($row['fileurl'] ?? '');
                if ($address === '') {
                    // A text is looked at twice: for its files, and to be written.
                    if (!isset($this->gone[$this->numbered($file)])) {
                        $this->report->count('attachments posts name that no longer exist');
                        $this->gone[$this->numbered($file)] = true;
                    }
                    return null;
                }
                return ['address' => self::decode($address), 'name' => trim(self::decode($row['filename'] ?? '')) ?: rawurldecode(basename($address))];
            },
        )->asHtml(...);
    }

    /** wpForo writes the time before the name of a file: "1690000000-plan.pdf". */
    #[Override]
    protected function fileName(string $name): string
    {
        return preg_replace('/^\d{10}-(?=.)/', '', $name) ?? $name;
    }

    // What the team decided, and members keep an eye on

    private function bans(): int
    {
        $count = 0;
        foreach ($this->batches('wpforo_profiles', 'userid', 0, "status IN ('banned', 'blocked', 'spamer')") as $rows) {
            foreach ($rows as $row) {
                $user = $this->user($row['userid']);
                $count += $user > 0 && $this->writer->ban($user, $row['status'] === 'spamer' ? $this->moderation->reason('spam') : '', 0, 0) ? 1 : 0;
            }
        }
        return $count + $this->spammers();
    }

    private function watches(): int
    {
        $guests = 0;
        $count = $this->each(function () use (&$guests): int {
            $count = 0;
            $top = array_keys(array_filter($this->forums(), fn (array $forum): bool => $forum['board'] === $this->board && $forum['parent'] === 0));
            foreach ($this->batches($this->own('subscribes'), 'subid', 0, 'active = 1') as $rows) {
                $threads = $this->map->many('thread', $this->allNumbered(...array_column(array_filter($rows, static fn (array $row): bool => $row['type'] === 'topic'), 'itemid')));
                $count += $this->atomically(function () use ($rows, $threads, $top, &$guests): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['userid']);
                        $guests += (int) $row['userid'] === 0 ? 1 : 0;
                        $done += $user > 0 && $this->watch($user, (string) $row['type'], $this->numbered($row['itemid']), $threads, $top) ? 1 : 0;
                    }
                    return $done;
                });
            }
            return $count;
        });
        if ($guests > 0) {
            $this->report->count('subscriptions of guests by e-mail, left behind', $guests);
        }
        return $count;
    }

    /**
     * @param array<int, int> $threads
     * @param list<int> $top the forums at the top of the board
     */
    private function watch(int $user, string $type, int $item, array $threads, array $top): bool
    {
        if ($type === 'topic') {
            $thread = $threads[$item] ?? null;
            if ($thread !== null) {
                $this->writer->watchThread($user, $thread, email: true);
            }
            return $thread !== null;
        }
        // "forum" is about new topics, "forum-topic" about all that is written there; "forums" and "forums-topics" the same of all forums.
        $forums = $this->map->many('forum', in_array($type, ['forums', 'forums-topics'], true) ? $top : [$item]);
        foreach ($forums as $forum) {
            $this->writer->watchNode($user, $forum, email: true, everyMessage: str_ends_with($type, '-topic') || str_ends_with($type, '-topics'));
        }
        return $forums !== [];
    }

    private function bookmarks(): int
    {
        $count = 0;
        foreach ($this->hasTable('wpforo_bookmarks') ? $this->batches('wpforo_bookmarks', 'bookmarkid', 0, 'status = 1') : [] as $rows) {
            $numbers = array_map(static fn (array $row): int => (int) $row['boardid'] * self::BOARD + (int) $row['postid'], $rows);
            $posts = $this->map->many('post', array_values(array_unique($numbers)));
            $count += $this->atomically(function () use ($rows, $numbers, $posts): int {
                $done = 0;
                foreach ($rows as $index => $row) {
                    [$user, $post] = [$this->user($row['userid']), $posts[$numbers[$index]] ?? null];
                    if ($user > 0 && $post !== null) {
                        $this->writer->bookmark($user, $post, (int) $row['created']);
                        $done++;
                    }
                }
                return $done;
            });
        }
        $this->leftBehind();
        return $count;
    }

    #[Override]
    protected function leftBehind(): void
    {
        parent::leftBehind();
        $answers = [];
        $this->each(function () use (&$answers): int {
            foreach ($this->hasTable($this->own('postmeta')) ? $this->source->strings("SELECT DISTINCT metakey FROM {$this->table($this->own('postmeta'))}") : [] as $key) {
                $answers[$key] = true;
            }
            return 0;
        });
        if ($answers !== []) {
            $this->report->note('Topics had fields of their own, by the add-on Topic Custom Fields. Their answers were left behind, as it does not say in a known place what the fields were: ' . implode(', ', array_slice(array_keys($answers), 0, 20)) . '.');
        }
        $unknown = [];
        $prefix = strtolower($this->table('wpforo_'));
        foreach (new TableCatalog($this->source)->tables() as $table) {
            if (str_starts_with(strtolower($table), $prefix) && preg_match('/^(?:\d+_)?(\w+)$/', substr(strtolower($table), strlen($prefix)), $m) === 1 && !in_array($m[1], self::TABLES, true) && !str_starts_with($m[1], 'ai_')
                && $this->source->scalar('SELECT 1 FROM ' . $this->source->dialect->quote($table) . ' LIMIT 1') !== null) {
                $unknown[] = $table;
            }
        }
        if ($unknown !== []) {
            $this->report->warn('Add-ons of wpForo kept something the import does not know, such as private messages or polls. It was left behind: ' . implode(', ', $unknown) . '. Please report it with the names of the tables and their columns.');
        }
    }
}
