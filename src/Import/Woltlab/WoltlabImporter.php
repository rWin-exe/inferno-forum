<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Generator;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\ForumMode;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Import\CharsetRepair;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\ModerationWriter;
use Inferno\Import\SourceTables;
use Inferno\Import\ThreadDetailsWriter;
use Inferno\Import\Timezones;
use Inferno\Poll\PollResults;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports the forums of WoltLab: WoltLab Suite Forum, and Burning Board 2, 3
 * and 4, which came before it. Groups with their leaders, members (with
 * their passwords, profile fields and avatars), forums with who may do what
 * in them, threads with their labels, tags and answers to forms, posts with
 * their files and earlier versions, polls, reactions, conversations, comments
 * on profiles, pages, and what the team knew and decided.
 *
 * WoltLab's forum is not free software, and none of its code was used. What
 * its tables hold is known from what WoltLab gives away (the core all its
 * applications stand on, conversations, and its own tool for moving forums)
 * and from open tools by others.
 *
 * Version 2, version 3, and everything since have hardly a table in common;
 * see WoltlabTables for who reads which.
 */
final class WoltlabImporter extends Importer
{
    /** The prefix of threads their authors had marked as done, among those of the forum. */
    private const string DONE = 'is-done';

    /** Fields every profile has here. */
    private const array PARTS = ['aboutMe', 'location', 'homepage', 'birthday'];
    /** Not for others to read there, or of services that are gone. */
    private const array NO_FIELDS = ['birthday', 'birthdayShowYear', 'adminComment', 'aim', 'googlePlus', 'icq', 'msn', 'skype', 'yim'];

    /** The pictures of its own smilies, up to version 4; later ones are named by the emoji they show. */
    private const array SMILIES = [
        'smile' => '🙂', 'sad' => '🙁', 'frown' => '🙁', 'wink' => '😉', 'tongue' => '😛', 'grin' => '😄', 'happy' => '😄', 'biggrin' => '😀', 'crying' => '😭', 'angry' => '😠', 'mad' => '😠', 'cursing' => '😡', 'kiss' => '😘',
        'mellow' => '😐', 'pleased' => '😌', 'w00t' => '😜', 'scared' => '😨', 'sick' => '🤢', 'tired' => '😫', 'sleeping' => '😴', 'unsure' => '🤔', 'wacko' => '🙃', 'pinch' => '😒', 'cool' => '😎', 'confused' => '😕', 'huh' => '😮',
        'eek' => '😲', 'blink' => '😲', 'redface' => '😳', 'rolleyes' => '🙄', 'love' => '😍', 'whistling' => '😗', 'evil' => '😈', 'saint' => '😇', 'thumbup' => '👍', 'thumbsup' => '👍', 'thumbdown' => '👎', 'heart' => '❤️',
        'attention' => '❗', 'question' => '❓',
    ];

    /** The pictures of its reactions. */
    private const array REACTIONS = ['like' => '👍', 'thumbsup' => '👍', 'thanks' => '👍', 'haha' => '😂', 'confused' => '😕', 'sad' => '😢'];

    private const array COLORS = [
        'yellow' => PrefixStyle::Yellow, 'orange' => PrefixStyle::Orange, 'brown' => PrefixStyle::Orange, 'red' => PrefixStyle::Red, 'pink' => PrefixStyle::Pink, 'purple' => PrefixStyle::Purple, 'blue' => PrefixStyle::Blue, 'green' => PrefixStyle::Green,
    ];

    /** @var Closure(int): WoltlabTables what reads the version there is, given the time */
    private Closure $opens;
    private ?WoltlabTables $reader = null;
    private ?WoltlabMarkup $markup = null;
    /** @var array<string, true>|null which of PARTS all who see profiles here may see */
    private ?array $parts = null;
    /** @var array<string, array{int, string}> the forum's prefixes => here, and their titles */
    private array $prefixes = [];
    /** @var array<int, int> what threads were asked there => their field here */
    private array $threadFields = [];

    public function __construct(private readonly ThreadDetailsWriter $details)
    {
    }

    #[Override]
    public static function key(): string
    {
        return 'woltlab';
    }

    #[Override]
    public static function title(): string
    {
        return 'WoltLab Suite Forum and Burning Board 2 to 4';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'wcf1_';
    }

    #[Override]
    protected function check(): array
    {
        $prefix = $this->from->prefix;
        $any = new SourceTables($this->source, static fn (string $name): string => $name);
        if ($any->has("{$prefix}boards") && $any->has("{$prefix}users")) {
            return $this->openBurningBoard2();
        }
        // The forum's tables have the number of the installation they belong to; in version 3, one of their own as well.
        if (preg_match('/^(?:wcf|wbb)(\d+)_(?:(\d+)_)?$/', $prefix, $m) !== 1) {
            return ["With the prefix \"{$prefix}\" there are no tables of Burning Board 2 (\"{$prefix}boards\"). Newer versions have one like \"wcf1_\"."];
        }
        [$number, $copy] = [$m[1], $m[2] ?? ''];
        $isSuite = $copy === '' && $any->has("wbb{$number}_board");
        if (!$isSuite) {
            $copy = (string) array_find($copy !== '' ? [$copy] : range(1, 20), static fn (int|string $of): bool => $any->has("wbb{$number}_{$of}_board"));
            if ($copy === '') {
                return ["There is no forum of WoltLab's with the prefix \"{$prefix}\": neither \"wbb{$number}_board\" (WoltLab Suite and Burning Board 4) nor \"wbb{$number}_1_board\" (Burning Board 3). Burning Board 2 has another one, mostly \"bb1_\"."];
            }
        }
        $core = new SourceTables($this->source, static fn (string $name): string => "wcf{$number}_{$name}");
        $forum = new SourceTables($this->source, static fn (string $name): string => $isSuite ? "wbb{$number}_{$name}" : "wbb{$number}_{$copy}_{$name}");
        $beside = fn (string $application): SourceTables => new SourceTables($this->source, static fn (string $name): string => "{$application}{$number}_{$name}");
        $this->opens = static fn (int $now): WoltlabTables => $isSuite ? new SuiteTables($core, $forum, $now, $beside) : new BurningBoard3Tables($core, $forum, $now, $beside);
        return self::missing($core, [
            'user', 'user_option', 'user_option_category', 'user_option_value', 'option', 'language', 'package',
            ...$isSuite ? ['user_group', 'user_group_option', 'user_group_option_value', 'user_to_group', 'object_type', 'object_type_definition', 'acl_option', 'acl_option_to_group', 'acl_option_to_user', 'attachment']
                : ['group', 'group_option', 'group_option_value', 'user_to_groups'],
        ]) ?: self::missing($forum, ['board', 'thread', 'thread_announcement', 'post', ...$isSuite ? [] : ['board_structure', 'board_to_group']]);
    }

