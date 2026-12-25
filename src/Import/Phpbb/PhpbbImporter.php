<?php

declare(strict_types=1);

namespace Inferno\Import\Phpbb;

use Closure;
use Inferno\Forum\ForumMode;
use Inferno\Forum\SuggestionStatus;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ForumRight;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Import\Markup\S9eXmlParser;
use Inferno\Import\SerializedArray;
use Inferno\Import\Timezones;
use Inferno\Page\PageAudience;
use Inferno\User\GroupStyle;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Override;

/**
 * Imports a phpBB 3.0 to 3.3 board: groups, members (with their passwords,
 * signatures and uploaded avatars), forums and who may read and write in them, topics,
 * posts with attachments, polls, private messages, bans, watched topics and
 * forums, and bookmarks.
 *
 * Posts of phpBB 3.2 and later are stored as s9e XML and read as such;
 * older posts as BBCode tagged with the post's uid. Moved-topic shadows,
 * bots and the anonymous user are left out; guests' posts keep their name.
 */
final class PhpbbImporter extends Importer
{
    private const int ANONYMOUS = 1;
    /** Members ask to join, and a leader decides. */
    private const int GROUP_OPEN = 0;
    /** Its leaders invite. */
    private const int GROUP_CLOSED = 1;
    /** Only its members see it. */
    private const int GROUP_HIDDEN = 2;
    /** One of phpBB's own. */
    private const int GROUP_SPECIAL = 3;
    /** Members join at once. */
    private const int GROUP_FREE = 4;
    private const int USER_INACTIVE = 1;
    private const int USER_IGNORE = 2;
    private const int USER_FOUNDER = 3;
    private const int INACTIVE_MANUAL = 3;
    private const int ACL_NEVER = 0;
    private const int ACL_YES = 1;
    private const int ACL_NO = -1;
    private const int TOPIC_GLOBAL = 3;
    /** phpBB's own profile fields that still mean something, and are no part of every profile here. */
    private const array STOCK_FIELDS = [
        'phpbb_occupation' => 'Occupation', 'phpbb_interests' => 'Interests',
        'phpbb_facebook' => 'Facebook', 'phpbb_twitter' => 'X (Twitter)', 'phpbb_youtube' => 'YouTube',
    ];
    /** The types of profile fields as phpBB 3.0 numbered them. */
    private const array FIELD_TYPES = [1 => 'int', 2 => 'string', 3 => 'text', 4 => 'bool', 5 => 'dropdown', 6 => 'date'];
    /** What a group may in a forum, as far as it matters here. */
    private const array FORUM_OPTIONS = ['f_list', 'f_read', 'f_post', 'f_reply', 'f_noapprove', 'f_postcount'];
    /** The statuses of its extension "Ideas"; the last is "Invalid". */
    private const array IDEA_STATUS = [
        1 => SuggestionStatus::Open,
        2 => SuggestionStatus::InProgress,
        3 => SuggestionStatus::Done,
        4 => SuggestionStatus::Duplicate,
        5 => SuggestionStatus::Declined,
    ];

    /** @var array<string, string> */
    private array $config = [];
    private ?int $globalForum = null;
    /** The group of everybody with an account. */
    private int $registered = 0;
    /** @var array<int, true> forums where members' posts did not count */
    private array $uncounted = [];

    #[Override]
    public static function key(): string
    {
        return 'phpbb';
    }

