<?php

declare(strict_types=1);

namespace Inferno\Import\Xenforo;

use Generator;
use Inferno\Forum\Fields\FieldInput;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\ForumMode;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\ThreadSort;
use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\ModerationWriter;
use Inferno\Import\SerializedArray;
use Inferno\Import\ThreadDetailsWriter;
use Inferno\Page\PageAudience;
use Inferno\Poll\PollResults;
use Inferno\Support\Value;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports a XenForo forum, 1.2 to 2.3: groups, members (with their
 * passwords, profile fields and connected accounts), categories and forums
 * with who may do what in them, prefixes, thread fields, threads of every
 * kind, posts with their files and earlier versions, polls, reactions,
 * conversations, profile posts, and what the team knew and decided.
 *
 * XenForo's code is not public, and none of it was used. What its tables
 * hold is known from open tools for moving forums, and what was not from
 * using it.
 *
 * XenForo 1 and 2 keep nearly the same tables. XenForo 1 names its phrases
 * differently and stores lists serialized by PHP, XenForo 2 as JSON.
 */
final class XenforoImporter extends Importer
{
    private const int GUESTS = 1;
    private const int REGISTERED = 2;
    private const int ADMINISTRATIVE = 3;
    private const int MODERATING = 4;
    /** Where a forum says something for everybody: how XenForo makes one private. */
    private const int EVERYBODY = 0;

    /** What a group may in a forum: the permission there, by its group and name => what it is called here. */
    private const array PERMISSIONS = [
        // The forum as a whole
        'general.view' => 'enter',
        'general.viewNode' => 'view',
        'forum.viewOthers' => 'others',
        'forum.viewContent' => 'read',
        'forum.postThread' => 'start',
        'forum.postReply' => 'reply',
        // Without it, everything somebody writes waits for approval: XenForo 2, and what XenForo 1 calls it.
        'general.submitWithoutApproval' => 'free',
        'general.followModerationRules' => 'free',
        'forum.approveUnapprove' => 'approve',
    ];

    /** Of those, what a group of the board's own may be refused for good. */
    private const array RIGHTS = ['view' => ForumRight::View, 'read' => ForumRight::Read, 'others' => ForumRight::Others, 'start' => ForumRight::Start, 'reply' => ForumRight::Reply];

    /** Which of several answers to the same question counts: the first of these that one of a member's groups gives. */
    private const array ANSWERS = ['deny', 'content_allow', 'reset', 'allow', 'unset'];

    /** Smilies XenForo comes with, beyond those the board knows from others. */
    private const array SMILIES = [
        'o_O' => '😳', ':cautious:' => '🤨', ':censored:' => '🤐', ':cry:' => '😢', ':love:' => '😍', ':LOL:' => '😂', ':ROFLMAO:' => '🤣', ':sick:' => '🤢', ':sleep:' => '😴', ':sneaky:' => '😏',
        '(y)' => '👍', '(n)' => '👎', ':unsure:' => '🤔', ':whistle:' => '😗', ':coffee:' => '☕', ':giggle:' => '🤭', ':alien:' => '👽', ':devilish:' => '😈', ':geek:' => '🤓', ':poop:' => '💩',
        ':eek:' => '😮', ':mad:' => '😠', ':cool:' => '😎', ':oops:' => '😳', ':rolleyes:' => '🙄', ':confused:' => '😕', ':p' => '😛', ':D' => '😀', ':)' => '🙂', ';)' => '😉', ':(' => '🙁',
    ];

    /** The reactions XenForo comes with, by number. */
    private const array REACTIONS = [1 => '👍', 2 => '❤️', 3 => '😂', 4 => '😮', 5 => '😢', 6 => '😡'];

    /** The colours of its prefixes, by the class it gives them ("label label--skyBlue", "prefix prefixRed"). */
    private const array COLORS = [
        'primary' => PrefixStyle::Blue, 'secondary' => PrefixStyle::Neutral, 'accent' => PrefixStyle::Orange, 'red' => PrefixStyle::Red, 'green' => PrefixStyle::Green, 'olive' => PrefixStyle::Green, 'lightgreen' => PrefixStyle::Green,
        'blue' => PrefixStyle::Blue, 'royalblue' => PrefixStyle::Blue, 'skyblue' => PrefixStyle::Teal, 'yellow' => PrefixStyle::Yellow, 'orange' => PrefixStyle::Orange, 'gray' => PrefixStyle::Neutral, 'silver' => PrefixStyle::Neutral,
    ];

    /** What its templates have beyond HTML: what belongs elsewhere on the page, with what is in it; other tags; and values. */
    private const array TEMPLATE = [
        '~<(xf|xen):(title|h1|description|head|css|js|page|container|breadcrumb|pageaction|sidebar|macro|comment)\b[^>]*(?<!/)>.*?</\1:\2>~is',
        '~</?(?:xf|xen):[^>]*>~i',
        '~\{(?:\{.*?\}|(?:\$|xen:)[^}]*)\}~s',
    ];

    /** @var array<string, string> */
    private array $options = [];
    private bool $first = false;
    /** @var array<int, true>|null administrators nothing was kept from; null: all of them */
    private ?array $administrators = null;
    /** @var array<int, true> who could moderate everywhere */
    private array $moderators = [];
    /** @var array<string, int> profile fields, by XenForo's names for them */
    private array $userFields = [];
    /** @var array<string, array{int, FieldType, array<array-key, int>}> name => field here, its type, its options by key */
    private array $threadFields = [];
    /** @var array<string, array<int, array<int, array<string, string>>>> table => what answers() says */
    private array $answers = [];
    private ?XenforoMarkup $markup = null;
    /** @var list<string>|null whom members had let see their profile, for those everybody may see here */
    private ?array $openProfiles = null;
    /** @var array<int, list<int>> forum => prefixes that say a suggestion there is done, or closed */
    private array $donePrefixes = [];
    /** @var array<int, list<int>> */
    private array $closedPrefixes = [];

    public function __construct(private readonly ThreadDetailsWriter $details)
    {
    }

    #[Override]
    public static function key(): string
    {
        return 'xenforo';
    }