    /** @return list<string> */
    private function openBurningBoard2(): array
    {
        $tables = $this->tables();
        $missing = self::missing($tables, ['groups', 'user2groups', 'userfields', 'options', 'permissions', 'threads', 'posts']);
        if ($missing !== []) {
            return $missing;
        }
        $charset = $tables->hasColumn('languages', 'itemname') && $tables->hasColumn('languages', 'item') ? (string) $this->source->scalar("SELECT item FROM {$tables->name('languages')} WHERE itemname = 'LANG_GLOBAL_ENCODING'") : '';
        $tables->repair = CharsetRepair::for($charset, $this->samples($tables));
        if ($tables->repair !== null) {
            $this->report->note("The old forum's database took its texts for Western European ones, though the forum wrote \"{$charset}\". They were read as what they are; look at a few names and posts.");
        }
        $beside = static fn (): SourceTables => $tables;
        $this->opens = static fn (int $now): WoltlabTables => new BurningBoard2Tables($tables, $tables, $now, $beside);
        return [];
    }

    /**
     * Some of the forum's texts, to see whether they were read right.
     *
     * @return Generator<string>
     */
    private function samples(SourceTables $tables): Generator
    {
        foreach ([['users', 'username', 'userid', 1000], ['threads', 'topic', 'threadid', 1000], ['posts', 'message', 'postid', 300]] as [$table, $column, $id, $many]) {
            foreach ($this->source->select("SELECT {$column} AS sample FROM {$tables->name($table)} WHERE {$column} IS NOT NULL ORDER BY {$id} DESC LIMIT {$many}") as $row) {
                yield (string) $row['sample'];
            }
        }
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function missing(SourceTables $tables, array $names): array
    {
        $missing = array_filter($names, static fn (string $name): bool => !$tables->has($name));
        return $missing === [] ? [] : ['These tables are missing: ' . implode(', ', array_map($tables->name(...), $missing))];
    }

    private function reader(): WoltlabTables
    {
        return $this->reader ??= ($this->opens)($this->writer->now());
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
            'Categories and forums' => $this->nodes(...),
            'Thread prefixes' => $this->ownPrefixes(...),
            'Thread fields' => $this->questions(...),
            'Threads' => $this->threads(...),
            'Tags' => $this->tags(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Scheduled threads' => $this->scheduled(...),
            'Solved questions' => $this->solutions(...),
            'Earlier versions of posts' => $this->revisions(...),
            'Polls' => $this->polls(...),
            'Reactions' => $this->reactions(...),
            'Conversations' => $this->conversations(...),
            'Profile posts' => $this->profilePosts(...),
            'Bans' => $this->bans(...),
            'Warnings' => $this->warned(...),
            'Notes about members' => $this->notes(...),
            'Reports' => $this->reported(...),
            'User titles' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Pages' => $this->pages(...),
            'Watched threads and forums' => $this->watches(...),
            'What stays behind' => $this->others(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return [
            'Profile fields', 'Group leaders', 'Ignored members', 'Followed members', 'Sign-in accounts', 'Thread fields', 'Tags', 'Scheduled threads', 'Solved questions', 'Earlier versions of posts', 'Polls', 'Reactions', 'Conversations', 'Profile posts',
            'Warnings', 'Notes about members', 'Reports', 'User titles', 'Reserved names and domains', 'Pages', 'Watched threads and forums', 'What stays behind',
        ];
    }

    private function importGroups(): int
    {
        // Older tables may lie beside newer ones, from before the forum was moved.
        $this->report->note("What was read is {$this->reader()->software()}.");
        $created = 0;
        foreach ($this->reader()->groups() as $id => $group) {
            if ($group->kind === WoltlabGroup::EVERYBODY) {
                // With guests in it; what it may, the two groups below have as well.
                continue;
            }
            $system = match (true) {
                $group->kind === WoltlabGroup::GUESTS => SystemGroup::Guest,
                $group->kind === WoltlabGroup::REGISTERED => SystemGroup::Registered,
                $group->administrates => SystemGroup::Administrator,
                $group->moderates => SystemGroup::Moderator,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $this->writer->group(
                $id,
                $group->title !== '' ? $group->title : "Group {$id}",
                preg_match('/(?<![\w-])color\s*[:=]\s*["\']?([^;"\'<>]+)/i', $group->color, $m) === 1 ? GroupStyle::fromColor($m[1]) : GroupStyle::None,
                match (true) {
                    // The team's are filled by administrators.
                    $group->hasPowers => GroupAccess::Internal,
                    $group->kind === WoltlabGroup::OPEN => GroupAccess::Open,
                    $group->kind === WoltlabGroup::ON_REQUEST => GroupAccess::Request,
                    $group->kind === WoltlabGroup::LED => GroupAccess::Invite,
                    default => GroupAccess::Internal,
                },
                $group->description,
            );
        }
        $this->map->preload('group');
        return $created;
    }

    /** Those with a picture of their own; WoltLab's are emoji here. */
    private function ownSmilies(): int
    {
        $smilies = [];
        foreach ($this->reader()->smilies() as $order => $smiley) {
            $emoji = self::emoji($smiley['picture']);
            if ($emoji !== null) {
                $this->smilies = [...$this->smilies, ...array_fill_keys($smiley['codes'], $emoji)];
                continue;
            }
            $image = self::relative($smiley['picture']);
            $smilies[] = [...$smiley, 'path' => $this->from->path === '' ? null : ($image === null ? '' : (string) $this->from->existing(self::everywhere([$image]))), 'order' => $order];
        }
        return $this->importSmilies($smilies);
    }

    /** The emoji that one of WoltLab's own pictures shows. */
    private static function emoji(string $picture): ?string
    {
        if (preg_match('~(?:^|/)images/smilies/emojione/([0-9a-f]{4,5}(?:-[0-9a-f]{4,5})*)(?:@2x)?\.png$~i', $picture, $m) === 1) {
            $emoji = implode('', array_map(static fn (string $code): string => (string) mb_chr((int) hexdec($code)), explode('-', $m[1])));
            // The oldest are letters unless something says otherwise.
            return in_array($emoji, ["\u{2639}", "\u{263A}", "\u{2764}"], true) ? $emoji . "\u{FE0F}" : $emoji;
        }
        return preg_match('~(?:^|/)images/smilies/(\w+)\.(?:gif|png)$~i', $picture, $m) === 1 ? self::SMILIES[strtolower($m[1])] ?? null : null;
    }

    /**
     * What WoltLab keeps lies in the directory of its core, which may be one
     * in the forum's or the forum's itself.
     *
     * @param list<string> $places
     * @return list<string>
     */
    private static function everywhere(array $places): array
    {
        return array_merge(...array_map(static fn (string $place): array => [$place, "wcf/{$place}", "core/{$place}"], $places));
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
        [$guests, $members] = $this->reader()->profilesAreSeen();
        return match (true) {
            !$members => null,
            $guests || !$this->writer->guestsSeeProfiles() => 'everyone',
            default => 'members',
        };
    }

    /** @return 'everyone'|'members'|'staff' who is to read a field here, if a member hides nothing */
    private function seenBy(WoltlabField $field): string
    {
        $audience = $this->audience();
        return match (true) {
            $audience === null, $field->audience === 'staff' => 'staff',
            $audience === 'members' => 'members',
            default => $field->audience === 'members' && $this->writer->guestsSeeProfiles() ? 'members' : 'everyone',
        };
    }

    /** Whether a member shows their profile to fewer than see it here. */
    private function isHiding(int $whom): bool
    {
        return $whom > ($this->writer->guestsSeeProfiles() ? WoltlabMember::EVERYONE : WoltlabMember::MEMBERS);
    }

    /**
     * Which of the fields every profile has here say something: those that
     * all who see profiles there could read. Others stay fields.
     *
     * @return array<string, true>
     */
    private function parts(): array
    {
        if ($this->parts === null) {
            $this->parts = $this->audience() === 'everyone' ? array_fill_keys(self::PARTS, true) : [];
            foreach ($this->reader()->fields() as $field) {
                if ($this->seenBy($field) !== 'everyone') {
                    unset($this->parts[$field->name]);
                }
            }
        }
        return $this->parts;
    }

    private function members(): int
    {
        $groups = $this->reader()->groups();
        $partly = [];
        $count = 0;
        foreach ($this->reader()->members($this->map->last('user')) as $members) {
            $count += $this->atomically(function () use ($members, $groups, &$partly): int {
                foreach ($members as $member) {
                    $in = array_intersect_key($groups, array_flip($member->groups));
                    $primary = match (true) {
                        array_any($in, static fn (WoltlabGroup $group): bool => $group->administrates) => SystemGroup::Administrator,
                        array_any($in, static fn (WoltlabGroup $group): bool => $group->moderates) => SystemGroup::Moderator,
                        default => SystemGroup::Registered,
                    };
                    if ($primary !== SystemGroup::Administrator && array_any($in, static fn (WoltlabGroup $group): bool => $group->hasPowers)) {
                        $partly[] = $member->name;
                    }
                    $password = LegacyPasswords::woltlab($member->password, $member->name);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $isHiding = $this->isHiding($member->showsProfile);
                    if ($isHiding) {
                        $this->report->count('profiles not everybody could see, left empty');
                    }
                    $shows = fn (string $part): bool => !$isHiding && isset($this->parts()[$part]);
                    $id = $this->writer->user(
                        oldId: $member->id,
                        username: $member->name,
                        email: $member->email,
                        passwordHash: $password,
                        primaryGroupId: $primary->value,
                        groupIds: array_values(array_unique([$primary->value, ...array_diff($this->map->many('group', $member->groups), array_column(SystemGroup::cases(), 'value'))])),
                        createdAt: $member->registeredAt,
                        lastActivityAt: $member->lastSeenAt,
                        state: $member->state,
                        signature: $member->signature !== null ? $this->markup()->markdown($member->signature) : '',
                        website: $shows('homepage') ? self::website($member->website) : '',
                        location: $shows('location') ? $member->location : '',
                        timezone: Timezones::fromOffset($member->timezone),
                        locale: $this->writer->locale($member->language),
                        showOnline: $member->showsOnline,
                        allowConversations: $member->takesMessages,
                        customTitle: $member->title,
                        avatarPath: $this->from->existing(self::everywhere($member->pictures)),
                        about: $shows('aboutMe') && $member->about !== null ? $this->markup()->plain($member->about) : '',
                        birthday: $shows('birthday') ? $member->birthday : null,
                        profilePostsFrom: match ($member->takesComments) {
                            WoltlabMember::EVERYONE, WoltlabMember::MEMBERS => 'members',
                            WoltlabMember::FOLLOWED => 'followed',
                            default => 'nobody',
                        },
                    );
                    if ($member->formerName !== null) {
                        $this->writer->formerName($id, $member->formerName[0], $member->name, $member->formerName[1]);
                    }
                }
                return count($members);
            });
        }
        if ($partly !== []) {
            $this->report->note('These members had some of the powers of administrators or moderators and have none here: ' . implode(', ', array_slice($partly, 0, 20)) . (count($partly) > 20 ? ' …' : '') . '. Give them, or the groups they came along with, the permissions they need.');
        }
        $this->map->preload('user');
        return $count;
    }

    private static function website(string $address): string
    {
        return $address === '' || $address === 'http://' ? '' : (preg_match('~^https?://~i', $address) === 1 ? $address : "https://{$address}");
    }

    private function ownFields(): int
    {
        $known = [];
        $fields = [];
        foreach ($this->reader()->fields() as $field) {
            $type = strtolower($field->type);
            if ($type === 'password' || in_array($field->name, self::NO_FIELDS, true) || isset($this->parts()[$field->name])) {
                continue;
            }
            $known[$field->id] = $field;
            $isChoice = in_array($type, ['select', 'radiobutton', 'radiobuttons'], true) && $field->choices !== [];
            $fields[] = new ImportedField(
                oldId: $field->id,
                title: $field->title !== '' ? $field->title : "Field {$field->id}",
                type: match (true) {
                    $isChoice, $type === 'boolean' => 'choice',
                    in_array($type, ['textarea', 'message', 'aboutme'], true) => 'textarea',
                    in_array($type, ['url', 'labeledurl'], true), $field->name === 'homepage' => 'url',
                    default => 'text',
                },
                description: $field->description,
                choices: match (true) {
                    $isChoice => array_values(array_filter(self::choices($field), static fn (string $choice): bool => $choice !== '')),
                    $type === 'boolean' => $this->writer->yesAndNo(),
                    default => [],
                },
                isRequired: $field->isRequired,
                audience: $this->seenBy($field),
                onlyIfUsed: $field->name !== '',
            );
        }
        return $this->profileFields($fields, (function () use ($known): Generator {
            foreach ($this->reader()->answers(array_keys($known)) as $batch) {
                yield array_map(fn (array $answer): array => [...$answer, 'value' => $this->answer($known[$answer['field']], $answer['value'])], $batch);
            }
        })(), fn (array $members): array => array_map(static fn (): true => true, array_filter($this->reader()->hiding($members), $this->isHiding(...))));
    }

    /**
     * What there is to choose from in a field; its own for the gender begins with "not specified", which says nothing.
     *
     * @return array<array-key, string>
     */
    private static function choices(WoltlabField $field): array
    {
        return $field->name === 'gender' ? array_diff_key($field->choices, [0 => true]) : $field->choices;
    }

    /** What a member had entered in a field, as it reads. */
    private function answer(WoltlabField $field, string $value): string
    {
        $chosen = static fn (string $key): string => self::choices($field)[trim($key)] ?? '';
        return match (strtolower($field->type)) {
            'boolean' => $value === '1' ? $this->writer->yesAndNo()[0] : '',
            'select', 'radiobutton', 'radiobuttons' => $field->choices === [] ? $value : $chosen($value),
            'multiselect', 'checkboxes' => implode(', ', array_filter(array_map($chosen, preg_split('/\R/', $value) ?: []), static fn (string $text): bool => $text !== '')),
            'date', 'birthday' => str_starts_with($value, '0000') ? '' : $value,
            'message', 'aboutme' => $this->markup()->plain($this->reader()->guessed($value)),
            'labeledurl' => str_replace('%s', $value, $field->address),
            default => $value,
        };
    }

    private function leaders(): int
    {
        return $this->groupRoles($this->reader()->leaders(), []);
    }

    private function ignored(): int
    {
        return $this->ignoredMembers($this->reader()->ignored());
    }

    private function followed(): int
    {
        $count = 0;
        foreach ($this->reader()->followed() as $batch) {
            $count += $this->atomically(function () use ($batch): int {
                $done = 0;
                foreach ($batch as ['member' => $member, 'followed' => $followed, 'at' => $at]) {
                    [$user, $other] = [$this->user($member), $this->user($followed)];
                    $done += $user > 0 && $other > 0 && $this->writer->follow($user, $other, $at) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function accounts(): int
    {
        return $this->signInAccounts($this->reader()->accounts());
    }

    private function nodes(): int
    {
        $this->writer->removeDefaultForums();
        $forums = $this->reader()->forums();
        $needing = array_fill_keys($this->reader()->needingPrefix(), true);
        $access = $this->access($forums);
        $created = 0;
        $this->atomically(function () use ($forums, $needing, $access, &$created): void {
            $left = $forums;
            // Those above first; what is in a forum that is gone, or in a circle, is at the top.
            while ($left !== []) {
                $next = array_filter($left, static fn (WoltlabForum $forum): bool => !isset($left[$forum->parent]));
                foreach ($next ?: $left as $id => $forum) {
                    unset($left[$id]);
                    if ($this->map->get('forum', $id) !== null) {
                        continue;
                    }
                    $node = $this->writer->node(
                        oldId: $id,
                        type: $forum->kind,
                        title: $forum->title,
                        parentId: $this->map->get('forum', $forum->parent) ?? 0,
                        displayOrder: $forum->order,
                        description: $forum->description,
                        linkUrl: self::website($forum->link),
                        allowPosting: !$forum->isClosed,
                        requirePrefix: isset($needing[$id]),
                        countMessages: $forum->countsPosts,
                        sort: match ($forum->sort) {
                            'time' => ThreadSort::Created,
                            'topic' => ThreadSort::Title,
                            'replies' => ThreadSort::Replies,
                            'views' => ThreadSort::Views,
                            default => ThreadSort::LastPost,
                        },
                    );
                    $this->writer->nodeAccess($node, $access[$id] ?? []);
                    if ($forum->takesAnswers) {
                        $this->writer->forumMode($node, ForumMode::Questions);
                    }
                    $created++;
                }
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    /**
     * @param array<int, WoltlabForum> $forums
     * @return array<int, array<int, ForumAccess>> forum => group here => what it may
     */
    private function access(array $forums): array
    {
        $groups = $this->reader()->groups();
        $rights = new WoltlabAccess($groups, $this->reader()->entries(), $forums);
        $of = static fn (int ...$kinds): array => array_keys(array_filter($groups, static fn (WoltlabGroup $group): bool => in_array($group->kind, $kinds, true)));
        [$guests, $members] = [$of(WoltlabGroup::EVERYBODY, WoltlabGroup::GUESTS), $of(WoltlabGroup::EVERYBODY, WoltlabGroup::REGISTERED)];
        $others = array_diff(array_keys($groups), $guests, $members);
        $here = fn (int $group): int => $this->map->get('group', $group) ?? -$group;
        $access = [];
        $places = [];
        [$hidden, $locked, $own] = [[], [], []];
        foreach ($forums as $id => $forum) {
            $places[$id] = ['name' => $forum->title, 'parent' => $forum->parent, 'threads' => $forum->kind === 'forum'];
            $access[$id] = [SystemGroup::Guest->value => $rights->of($guests, $forum), SystemGroup::Registered->value => $rights->of($members, $forum)];
            foreach ($others as $group) {
                // Everybody in it is a registered member, too, and what one group says may take from another.
                $access[$id][$here($group)] = $rights->of([...$members, $group], $forum)->with($access[$id][$here($group)] ?? null);
            }
            if ($rights->isHidden($forum)) {
                $hidden[] = $forum->title;
            } elseif ($rights->isLocked($forum)) {
                $locked[] = $forum->title;
            } elseif ($forum->kind === 'forum') {
                $names = $rights->onlyInTheirOwn($members, $forum) ? ['registered members'] : array_values(array_map(
                    static fn (int $group): string => $groups[$group]->title,
                    array_filter($others, static fn (int $group): bool => $rights->onlyInTheirOwn([...$members, $group], $forum)),
                ));
                $own += $names !== [] ? [$forum->title => $names] : [];
            }
        }
        foreach ([
            'These forums were left out of the list of forums; they are open only to administrators until you allow others' => $hidden,
            'Forums behind a password are open only to administrators until you allow others' => $locked,
        ] as $what => $names) {
            if ($names !== []) {
                $this->report->note("{$what}: " . implode(', ', $names) . '.');
            }
        }
        if (!$this->reader()->saysWhatGroupsMay()) {
            $this->report->warn('What groups could do in general was not found, only what single forums say. A forum that says nothing of a group is closed to it; look through the permissions of all forums.');
        }
        if ($own !== []) {
            $this->report->note('These groups could reply in some forums, but only in threads of their own, which the board does not tell apart; they cannot reply there: ' . self::forumGroups($own) . '.');
        }
        foreach ([
            'Moderators of single forums were not carried over: give them, or a group of theirs, moderation permissions there' => $this->reader()->moderators(),
            'Some members had rights of their own in forums, or were refused some, which was not carried over; look at them there' => $this->reader()->exceptions(),
        ] as $what => $people) {
            $named = [];
            foreach (array_intersect_key($people, $forums) as $id => $names) {
                $named[$forums[$id]->title] = [...$named[$forums[$id]->title] ?? [], ...$names];
            }
            if ($named !== []) {
                $this->report->note("{$what}: " . self::forumGroups($named) . '.');
            }
        }
        return $this->noMoreThanBefore($access, $places, $this->combinations($rights, $forums, $here));
    }

    /**
     * The groups members were in together, how many were in just these, and
     * what that let them do.
     *
     * @param array<int, WoltlabForum> $forums
     * @param Closure(int): int $here a group there => here, or below zero
     * @return Generator<array{list<int>, int, Closure(int): ForumAccess}>
     */
    private function combinations(WoltlabAccess $rights, array $forums, Closure $here): Generator
    {
        $groups = $this->reader()->groups();
        $many = [];
        foreach ($this->reader()->memberships() as [, $in]) {
            $key = implode(',', $in);
            $many[$key] = ($many[$key] ?? 0) + 1;
        }
        foreach ($many as $key => $count) {
            $in = array_map(intval(...), explode(',', (string) $key));
            $kinds = array_map(static fn (int $group): int => $groups[$group]->kind ?? 0, $in);
            // Whoever still waits to be let in is a guest until then.
            if (!in_array(WoltlabGroup::GUESTS, $kinds, true)) {
                $named = array_filter($in, static fn (int $group): bool => ($groups[$group]->kind ?? 0) !== WoltlabGroup::EVERYBODY);
                yield [array_values(array_unique(array_map($here, $named))), $count, static fn (int $forum): ForumAccess => $rights->of($in, $forums[$forum])];
            }
        }
    }

    private function ownPrefixes(): int
    {
        $prefixes = $this->reader()->prefixes();
        $done = $this->reader()->doneIn();
        if ($done !== []) {
            $prefixes[] = new WoltlabPrefix(self::DONE, $this->reader()->done() ?: $this->moderation->phrase('questions.solved', []), 'green', $done);
        }
        return $this->atomically(function () use ($prefixes): int {
            $created = 0;
            foreach ($prefixes as $order => $prefix) {
                $id = $this->writer->named('prefix', $prefix->key);
                if ($id === null) {
                    $id = $this->writer->prefix($order + 1, $prefix->title, self::COLORS[$prefix->color] ?? PrefixStyle::Neutral, array_values($this->map->many('forum', $prefix->forums)), ($order + 1) * 10);
                    $this->writer->name('prefix', $prefix->key, $id);
                    $created++;
                }
                $this->prefixes[$prefix->key] = [$id, $prefix->title];
            }
            return $created;
        });
    }

    /** What whoever started a thread was asked in some forums, which is a field of threads here. */
    private function questions(): int
    {
        return $this->atomically(function (): int {
            $created = 0;
            foreach ($this->reader()->questions() as $order => $question) {
                $name = (string) $question['id'];
                $id = $this->writer->named('thread-field', $name);
                if ($id === null) {
                    [$id] = $this->details->field(
                        title: $question['title'],
                        description: '',
                        type: FieldType::Text,
                        choices: [],
                        maxLength: 0,
                        isRequired: false,
                        displayOrder: ($order + 1) * 10,
                        nodeIds: array_values($this->map->many('forum', $question['forums'])),
                    );
                    $this->writer->name('thread-field', $name, $id);
                    $created++;
                }
                $this->threadFields[$question['id']] = $id;
            }
            return $created;
        });
    }

    private function threads(): int
    {
        $questions = array_filter($this->reader()->forums(), static fn (WoltlabForum $forum): bool => $forum->takesAnswers);
        $count = 0;
        foreach ($this->reader()->threads($this->map->last('thread')) as $threads) {
            $said = $this->threadFields === [] ? [] : $this->reader()->answered(array_map(static fn (WoltlabThread $thread): int => $thread->id, $threads));
            $count += $this->atomically(function () use ($threads, $said, $questions): int {
                $done = 0;
                foreach ($threads as $thread) {
                    $node = $this->map->get('forum', $thread->forum);
                    if ($node === null) {
                        continue;
                    }
                    [$user, $name] = $this->author($thread->user, $thread->username);
                    $labels = array_values(array_intersect_key($this->prefixes, array_flip([...$thread->prefixes, ...$thread->isDone ? [self::DONE] : []])));
                    $id = $this->writer->thread(
                        oldId: $thread->id,
                        nodeId: $node,
                        userId: $user,
                        username: $name,
                        title: $thread->title,
                        createdAt: $thread->createdAt,
                        viewCount: $thread->views,
                        sticky: $thread->isSticky || in_array($thread->forum, $thread->announcedIn, true),
                        locked: $thread->isClosed,
                        state: $thread->state,
                        prefixId: $labels[0][0] ?? 0,
                    );
                    // A thread has one prefix here; what else it was labelled with are tags.
                    if (count($labels) > 1) {
                        $this->writer->tags($id, $user, array_column(array_slice($labels, 1), 1), $thread->createdAt);
                    }
                    foreach (array_diff($this->map->many('forum', $thread->announcedIn), [$node]) as $other) {
                        $this->writer->announce($id, $other, $thread->createdAt);
                    }
                    if (isset($questions[$thread->forum])) {
                        $this->writer->question($id);
                    }
                    $answers = [];
                    foreach (array_intersect_key($said[$thread->id] ?? [], $this->threadFields) as $question => $answer) {
                        $answers[$this->threadFields[$question]] = mb_substr($answer, 0, 500);
                    }
                    if ($answers !== []) {
                        $this->details->answers($id, $answers);
                    }
                    $this->deleted('thread', $id, $thread->state, $thread->deletion, $thread->createdAt);
                    $done++;
                }
                return $done;
            });
        }
        $this->atomically(function (): void {
            foreach ($this->reader()->redirects() as [$from, $to]) {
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
        $names = $this->reader()->tagNames();
        $count = 0;
        foreach ($this->reader()->tags() as $tags) {
            $threads = $this->map->many('thread', array_column($tags, 'thread'));
            $count += $this->atomically(function () use ($tags, $names, $threads): int {
                $done = 0;
                foreach ($tags as ['thread' => $thread, 'tag' => $tag, 'user' => $user, 'at' => $at]) {
                    $done += isset($threads[$thread], $names[$tag]) ? $this->writer->tags($threads[$thread], $this->user($user), [$names[$tag]], $at) : 0;
                }
                return $done;
            });
        }
        // Their numbers are in addresses.
        $this->atomically(function () use ($names): void {
            foreach ($names as $number => $name) {
                $tag = $this->writer->tagId($name);
                if ($tag !== null && $this->map->get('tag', $number) === null) {
                    $this->map->set('tag', $number, $tag);
                }
            }
        });
        return $count;
    }

    private function attachments(): int
    {
        $count = 0;
        foreach ($this->reader()->files($this->map->last('attachment')) as $files) {
            if ($this->from->path === '') {
                $this->report->warn("Attachments were not imported: give the old forum's directory (--path) to bring them over.");
                return $count;
            }
            foreach ($files as $file) {
                $id = $this->writer->attachment(
                    oldId: $file->id,
                    path: (string) $this->from->existing(self::everywhere($file->places)),
                    filename: $file->name,
                    userId: $this->user($file->user),
                    key: self::fileKey($file->ofPost, $file->owner),
                    createdAt: $file->createdAt,
                    downloads: $file->downloads,
                );
                $count += $id !== null ? 1 : 0;
            }
        }
        return $count;
    }

    private static function fileKey(bool $ofPost, int $id): string
    {
        return 'import:woltlab:' . ($ofPost ? 'post' : 'message') . "-{$id}";
    }

    /**
     * The files of some posts or messages that came along.
     *
     * @param list<WoltlabPost> $posts
     * @return array<int, array<int, int>> post or message => number there => here
     */
    private function filesOf(bool $ofPosts, array $posts): array
    {
        $of = $this->reader()->filesOf($ofPosts, array_map(static fn (WoltlabPost $post): int => $post->id, $posts));
        $here = $of === [] ? [] : $this->map->many('attachment', array_merge(...array_values($of)));
        return array_filter(array_map(static fn (array $files): array => array_intersect_key($here, array_flip($files)), $of));
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->reader()->posts($this->map->last('post')) as $posts) {
            $threads = $this->map->many('thread', array_map(static fn (WoltlabPost $post): int => $post->thread, $posts));
            $posts = array_values(array_filter($posts, static fn (WoltlabPost $post): bool => isset($threads[$post->thread])));
            $files = $this->filesOf(true, $posts);
            $count += $this->atomically(function () use ($posts, $threads, $files): int {
                foreach ($posts as $post) {
                    [$user, $name] = $this->author($post->user, $post->username);
                    [$edits, $editor, $editedAt] = $post->edit ?? [0, 0, 0];
                    $id = $this->writer->post(
                        oldId: $post->id,
                        threadId: $threads[$post->thread],
                        userId: $user,
                        username: $name,
                        createdAt: $post->createdAt,
                        message: WoltlabMarkup::titled($post->title, $this->markup()->markdown($post->text, $files[$post->id] ?? [])),
                        attachments: isset($files[$post->id]) ? $this->writer->pendingAttachments(self::fileKey(true, $post->id)) : [],
                        state: $post->state,
                        editCount: $edits,
                        lastEditAt: $editedAt,
                        lastEditUserId: $this->user($editor),
                        ip: self::address($post->ip),
                    );
                    $this->deleted('post', $id, $post->state, $post->deletion, $post->createdAt);
                }
                return count($posts);
            });
        }
        return $count;
    }

    /** Threads that were to appear by themselves do so here. */
    private function scheduled(): int
    {
        $count = 0;
        foreach ($this->reader()->scheduled() as $batch) {
            $files = $this->filesOf(true, array_column($batch, 'post'));
            $count += $this->atomically(function () use ($batch, $files): int {
                $done = 0;
                foreach ($batch as ['forum' => $forum, 'title' => $title, 'post' => $post, 'at' => $at]) {
                    [$node, $user] = [$this->map->get('forum', $forum), $this->user($post->user)];
                    if ($node === null || $this->map->get('scheduled', $post->thread) !== null) {
                        continue;
                    }
                    if ($user === 0) {
                        $this->report->count('threads to appear later whose author is gone, left behind');
                        continue;
                    }
                    // Its files wait for the thread under this key, as those of a thread scheduled here do.
                    $key = "woltlab-scheduled-{$post->thread}";
                    $waiting = isset($files[$post->id]) ? $this->writer->keepFor(self::fileKey(true, $post->id), $key) : 0;
                    $this->writer->scheduledThread($post->thread, $node, $user, $title, $this->markup()->markdown($post->text, $files[$post->id] ?? []), $at, $waiting > 0 ? $key : '', ip: self::address($post->ip));
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Since version 4 every address is written as one of IPv6: "::ffff:c000:201" for 192.0.2.1. */
    private static function address(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? (string) inet_pton($ip) : '';
        return str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF") ? (string) inet_ntop(substr($bytes, 12)) : self::ip($ip);
    }

    private function solutions(): int
    {
        $count = 0;
        foreach ($this->reader()->solutions() as $solutions) {
            [$threads, $posts] = [$this->map->many('thread', array_column($solutions, 0)), $this->map->many('post', array_column($solutions, 1))];
            $count += $this->atomically(function () use ($solutions, $threads, $posts): int {
                $done = 0;
                foreach ($solutions as [$thread, $post]) {
                    if (isset($threads[$thread], $posts[$post])) {
                        $this->writer->question($threads[$thread], $posts[$post]);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function revisions(): int
    {
        $count = 0;
        foreach ($this->reader()->versions() as $versions) {
            $posts = $this->map->many('post', array_column($versions, 'post'));
            $count += $this->atomically(function () use ($versions, $posts): int {
                $done = 0;
                foreach ($versions as $version) {
                    $post = $posts[$version['post']] ?? null;
                    if ($post === null || trim($version['text']->text) === '' || $this->map->get('revision', $version['id']) !== null) {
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

    /** Every post could have one there, but a thread has one here: that of its first post, else the first of all others. */
    private function polls(): int
    {
        $count = 0;
        foreach ([true, false] as $first) {
            foreach ($this->reader()->polls($first) as $polls) {
                $count += $this->atomically(function () use ($polls): int {
                    $done = 0;
                    foreach ($polls as $poll) {
                        $thread = $this->map->get('thread', $poll->thread);
                        if ($thread === null || $poll->options === []) {
                            continue;
                        }
                        $places = array_flip(array_keys($poll->options));
                        $isNew = $this->writer->poll(
                            threadId: $thread,
                            question: $poll->question,
                            options: array_values($poll->options),
                            // It does not say when they voted.
                            votes: array_map(fn (array $vote): array => ['user' => $this->user($vote[0]), 'option' => $places[$vote[1]] ?? -1, 'at' => $poll->createdAt], $poll->votes),
                            maxChoices: $poll->maxChoices,
                            changeVote: $poll->canChange,
                            closeAt: $poll->closesAt,
                            createdAt: $poll->createdAt,
                            results: $poll->showsAfterVote ? PollResults::AfterVote : PollResults::Always,
                        );
                        if (!$isNew) {
                            $this->report->count('polls of threads that have one already, left behind');
                        }
                        $done += $isNew ? 1 : 0;
                    }
                    return $done;
                });
            }
        }
        return $count;
    }

    private function reactions(): int
    {
        $kinds = $this->kinds();
        $count = 0;
        foreach ($this->reader()->reactions() as $reactions) {
            $posts = $this->map->many('post', array_column($reactions, 'post'));
            $count += $this->atomically(function () use ($reactions, $kinds, $posts): int {
                $done = 0;
                foreach ($reactions as ['post' => $post, 'user' => $user, 'kind' => $kind, 'at' => $at]) {
                    [$reaction, $title] = $kinds[$kind] ?? [null, (string) $kind];
                    if ($reaction === null) {
                        $this->report->count("reactions \"{$title}\" the board does not have");
                        continue;
                    }
                    $done += isset($posts[$post]) && $this->user($user) > 0 && $this->writer->reaction($posts[$post], $this->user($user), $reaction, $at) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** @return array<int, array{int|null, string}> the kinds there => the reaction here, and what it was called */
    private function kinds(): array
    {
        $like = $this->writer->likeReaction();
        // All there was before version 5.2.
        $kinds = [1 => [$like, 'Like'], -1 => [null, 'Dislike']];
        foreach ($this->reader()->kinds() as $kind => ['title' => $title, 'picture' => $picture]) {
            $emoji = self::REACTIONS[$picture] ?? null;
            $kinds[$kind] = [match ($emoji) {
                null => $this->writer->reactionByName(mb_strtolower($title)),
                '👍' => $like,
                default => $this->writer->reactionByEmoji($emoji),
            }, $title];
        }
        return $kinds;
    }

    private function conversations(): int
    {
        $count = 0;
        foreach ($this->reader()->conversations(fn (array $ids): array => $this->map->many('conversation', $ids)) as $batch) {
            $files = $this->filesOf(false, array_merge(...array_map(static fn (WoltlabConversation $one): array => $one->messages, $batch)));
            $count += $this->atomically(function () use ($batch, $files): int {
                $done = 0;
                foreach ($batch as $one) {
                    [$people, $left] = [[], []];
                    foreach ($one->people as $member => $has) {
                        $user = $this->user($member);
                        if ($user > 0) {
                            $people[$user] = $has['read'];
                            $left = $has['left'] ? [...$left, $user] : $left;
                        }
                    }
                    $id = count($left) < count($people) ? $this->converse($one, $one->messages, $files, $people, $left, isOwn: false) : null;
                    $done += $id !== null ? 1 : 0;
                    // Everybody reads all of a conversation here, and sees who takes part: whoever did not there has it alone.
                    foreach ($one->aside as $member => [$since, $until]) {
                        $user = $this->user($member);
                        $read = array_values(array_filter($one->messages, static fn (WoltlabPost $message): bool => $message->createdAt >= $since && ($until === 0 || $message->createdAt <= $until)));
                        if ($user === 0 || $read === []) {
                            continue;
                        }
                        // A file belongs to one message here: the first it was written down with.
                        $isFirst = $id === null;
                        $copy = $this->converse($one, $read, $isFirst ? $files : [], [$user => true], [], isOwn: true);
                        $without = $isFirst ? 0 : array_sum(array_map(static fn (WoltlabPost $message): int => count($files[$message->id] ?? []), $read));
                        if ($without > 0) {
                            $this->report->count('files missing from such a copy', $without);
                        }
                        if ($copy !== null) {
                            $id ??= $copy;
                            $this->report->count('conversations somebody has as their own copy, having come later, left early or not been seen by the others');
                            $done++;
                        }
                    }
                    if ($id !== null && $this->map->get('conversation', $one->id) === null) {
                        $this->map->set('conversation', $one->id, $id);
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * @param non-empty-list<WoltlabPost> $messages
     * @param array<int, array<int, int>> $files see filesOf()
     * @param array<int, bool> $people member here => whether they had read it
     * @param list<int> $left
     * @param bool $isOwn whether somebody has it alone, and nobody to write to
     */
    private function converse(WoltlabConversation $one, array $messages, array $files, array $people, array $left, bool $isOwn): ?int
    {
        $written = array_map(function (WoltlabPost $post) use ($files): array {
            [$user, $name] = $this->author($post->user, $post->username);
            return [
                'user' => $user, 'username' => $name, 'at' => $post->createdAt, 'message' => $this->markup()->markdown($post->text, $files[$post->id] ?? []),
                'ip' => self::address($post->ip), 'files' => isset($files[$post->id]) ? self::fileKey(false, $post->id) : '',
            ];
        }, $messages);
        $id = $this->writer->conversation($isOwn ? null : $one->id, $one->title !== '' ? $one->title : self::titleFrom($written[0]['message']), $people, $written, $left, $one->isOpen && !$isOwn);
        if ($id === null) {
            return null;
        }
        foreach ($one->folders as $member => $folder) {
            $user = $this->user($member);
            if (isset($people[$user]) && !in_array($user, $left, true)) {
                $this->writer->fileConversation($id, $user, $folder);
            }
        }
        return $id;
    }

    /** What members wrote on each other's profiles. */
    private function profilePosts(): int
    {
        $isOpen = $this->audience() === 'everyone';
        $count = 0;
        foreach ($this->reader()->comments($this->map->last('profile_post')) as $comments) {
            $hiding = array_filter($this->reader()->hiding(array_values(array_unique(array_column($comments, 'profile')))), $this->isHiding(...));
            $count += $this->atomically(function () use ($comments, $hiding, $isOpen): int {
                $done = 0;
                foreach ($comments as $comment) {
                    $profile = $this->user($comment['profile']);
                    if (!$isOpen || isset($hiding[$comment['profile']])) {
                        $this->report->count('comments on profiles not everybody could see, left behind');
                    } elseif ($profile > 0) {
                        $this->writer->profilePost($comment['id'], $profile, ...$this->author($comment['user'], $comment['username']), message: $this->markup()->markdown($comment['text']), createdAt: $comment['at']);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function bans(): int
    {
        $count = 0;
        foreach ($this->reader()->bans() as $bans) {
            $count += $this->atomically(function () use ($bans): int {
                $done = 0;
                foreach ($bans as ['member' => $member, 'reason' => $reason, 'at' => $at, 'ends' => $ends]) {
                    $user = $this->user($member);
                    // Those whose time is over, the forum would have let in on its next round.
                    $done += $user > 0 && ($ends === 0 || $ends > $this->writer->now()) && $this->writer->ban($user, $reason, $at, $ends) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function warned(): int
    {
        return $this->warnings((function (): Generator {
            foreach ($this->reader()->warnings() as $batch) {
                yield array_map(fn (array $warning): array => [
                    'member' => $warning['member'],
                    'by' => $warning['by'],
                    'reason' => $warning['title'] !== '' ? $warning['title'] : $this->moderation->reason('rules'),
                    'at' => $warning['at'],
                    'ends' => $warning['ends'],
                    'message' => $warning['reason'],
                    'note' => $this->moderation->phrase('warnings.import_points', ['software' => 'WoltLab', 'points' => $warning['points']]),
                    // It does not say when.
                    'withdrawn' => $warning['isWithdrawn'] ? max(1, $warning['at']) : 0,
                ], $batch);
            }
        })());
    }

    private function notes(): int
    {
        return $this->memberNotes((function (): Generator {
            foreach ($this->reader()->notes() as $batch) {
                // It says neither who wrote it nor when.
                yield array_map(static fn (array $note): array => ['member' => $note['member'], 'by' => 0, 'name' => 'WoltLab', 'body' => $note['text'], 'at' => 0], $batch);
            }
        })());
    }

    private function reported(): int
    {
        $cases = [];
        foreach ($this->reader()->reports() as $report) {
            $about = isset($report['post']) ? ['post' => $report['post']] : ['member' => $report['member'] ?? 0];
            $key = (string) json_encode($about);
            $cases[$key] ??= [...$about, 'reports' => []];
            $cases[$key]['reports'][] = ['by' => $report['by'], 'reason' => $report['reason'], 'at' => $report['at']];
        }
        return $this->openReports($cases);
    }

    private function titles(): int
    {
        return $this->atomically(fn (): int => $this->moderation->titles($this->reader()->titles()));
    }

    private function refused(): int
    {
        return $this->registrationRules(...$this->reader()->refused());
    }

    private function pages(): int
    {
        return $this->ownPages(array_map(fn (array $page): array => [
            'id' => $page['id'], 'slug' => $page['slug'], 'title' => $page['title'], 'body' => $this->markup()->markdown($page['text']), 'published' => $page['isPublic'],
        ], $this->reader()->pages()));
    }

    private function watches(): int
    {
        $count = 0;
        foreach ($this->reader()->watches() as $watches) {
            $threads = $this->map->many('thread', array_column($watches, 'thread'));
            $count += $this->atomically(function () use ($watches, $threads): int {
                $done = 0;
                foreach ($watches as $watch) {
                    $user = $this->user($watch['member']);
                    [$thread, $node] = [$threads[$watch['thread']] ?? null, $this->map->get('forum', $watch['forum'])];
                    if ($user === 0 || ($thread === null && $node === null)) {
                        continue;
                    }
                    if ($watch['ignores'] && $thread !== null) {
                        $this->report->count('threads members ignored, which they can only do with forums here');
                        continue;
                    }
                    match (true) {
                        $thread !== null => $this->writer->watchThread($user, $thread, $watch['email']),
                        $watch['ignores'] => $this->writer->ignoreNode($user, (int) $node),
                        default => $this->writer->watchNode($user, (int) $node, $watch['email'], everyMessage: $watch['everyPost'] ?? false),
                    };
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    private function others(): int
    {
        foreach (array_filter($this->reader()->leftBehind()) as $what => $many) {
            $this->report->count($what, $many);
        }
        return 0;
    }

    private function markup(): WoltlabMarkup
    {
        return $this->markup ??= new WoltlabMarkup(
            fn (int $post): ?int => $this->map->get('post', $post),
            function (int $member): ?string {
                $user = $this->user($member);
                return $user > 0 ? $this->writer->usernameOf($user) : null;
            },
            $this->reader()->address(),
            $this->smilies,
            $this->reader()->codes(),
        );
    }
}