    #[Override]
    public static function title(): string
    {
        return 'phpBB 3.0 to 3.3';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'phpbb_';
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['config', 'users', 'groups', 'user_group', 'forums', 'topics', 'posts']);
        if ($missing !== []) {
            return $missing;
        }
        foreach ($this->source->select("SELECT config_name, config_value FROM {$this->table('config')}") as $row) {
            $this->config[(string) $row['config_name']] = (string) $row['config_value'];
        }
        $version = $this->config['version'] ?? '';
        return preg_match('/^3\.[0-3]\./', $version) === 1 ? [] : ["This is phpBB \"{$version}\"; the importer reads phpBB 3.0 to 3.3."];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->groups(...),
            'Smilies' => $this->ownSmilies(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Ignored members' => $this->foes(...),
            'Sign-in accounts' => $this->accounts(...),
            'Group leaders and requests' => $this->leaders(...),
            'Forums' => $this->forums(...),
            'Threads' => $this->threads(...),
            'Attachments' => $this->attachments(...),
            'Posts' => $this->posts(...),
            'Polls' => $this->polls(...),
            'Thanks' => $this->thanks(...),
            'Suggestions' => $this->ideas(...),
            'Conversations' => $this->conversations(...),
            'Bans' => $this->bans(...),
            'Warnings and notes' => $this->warningsAndNotes(...),
            'Open reports' => $this->reported(...),
            'Rank titles' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Pages' => $this->pages(...),
            'Watched threads and forums' => $this->watches(...),
            'Bookmarks' => $this->bookmarks(...),
        ];
    }

    /** Smilies of the board's own; those phpBB comes with are emoji here. */
    private function ownSmilies(): int
    {
        if (!$this->hasTable('smilies')) {
            return 0;
        }
        $directory = self::relative($this->config['smilies_path'] ?? '') ?? 'images/smilies';
        return $this->importSmilies(array_map(fn (array $row): array => [
            'id' => (int) $row['smiley_id'],
            'codes' => [self::decode($row['code'])],
            'picture' => (string) $row['smiley_url'],
            'path' => $this->from->file($directory . '/' . (self::relative((string) $row['smiley_url']) ?? '')),
            'name' => self::decode($row['emotion']),
            'order' => (int) $row['smiley_order'],
        ], $this->source->select("SELECT * FROM {$this->table('smilies')} ORDER BY smiley_order, smiley_id")));
    }

    private function groups(): int
    {
        $created = 0;
        $staff = $this->staffGroups();
        foreach ($this->source->select("SELECT * FROM {$this->table('groups')} ORDER BY group_id") as $row) {
            $id = (int) $row['group_id'];
            $name = (string) $row['group_name'];
            $type = (int) $row['group_type'];
            $system = $type !== self::GROUP_SPECIAL ? null : match ($name) {
                'ADMINISTRATORS' => SystemGroup::Administrator,
                'GLOBAL_MODERATORS' => SystemGroup::Moderator,
                'REGISTERED', 'REGISTERED_COPPA', 'NEWLY_REGISTERED' => SystemGroup::Registered,
                'GUESTS' => SystemGroup::Guest,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                $this->registered = $name === 'REGISTERED' ? $id : $this->registered;
            } elseif ($name !== 'BOTS' && $this->map->get('group', $id) === null) {
                $title = self::decode($name);
                $this->writer->group(
                    $id,
                    $title,
                    // phpBB keeps the colour of members' names as hex digits without the "#".
                    GroupStyle::fromColor('#' . (string) ($row['group_colour'] ?? '')),
                    isset($staff[$id]) ? GroupAccess::Internal : match ($type) {
                        self::GROUP_OPEN => GroupAccess::Request,
                        self::GROUP_CLOSED => GroupAccess::Invite,
                        self::GROUP_HIDDEN => GroupAccess::Private,
                        self::GROUP_FREE => GroupAccess::Open,
                        default => GroupAccess::Internal,
                    },
                    $this->markdown((string) ($row['group_desc'] ?? ''), (string) ($row['group_desc_uid'] ?? '')),
                );
                $created++;
                if (isset($staff[$id])) {
                    $this->report->note($staff[$id] === 'a'
                        ? "Members of \"{$title}\" had administrator permissions in phpBB; make them administrators here if they still should be."
                        : "Members of \"{$title}\" had moderator permissions in phpBB; give the group moderation permissions here if they still should.");
                }
            }
        }
        $this->map->preload('group');
        return $created;
    }

    /**
     * The groups with a permission to administer or to moderate anything,
     * directly or through a role.
     *
     * @return array<int, string> group => "a" (administrator) or "m" (moderator)
     */
    private function staffGroups(): array
    {
        if (!$this->hasTable('acl_groups') || !$this->hasTable('acl_options') || !$this->hasTable('acl_roles_data')) {
            return [];
        }
        $options = [];
        foreach ($this->source->select("SELECT auth_option_id, auth_option FROM {$this->table('acl_options')}") as $row) {
            if (preg_match('/^([am])_/', (string) $row['auth_option'], $m) === 1) {
                $options[(int) $row['auth_option_id']] = $m[1];
            }
        }
        if ($options === []) {
            return [];
        }
        $roles = [];
        foreach ($this->source->select("SELECT role_id, auth_option_id FROM {$this->table('acl_roles_data')} WHERE auth_setting = 1 AND auth_option_id IN (?)", [array_keys($options)]) as $row) {
            $kind = $options[(int) $row['auth_option_id']];
            $roles[(int) $row['role_id']] = min($roles[(int) $row['role_id']] ?? $kind, $kind);
        }
        $staff = [];
        foreach ($this->source->select("SELECT DISTINCT group_id, auth_option_id, auth_role_id, auth_setting FROM {$this->table('acl_groups')}") as $row) {
            $kind = match (true) {
                (int) $row['auth_role_id'] > 0 => $roles[(int) $row['auth_role_id']] ?? null,
                (int) $row['auth_setting'] === self::ACL_YES => $options[(int) $row['auth_option_id']] ?? null,
                default => null,
            };
            if ($kind !== null) {
                $staff[(int) $row['group_id']] = min($staff[(int) $row['group_id']] ?? $kind, $kind);
            }
        }
        return $staff;
    }

    private function leaders(): int
    {
        $rows = $this->source->select("SELECT group_id, user_id, group_leader, user_pending FROM {$this->table('user_group')} WHERE group_leader = 1 OR user_pending = 1 ORDER BY group_id, user_id");
        return $this->groupRoles(
            array_map(static fn (array $row): array => [(int) $row['group_id'], (int) $row['user_id']], array_values(array_filter($rows, static fn (array $row): bool => (int) $row['user_pending'] === 0))),
            array_map(static fn (array $row): array => ['group' => (int) $row['group_id'], 'user' => (int) $row['user_id']], array_values(array_filter($rows, static fn (array $row): bool => (int) $row['user_pending'] === 1))),
        );
    }

    private function members(): int
    {
        $count = 0;
        $avatarDirectory = $this->config['avatar_path'] ?? 'images/avatars/upload';
        $avatarSalt = $this->config['avatar_salt'] ?? '';
        $hasFields = $this->hasTable('profile_fields_data');
        // Ranks given to members one by one or by their group, whatever they had posted.
        $ranks = $this->hasTable('ranks') ? array_column($this->source->select("SELECT rank_id, rank_title FROM {$this->table('ranks')} WHERE rank_special = 1"), 'rank_title', 'rank_id') : [];
        foreach ($this->batches('users', 'user_id', $this->map->last('user'), 'user_type <> ?', [self::USER_IGNORE], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
            $groups = [];
            foreach ($this->source->select("SELECT user_id, group_id FROM {$this->table('user_group')} WHERE user_pending = 0 AND user_id IN (?)", [$ids]) as $row) {
                $groups[(int) $row['user_id']][] = (int) $row['group_id'];
            }
            $fields = $hasFields ? $this->websiteAndLocation($ids) : [];

            $count += $this->atomically(function () use ($rows, $groups, $fields, $ranks, $avatarDirectory, $avatarSalt): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['user_id'];
                    $mapped = array_values(array_unique(array_filter(array_map(
                        fn (int $group): ?int => $this->map->get('group', $group),
                        [...($groups[$oldId] ?? []), (int) $row['group_id']],
                    ))));
                    if ((int) $row['user_type'] === self::USER_FOUNDER) {
                        $mapped[] = SystemGroup::Administrator->value;
                    }
                    $primary = match (true) {
                        in_array(SystemGroup::Administrator->value, $mapped, true) => SystemGroup::Administrator->value,
                        in_array(SystemGroup::Moderator->value, $mapped, true) => SystemGroup::Moderator->value,
                        default => SystemGroup::Registered->value,
                    };
                    $password = self::password((string) $row['user_password']);
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $this->writer->user(
                        oldId: $oldId,
                        username: self::decode($row['username']),
                        email: (string) $row['user_email'],
                        passwordHash: $password,
                        primaryGroupId: $primary,
                        groupIds: array_values(array_diff($mapped, [SystemGroup::Guest->value])),
                        createdAt: (int) $row['user_regdate'],
                        lastActivityAt: max((int) $row['user_lastvisit'], (int) ($row['user_last_active'] ?? 0)),
                        state: (int) $row['user_type'] !== self::USER_INACTIVE ? 'valid' : ((int) $row['user_inactive_reason'] === self::INACTIVE_MANUAL ? 'disabled' : 'email_pending'),
                        signature: $this->markdown((string) $row['user_sig'], (string) $row['user_sig_bbcode_uid']),
                        website: $fields[$oldId]['website'] ?? (string) ($row['user_website'] ?? ''),
                        location: $fields[$oldId]['location'] ?? self::decode($row['user_from'] ?? ''),
                        // phpBB 3.0 kept an offset in hours ("1.00"), later versions a zone.
                        timezone: Timezones::fromOffset((string) $row['user_timezone']),
                        locale: $this->writer->locale((string) $row['user_lang']),
                        showOnline: (bool) $row['user_allow_viewonline'],
                        allowConversations: (bool) $row['user_allow_pm'],
                        customTitle: self::decode($ranks[(int) ($row['user_rank'] ?? 0)] ?? ''),
                        avatarPath: $this->avatar($row, $avatarDirectory, $avatarSalt),
                    );
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        return $count;
    }

    /**
     * Google accounts members linked (phpBB 3.1 and later). Of the other services, phpBB's own
     * (Facebook, Twitter, Bitly) have no sign-in here, and extensions decide by themselves what
     * they store of an account: it might not be its number.
     */
    private function accounts(): int
    {
        if (!$this->hasTable('oauth_accounts')) {
            return 0;
        }
        foreach ($this->source->select("SELECT LOWER(provider) AS service, COUNT(*) AS members FROM {$this->table('oauth_accounts')} WHERE LOWER(provider) <> 'google' GROUP BY LOWER(provider) ORDER BY 1") as $row) {
            $this->leaveSignIns((string) $row['service'], (int) $row['members']);
        }
        return $this->signInAccounts((function (): iterable {
            // A member has one account of each service.
            foreach ($this->batches('oauth_accounts', 'user_id', 0, "LOWER(provider) = 'google'") as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['user_id'], 'service' => 'google', 'subject' => (string) $row['oauth_provider_id'], 'at' => 0], $rows);
            }
        })());
    }

    /**
     * Website and location from phpBB 3.1+'s profile fields.
     *
     * @param list<int> $ids
     * @return array<int, array{website: string, location: string}>
     */
    private function websiteAndLocation(array $ids): array
    {
        try {
            $rows = $this->source->select("SELECT user_id, pf_phpbb_website, pf_phpbb_location FROM {$this->table('profile_fields_data')} WHERE user_id IN (?)", [$ids]);
        } catch (\Throwable) {
            return [];
        }
        $fields = [];
        foreach ($rows as $row) {
            $fields[(int) $row['user_id']] = ['website' => (string) $row['pf_phpbb_website'], 'location' => self::decode($row['pf_phpbb_location'])];
        }
        return $fields;
    }

    /**
     * The fields administrators had added to profiles, and phpBB's own that
     * are more than the address of a service that is gone (ICQ, Skype …).
     * phpBB 3.0 kept occupation and interests with the member.
     */
    private function ownFields(): int
    {
        if ($this->hasColumn('users', 'user_occ') && $this->hasColumn('users', 'user_interests')) {
            return $this->profileFields(
                [new ImportedField(1_000_001, 'Occupation', onlyIfUsed: true), new ImportedField(1_000_002, 'Interests', onlyIfUsed: true)],
                (function (): iterable {
                    foreach ($this->batches('users', 'user_id', 0, "user_occ <> '' OR user_interests <> ''") as $rows) {
                        $answers = [];
                        foreach ($rows as $row) {
                            $answers[] = ['member' => (int) $row['user_id'], 'field' => 1_000_001, 'value' => self::decode($row['user_occ'])];
                            $answers[] = ['member' => (int) $row['user_id'], 'field' => 1_000_002, 'value' => self::decode($row['user_interests'])];
                        }
                        yield $answers;
                    }
                })(),
            ) + $this->addedFields();
        }
        return $this->addedFields();
    }

    private function addedFields(): int
    {
        if ($this->missingTables(['profile_fields', 'profile_fields_data', 'profile_lang', 'profile_fields_lang']) !== []) {
            return 0;
        }
        $names = $this->inBoardLanguage('profile_lang', static fn (array $row): string => "field {$row['field_id']}");
        $options = [];
        foreach ($this->inBoardLanguage('profile_fields_lang', static fn (array $row): string => $row['field_id'] . ':' . $row['option_id']) as $row) {
            $options[(int) $row['field_id']][(int) $row['option_id']] = self::decode($row['lang_value']);
        }
        $fields = [];
        $read = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('profile_fields')} WHERE field_active = 1 ORDER BY field_order, field_id") as $row) {
            $id = (int) $row['field_id'];
            $ident = (string) $row['field_ident'];
            $stock = self::STOCK_FIELDS[$ident] ?? null;
            if ($stock === null && str_starts_with($ident, 'phpbb_')) {
                continue;
            }
            $type = is_numeric($row['field_type']) ? self::FIELD_TYPES[(int) $row['field_type']] ?? 'string' : substr((string) strrchr((string) $row['field_type'], '.'), 1);
            $choices = $options[$id] ?? [];
            ksort($choices);
            $choices = array_values($choices);
            // An account elsewhere ("https://x.com/%s") is a link to it here.
            $address = (int) ($row['field_is_contact'] ?? 0) === 1 && preg_match('~^https?://.*%s~', (string) ($row['field_contact_url'] ?? '')) === 1 ? (string) $row['field_contact_url'] : '';
            $fields[] = new ImportedField(
                oldId: $id,
                title: $stock ?? self::decode($names["field {$id}"]['lang_name'] ?? $row['field_name']),
                type: match (true) {
                    $address !== '', $type === 'url' => 'url',
                    $type === 'text' => 'textarea',
                    $type === 'dropdown', $type === 'bool' => 'choice',
                    default => 'text',
                },
                description: $stock !== null ? '' : self::decode($names["field {$id}"]['lang_explain'] ?? ''),
                choices: $choices,
                maxLength: in_array($type, ['string', 'text'], true) && $address === '' ? (int) $row['field_maxlen'] : 0,
                isRequired: (int) $row['field_required'] === 1,
                audience: (int) $row['field_hide'] === 1 || (int) $row['field_no_view'] === 1 ? 'staff' : 'everyone',
                showInPosts: (int) ($row['field_show_on_vt'] ?? 0) === 1,
                onlyIfUsed: $stock !== null,
            );
            $none = (string) $row['field_novalue'];
            $radio = (int) $row['field_length'] === 1;
            $read['pf_' . $ident] = [$id, static fn (string $stored): string => match (true) {
                $address !== '' => str_replace('%s', strtr(rawurlencode($stored), ['%2F' => '/', '%40' => '@']), $address),
                // Options are counted from 1; a box to tick shows the second of two when it is ticked.
                $type === 'dropdown' => $stored === $none ? '' : $choices[(int) $stored - 1] ?? '',
                $type === 'bool' => $choices[$radio ? (int) $stored - 1 : ((int) $stored === 1 ? 1 : -1)] ?? '',
                // "31- 1-1990", with 0 for what is not said.
                $type === 'date' => preg_match('/^\s*(\d+)-\s*(\d+)-\s*(\d+)$/', $stored, $m) === 1 && (int) $m[1] * (int) $m[2] * (int) $m[3] > 0
                    ? sprintf('%04d-%02d-%02d', (int) $m[3], (int) $m[2], (int) $m[1])
                    : '',
                $stored === $none => '',
                default => self::decode($stored),
            }];
        }
        return $this->profileFields($fields, (function () use ($read): iterable {
            foreach ($this->batches('profile_fields_data', 'user_id', 0) as $rows) {
                $answers = [];
                foreach ($rows as $row) {
                    foreach ($read as $column => [$field, $value]) {
                        $stored = trim((string) ($row[$column] ?? ''));
                        if ($stored !== '') {
                            $answers[] = ['member' => (int) $row['user_id'], 'field' => $field, 'value' => $value($stored)];
                        }
                    }
                }
                yield $answers;
            }
        })());
    }

    /**
     * Rows that exist once for each language, in the old board's own where
     * it has them.
     *
     * @param Closure(array<string, scalar|null>): string $key
     * @return array<string, array<string, scalar|null>>
     */
    private function inBoardLanguage(string $table, Closure $key): array
    {
        $language = $this->hasTable('lang') ? (int) $this->source->scalar("SELECT lang_id FROM {$this->table('lang')} WHERE lang_iso = ?", [$this->config['default_lang'] ?? 'en']) : 0;
        $rows = [];
        foreach ($this->source->select("SELECT * FROM {$this->table($table)} ORDER BY lang_id") as $row) {
            if (!isset($rows[$key($row)]) || (int) $row['lang_id'] === $language) {
                $rows[$key($row)] = $row;
            }
        }
        return $rows;
    }

    /** Members on others' list of foes. Friends mean little in phpBB, and following somebody here brings alerts. */
    private function foes(): int
    {
        if (!$this->hasTable('zebra')) {
            return 0;
        }
        return $this->ignoredMembers((function (): iterable {
            foreach ($this->pairs('zebra', 'user_id', 'zebra_id', 'user_id, zebra_id', condition: 'foe = 1') as $rows) {
                yield array_map(static fn (array $row): array => ['member' => (int) $row['user_id'], 'ignored' => (int) $row['zebra_id'], 'at' => 0], $rows);
            }
        })());
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function avatar(array $row, string $directory, string $salt): ?string
    {
        $type = (string) $row['user_avatar_type'];
        $avatar = (string) $row['user_avatar'];
        if ($avatar === '' || $salt === '' || !in_array($type, ['avatar.driver.upload', '1'], true)) {
            return null;
        }
        // phpBB keeps uploads as "<salt>_<user id>.<extension>"; user_avatar names the extension.
        $extension = strtolower(pathinfo($avatar, PATHINFO_EXTENSION));
        return preg_match('/^[a-z]{3,4}$/', $extension) === 1 ? $this->from->file($directory . '/' . $salt . '_' . (int) $row['user_id'] . '.' . $extension) : null;
    }

    /** A password hash the board can check, or "" when the member must choose a new one. */
    private static function password(string $hash): string
    {
        return LegacyPasswords::forPhpbb($hash);
    }

    private function forums(): int
    {
        $this->writer->removeDefaultForums();
        $rows = $this->source->select("SELECT * FROM {$this->table('forums')} ORDER BY left_id, forum_id");
        $places = [];
        foreach ($rows as $row) {
            $places[(int) $row['forum_id']] = ['name' => self::decode($row['forum_name']), 'parent' => (int) $row['parent_id'], 'threads' => (int) $row['forum_type'] === 1];
        }
        $access = $this->noMoreThanBefore($this->forumAccess(), $places, array_map(
            // Everybody in one of the groups is a registered user, too; only a Never takes something from them.
            static fn (int $group): array => [[SystemGroup::Registered->value, $group], 1],
            array_values(array_filter(
                $this->map->many('group', $this->source->ints("SELECT group_id FROM {$this->table('groups')}")),
                static fn (int $group): bool => SystemGroup::tryFrom($group) === null,
            )),
        ));
        $created = 0;
        $this->atomically(function () use ($rows, $access, &$created): void {
            foreach ($rows as $row) {
                $oldId = (int) $row['forum_id'];
                if ($this->map->get('forum', $oldId) !== null) {
                    continue;
                }
                $id = $this->writer->node(
                    oldId: $oldId,
                    type: match ((int) $row['forum_type']) {
                        0 => 'category',
                        2 => 'link',
                        default => 'forum',
                    },
                    title: self::decode($row['forum_name']),
                    parentId: (int) $row['parent_id'] > 0 ? ($this->map->get('forum', (int) $row['parent_id']) ?? 0) : 0,
                    displayOrder: (int) $row['left_id'],
                    description: $this->plain((string) $row['forum_desc'], (string) $row['forum_desc_uid']),
                    linkUrl: (string) $row['forum_link'],
                    allowPosting: (int) $row['forum_status'] !== 1,
                    rules: $this->rules($row),
                    countMessages: !isset($this->uncounted[$oldId]),
                );
                if (isset($access[$oldId])) {
                    $this->writer->nodeAccess($id, $access[$oldId]);
                }
                $created++;
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    /**
     * Who may see each forum (f_list), read it (f_read), start topics
     * (f_post) and reply (f_reply), and whose posts waited for approval (no
     * f_noapprove), from phpBB's group permissions: Yes there (directly or
     * through a role) and Never nowhere. Groups without a setting may not, as
     * in phpBB (No). Permissions of single members are not carried over.
     *
     * @return array<int, array<int, ForumAccess>> forum => board group => what it may
     */
    private function forumAccess(): array
    {
        if (!$this->hasTable('acl_groups') || !$this->hasTable('acl_options') || !$this->hasTable('acl_roles_data')) {
            return [];
        }
        $options = [];
        foreach ($this->source->select("SELECT auth_option_id, auth_option FROM {$this->table('acl_options')} WHERE auth_option IN (?)", [self::FORUM_OPTIONS]) as $row) {
            $options[(int) $row['auth_option_id']] = (string) $row['auth_option'];
        }
        if ($options === []) {
            return [];
        }
        $roles = [];
        foreach ($this->source->select("SELECT role_id, auth_option_id, auth_setting FROM {$this->table('acl_roles_data')} WHERE auth_option_id IN (?)", [array_keys($options)]) as $row) {
            $roles[(int) $row['role_id']][$options[(int) $row['auth_option_id']]] = (int) $row['auth_setting'];
        }
        $settings = [];
        foreach ($this->source->select("SELECT group_id, forum_id, auth_option_id, auth_role_id, auth_setting FROM {$this->table('acl_groups')} WHERE forum_id > 0") as $row) {
            $forum = (int) $row['forum_id'];
            $group = (int) $row['group_id'];
            if ((int) $row['auth_role_id'] > 0) {
                foreach ($options as $option) {
                    // A role without the option says No.
                    $settings[$forum][$group][$option][] = $roles[(int) $row['auth_role_id']][$option] ?? self::ACL_NO;
                }
            } elseif (isset($options[(int) $row['auth_option_id']])) {
                $settings[$forum][$group][$options[(int) $row['auth_option_id']]][] = (int) $row['auth_setting'];
            }
        }
        if ($this->hasTable('acl_users') && (int) ($this->source->scalar("SELECT COUNT(*) FROM {$this->table('acl_users')} WHERE forum_id > 0") ?? 0) > 0) {
            $this->report->note('Forum permissions given to single members in phpBB were not carried over: give them to a group.');
        }

        $boardGroups = array_unique(array_values($this->map->many('group', array_map(intval(...), $this->source->column("SELECT group_id FROM {$this->table('groups')}")))));
        $counted = [];
        $writers = [];
        $access = [];
        foreach (array_map(intval(...), $this->source->column("SELECT forum_id FROM {$this->table('forums')}")) as $forum) {
            foreach ($boardGroups as $boardGroup) {
                $access[$forum][$boardGroup] = ForumAccess::none();
            }
            foreach ($settings[$forum] ?? [] as $group => $values) {
                $boardGroup = $this->map->get('group', $group);
                if ($boardGroup === null) {
                    continue;
                }
                // Several phpBB groups can become one of the board's (all members' groups → Registered): any may.
                $never = static fn (int $of, string $option): bool => in_array(self::ACL_NEVER, $settings[$forum][$of][$option] ?? [], true);
                // What everybody with an account is refused, no other group gives.
                $may = fn (string $option): bool => self::granted($values[$option] ?? []) && ($boardGroup === SystemGroup::Guest->value || !$never($this->registered, $option));
                // A board that never had the option (it came with phpBB 3.0) held nothing back.
                $held = in_array('f_noapprove', $options, true) && !$may('f_noapprove');
                $counted[$forum][$boardGroup] = ($counted[$forum][$boardGroup] ?? false) || $may('f_postcount');
                if ($may('f_post') || $may('f_reply')) {
                    $writers[$forum][$boardGroup] = true;
                }
                $access[$forum][$boardGroup] = new ForumAccess(
                    view: $may('f_list'),
                    read: $may('f_read'),
                    start: $may('f_post'),
                    reply: $may('f_reply'),
                    threadsHeld: $held,
                    repliesHeld: $held,
                    // Everybody is in the board's own groups, administrators too; those refuse nothing for good.
                    never: SystemGroup::tryFrom($boardGroup) !== null ? [] : array_values(array_filter(
                        ['f_list' => ForumRight::View, 'f_read' => ForumRight::Read, 'f_post' => ForumRight::Start, 'f_reply' => ForumRight::Reply],
                        static fn (string $option): bool => $never($group, $option),
                        ARRAY_FILTER_USE_KEY,
                    )),
                )->with($access[$forum][$boardGroup] ?? null);
            }
        }
        if (in_array('f_postcount', $options, true)) {
            // phpBB counts a post or not by who wrote it, the board by where: as for the registered members where they may write.
            foreach ($writers as $forum => $groups) {
                $counts = array_intersect_key($counted[$forum], isset($groups[SystemGroup::Registered->value]) ? [SystemGroup::Registered->value => true] : $groups);
                if (!in_array(true, $counts, true)) {
                    $this->uncounted[$forum] = true;
                }
            }
        }
        return $access;
    }

    /**
     * Yes from at least one setting or role, and Never from none.
     *
     * @param list<int> $settings
     */
    private static function granted(array $settings): bool
    {
        return in_array(self::ACL_YES, $settings, true) && !in_array(self::ACL_NEVER, $settings, true);
    }

    private function threads(): int
    {
        $count = 0;
        foreach ($this->batches('topics', 'topic_id', $this->map->last('thread'), 'topic_moved_id = 0 AND topic_status <> 2') as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $node = (int) $row['forum_id'] === 0 ? $this->globalAnnouncements() : $this->map->get('forum', (int) $row['forum_id']);
                    if ($node === null) {
                        continue;
                    }
                    $user = $this->user((int) $row['topic_poster']);
                    $state = self::state((int) ($row['topic_visibility'] ?? $row['topic_approved'] ?? 1));
                    // Stickies and announcements whose time limit passed are ordinary topics in phpBB.
                    $limit = (int) ($row['topic_time_limit'] ?? 0);
                    $endsAt = $limit > 0 ? (int) $row['topic_time'] + $limit : 0;
                    $expired = $endsAt !== 0 && $endsAt <= $this->writer->now();
                    $id = $this->writer->thread(
                        oldId: (int) $row['topic_id'],
                        nodeId: $node,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : self::decode($row['topic_first_poster_name']),
                        title: self::decode($row['topic_title']),
                        createdAt: (int) $row['topic_time'],
                        viewCount: (int) $row['topic_views'],
                        sticky: (int) $row['topic_type'] > 0 && !$expired,
                        locked: (int) $row['topic_status'] === 1,
                        state: $state,
                        stickyUntil: $endsAt,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, $this->user((int) ($row['topic_delete_user'] ?? 0)), (int) ($row['topic_delete_time'] ?? 0), self::decode($row['topic_delete_reason'] ?? ''));
                    }
                    // Global announcements show in every forum; phpBB's time limit ends them.
                    if ((int) $row['topic_type'] === self::TOPIC_GLOBAL || (int) $row['forum_id'] === 0) {
                        $this->writer->announce($id, 0, (int) $row['topic_time'], $endsAt);
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Where phpBB 3.0's global announcements (topics of no forum) live: the first forum, announced in all of them. */
    private function globalAnnouncements(): ?int
    {
        if ($this->globalForum === null) {
            $first = $this->source->scalar("SELECT forum_id FROM {$this->table('forums')} WHERE forum_type = 1 ORDER BY left_id LIMIT 1");
            $this->globalForum = $first !== null ? ($this->map->get('forum', (int) $first) ?? 0) : 0;
            if ($this->globalForum > 0) {
                $this->report->note('Global announcements of phpBB 3.0 now belong to the first forum and are announced in all forums.');
            }
        }
        return $this->globalForum > 0 ? $this->globalForum : null;
    }

    private function attachments(): int
    {
        if (!$this->hasTable('attachments') || (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('attachments')}") === 0) {
            return 0;
        }
        if ($this->from->path === '') {
            $this->report->warn("Attachments were not imported: give the old board's directory (--path) to bring them over.");
            return 0;
        }
        $directory = $this->config['upload_path'] ?? 'files';
        $count = 0;
        foreach ($this->batches('attachments', 'attach_id', $this->map->last('attachment'), 'is_orphan = 0', [], 100) as $rows) {
            foreach ($rows as $row) {
                $id = $this->writer->attachment(
                    oldId: (int) $row['attach_id'],
                    path: (string) $this->from->file($directory . '/' . basename((string) $row['physical_filename'])),
                    filename: self::decode($row['real_filename']),
                    userId: $this->user((int) $row['poster_id']),
                    key: self::fileKey((int) $row['post_msg_id'], (bool) $row['in_message']),
                    createdAt: (int) $row['filetime'],
                    downloads: (int) $row['download_count'],
                );
                $count += $id !== null ? 1 : 0;
            }
        }
        return $count;
    }

    /** What the files of a post, or of a private message, wait under. */
    private static function fileKey(int $id, bool $private = false): string
    {
        return 'import:phpbb:' . ($private ? 'pm' : '') . $id;
    }

    private function posts(): int
    {
        $count = 0;
        $hasAttachments = $this->hasTable('attachments');
        foreach ($this->batches('posts', 'post_id', $this->map->last('post'), '1 = 1', [], 250) as $rows) {
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['topic_id'], $rows));
            $inline = $hasAttachments ? $this->postAttachments(array_map(static fn (array $row): int => (int) $row['post_id'], $rows)) : [];
            $count += $this->atomically(function () use ($rows, $threads, $inline): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $threads[(int) $row['topic_id']] ?? null;
                    if ($thread === null) {
                        continue;
                    }
                    $oldId = (int) $row['post_id'];
                    $attachments = isset($inline[$oldId]) ? $this->writer->pendingAttachments(self::fileKey($oldId)) : [];
                    $user = $this->user((int) $row['poster_id']);
                    $state = self::state((int) ($row['post_visibility'] ?? $row['post_approved'] ?? 1));
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $thread,
                        userId: $user,
                        username: $user > 0 ? $this->writer->usernameOf($user) : (self::decode($row['post_username']) ?: 'Guest'),
                        createdAt: (int) $row['post_time'],
                        message: $this->markdown((string) $row['post_text'], (string) $row['bbcode_uid'], $this->attachmentLookup($inline[$oldId] ?? [])),
                        attachments: $attachments,
                        state: $state,
                        editCount: (int) $row['post_edit_count'],
                        lastEditAt: (int) $row['post_edit_time'],
                        lastEditUserId: $this->user((int) $row['post_edit_user']),
                        ip: (string) $row['poster_ip'],
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('post', $id, $this->user((int) ($row['post_delete_user'] ?? 0)), (int) ($row['post_delete_time'] ?? 0), self::decode($row['post_delete_reason'] ?? ''));
                    }
                    $done++;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * The attachments of each post, or private message, as phpBB numbers
     * them for inline [attachment=n]: newest first, whatever order the board
     * showed them in, and counting those that were not imported.
     *
     * @param list<int> $ids
     * @return array<int, list<array{id: int, filename: string}>> post or message => attachments
     */
    private function postAttachments(array $ids, bool $private = false): array
    {
        $attachments = [];
        foreach ($this->source->select(
            "SELECT attach_id, post_msg_id, real_filename FROM {$this->table('attachments')} WHERE in_message = ? AND is_orphan = 0 AND post_msg_id IN (?) ORDER BY attach_id DESC",
            [$private ? 1 : 0, $ids],
        ) as $row) {
            $attachments[(int) $row['post_msg_id']][] = ['id' => (int) $row['attach_id'], 'filename' => self::decode($row['real_filename'])];
        }
        return $attachments;
    }

    /**
     * Finds the attachment an inline [attachment=n] means: by its number, or
     * by its file name when the number is missing.
     *
     * @param list<array{id: int, filename: string}> $listed the attachments, as postAttachments() lists them
     * @return Closure(array<string, string>, string): ?int
     */
    private function attachmentLookup(array $listed): Closure
    {
        $map = $this->map;
        return static function (array $attributes, string $filename) use ($listed, $map): ?int {
            $index = $attributes['index'] ?? $attributes['default'] ?? '';
            $oldId = ctype_digit($index) ? ($listed[(int) $index]['id'] ?? null) : null;
            foreach ($oldId === null ? $listed : [] as $attachment) {
                if (strcasecmp($attachment['filename'], $filename) === 0) {
                    $oldId = $attachment['id'];
                    break;
                }
            }
            return $oldId !== null ? $map->get('attachment', $oldId) : null;
        };
    }

    private function polls(): int
    {
        if (!$this->hasTable('poll_options')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('topics', 'topic_id', 0, "poll_title <> '' AND topic_moved_id = 0", [], 200) as $rows) {
            foreach ($rows as $row) {
                $topic = (int) $row['topic_id'];
                $thread = $this->map->get('thread', $topic);
                if ($thread === null) {
                    continue;
                }
                $index = [];
                $labels = [];
                foreach ($this->source->select("SELECT poll_option_id, poll_option_text FROM {$this->table('poll_options')} WHERE topic_id = ? ORDER BY poll_option_id", [$topic]) as $option) {
                    $index[(int) $option['poll_option_id']] = count($labels);
                    $labels[] = $this->plain((string) $option['poll_option_text'], '');
                }
                $votes = [];
                if ($this->hasTable('poll_votes')) {
                    foreach ($this->source->select("SELECT poll_option_id, vote_user_id FROM {$this->table('poll_votes')} WHERE topic_id = ?", [$topic]) as $vote) {
                        $user = $this->user((int) $vote['vote_user_id']);
                        if ($user > 0 && isset($index[(int) $vote['poll_option_id']])) {
                            $votes[] = ['user' => $user, 'option' => $index[(int) $vote['poll_option_id']], 'at' => max((int) $row['poll_last_vote'], (int) $row['poll_start'])];
                        }
                    }
                }
                $this->writer->poll(
                    threadId: $thread,
                    question: $this->plain((string) $row['poll_title'], ''),
                    options: $labels,
                    votes: $votes,
                    maxChoices: max(1, (int) $row['poll_max_options']),
                    changeVote: (bool) $row['poll_vote_change'],
                    closeAt: (int) $row['poll_length'] > 0 ? (int) $row['poll_start'] + (int) $row['poll_length'] : 0,
                    createdAt: (int) $row['poll_start'],
                );
                $count++;
            }
        }
        return $count;
    }

    /**
     * phpBB's own extension "Ideas": its forum is one for suggestions here,
     * and its ideas are suggestions with their status and the votes for them.
     */
    private function ideas(): int
    {
        if (!$this->hasTable('ideas_ideas') || !$this->hasTable('ideas_votes')) {
            return 0;
        }
        $forum = $this->map->get('forum', (int) ($this->config['ideas_forum_id'] ?? 0));
        if ($forum !== null) {
            $this->writer->forumMode($forum, ForumMode::Suggestions);
        }
        $hasOriginals = $this->hasColumn('ideas_ideas', 'duplicate_id');
        $count = 0;
        $against = 0;
        foreach ($this->batches('ideas_ideas', 'idea_id', 0, 'topic_id > 0') as $rows) {
            $votes = [];
            foreach ($this->source->select("SELECT idea_id, user_id, vote_value FROM {$this->table('ideas_votes')} WHERE idea_id IN (?)", [array_column($rows, 'idea_id')]) as $vote) {
                if ((int) $vote['vote_value'] === 1) {
                    $votes[(int) $vote['idea_id']][] = $this->user((int) $vote['user_id']);
                } else {
                    $against++;
                }
            }
            $originals = $hasOriginals ? $this->source->pairs(
                "SELECT idea_id, topic_id FROM {$this->table('ideas_ideas')} WHERE idea_id IN (?)",
                [array_values(array_unique([0, ...array_column($rows, 'duplicate_id')]))],
            ) : [];
            $count += $this->atomically(function () use ($rows, $votes, $originals): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $this->map->get('thread', (int) $row['topic_id']);
                    if ($thread === null) {
                        continue;
                    }
                    $this->writer->suggestion(
                        $thread,
                        self::IDEA_STATUS[(int) $row['idea_status']] ?? SuggestionStatus::Open,
                        // Nobody knows any more when they voted.
                        array_fill_keys($votes[(int) $row['idea_id']] ?? [], (int) $row['idea_date']),
                        $this->map->get('thread', (int) ($originals[(int) ($row['duplicate_id'] ?? 0)] ?? 0)) ?? 0,
                    );
                    $done++;
                }
                return $done;
            });
        }
        if ($against > 0) {
            $this->report->note("{$against} votes against ideas were left out: here members vote for suggestions only.");
        }
        return $count;
    }

    private function conversations(): int
    {
        if (!$this->hasTable('privmsgs') || !$this->hasTable('privmsgs_to')) {
            return 0;
        }
        $count = 0;
        $hasAttachments = $this->hasTable('attachments');
        $folderNames = $this->hasTable('privmsgs_folder') ? $this->source->pairs("SELECT folder_id, folder_name FROM {$this->table('privmsgs_folder')}") : [];
        $last = $this->map->last('conversation');
        while (true) {
            // A conversation is a first message and its replies (root_level points at the first).
            $roots = array_map(intval(...), $this->source->column(
                "SELECT r FROM (SELECT CASE WHEN root_level = 0 THEN msg_id ELSE root_level END AS r FROM {$this->table('privmsgs')}) roots WHERE r > ? GROUP BY r ORDER BY r LIMIT 100",
                [$last],
            ));
            if ($roots === []) {
                return $count;
            }
            foreach ($roots as $root) {
                $last = $root;
                $messages = $this->source->select("SELECT * FROM {$this->table('privmsgs')} WHERE msg_id = ? OR root_level = ? ORDER BY message_time, msg_id", [$root, $root]);
                $ids = array_map(static fn (array $message): int => (int) $message['msg_id'], $messages);
                $inline = $hasAttachments ? $this->postAttachments($ids, private: true) : [];
                $participants = [];
                $rows = [];
                foreach ($messages as $message) {
                    $oldId = (int) $message['msg_id'];
                    $author = $this->user((int) $message['author_id']);
                    if ($author > 0) {
                        $participants[$author] ??= true;
                    }
                    $rows[] = [
                        'user' => $author,
                        'username' => $author > 0 ? $this->writer->usernameOf($author) : 'Former member',
                        'at' => (int) $message['message_time'],
                        'message' => $this->markdown((string) $message['message_text'], (string) $message['bbcode_uid'], $this->attachmentLookup($inline[$oldId] ?? [])),
                        'ip' => (string) $message['author_ip'],
                        'files' => isset($inline[$oldId]) ? self::fileKey($oldId, private: true) : '',
                    ];
                }
                $folders = [];
                foreach ($this->source->select("SELECT user_id, pm_unread, folder_id FROM {$this->table('privmsgs_to')} WHERE msg_id IN (?) ORDER BY msg_id", [$ids]) as $copy) {
                    $user = $this->user((int) $copy['user_id']);
                    if ($user > 0) {
                        // Folders of the member's own; phpBB's (inbox, sent, ...) are 0 and below.
                        if (isset($folderNames[(int) $copy['folder_id']])) {
                            $folders[$user] = $this->plain((string) $folderNames[(int) $copy['folder_id']], '');
                        }
                        $participants[$user] = ($participants[$user] ?? true) && !(bool) $copy['pm_unread'];
                    }
                }
                if (count($participants) < 2) {
                    continue;
                }
                $created = $this->atomically(function () use ($root, $messages, $participants, $rows, $folders): ?int {
                    $id = $this->writer->conversation($root, $this->plain((string) $messages[0]['message_subject'], ''), $participants, $rows);
                    foreach ($id === null ? [] : $folders as $user => $folder) {
                        $this->writer->fileConversation((int) $id, $user, $folder);
                    }
                    return $id;
                });
                $count += $created !== null ? 1 : 0;
            }
        }
    }

    private function bans(): int
    {
        if (!$this->hasTable('banlist')) {
            return 0;
        }
        $count = 0;
        foreach ($this->source->select("SELECT ban_userid, ban_start, ban_end, ban_reason FROM {$this->table('banlist')} WHERE ban_userid > 0 AND ban_exclude = 0") as $row) {
            $user = $this->user((int) $row['ban_userid']);
            if ($user > 0) {
                $this->writer->ban($user, self::decode($row['ban_reason']), (int) $row['ban_start'], (int) $row['ban_end']);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Warnings, and what moderators had noted about members: phpBB keeps the
     * words of both in its log. A warning that ran out left the table of
     * warnings, but not the log.
     */
    private function warningsAndNotes(): int
    {
        if (!$this->hasTable('log') || !$this->hasTable('warnings')) {
            return 0;
        }
        $lifetime = (int) ($this->config['warnings_expire_days'] ?? '90') * 86_400;
        $warnings = function () use ($lifetime): iterable {
            foreach ($this->batches('warnings', 'warning_id', 0) as $rows) {
                $logs = array_column($this->source->select("SELECT log_id, user_id, log_data FROM {$this->table('log')} WHERE log_id IN (?)", [array_map(static fn (array $row): int => (int) $row['log_id'], $rows)]), null, 'log_id');
                $batch = [];
                foreach ($rows as $row) {
                    $log = $logs[(int) $row['log_id']] ?? null;
                    $batch[] = [
                        'member' => (int) $row['user_id'], 'by' => (int) ($log['user_id'] ?? 0), 'reason' => self::logged($log['log_data'] ?? ''), 'at' => (int) $row['warning_time'],
                        'ends' => $lifetime > 0 ? (int) $row['warning_time'] + $lifetime : 0, 'post' => (int) $row['post_id'],
                    ];
                }
                yield $batch;
            }
            foreach ($this->batches('log', 'log_id', 0, "log_operation = 'LOG_USER_WARNING_BODY' AND log_id NOT IN (SELECT log_id FROM {$this->table('warnings')})") as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    $ends = (int) $row['log_time'] + $lifetime;
                    // Gone before its time: an administrator had taken it back.
                    if ($lifetime > 0 && $ends <= $this->writer->now()) {
                        $batch[] = ['member' => (int) $row['reportee_id'], 'by' => (int) $row['user_id'], 'reason' => self::logged($row['log_data']), 'at' => (int) $row['log_time'], 'ends' => $ends];
                    }
                }
                yield $batch;
            }
        };
        $notes = function (): iterable {
            foreach ($this->batches('log', 'log_id', 0, "log_operation = 'LOG_USER_GENERAL'") as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['reportee_id'], 'by' => (int) $row['user_id'], 'body' => self::logged($row['log_data']), 'at' => (int) $row['log_time'],
                ], $rows);
            }
        };
        return $this->warnings($warnings()) + $this->memberNotes($notes());
    }

    /** What an entry of phpBB's log says, stored as an array serialized by PHP. */
    private static function logged(int|float|string|bool|null $data): string
    {
        return self::decode(SerializedArray::flat((string) $data)[0] ?? '');
    }

    /** Reports no moderator had closed. Those of private messages stay behind: who reported one showed it to phpBB's moderators alone. */
    private function reported(): int
    {
        if (!$this->hasTable('reports')) {
            return 0;
        }
        $reasons = [];
        foreach ($this->hasTable('reports_reasons') ? $this->source->select("SELECT reason_id, reason_title, reason_description FROM {$this->table('reports_reasons')}") : [] as $row) {
            // phpBB's own are words for its language files; what they mean is in the description.
            $reasons[(int) $row['reason_id']] = match (strtolower((string) $row['reason_title'])) {
                'warez', 'spam', 'off_topic' => self::decode($row['reason_description']),
                'other' => '',
                default => self::decode($row['reason_title']),
            };
        }
        $cases = function () use ($reasons): iterable {
            foreach ($this->batches('reports', 'report_id', 0, 'report_closed = 0') as $rows) {
                foreach ($rows as $row) {
                    if ((int) $row['post_id'] === 0) {
                        $this->report->count('open reports of private messages, left out');
                        continue;
                    }
                    yield [
                        'post' => (int) $row['post_id'],
                        'was' => $this->markdown((string) ($row['reported_post_text'] ?? ''), (string) ($row['reported_post_uid'] ?? '')),
                        'reports' => [['by' => (int) $row['user_id'], 'reason' => trim(($reasons[(int) $row['reason_id']] ?? '') . "\n" . self::decode($row['report_text'])), 'at' => (int) $row['report_time']]],
                    ];
                }
            }
        };
        return $this->openReports($cases());
    }

    /** Ranks members got by their posts. */
    private function titles(): int
    {
        $titles = [];
        foreach ($this->hasTable('ranks') ? $this->source->select("SELECT rank_title, rank_min FROM {$this->table('ranks')} WHERE rank_special = 0") : [] as $row) {
            $titles[(int) $row['rank_min']] = self::decode($row['rank_title']);
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    /** Thanks for posts, of the extension by that name: what a like is here. */
    private function thanks(): int
    {
        $like = $this->hasTable('thanks') ? $this->writer->likeReaction() : null;
        if ($like === null) {
            return 0;
        }
        $count = 0;
        foreach ($this->pairs('thanks', 'post_id', 'user_id', 'post_id, user_id, thanks_time') as $rows) {
            $posts = $this->map->many('post', array_map(static fn (array $row): int => (int) $row['post_id'], $rows));
            $count += $this->atomically(function () use ($rows, $posts, $like): int {
                $done = 0;
                foreach ($rows as $row) {
                    $post = $posts[(int) $row['post_id']] ?? null;
                    $user = $this->user((int) $row['user_id']);
                    $done += $post !== null && $user > 0 && $this->writer->reaction($post, $user, $like, (int) $row['thanks_time']) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Pages of phpBB's extension "Pages". */
    private function pages(): int
    {
        if (!$this->hasTable('pages') || !$this->hasColumn('pages', 'page_route')) {
            return 0;
        }
        $pages = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('pages')} ORDER BY page_order, page_id") as $row) {
            $stored = (string) $row['page_content'];
            $pages[] = [
                'id' => (int) $row['page_id'], 'slug' => (string) $row['page_route'], 'title' => self::decode($row['page_title']), 'published' => (bool) $row['page_display'],
                'audience' => (bool) $row['page_display_to_guests'] ? PageAudience::Everyone : PageAudience::Members,
                'body' => match (true) {
                    (bool) ($row['page_content_markdown'] ?? false) => trim(self::decode($stored)),
                    // The administrators' own HTML, which phpBB keeps escaped like any text.
                    (bool) $row['page_content_allow_html'] => new MarkdownWriter()->write(new HtmlParser(breaks: false)->parse(self::decode(S9eXmlParser::isXml($stored) ? strip_tags($stored) : $stored))),
                    default => $this->markdown($stored, (string) $row['page_content_bbcode_uid']),
                },
            ];
        }
        return $this->ownPages($pages);
    }

    /** Names and mail addresses nobody could register with. */
    private function refused(): int
    {
        $names = $this->hasTable('disallow') ? $this->source->column("SELECT disallow_username FROM {$this->table('disallow')} ORDER BY disallow_id") : [];
        $addresses = $this->hasTable('banlist') ? $this->source->column(
            "SELECT ban_email FROM {$this->table('banlist')} WHERE ban_email <> '' AND ban_exclude = 0 AND (ban_end = 0 OR ban_end > ?) ORDER BY ban_id",
            [$this->writer->now()],
        ) : [];
        return $this->registrationRules(
            array_map(static fn (int|float|string|bool|null $name): string => str_replace('%', '*', self::decode($name)), $names),
            array_map(self::decode(...), $addresses),
        );
    }

    private function watches(): int
    {
        $count = 0;
        foreach ($this->hasTable('topics_watch') ? $this->pairs('topics_watch', 'topic_id', 'user_id', 'topic_id, user_id') : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['user_id']);
                    $thread = $this->map->get('thread', (int) $row['topic_id']);
                    if ($user > 0 && $thread !== null) {
                        // In phpBB, watching a topic meant being told about replies by e-mail.
                        $this->writer->watchThread($user, $thread, true);
                        $done++;
                    }
                }
                return $done;
            });
        }
        foreach ($this->hasTable('forums_watch') ? $this->pairs('forums_watch', 'forum_id', 'user_id', 'forum_id, user_id') : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['user_id']);
                    $node = $this->map->get('forum', (int) $row['forum_id']);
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

    private function bookmarks(): int
    {
        $count = 0;
        foreach ($this->hasTable('bookmarks') ? $this->pairs('bookmarks', 'topic_id', 'user_id', 'topic_id, user_id') : [] as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user((int) $row['user_id']);
                    $thread = $this->map->get('thread', (int) $row['topic_id']);
                    if ($user > 0 && $thread !== null) {
                        $this->writer->bookmarkThread($user, $thread, 0);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** The board's id of a phpBB member, or 0 for guests and members not imported. */
    private function user(int $oldId): int
    {
        return $oldId > 0 && $oldId !== self::ANONYMOUS ? ($this->map->get('user', $oldId) ?? 0) : 0;
    }

    /** phpBB's visibility (0 unapproved, 1 approved, 2 deleted, 3 waiting for re-approval). */
    private static function state(int $visibility): string
    {
        return match ($visibility) {
            1 => 'visible',
            2 => 'deleted',
            default => 'moderated',
        };
    }

    /**
     * phpBB's stored text (s9e XML, or BBCode tagged with the uid before 3.2) as the board's Markdown.
     *
     * @param (Closure(array<string, string>, string): ?int)|null $attachment
     */
    private function markdown(string $stored, string $uid, ?Closure $attachment = null): string
    {
        return $stored === '' ? '' : new MarkdownWriter(fn (int $post): ?int => $this->map->get('post', $post), $attachment, ownSmilies: $this->smilies)->write($this->tree($stored, $uid));
    }

    /**
     * A forum's rules, and the address phpBB could show them at instead.
     *
     * @param array<string, scalar|null> $row
     */
    private function rules(array $row): string
    {
        $rules = $this->markdown((string) ($row['forum_rules'] ?? ''), (string) ($row['forum_rules_uid'] ?? ''));
        $link = trim((string) ($row['forum_rules_link'] ?? ''));
        if (preg_match('~^https?://\S+$~i', $link) === 1) {
            $rules = trim($rules . "\n\n<{$link}>");
        }
        return $rules;
    }

    /** The words of a stored text without any formatting (forum descriptions, poll options). */
    private function plain(string $stored, string $uid): string
    {
        return trim(preg_replace('/\s+/u', ' ', MarkdownWriter::withoutMarks($this->tree($stored, $uid)->text())) ?? '');
    }

    private function tree(string $stored, string $uid): MarkupNode
    {
        if (S9eXmlParser::isXml($stored)) {
            return new S9eXmlParser()->parse($stored);
        }
        // phpBB 3.0/3.1: "[b:uid]…[/b:uid]", "[/list:u:uid]", smilies and links as HTML with comments around.
        $text = $uid !== '' ? str_replace(':' . $uid . ']', ']', $stored) : $stored;
        $text = preg_replace('~\[/(list|\*):[oum]\]~', '[/$1]', $text) ?? $text;
        $text = preg_replace_callback(
            '~<!-- s(.*?) --><img [^>]*><!-- s\1 -->~s',
            fn (array $m): string => MarkdownWriter::smileyIn(self::decode($m[1]), $this->smilies) ?? $m[1],
            $text,
        ) ?? $text;
        $text = preg_replace('~<!-- ([mlwe]) --><a [^>]*href="(?:mailto:)?([^"]*)"[^>]*>.*?</a><!-- \1 -->~s', '$2', $text) ?? $text;
        return new BbCodeParser()->parse(BbCodeParser::fromStoredHtml($text));
    }
}