    #[Override]
    public static function title(): string
    {
        return 'XenForo 1.2 to 2.3';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'xf_';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['option', 'user', 'user_profile', 'user_group', 'node', 'forum', 'thread', 'post']);
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->source->select("SELECT option_id, option_value FROM {$this->table('option')}") as $row) {
            $this->options[(string) $row['option_id']] = (string) $row['option_value'];
        }
        // 1050970 is 1.5.9, 2030470 is 2.3.4.
        $version = (int) ($this->options['currentVersionId'] ?? 0);
        $this->first = $version < 2_000_000;
        if ($version < 1_020_000 || $version >= 2_040_000) {
            $name = $version > 0 ? intdiv($version, 1_000_000) . '.' . intdiv($version % 1_000_000, 10_000) : '?';
            return ["This is XenForo \"{$name}\"; the importer reads XenForo 1.2 to 2.3."];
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
            'Former names' => $this->formerNames(...),
            'Ignored members' => $this->ignored(...),
            'Followed members' => $this->followed(...),
            'Sign-in accounts' => $this->accounts(...),
            'Categories and forums' => $this->nodes(...),
            'Thread prefixes' => $this->prefixes(...),
            'Thread fields' => $this->fields(...),
            'Threads' => $this->threads(...),
            'Tags' => $this->tags(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Earlier versions of posts' => $this->revisions(...),
            'Questions, suggestions and articles' => $this->kinds(...),
            'Votes for answers' => $this->votes(...),
            'Polls' => $this->polls(...),
            'Reactions' => $this->reactions(...),
            'Conversations' => $this->conversations(...),
            'Profile posts' => $this->profilePosts(...),
            'Bans' => $this->bans(...),
            'Members kept from replying' => $this->replyBans(...),
            'Warnings' => $this->warned(...),
            'Open reports' => $this->reported(...),
            'User titles' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched threads and forums' => $this->watches(...),
            'Bookmarks' => $this->bookmarks(...),
            'Featured threads' => $this->featured(...),
            'Pages' => $this->pages(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return [
            'Profile fields', 'Former names', 'Ignored members', 'Followed members', 'Sign-in accounts', 'Tags', 'Earlier versions of posts', 'Questions, suggestions and articles', 'Votes for answers', 'Polls', 'Reactions',
            'Conversations', 'Profile posts', 'Members kept from replying', 'Warnings', 'Open reports', 'User titles', 'Reserved names and domains', 'Watched threads and forums', 'Bookmarks', 'Featured threads', 'Pages',
        ];
    }

    /**
     * Texts XenForo keeps as phrases: in the forum's own language, where
     * somebody translated them.
     *
     * @param string $second how XenForo 2 names them ("thread_prefix", then a dot), $first how XenForo 1 does, if it has them
     * @return array<array-key, string> the rest of the name => text
     */
    private function phrases(string $second, string $first = ''): array
    {
        $start = $this->first ? "{$first}_" : "{$second}.";
        $texts = [];
        foreach ($this->hasTable('phrase') ? $this->source->select(
            "SELECT title, phrase_text FROM {$this->table('phrase')} WHERE title LIKE ? AND language_id IN (0, ?) ORDER BY language_id",
            [$start . '%', (int) ($this->options['defaultLanguageId'] ?? 0)],
        ) : [] as $row) {
            $title = (string) $row['title'];
            if (str_starts_with($title, $start)) {
                $texts[substr($title, strlen($start))] = (string) $row['phrase_text'];
            }
        }
        return $texts;
    }

    /**
     * A list or map as XenForo stores it.
     *
     * @return array<array-key, mixed>
     */
    private static function stored(int|float|string|bool|null $value): array
    {
        $value = (string) $value;
        return str_starts_with($value, 'a:') ? SerializedArray::flat($value) : Value::array(json_decode($value, true));
    }

    private function importGroups(): int
    {
        $this->administrators = $this->fullAdministrators();
        $this->moderators = $this->hasTable('moderator') ? array_fill_keys($this->source->ints("SELECT user_id FROM {$this->table('moderator')} WHERE is_super_moderator = 1"), true) : [];
        $created = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('user_group')} ORDER BY user_group_id") as $row) {
            $id = (int) $row['user_group_id'];
            $system = match (true) {
                $id === self::GUESTS => SystemGroup::Guest,
                $id === self::REGISTERED => SystemGroup::Registered,
                // The team's groups gave nobody their powers. Those in them who are not of the team here keep
                // the group, for what else it let them see.
                $id === self::ADMINISTRATIVE && !$this->hasOthers($id) => SystemGroup::Administrator,
                $id === self::MODERATING && !$this->hasOthers($id) => SystemGroup::Moderator,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $this->writer->group($id, (string) $row['title'], preg_match('/(?<![\w-])color\s*:\s*([^;]+)/i', (string) ($row['username_css'] ?? ''), $m) === 1 ? GroupStyle::fromColor($m[1]) : GroupStyle::None);
        }
        $this->map->preload('group');
        return $created;
    }

    /**
     * XenForo 2 marks administrators nothing is kept from. XenForo 1 names
     * them in a file; there it is whoever has every permission it knows.
     *
     * @return array<int, true>|null
     */
    private function fullAdministrators(): ?array
    {
        if ($this->hasTable('admin') && $this->hasColumn('admin', 'is_super_admin')) {
            return array_fill_keys($this->source->ints("SELECT user_id FROM {$this->table('admin')} WHERE is_super_admin = 1"), true);
        }
        if (!$this->hasTable('admin_permission') || !$this->hasTable('admin_permission_entry')) {
            return null;
        }
        return array_fill_keys($this->source->ints(
            "SELECT user_id FROM {$this->table('admin_permission_entry')} GROUP BY user_id HAVING COUNT(DISTINCT admin_permission_id) >= ?",
            [(int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('admin_permission')}")],
        ), true);
    }

    /** @param array<string, scalar|null> $user */
    private function isAdministrator(array $user): bool
    {
        return (int) $user['is_admin'] === 1 && ($this->administrators === null || isset($this->administrators[(int) $user['user_id']]));
    }

    /** Whether one of the team's groups has members who are not of the team here. */
    private function hasOthers(int $group): bool
    {
        return array_any(
            $this->source->select(
                "SELECT user_id, is_admin FROM {$this->table('user')} WHERE user_group_id = ? OR secondary_group_ids = ? OR secondary_group_ids LIKE ? OR secondary_group_ids LIKE ? OR secondary_group_ids LIKE ?",
                [$group, (string) $group, "{$group},%", "%,{$group}", "%,{$group},%"],
            ),
            fn (array $user): bool => !$this->isAdministrator($user) && ($group === self::ADMINISTRATIVE || !isset($this->moderators[(int) $user['user_id']])),
        );
    }

    /** Those with a picture of their own; XenForo's are emoji here. */
    private function ownSmilies(): int
    {
        $smilies = [];
        // Before XenForo 1.3 they had no order.
        $sorted = $this->hasTable('smilie') && $this->hasColumn('smilie', 'display_order') ? 'display_order, ' : '';
        foreach ($this->hasTable('smilie') ? $this->source->select("SELECT * FROM {$this->table('smilie')} ORDER BY {$sorted}smilie_id") : [] as $order => $row) {
            $codes = array_values(array_filter(array_map(trim(...), explode("\n", (string) $row['smilie_text'])), static fn (string $code): bool => $code !== ''));
            $known = array_find(array_map(static fn (string $code): ?string => self::SMILIES[$code] ?? null, $codes), static fn (?string $emoji): bool => $emoji !== null)
                ?? MarkdownWriter::emoji((string) ($row['emoji_shortname'] ?? ''));
            if ($known !== null) {
                foreach ($codes as $code) {
                    $this->smilies[$code] = $known;
                }
                continue;
            }
            $image = self::relative((string) $row['image_url']);
            $smilies[] = [
                'id' => (int) $row['smilie_id'],
                'codes' => $codes,
                'picture' => (string) $row['image_url'] . ((int) ($row['sprite_mode'] ?? 0) === 1 ? "#{$row['smilie_id']}" : ''),
                // One picture with many smilies has no file for each.
                'path' => (int) ($row['sprite_mode'] ?? 0) === 1 || $image === null ? '' : ($this->from->path === '' ? null : $this->from->file($image)),
                'name' => (string) $row['title'],
                'order' => $order,
            ];
        }
        return $this->importSmilies($smilies);
    }

    private function members(): int
    {
        $languages = $this->hasTable('language') ? array_column($this->source->select("SELECT language_id, language_code FROM {$this->table('language')}"), 'language_code', 'language_id') : [];
        $partly = [];
        $count = 0;
        foreach ($this->batches('user', 'user_id', $this->map->last('user'), '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
            $of = fn (string $table): array => $this->hasTable($table) ? array_column($this->source->select("SELECT * FROM {$this->table($table)} WHERE user_id IN (?)", [$ids]), null, 'user_id') : [];
            [$profiles, $choices, $privacy, $secrets, $hiding] = [$of('user_profile'), $of('user_option'), $of('user_privacy'), $of('user_authenticate'), $this->hiding($ids)];
            $count += $this->atomically(function () use ($rows, $profiles, $choices, $privacy, $secrets, $hiding, $languages, &$partly): int {
                foreach ($rows as $row) {
                    $id = (int) $row['user_id'];
                    $profile = $profiles[$id] ?? [];
                    $signature = (string) ($profile['signature'] ?? '');
                    if (isset($hiding[$id])) {
                        $profile = [];
                        $this->report->count('profiles not everybody could see, left empty');
                    }
                    $password = self::password($secrets[$id] ?? []);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $isAdmin = $this->isAdministrator($row);
                    $isModerator = isset($this->moderators[$id]);
                    if (!$isAdmin && ((int) $row['is_admin'] === 1 || ((int) $row['is_moderator'] === 1 && !$isModerator))) {
                        $partly[] = (string) $row['username'];
                    }
                    $groups = array_diff(
                        $this->map->many('group', array_map(intval(...), [(int) $row['user_group_id'], ...explode(',', (string) $row['secondary_group_ids'])])),
                        array_column(SystemGroup::cases(), 'value'),
                    );
                    $primary = match (true) {
                        $isAdmin => SystemGroup::Administrator->value,
                        $isModerator => SystemGroup::Moderator->value,
                        default => SystemGroup::Registered->value,
                    };
                    $allowed = $privacy[$id] ?? [];
                    $this->writer->user(
                        oldId: $id,
                        username: (string) $row['username'],
                        email: (string) $row['email'],
                        passwordHash: $password,
                        primaryGroupId: $primary,
                        groupIds: array_values(array_unique([$primary, ...array_values($groups)])),
                        createdAt: (int) $row['register_date'],
                        lastActivityAt: (int) $row['last_activity'],
                        state: match ((string) $row['user_state']) {
                            'email_confirm' => 'email_pending',
                            'moderated' => 'moderated',
                            'rejected', 'disabled' => 'disabled',
                            default => 'valid',
                        },
                        signature: $this->markup()->markdown($signature),
                        website: (string) ($profile['website'] ?? ''),
                        location: (string) ($profile['location'] ?? ''),
                        timezone: (string) $row['timezone'],
                        locale: $this->writer->locale((string) ($languages[(int) $row['language_id']] ?? $languages[(int) ($this->options['defaultLanguageId'] ?? 0)] ?? '')),
                        showOnline: (int) $row['visible'] === 1,
                        allowConversations: ($allowed['allow_send_personal_conversation'] ?? '') !== 'none',
                        customTitle: (string) $row['custom_title'],
                        avatarPath: (int) $row['avatar_date'] > 0 ? $this->avatar($id) : null,
                        about: $this->markup()->plain((string) ($profile['about'] ?? '')),
                        birthday: self::birthday($profile, $choices[$id] ?? []),
                        profilePostsFrom: match ((string) ($allowed['allow_post_profile'] ?? '')) {
                            'followed' => 'followed',
                            'none' => 'nobody',
                            default => 'members',
                        },
                    );
                }
                return count($rows);
            });
        }
        if ($partly !== []) {
            $names = implode(', ', array_slice($partly, 0, 20)) . (count($partly) > 20 ? ' …' : '');
            $this->report->note("These members had some of the powers of administrators or moderators, or had them in some forums, and have none here: {$names}. Give them, or the groups they came along with, the permissions they need.");
        }
        $this->map->preload('user');
        return $count;
    }

    /**
     * Members who had let only some see their profile. Where guests see
     * profiles here, those for members only are among them.
     *
     * @param list<int> $members
     * @return array<int, true>
     */
    private function hiding(array $members): array
    {
        $this->openProfiles ??= $this->writer->guestsSeeProfiles() ? ['everyone'] : ['everyone', 'members'];
        return $members === [] || !$this->hasTable('user_privacy') ? [] : array_fill_keys($this->source->ints(
            "SELECT user_id FROM {$this->table('user_privacy')} WHERE user_id IN (?) AND allow_view_profile NOT IN (?)",
            [$members, $this->openProfiles],
        ), true);
    }

    /**
     * Members say whether others see their birthday, and the year.
     *
     * @param array<string, scalar|null> $profile
     * @param array<string, scalar|null> $choices
     * @return array{int, int, int}|null
     */
    private static function birthday(array $profile, array $choices): ?array
    {
        return (int) ($choices['show_dob_date'] ?? 0) === 1
            ? [(int) ($profile['dob_day'] ?? 0), (int) ($profile['dob_month'] ?? 0), (int) ($choices['show_dob_year'] ?? 0) === 1 ? (int) ($profile['dob_year'] ?? 0) : 0]
            : null;
    }

    /** The largest version of an avatar there is. */
    private function avatar(int $member): ?string
    {
        foreach ($this->from->path === '' ? [] : ['o', 'h', 'l', 'm'] as $size) {
            foreach (['jpg', 'webp'] as $type) {
                $file = $this->from->file("data/avatars/{$size}/" . intdiv($member, 1000) . "/{$member}.{$type}");
                if ($file !== null && is_file($file)) {
                    return $file;
                }
            }
        }
        return null;
    }

    /**
     * A password hash the board can check, or "" when the member must choose
     * a new one: XenForo says with each which way it was made, as forums
     * that moved to it brought theirs.
     *
     * @param array<string, scalar|null> $row
     */
    private static function password(array $row): string
    {
        $data = self::stored($row['data'] ?? '');
        $hash = Value::string($data['hash'] ?? '');
        $salt = Value::string($data['salt'] ?? '');
        $scheme = strtolower((string) preg_replace('/^.*[:_\\\\]/', '', (string) ($row['scheme_class'] ?? '')));
        return match (true) {
            preg_match('/^\$(?:2[axy]|argon2id?|[HP])\$/', $hash) === 1 => $hash,
            // XenForo's first own way.
            $scheme === 'core' && in_array(Value::string($data['hashFunc'] ?? ''), ['sha256', 'sha1'], true) => LegacyPasswords::xenforo($salt, $hash),
            $scheme === 'mybb' && $salt !== '' => LegacyPasswords::mybb($salt, $hash),
            $scheme === 'ipboard' && $salt !== '' => LegacyPasswords::invision($salt, $hash),
            $scheme === 'smf' && ($data['username'] ?? '') !== '' => LegacyPasswords::smf(Value::string($data['username']), $hash),
            in_array($scheme, ['vbulletin', 'vb3'], true) && $salt !== '' => LegacyPasswords::vbulletin($salt, $hash),
            default => '',
        };
    }

    private function ownFields(): int
    {
        if (!$this->hasTable('user_field') || !$this->hasTable('user_field_value')) {
            return 0;
        }
        $titles = $this->phrases('user_field_title', 'user_field');
        $descriptions = $this->phrases('user_field_desc', 'user_field');
        $fields = [];
        $formatted = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('user_field')} ORDER BY field_id") as $number => $row) {
            $name = (string) $row['field_id'];
            // Services that are gone.
            if (in_array($name, ['aim', 'yahoo', 'icq', 'gtalk', 'msn', 'skype'], true)) {
                continue;
            }
            $this->userFields[$name] = $number + 1;
            $type = (string) $row['field_type'];
            $formatted += $type === 'bbcode' ? [$name => true] : [];
            $fields[(int) $row['display_order'] * 1000 + $number] = new ImportedField(
                oldId: $number + 1,
                title: $titles[$name] ?? ucfirst($name),
                type: match (true) {
                    in_array($type, ['select', 'radio'], true) => 'choice',
                    in_array($type, ['textarea', 'bbcode'], true) => 'textarea',
                    (string) $row['match_type'] === 'url' => 'url',
                    default => 'text',
                },
                description: $this->first ? $titles["{$name}_desc"] ?? '' : $descriptions[$name] ?? '',
                choices: in_array($type, ['select', 'radio'], true) ? Value::strings(array_values(self::stored($row['field_choices']))) : [],
                maxLength: (int) $row['max_length'],
                isRequired: (int) $row['required'] === 1,
                audience: (int) ($row['viewable_profile'] ?? 1) === 1 ? 'everyone' : 'staff',
                showInPosts: (int) ($row['viewable_message'] ?? 0) === 1,
                onlyIfUsed: in_array($name, ['facebook', 'twitter'], true),
            );
        }
        ksort($fields);
        $texts = $this->choiceTexts('user_field');
        return $this->profileFields(array_values($fields), (function () use ($texts, $formatted): Generator {
            foreach ($this->batches('user', 'user_id', 0) as $rows) {
                $batch = [];
                foreach ($this->source->select("SELECT user_id, field_id, field_value FROM {$this->table('user_field_value')} WHERE user_id IN (?)", [array_map(static fn (array $row): int => (int) $row['user_id'], $rows)]) as $row) {
                    $name = (string) $row['field_id'];
                    $value = trim((string) $row['field_value']);
                    if (isset($this->userFields[$name]) && $value !== '') {
                        $batch[] = ['member' => (int) $row['user_id'], 'field' => $this->userFields[$name], 'value' => match (true) {
                            isset($formatted[$name]) => $this->markup()->plain($value),
                            !isset($texts[$name]) => $value,
                            isset($texts[$name][$value]) => $texts[$name][$value],
                            // Several at once.
                            default => implode(', ', array_intersect_key($texts[$name], array_flip(Value::strings(array_values(self::stored($value)))))),
                        }];
                    }
                }
                yield $batch;
            }
        })(), $this->hiding(...));
    }

    /**
     * What the choices of fields say, by field and key.
     *
     * @return array<string, array<array-key, string>>
     */
    private function choiceTexts(string $table): array
    {
        $texts = [];
        foreach ($this->source->select("SELECT field_id, field_choices FROM {$this->table($table)}") as $row) {
            $choices = array_map(static fn (mixed $text): string => Value::string($text), self::stored($row['field_choices']));
            if ($choices !== []) {
                $texts[(string) $row['field_id']] = $choices;
            }
        }
        return $texts;
    }

    /** XenForo 2.2 and later: names members had before. */
    private function formerNames(): int
    {
        $count = 0;
        foreach ($this->hasTable('username_change') ? $this->batches('username_change', 'change_id', 0, "change_state = 'approved'") : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['user_id']);
                    // Some were not for everybody to know, which only a list for everybody could keep here.
                    if ($user > 0 && (int) ($row['visible'] ?? 1) === 1) {
                        $done += $this->writer->formerName($user, (string) $row['old_username'], (string) $row['new_username'], (int) $row['change_date'], $this->user((int) ($row['change_user_id'] ?? 0))) ? 1 : 0;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function ignored(): int
    {
        return $this->ignoredMembers((function (): Generator {
            foreach ($this->hasTable('user_ignored') ? $this->pairs('user_ignored', 'user_id', 'ignored_user_id', 'user_id, ignored_user_id') : [] as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['user_id'], 'ignored' => (int) $row['ignored_user_id'], 'at' => 0], $rows);
            }
        })());
    }

    private function followed(): int
    {
        $count = 0;
        foreach ($this->hasTable('user_follow') ? $this->pairs('user_follow', 'user_id', 'follow_user_id', 'user_id, follow_user_id, follow_date') : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $other] = [$this->user((int) $row['user_id']), $this->user((int) $row['follow_user_id'])];
                    $done += $user > 0 && $other > 0 && $this->writer->follow($user, $other, (int) $row['follow_date']) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function accounts(): int
    {
        // As XenForo 2 calls them, and XenForo 1.
        $table = $this->hasTable('user_connected_account') ? 'user_connected_account' : 'user_external_auth';
        if (!$this->hasTable($table)) {
            return 0;
        }
        return $this->signInAccounts((function () use ($table): Generator {
            foreach ($this->batches('user', 'user_id', 0) as $rows) {
                $joined = array_column($rows, 'register_date', 'user_id');
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'service' => (string) $row['provider'], 'subject' => (string) $row['provider_key'], 'at' => (int) ($joined[(int) $row['user_id']] ?? 0),
                ], $this->source->select("SELECT * FROM {$this->table($table)} WHERE user_id IN (?) ORDER BY user_id, provider", [array_keys($joined)]));
            }
        })());
    }

    private function nodes(): int
    {
        $this->writer->removeDefaultForums();
        $forums = array_column($this->source->select("SELECT * FROM {$this->table('forum')}"), null, 'node_id');
        $links = $this->hasTable('link_forum') ? array_column($this->source->select("SELECT node_id, link_url FROM {$this->table('link_forum')}"), 'link_url', 'node_id') : [];
        $rows = array_column($this->source->select("SELECT * FROM {$this->table('node')} ORDER BY lft, node_id"), null, 'node_id');
        $access = $this->forumAccess($rows, $forums);
        $created = 0;
        $others = [];
        $this->atomically(function () use ($rows, $forums, $links, $access, &$created, &$others): void {
            foreach ($rows as $row) {
                $oldId = (int) $row['node_id'];
                $type = match ((string) $row['node_type_id']) {
                    'Category' => 'category',
                    'Forum' => 'forum',
                    'LinkForum' => 'link',
                    default => null,
                };
                $forum = $forums[$oldId] ?? [];
                if ($type === null || ($type === 'forum' && $forum === [])) {
                    if ((string) $row['node_type_id'] !== 'Page') {
                        $others[] = (string) $row['title'];
                    }
                    continue;
                }
                $config = self::stored($forum['type_config'] ?? '');
                $this->donePrefixes[$oldId] = Value::ints($config['implemented_prefix_ids'] ?? []);
                $this->closedPrefixes[$oldId] = Value::ints($config['closed_prefix_ids'] ?? []);
                if ($this->map->get('forum', $oldId) !== null) {
                    continue;
                }
                $id = $this->writer->node(
                    oldId: $oldId,
                    type: $type,
                    title: (string) $row['title'],
                    parentId: $this->map->get('forum', (int) $row['parent_node_id']) ?? 0,
                    displayOrder: (int) $row['lft'],
                    description: trim(preg_replace('/\s+/u', ' ', self::decode(strip_tags((string) $row['description']))) ?? ''),
                    linkUrl: (string) ($links[$oldId] ?? ''),
                    allowPosting: (int) ($forum['allow_posting'] ?? 1) === 1,
                    requirePrefix: (int) ($forum['require_prefix'] ?? 0) === 1,
                    countMessages: (int) ($forum['count_messages'] ?? 1) === 1,
                    sort: match ((string) ($forum['default_sort_order'] ?? '')) {
                        'post_date' => ThreadSort::Created,
                        'title' => ThreadSort::Title,
                        'reply_count' => ThreadSort::Replies,
                        'view_count' => ThreadSort::Views,
                        default => ThreadSort::LastPost,
                    },
                );
                $mode = match ((string) ($forum['forum_type_id'] ?? '')) {
                    'article' => ForumMode::Articles,
                    'question' => ForumMode::Questions,
                    'suggestion' => ForumMode::Suggestions,
                    default => null,
                };
                if ($mode !== null) {
                    $this->writer->forumMode($id, $mode);
                }
                $this->writer->nodeAccess($id, $access[$oldId] ?? []);
                $created++;
            }
        });
        if ($others !== []) {
            $this->report->note('Neither forums, links nor pages, and left behind: ' . implode(', ', $others) . '.');
        }
        $moderated = $this->moderatorsOf($rows);
        if ($moderated !== []) {
            $this->report->note('Moderators of single forums were not carried over: give them, or a group of theirs, moderation permissions there: ' . self::forumGroups($moderated) . '.');
        }
        $this->map->preload('forum');
        return $created;
    }

    /**
     * @param array<array-key, array<string, scalar|null>> $nodes
     * @return array<string, list<string>> forum => names
     */
    private function moderatorsOf(array $nodes): array
    {
        $moderated = [];
        foreach ($this->hasTable('moderator_content') ? $this->source->select(
            "SELECT m.content_id, u.username FROM {$this->table('moderator_content')} m INNER JOIN {$this->table('user')} u ON u.user_id = m.user_id WHERE m.content_type = 'node' ORDER BY m.content_id, u.username",
        ) : [] as $row) {
            $moderated[(string) ($nodes[(int) $row['content_id']]['title'] ?? '?')][] = (string) $row['username'];
        }
        return $moderated;
    }

    /**
     * Who may do what in each forum. A group has a permission for the whole
     * forum or not; forums, on the way down to one, may give it, take it
     * back or refuse it for good, for a group or for everybody (a "private"
     * forum). Of several answers one counts, and a forum's own come before
     * those from above: a forum closed to registered members is closed to
     * all their other groups that it does not name, too.
     *
     * @param array<array-key, array<string, scalar|null>> $nodes
     * @param array<array-key, array<string, scalar|null>> $forums
     * @return array<int, array<int, ForumAccess>>
     */
    private function forumAccess(array $nodes, array $forums): array
    {
        // Asked for forums, and again for pages.
        $everywhere = $this->answers['permission_entry'] ??= $this->answers('permission_entry');
        $here = $this->answers['permission_entry_content'] ??= $this->answers('permission_entry_content');
        $held = array_any($everywhere[0] ?? [], static fn (array $may): bool => ($may['free'] ?? '') === 'allow');
        $access = [];
        $places = [];
        foreach ($nodes as $node => $row) {
            $places[(int) $node] = ['name' => (string) $row['title'], 'parent' => (int) $row['parent_node_id'], 'threads' => isset($forums[(int) $node])];
            $path = [];
            for ($at = (int) $node; $at > 0 && isset($nodes[$at]) && !in_array($at, $path, true); $at = (int) $nodes[$at]['parent_node_id']) {
                array_unshift($path, $at);
            }
            // What the members of a group may, who are all registered members as well.
            $may = static function (int $group, string $name) use ($everywhere, $here, $path): string {
                $groups = $group === self::GUESTS ? [$group] : [self::REGISTERED, $group];
                $value = 'unset';
                foreach ([0, ...$path] as $at) {
                    $answers = [$value];
                    foreach ($at === 0 ? $groups : [self::EVERYBODY, ...$groups] as $who) {
                        $answers[] = ($at === 0 ? $everywhere : $here)[$at][$who][$name] ?? 'unset';
                    }
                    $value = array_find(self::ANSWERS, static fn (string $answer): bool => in_array($answer, $answers, true)) ?? 'unset';
                    $value = match ($value) {
                        'content_allow' => 'allow',
                        'reset' => 'unset',
                        default => $value,
                    };
                }
                return $value;
            };
            $forum = $forums[(int) $node] ?? [];
            $waits = [(int) ($forum['moderate_threads'] ?? $forum['moderate_messages'] ?? 0) === 1, (int) ($forum['moderate_replies'] ?? $forum['moderate_messages'] ?? 0) === 1];
            foreach ($this->groupsHere() as $group => $board) {
                $answers = ['view' => [$may($group, 'enter'), $may($group, 'view')]];
                foreach (['read', 'others', 'start', 'reply'] as $name) {
                    $answers[$name] = [$may($group, $name)];
                }
                $does = static fn (string $name): bool => array_diff($answers[$name], ['allow']) === [];
                $approves = $may($group, 'approve') === 'allow';
                $free = !$held || $may($group, 'free') === 'allow';
                foreach ($board as $id) {
                    // Everybody is in the board's own groups, administrators too: of those, only who sees a forum is refused for good.
                    $refusing = SystemGroup::tryFrom($id) === null ? $answers : ['view' => $answers['view']];
                    $access[(int) $node][$id] = new ForumAccess(
                        view: $does('view'),
                        read: $does('view') && $does('read'),
                        others: $does('others'),
                        start: $does('start'),
                        reply: $does('reply'),
                        threadsHeld: !$approves && ($waits[0] || !$free),
                        repliesHeld: !$approves && ($waits[1] || !$free),
                        never: array_values(array_intersect_key(self::RIGHTS, array_filter($refusing, static fn (array $given): bool => in_array('deny', $given, true)))),
                    );
                }
            }
        }
        // A group's rights are those of its members, who are registered members as well.
        $own = array_values(array_filter(array_merge(...array_values($this->groupsHere())), static fn (int $id): bool => SystemGroup::tryFrom($id) === null));
        return $this->noMoreThanBefore($access, $places, array_map(static fn (int $id): array => [[$id], 1], $own));
    }

    /**
     * What a group there is here. The moderators' may be two: the board's
     * moderators, and those who were in it without being one.
     *
     * @return array<int, list<int>>
     */
    private function groupsHere(): array
    {
        $groups = [];
        foreach ($this->source->ints("SELECT user_group_id FROM {$this->table('user_group')} ORDER BY user_group_id") as $group) {
            $id = $this->map->get('group', $group);
            $groups[$group] = array_values(array_unique([...($id !== null ? [$id] : []), ...($group === self::MODERATING ? [SystemGroup::Moderator->value] : [])]));
        }
        return $groups;
    }

    /**
     * What groups may everywhere, or in single forums; what single members
     * may is in the report.
     *
     * @return array<int, array<int, array<string, string>>> forum (0: everywhere) => group => permission here => answer
     */
    private function answers(string $table): array
    {
        if (!$this->hasTable($table)) {
            return [];
        }
        $everywhere = $table === 'permission_entry';
        $names = array_map(static fn (string $permission): string => explode('.', $permission)[1], array_keys(self::PERMISSIONS));
        $answers = [];
        $single = [];
        foreach ($this->source->select("SELECT * FROM {$this->table($table)} WHERE permission_id IN (?)" . ($everywhere ? '' : " AND content_type = 'node'"), [$names]) as $row) {
            $name = self::PERMISSIONS["{$row['permission_group_id']}.{$row['permission_id']}"] ?? null;
            if ($name === null) {
                continue;
            }
            if ((int) $row['user_id'] > 0) {
                // Those of moderators are said with who moderated what.
                if ($name !== 'approve' && (string) $row['permission_value'] !== 'unset') {
                    $single[(int) $row['user_id']] = true;
                }
                continue;
            }
            $answers[$everywhere ? 0 : (int) $row['content_id']][(int) $row['user_group_id']][$name] = (string) $row['permission_value'];
        }
        $names = array_map(fn (int $member): string => $this->user($member) > 0 ? $this->writer->usernameOf($this->user($member)) : '', array_keys($single));
        $names = array_values(array_filter($names, static fn (string $name): bool => $name !== ''));
        if ($names !== []) {
            $this->report->note('Permissions single members had ' . ($everywhere ? '' : 'in single forums ') . 'were not carried over; give them to a group these members are in: ' . implode(', ', array_slice($names, 0, 20)) . (count($names) > 20 ? ' …' : '') . '.');
        }
        return $answers;
    }

    private function prefixes(): int
    {
        if (!$this->hasTable('thread_prefix')) {
            return 0;
        }
        $titles = $this->phrases('thread_prefix', 'thread_prefix');
        $nodes = [];
        foreach ($this->hasTable('forum_prefix') ? $this->source->select("SELECT node_id, prefix_id FROM {$this->table('forum_prefix')}") : [] as $row) {
            $node = $this->map->get('forum', (int) $row['node_id']);
            if ($node !== null) {
                $nodes[(int) $row['prefix_id']][] = $node;
            }
        }
        $created = 0;
        $this->atomically(function () use ($titles, $nodes, &$created): void {
            foreach ($this->source->select("SELECT * FROM {$this->table('thread_prefix')} ORDER BY materialized_order, prefix_id") as $order => $row) {
                $id = (int) $row['prefix_id'];
                $created += $this->map->get('prefix', $id) === null ? 1 : 0;
                preg_match('/(?:label--|prefix)([a-z]+)\s*$/i', (string) $row['css_class'], $m);
                $this->writer->prefix($id, $titles[$id] ?? "Prefix {$id}", self::COLORS[strtolower($m[1] ?? '')] ?? PrefixStyle::Neutral, $nodes[$id] ?? [], ($order + 1) * 10);
            }
        });
        return $created;
    }

    /** XenForo 2: what threads were asked for in some forums, which is a field of threads here. */
    private function fields(): int
    {
        if (!$this->hasTable('thread_field') || !$this->hasTable('forum_field')) {
            return 0;
        }
        $titles = $this->phrases('thread_field_title');
        $descriptions = $this->phrases('thread_field_desc');
        $nodes = [];
        foreach ($this->source->select("SELECT field_id, node_id FROM {$this->table('forum_field')} ORDER BY node_id") as $row) {
            $node = $this->map->get('forum', (int) $row['node_id']);
            if ($node !== null) {
                $nodes[(string) $row['field_id']][] = $node;
            }
        }
        $created = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('thread_field')} ORDER BY display_order, field_id") as $number => $row) {
            $name = (string) $row['field_id'];
            $type = match ((string) $row['field_type']) {
                'select', 'radio' => FieldType::Choice,
                'checkbox', 'multiselect' => FieldType::Choices,
                'stars' => FieldType::Number,
                'date' => FieldType::Date,
                default => match ((string) $row['match_type']) {
                    'number' => FieldType::Number,
                    'url' => FieldType::Url,
                    'date' => FieldType::Date,
                    default => FieldType::Text,
                },
            };
            $choices = array_map(static fn (mixed $text): string => Value::string($text), self::stored($row['field_choices']));
            $this->atomically(function () use ($name, $type, $choices, $titles, $descriptions, $nodes, $row, $number, &$created): void {
                $known = $this->writer->named('thread-field', $name);
                [$id, $options] = $known !== null ? [$known, $this->details->options($known, $choices)] : $this->details->field(
                    title: $titles[$name] ?? ucfirst($name),
                    description: $descriptions[$name] ?? '',
                    type: $type,
                    choices: $choices,
                    maxLength: (int) $row['max_length'],
                    isRequired: (int) $row['required'] === 1,
                    displayOrder: ($number + 1) * 10,
                    nodeIds: $nodes[$name] ?? [],
                );
                if ($known === null) {
                    $this->writer->name('thread-field', $name, $id);
                    $created++;
                }
                $this->threadFields[$name] = [$id, $type, $options];
            });
        }
        return $created;
    }

    private function threads(): int
    {
        $count = 0;
        foreach ($this->batches('thread', 'thread_id', $this->map->last('thread'), "discussion_type <> 'redirect'") as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['thread_id'], $rows);
            $deleted = $this->deletions('thread', $ids);
            $said = [];
            foreach ($this->threadFields === [] || !$this->hasTable('thread_field_value') ? [] : $this->source->select("SELECT * FROM {$this->table('thread_field_value')} WHERE thread_id IN (?)", [$ids]) as $row) {
                $said[(int) $row['thread_id']][(string) $row['field_id']] = (string) $row['field_value'];
            }
            $count += $this->atomically(function () use ($rows, $deleted, $said): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['thread_id'];
                    $node = $this->map->get('forum', (int) $row['node_id']);
                    if ($node === null) {
                        continue;
                    }
                    $user = $this->user((int) $row['user_id']);
                    $state = self::state((string) $row['discussion_state']);
                    $id = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: $node,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (string) $row['username'],
                        title: (string) $row['title'],
                        createdAt: (int) $row['post_date'],
                        viewCount: (int) $row['view_count'],
                        sticky: (int) $row['sticky'] === 1,
                        locked: (int) $row['discussion_open'] === 0,
                        state: $state,
                        prefixId: (int) $row['prefix_id'] > 0 ? $this->map->get('prefix', (int) $row['prefix_id']) ?? 0 : 0,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, ...$deleted[$oldId] ?? [0, (int) $row['last_post_date'], '']);
                    }
                    if (isset($said[$oldId])) {
                        $this->details->answers($id, $this->answersTo($said[$oldId]));
                    }
                    $done++;
                }
                return $done;
            });
        }
        // Where a thread was moved from, one without posts leads to it for a while.
        foreach ($this->hasTable('thread_redirect') ? $this->source->select("SELECT thread_id, redirect_key FROM {$this->table('thread_redirect')}") : [] as $row) {
            $target = preg_match('/^thread-(\d+)-/', (string) $row['redirect_key'], $m) === 1 ? $this->map->get('thread', (int) $m[1]) : null;
            if ($target !== null && $this->map->get('thread', (int) $row['thread_id']) === null) {
                $this->map->set('thread', (int) $row['thread_id'], $target);
            }
        }
        return $count;
    }

    /**
     * Who deleted something, when and why.
     *
     * @param list<int> $ids
     * @return array<int, array{int, int, string}>
     */
    private function deletions(string $type, array $ids): array
    {
        $deleted = [];
        foreach ($ids === [] || !$this->hasTable('deletion_log') ? [] : $this->source->select("SELECT * FROM {$this->table('deletion_log')} WHERE content_type = ? AND content_id IN (?)", [$type, $ids]) as $row) {
            $deleted[(int) $row['content_id']] = [$this->user((int) $row['delete_user_id']), (int) $row['delete_date'], (string) $row['delete_reason']];
        }
        return $deleted;
    }

    private static function state(string $state): string
    {
        return in_array($state, ['moderated', 'deleted'], true) ? $state : 'visible';
    }

    /**
     * What a thread said to its fields, as the board keeps it.
     *
     * @param array<string, string> $said
     * @return array<int, string|list<int>>
     */
    private function answersTo(array $said): array
    {
        $answers = [];
        foreach ($said as $name => $value) {
            [$id, $type, $options] = $this->threadFields[$name] ?? [0, FieldType::Text, []];
            $value = trim($value);
            if ($id === 0 || $value === '') {
                continue;
            }
            $answer = match ($type) {
                FieldType::Choice => array_values(array_intersect_key($options, [$value => true])),
                FieldType::Choices => array_values(array_intersect_key($options, array_flip(Value::strings(array_values(self::stored($value)))))),
                FieldType::Number => FieldInput::number($value) ?? '',
                FieldType::Date => FieldInput::date($value) ?? '',
                FieldType::Url => filter_var($value, FILTER_VALIDATE_URL) !== false ? $value : '',
                FieldType::Text => mb_substr($this->markup()->plain($value), 0, 500),
            };
            if ($answer === '' || $answer === []) {
                $this->report->count('answers of threads their field cannot hold');
                continue;
            }
            $answers[$id] = $answer;
        }
        return $answers;
    }

    private function tags(): int
    {
        if (!$this->hasTable('tag') || !$this->hasTable('tag_content')) {
            return 0;
        }
        $tags = $this->source->select("SELECT * FROM {$this->table('tag')}");
        $names = array_column($tags, 'tag', 'tag_id');
        $count = 0;
        foreach ($this->batches('tag_content', 'tag_content_id', 0, "content_type = 'thread'") as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['content_id'], $rows));
            $count += $this->atomically(function () use ($rows, $names, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $threads[(int) $row['content_id']] ?? null;
                    $done += $thread !== null ? $this->writer->tags($thread, $this->user((int) $row['add_user_id']), [(string) ($names[(int) $row['tag_id']] ?? '')], (int) $row['add_date']) : 0;
                }
                return $done;
            });
        }
        // Their names in addresses.
        $this->atomically(function () use ($tags): int {
            foreach ($tags as $row) {
                [$name, $tag] = [mb_strtolower((string) ($row['tag_url'] ?? '')), $this->writer->tagId((string) $row['tag'])];
                if ($tag !== null && $name !== '' && mb_strlen($name) <= 150) {
                    $this->writer->name('tag', $name, $tag);
                }
            }
            return count($tags);
        });
        return $count;
    }

    private function attachments(): int
    {
        if (!$this->hasTable('attachment') || !$this->hasTable('attachment_data')) {
            return 0;
        }
        $condition = "content_type IN ('post', 'conversation_message') AND unassociated = 0";
        if ((int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attachment')} WHERE {$condition}") === 0) {
            return 0;
        }
        if ($this->from->path === '') {
            $this->report->warn("Attachments were not imported: give the old forum's directory (--path) to bring them over.");
            return 0;
        }
        $count = 0;
        foreach ($this->batches('attachment', 'attachment_id', $this->map->last('attachment'), $condition, [], 100) as $rows) {
            $files = array_column($this->source->select("SELECT * FROM {$this->table('attachment_data')} WHERE data_id IN (?)", [array_map(static fn (array $row): int => (int) $row['data_id'], $rows)]), null, 'data_id');
            foreach ($rows as $row) {
                $file = $files[(int) $row['data_id']] ?? null;
                if ($file === null) {
                    $this->report->count('attachment files missing');
                    continue;
                }
                $id = $this->writer->attachment(
                    oldId: (int) $row['attachment_id'],
                    path: (string) $this->storedFile($file),
                    filename: (string) $file['filename'],
                    userId: $this->user((int) $file['user_id']),
                    key: self::fileKey((string) $row['content_type'], (int) $row['content_id']),
                    createdAt: (int) $row['attach_date'],
                    downloads: (int) $row['view_count'],
                );
                $count += $id !== null ? 1 : 0;
            }
        }
        return $count;
    }

    private static function fileKey(string $type, int $id): string
    {
        return 'import:xenforo:' . ($type === 'post' ? 'post' : 'message') . "-{$id}";
    }

    /**
     * Where a file lies: named after its number and hash, a thousand to a directory.
     *
     * @param array<string, scalar|null> $data
     */
    private function storedFile(array $data): ?string
    {
        $id = (int) $data['data_id'];
        foreach (array_filter([(string) ($data['file_key'] ?? ''), (string) ($data['file_hash'] ?? '')], static fn (string $hash): bool => preg_match('/^[\w-]+$/', $hash) === 1) as $hash) {
            $file = $this->from->file('internal_data/attachments/' . intdiv($id, 1000) . "/{$id}-{$hash}.data");
            if ($file !== null && is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    private function posts(): int
    {
        $count = 0;
        foreach ($this->batches('post', 'post_id', $this->map->last('post')) as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['thread_id'], $rows));
            $deleted = $this->deletions('post', array_values(array_map(static fn (array $row): int => (int) $row['post_id'], array_filter($rows, static fn (array $row): bool => $row['message_state'] === 'deleted'))));
            $addresses = $this->addresses($rows);
            $count += $this->atomically(function () use ($rows, $threads, $deleted, $addresses): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['post_id'];
                    $thread = $threads[(int) $row['thread_id']] ?? null;
                    if ($thread === null) {
                        continue;
                    }
                    $user = $this->user((int) $row['user_id']);
                    $state = self::state((string) $row['message_state']);
                    $edits = (int) ($row['edit_count'] ?? 0);
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (string) $row['username'],
                        createdAt: (int) $row['post_date'],
                        message: $this->markup()->markdown((string) $row['message']),
                        attachments: (int) $row['attach_count'] > 0 ? $this->writer->pendingAttachments(self::fileKey('post', $oldId)) : [],
                        state: $state,
                        editCount: $edits,
                        lastEditAt: (int) ($row['last_edit_date'] ?? 0),
                        lastEditUserId: $edits > 0 ? $this->user((int) ($row['last_edit_user_id'] ?? 0)) : 0,
                        ip: $addresses[(int) $row['ip_id']] ?? '',
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('post', $id, ...$deleted[$oldId] ?? [0, (int) $row['post_date'], '']);
                    }
                    if (trim((string) ($row['warning_message'] ?? '')) !== '') {
                        $this->details->publicNote($id, (string) $row['warning_message']);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * The IP addresses some content came from, which XenForo keeps in a table of their own.
     *
     * @param list<array<string, scalar|null>> $rows with ip_id
     * @return array<int, string>
     */
    private function addresses(array $rows): array
    {
        $ids = array_values(array_filter(array_unique(array_map(static fn (array $row): int => (int) ($row['ip_id'] ?? 0), $rows))));
        $addresses = [];
        foreach ($ids === [] || !$this->hasTable('ip') ? [] : $this->source->select("SELECT ip_id, ip FROM {$this->table('ip')} WHERE ip_id IN (?)", [$ids]) as $row) {
            $packed = (string) $row['ip'];
            $address = in_array(strlen($packed), [4, 16], true) ? inet_ntop($packed) : false;
            $addresses[(int) $row['ip_id']] = $address !== false ? $address : '';
        }
        return $addresses;
    }

    /**
     * What posts said before each edit. XenForo writes down the text an edit
     * replaced, by whom and when; who had written that, and since when, says
     * the edit before.
     */
    private function revisions(): int
    {
        if (!$this->hasTable('edit_history')) {
            return 0;
        }
        $count = 0;
        // Whose text a post had, and since when, after the last edit seen: a page may end within a post's edits.
        $current = [];
        foreach ($this->pairs('edit_history', 'content_id', 'edit_history_id', '*', 250, "content_type = 'post'") as $rows) {
            $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['content_id'], $rows)));
            $posts = $this->map->many('post', $ids);
            $written = array_column($this->source->select("SELECT post_id, user_id, username, post_date FROM {$this->table('post')} WHERE post_id IN (?)", [$ids]), null, 'post_id');
            $current = array_intersect_key($current, array_flip($ids));
            $count += $this->atomically(function () use ($rows, $posts, $written, &$current): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldPost = (int) $row['content_id'];
                    $post = $posts[$oldPost] ?? null;
                    $first = $written[$oldPost] ?? null;
                    if ($post === null || $first === null) {
                        continue;
                    }
                    [$author, $name, $since] = $current[$oldPost] ?? [(int) $first['user_id'], (string) $first['username'], (int) $first['post_date']];
                    $at = (int) $row['edit_date'];
                    $current[$oldPost] = [(int) $row['edit_user_id'], '', $at];
                    if ($this->map->get('revision', (int) $row['edit_history_id']) !== null) {
                        continue;
                    }
                    $user = $this->user($author);
                    $this->map->set('revision', (int) $row['edit_history_id'], $this->details->revision(
                        $post,
                        $this->markup()->markdown((string) $row['old_text']),
                        $user,
                        $user > 0 ? $this->writer->usernameOf($user) : ($name !== '' ? $name : ModerationWriter::FORMER),
                        $since,
                        $at,
                    ));
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /** XenForo 2.2 and later: articles, questions with their solution, and suggestions with their votes. */
    private function kinds(): int
    {
        $count = 0;
        $solutions = $this->hasTable('thread_question');
        $votes = $this->hasTable('content_vote');
        foreach ($this->batches('thread', 'thread_id', 0, "discussion_type IN ('article', 'question', 'suggestion')") as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['thread_id'], $rows);
            $solved = $solutions ? array_column($this->source->select("SELECT thread_id, solution_post_id FROM {$this->table('thread_question')} WHERE thread_id IN (?)", [$ids]), 'solution_post_id', 'thread_id') : [];
            $supporters = $votes ? $this->supporters('thread', $ids) : [];
            $threads = $this->map->many('thread', $ids);
            $count += $this->atomically(function () use ($rows, $solved, $supporters, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['thread_id'];
                    $thread = $threads[$oldId] ?? null;
                    if ($thread === null) {
                        continue;
                    }
                    [$forum, $prefix] = [(int) $row['node_id'], (int) $row['prefix_id']];
                    match ((string) $row['discussion_type']) {
                        'article' => $this->details->article($thread),
                        'question' => $this->writer->question($thread, $this->map->get('post', (int) ($solved[$oldId] ?? 0)) ?? 0),
                        // What became of a suggestion, its prefix says.
                        default => $this->writer->suggestion($thread, match (true) {
                            in_array($prefix, $this->donePrefixes[$forum] ?? [], true) => SuggestionStatus::Done,
                            in_array($prefix, $this->closedPrefixes[$forum] ?? [], true) => SuggestionStatus::Declined,
                            default => SuggestionStatus::Open,
                        }, $supporters[$oldId] ?? []),
                    };
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Who voted for some content, and when; votes against it have no place here.
     *
     * @param list<int> $ids
     * @return array<int, array<int, int>> content => member here => when
     */
    private function supporters(string $type, array $ids): array
    {
        $votes = [];
        foreach ($this->source->select("SELECT content_id, vote_user_id, score, vote_date FROM {$this->table('content_vote')} WHERE content_type = ? AND content_id IN (?)", [$type, $ids]) as $row) {
            $user = $this->user((int) $row['vote_user_id']);
            if ((int) $row['score'] < 0) {
                $this->report->count('votes against something, left out');
            } elseif ($user > 0) {
                $votes[(int) $row['content_id']][$user] = (int) $row['vote_date'];
            }
        }
        return $votes;
    }

    /** Votes for replies to questions, which are helpful ones here. */
    private function votes(): int
    {
        if (!$this->hasTable('content_vote')) {
            return 0;
        }
        $count = 0;
        $last = 0;
        while (true) {
            $ids = $this->source->ints("SELECT DISTINCT content_id FROM {$this->table('content_vote')} WHERE content_type = 'post' AND content_id > ? ORDER BY content_id LIMIT 500", [$last]);
            if ($ids === []) {
                return $count;
            }
            $last = $ids[count($ids) - 1];
            $posts = $this->map->many('post', $ids);
            $votes = $this->supporters('post', $ids);
            $count += $this->atomically(function () use ($posts, $votes): int {
                $done = 0;
                foreach ($votes as $oldId => $of) {
                    $done += isset($posts[$oldId]) ? $this->details->helpful($posts[$oldId], $of) : 0;
                }
                return $done;
            });
        }
    }

    private function polls(): int
    {
        $count = 0;
        foreach ($this->hasTable('poll') ? $this->batches('poll', 'poll_id', 0, "content_type = 'thread'") : [] as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['poll_id'], $rows);
            $answers = [];
            foreach ($this->source->select("SELECT poll_response_id, poll_id, response FROM {$this->table('poll_response')} WHERE poll_id IN (?) ORDER BY poll_response_id", [$ids]) as $row) {
                $answers[(int) $row['poll_id']][(int) $row['poll_response_id']] = (string) $row['response'];
            }
            $given = [];
            foreach ($this->source->select("SELECT poll_id, poll_response_id, user_id, vote_date FROM {$this->table('poll_vote')} WHERE poll_id IN (?)", [$ids]) as $row) {
                $given[(int) $row['poll_id']][] = $row;
            }
            $count += $this->atomically(function () use ($rows, $answers, $given): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $this->map->get('thread', (int) $row['content_id']);
                    $options = $answers[(int) $row['poll_id']] ?? [];
                    if ($thread === null || $options === []) {
                        continue;
                    }
                    $places = array_flip(array_keys($options));
                    $votes = [];
                    foreach ($given[(int) $row['poll_id']] ?? [] as $vote) {
                        $user = $this->user((int) $vote['user_id']);
                        if ($user > 0 && isset($places[(int) $vote['poll_response_id']])) {
                            $votes[] = ['user' => $user, 'option' => $places[(int) $vote['poll_response_id']], 'at' => (int) $vote['vote_date']];
                        }
                    }
                    $this->writer->poll(
                        threadId: $thread,
                        question: (string) $row['question'],
                        options: array_values($options),
                        votes: $votes,
                        // 0: as many as one likes; before XenForo 1.5, only whether more than one.
                        maxChoices: isset($row['max_votes']) ? (int) $row['max_votes'] : ((int) ($row['multiple'] ?? 0) === 1 ? 0 : 1),
                        changeVote: (int) ($row['change_vote'] ?? 0) === 1,
                        closeAt: (int) $row['close_date'],
                        createdAt: $votes === [] ? $this->writer->now() : min(array_column($votes, 'at')),
                        results: (int) ($row['view_results_unvoted'] ?? 1) === 1 ? PollResults::Always : PollResults::AfterVote,
                    );
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Reactions of XenForo 2.1 and later, likes before. */
    private function reactions(): int
    {
        $table = $this->hasTable('reaction_content') ? 'reaction_content' : 'liked_content';
        if (!$this->hasTable($table)) {
            return 0;
        }
        [$id, $by, $at] = $table === 'reaction_content' ? ['reaction_content_id', 'reaction_user_id', 'reaction_date'] : ['like_id', 'like_user_id', 'like_date'];
        $this->leave("SELECT COUNT(*) FROM {$this->table($table)} WHERE content_type <> 'post'", 'reactions to other things than posts, left behind');
        $kinds = $table === 'reaction_content' ? $this->reactionKinds() : [];
        $like = $this->writer->likeReaction();
        $count = 0;
        foreach ($this->batches($table, $id, 0, "content_type = 'post'") as $rows) {
            $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['content_id'], $rows));
            $count += $this->atomically(function () use ($rows, $posts, $kinds, $like, $by, $at): int {
                $done = 0;
                foreach ($rows as $row) {
                    $kind = (int) ($row['reaction_id'] ?? 0);
                    $reaction = $kind === 0 ? $like : ($kinds[$kind][0] ?? null);
                    if ($reaction === null) {
                        $this->report->count('reactions "' . ($kinds[$kind][1] ?? $kind) . '" the board does not have');
                        continue;
                    }
                    [$post, $user] = [$posts[(int) $row['content_id']] ?? null, $this->user((int) $row[$by])];
                    $done += $post !== null && $user > 0 && $this->writer->reaction($post, $user, $reaction, (int) $row[$at]) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * What stands for XenForo's reactions here: the one with the same emoji, or of the same name.
     *
     * @return array<int, array{?int, string}> reaction here, and its name there
     */
    private function reactionKinds(): array
    {
        $titles = $this->phrases('reaction_title');
        $kinds = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('reaction')} ORDER BY reaction_id") as $row) {
            $id = (int) $row['reaction_id'];
            $title = $titles[$id] ?? (string) $id;
            $emoji = MarkdownWriter::emoji((string) ($row['emoji_shortname'] ?? '')) ?? self::REACTIONS[$id] ?? '';
            $kinds[$id] = [$id === 1 ? $this->writer->likeReaction() : (($emoji !== '' ? $this->writer->reactionByEmoji($emoji) : null) ?? $this->writer->reactionByName($title)), $title];
        }
        return $kinds;
    }

    private function conversations(): int
    {
        if (!$this->hasTable('conversation_master')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('conversation_master', 'conversation_id', $this->map->last('conversation'), '1 = 1', [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['conversation_id'], $rows);
            $messages = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('conversation_message')} WHERE conversation_id IN (?) ORDER BY message_date, message_id", [$ids]) as $row) {
                $messages[(int) $row['conversation_id']][] = $row;
            }
            $addresses = $this->addresses(array_merge(...array_values($messages)));
            $recipients = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('conversation_recipient')} WHERE conversation_id IN (?)", [$ids]) as $row) {
                $recipients[(int) $row['conversation_id']][] = $row;
            }
            $starred = [];
            foreach ($this->hasTable('conversation_user') ? $this->source->select("SELECT conversation_id, owner_user_id FROM {$this->table('conversation_user')} WHERE is_starred = 1 AND conversation_id IN (?)", [$ids]) : [] as $row) {
                $starred[(int) $row['conversation_id']][] = $this->user((int) $row['owner_user_id']);
            }
            $count += $this->atomically(function () use ($rows, $messages, $addresses, $recipients, $starred): int {
                $done = 0;
                foreach ($rows as $row) {
                    $oldId = (int) $row['conversation_id'];
                    $written = $messages[$oldId] ?? [];
                    $last = $written === [] ? 0 : (int) $written[count($written) - 1]['message_date'];
                    $participants = [];
                    $left = [];
                    foreach ($recipients[$oldId] ?? [] as $recipient) {
                        $user = $this->user((int) $recipient['user_id']);
                        // Who left for good and wants to hear no more of it is none of them.
                        if ($user > 0 && (string) $recipient['recipient_state'] !== 'deleted_ignored') {
                            $participants[$user] = (int) $recipient['last_read_date'] >= $last;
                            $left = (string) $recipient['recipient_state'] === 'active' ? $left : [...$left, $user];
                        }
                    }
                    if ($participants === [] || count($left) === count($participants)) {
                        continue;
                    }
                    $done += $this->writer->conversation($oldId, (string) $row['title'], $participants, array_map(function (array $message) use ($addresses): array {
                        $user = $this->user((int) $message['user_id']);
                        return [
                            'user' => $user, 'username' => $user > 0 ? $this->writer->usernameOf($user) : (string) $message['username'], 'at' => (int) $message['message_date'],
                            'message' => $this->markup()->markdown((string) $message['message'], conversation: true), 'ip' => $addresses[(int) ($message['ip_id'] ?? 0)] ?? '',
                            'files' => (int) ($message['attach_count'] ?? 0) > 0 ? self::fileKey('conversation_message', (int) $message['message_id']) : '',
                        ];
                    }, $written), $left, (int) $row['conversation_open'] === 1, $starred[$oldId] ?? []) !== null ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    private function profilePosts(): int
    {
        $count = 0;
        foreach ($this->hasTable('profile_post') ? $this->batches('profile_post', 'profile_post_id', $this->map->last('profile_post'), "message_state = 'visible'") : [] as $rows) {
            $addresses = $this->addresses($rows);
            $hiding = $this->hiding(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['profile_user_id'], $rows))));
            $count += $this->atomically(function () use ($rows, $addresses, $hiding): int {
                $done = 0;
                foreach ($rows as $row) {
                    $profile = $this->user((int) $row['profile_user_id']);
                    if (isset($hiding[(int) $row['profile_user_id']])) {
                        $this->report->count('posts on profiles not everybody could see, left behind');
                    } elseif ($profile > 0) {
                        $user = $this->user((int) $row['user_id']);
                        $this->writer->profilePost(
                            (int) $row['profile_post_id'],
                            $profile,
                            $user,
                            $user > 0 ? $this->writer->usernameOf($user) : (string) $row['username'],
                            $this->markup()->markdown((string) $row['message']),
                            (int) $row['post_date'],
                            $addresses[(int) $row['ip_id']] ?? '',
                        );
                        $done++;
                    }
                }
                return $done;
            });
        }
        if ($this->hasTable('profile_post_comment')) {
            $this->leave("SELECT COUNT(*) FROM {$this->table('profile_post_comment')}" . ($this->hasColumn('profile_post_comment', 'message_state') ? " WHERE message_state = 'visible'" : ''), 'comments on profile posts, left behind');
        }
        // XenForo's own add-ons, of XenForo 2 and 1.
        foreach (['rm_resource' => 'resources of the Resource Manager', 'resource' => 'resources of the Resource Manager', 'mg_media_item' => 'files of the Media Gallery', 'xengallery_media' => 'files of the Media Gallery'] as $table => $what) {
            if ($this->hasTable($table)) {
                $this->leave("SELECT COUNT(*) FROM {$this->table($table)}", "{$what}, left behind");
            }
        }
        return $count;
    }

    private function bans(): int
    {
        if (!$this->hasTable('user_ban')) {
            return 0;
        }
        return $this->atomically(function (): int {
            $done = 0;
            foreach ($this->source->select("SELECT * FROM {$this->table('user_ban')} ORDER BY user_id") as $row) {
                $user = $this->user((int) $row['user_id']);
                $done += $user > 0 && $this->writer->ban($user, (string) $row['user_reason'], (int) $row['ban_date'], (int) $row['end_date']) ? 1 : 0;
            }
            return $done;
        });
    }

    private function replyBans(): int
    {
        if (!$this->hasTable('thread_reply_ban')) {
            return 0;
        }
        return $this->atomically(function (): int {
            $done = 0;
            foreach ($this->source->select("SELECT * FROM {$this->table('thread_reply_ban')} ORDER BY thread_id, user_id") as $row) {
                [$thread, $user] = [$this->map->get('thread', (int) $row['thread_id']), $this->user((int) $row['user_id'])];
                $done += $thread !== null && $user > 0 && $this->details->replyBan($thread, $user, $this->user((int) $row['ban_user_id']), (string) $row['reason'], (int) $row['ban_date'], (int) ($row['expiry_date'] ?? 0)) ? 1 : 0;
            }
            return $done;
        });
    }

    private function warned(): int
    {
        return $this->warnings((function (): Generator {
            foreach ($this->hasTable('warning') ? $this->batches('warning', 'warning_id', 0) : [] as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'by' => (int) $row['warning_user_id'], 'reason' => (string) $row['title'], 'at' => (int) $row['warning_date'], 'ends' => (int) $row['expiry_date'],
                    'post' => (string) $row['content_type'] === 'post' ? (int) $row['content_id'] : 0,
                    'note' => trim($this->moderation->phrase('warnings.import_points', ['software' => 'XenForo', 'points' => (int) $row['points']]) . "\n" . (string) $row['notes']),
                ], $rows);
            }
        })());
    }

    /** Reports that are open, or that somebody of the team had taken on. */
    private function reported(): int
    {
        if (!$this->hasTable('report') || !$this->hasTable('report_comment')) {
            return 0;
        }
        return $this->openReports((function (): Generator {
            foreach ($this->batches('report', 'report_id', 0, "report_state IN ('open', 'assigned')") as $rows) {
                $said = [];
                foreach ($this->source->select("SELECT * FROM {$this->table('report_comment')} WHERE report_id IN (?) ORDER BY comment_date, report_comment_id", [array_map(static fn (array $row): int => (int) $row['report_id'], $rows)]) as $row) {
                    // Comments of the team are among them; which are reports, XenForo 1 did not write down.
                    if ((int) ($row['is_report'] ?? 1) === 1 && trim((string) $row['message']) !== '') {
                        $said[(int) $row['report_id']][] = ['by' => (int) $row['user_id'], 'name' => (string) $row['username'], 'reason' => $this->markup()->plain((string) $row['message']), 'at' => (int) $row['comment_date']];
                    }
                }
                foreach ($rows as $row) {
                    $type = (string) $row['content_type'];
                    if ($type !== 'post' && $type !== 'user') {
                        $this->report->count('open reports of other things than posts and members, left out');
                        continue;
                    }
                    $info = self::stored($row['content_info'] ?? '');
                    yield [
                        $type === 'post' ? 'post' : 'member' => (int) $row['content_id'],
                        'was' => $type === 'post' ? $this->markup()->markdown(Value::string($info['message'] ?? '')) : '',
                        'reports' => $said[(int) $row['report_id']] ?? [['by' => 0, 'reason' => '', 'at' => (int) $row['first_report_date']]],
                    ];
                }
            }
        })());
    }

    /** Titles members got by their messages; they could go by trophy points or reactions as well. */
    private function titles(): int
    {
        $titles = [];
        foreach ($this->hasTable('user_title_ladder') ? $this->source->select("SELECT minimum_level, title FROM {$this->table('user_title_ladder')} ORDER BY minimum_level") : [] as $row) {
            $titles[(int) $row['minimum_level']] = (string) $row['title'];
        }
        if ($titles !== [] && ($this->options['userTitleLadderField'] ?? 'message_count') !== 'message_count') {
            $this->report->note('Titles did not go by the number of messages in XenForo, as they do here, and were not carried over: ' . implode(', ', $titles) . '.');
            return 0;
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    private function refused(): int
    {
        $names = explode("\n", Value::string(self::stored($this->options['usernameValidation'] ?? '')['disallowedNames'] ?? ''));
        return $this->registrationRules(
            array_values(array_filter(array_map(trim(...), $names), static fn (string $name): bool => $name !== '')),
            $this->hasTable('ban_email') ? array_map(strval(...), $this->source->column("SELECT banned_email FROM {$this->table('ban_email')} ORDER BY banned_email")) : [],
        );
    }

    private function watches(): int
    {
        $count = 0;
        foreach ($this->hasTable('thread_watch') ? $this->pairs('thread_watch', 'user_id', 'thread_id', 'user_id, thread_id, email_subscribe') : [] as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['thread_id'], $rows));
            $count += $this->atomically(function () use ($rows, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $thread] = [$this->user((int) $row['user_id']), $threads[(int) $row['thread_id']] ?? null];
                    if ($user > 0 && $thread !== null) {
                        $this->writer->watchThread($user, $thread, (int) $row['email_subscribe'] === 1);
                        $done++;
                    }
                }
                return $done;
            });
        }
        foreach ($this->hasTable('forum_watch') ? $this->pairs('forum_watch', 'user_id', 'node_id', '*') : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $node] = [$this->user((int) $row['user_id']), $this->map->get('forum', (int) $row['node_id'])];
                    // Watching for nothing in particular only kept a forum in a list there.
                    if ($user > 0 && $node !== null && (string) $row['notify_on'] !== '') {
                        $this->writer->watchNode($user, $node, (int) $row['send_email'] === 1, everyMessage: (string) $row['notify_on'] === 'message');
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    private function bookmarks(): int
    {
        $count = 0;
        foreach ($this->hasTable('bookmark_item') ? $this->batches('bookmark_item', 'bookmark_id', 0, "content_type IN ('post', 'thread')") : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['user_id']);
                    $kind = (string) $row['content_type'];
                    $content = $this->map->get($kind, (int) $row['content_id']);
                    if ($user > 0 && $content !== null) {
                        $kind === 'post'
                            ? $this->writer->bookmark($user, $content, (int) $row['bookmark_date'], (string) ($row['message'] ?? ''))
                            : $this->writer->bookmarkThread($user, $content, (int) $row['bookmark_date'], (string) ($row['message'] ?? ''));
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** XenForo 2.3. */
    private function featured(): int
    {
        if (!$this->hasTable('featured_content') || !$this->hasColumn('featured_content', 'feature_date')) {
            return 0;
        }
        return $this->atomically(function (): int {
            $done = 0;
            foreach ($this->source->select("SELECT * FROM {$this->table('featured_content')} WHERE content_type = 'thread' ORDER BY feature_date") as $row) {
                $thread = $this->map->get('thread', (int) $row['content_id']);
                $done += $thread !== null && $this->details->feature($thread, $this->user((int) ($row['feature_user_id'] ?? 0)), (int) $row['feature_date'], $this->markup()->plain((string) ($row['snippet'] ?? ''))) ? 1 : 0;
            }
            return $done;
        });
    }

    /** Pages of the forum's own, whose text is a template: HTML the administrators wrote. */
    private function pages(): int
    {
        if (!$this->hasTable('page') || !$this->hasTable('template')) {
            return 0;
        }
        $nodes = array_column($this->source->select("SELECT * FROM {$this->table('node')}"), null, 'node_id');
        $access = $this->forumAccess($nodes, []);
        $pages = [];
        foreach ($nodes as $id => $node) {
            if ((string) $node['node_type_id'] !== 'Page') {
                continue;
            }
            $html = (string) $this->source->scalar("SELECT template FROM {$this->table('template')} WHERE title = ? AND style_id = 0", ["_page_node.{$id}"]);
            $for = $access[(int) $id] ?? [];
            [$guests, $members] = [$for[SystemGroup::Guest->value] ?? null, $for[SystemGroup::Registered->value] ?? null];
            $pages[] = [
                'id' => (int) $id, 'slug' => (string) $node['node_name'], 'title' => (string) $node['title'],
                // Without what XenForo's templates have of their own.
                'body' => new MarkdownWriter()->write(new HtmlParser(breaks: false)->parse(preg_replace(self::TEMPLATE, '', $html) ?? $html)),
                'published' => $guests?->view === true || $members?->view === true, 'audience' => $guests?->view === true ? PageAudience::Everyone : PageAudience::Members,
            ];
        }
        return $this->ownPages($pages);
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

    private function markup(): XenforoMarkup
    {
        return $this->markup ??= new XenforoMarkup(
            fn (int $post): ?int => $this->map->get('post', $post),
            fn (int $file): ?int => $this->map->get('attachment', $file),
            function (int $member): ?string {
                $user = $this->user($member);
                return $user > 0 ? $this->writer->usernameOf($user) : null;
            },
            [...self::SMILIES, ...$this->smilies],
        );
    }
}
