<?php

declare(strict_types=1);

namespace Inferno\Import\Discourse;

use DateTimeImmutable;
use DateTimeZone;
use Inferno\Forum\ForumMode;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\ThreadSort;
use Inferno\Group\GroupAccess;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Poll\PollResults;
use Inferno\Support\Value;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Inferno\Website\PageAddress;
use Override;

/**
 * Imports a Discourse forum from its PostgreSQL database: groups (and the
 * trust levels categories are opened to), members with their passwords,
 * avatars and profiles, categories as forums with who may see them, start
 * topics and reply there, topics and their posts with the files they show,
 * tags, accepted answers of discourse-solved, polls, likes and
 * discourse-reactions, personal messages as conversations, suspensions,
 * watched topics, categories and tags, bookmarks, ignored members, and
 * Discourse's own permalinks (the addresses of the forum before it).
 *
 * Discourse lets a category's groups see it, reply in it or start topics
 * there (readonly, create_post, full); everyone sees a category that is not
 * restricted. A group here gets what the Discourse groups of its members
 * got: members the permissions of "everyone", "trust_level_0" and
 * "logged_in_users", moderators those of "moderators" and "staff" as well.
 */
final class DiscourseImporter extends Importer
{
    private const int EVERYONE = 0;
    private const int ADMINS = 1;
    private const int MODERATORS = 2;
    private const int STAFF = 3;
    private const int LOGGED_IN = 5;
    private const int TRUST_LEVEL_0 = 10;
    /** Trust level 4; groups made by people come after it. */
    private const int LAST_AUTOMATIC_GROUP = 14;
    /** Who sees a group (groups.visibility_level): everyone and members of the site below it, only the staff or owners above. */
    private const int SEEN_BY_MEMBERS = 2;
    private const int FULL = 1;
    private const int CREATE_POST = 2;
    /** Discourse's post types: regular, moderator action, small action (a line like "closed the topic"), whisper. */
    private const int REGULAR = 1;
    private const int MODERATOR_ACTION = 2;
    private const int WHISPER = 4;
    private const int LIKE = 2;
    private const int SUSPEND_USER = 10;
    private const int SILENCE_USER = 30;
    /** Discourse's ranked-choice polls, which the board's polls cannot hold. */
    private const int RANKED_CHOICE = 3;
    /** The name shown for what members wrote whose accounts are gone. */
    private const string FORMER_MEMBER = 'Former member';
    /** Discourse suspends "forever" for a thousand years; a suspension past 2100 is a ban without end here. */
    private const int FOREVER = 4_102_444_800;

    /** @var array<string, string> */
    private array $settings = [];
    /** @var array<int, array{name: string, slug: string, description: string, parent: int, position: int, restricted: bool, solved: bool, template: string, sort: ThreadSort}> */
    private array $categories = [];
    /** @var array<int, array<int, int>> category => Discourse group => its permission there (1 full, 2 create_post, 3 readonly) */
    private array $permissions = [];
    /** @var array<int, array{topics?: bool, replies?: bool}> categories where the staff approved topics or replies first */
    private array $reviewed = [];
    /** @var array<int, int> Discourse trust-level groups (11 to 14) that categories are opened to => their level */
    private array $trustLevels = [];
    /** @var array<int, list<int>> the board's group => the Discourse groups whose permissions its members have */
    private array $viewerGroups = [];
    /** @var array<int, string> tag => its name (a synonym's: the tag it stands for) */
    private array $tagNames = [];
    /** @var array<int, true> tags only some groups could see */
    private array $hiddenTags = [];
    private int $extraForum = 0;
    /** @var array<int, string> accounts Discourse runs itself (system, discobot; ids below 1) => their names */
    private array $robots = [];
    /** @var array<string, string|null> */
    private array $memberNames = [];
    /** @var array<int, array{post: int, name: string}|null> topic => the poll that is its thread's poll here */
    private array $threadPolls = [];
    /** @var array<int, list<int>> */
    private array $groupMembers = [];
    /** @var array<string, int> "topic/number" => post here, for the batch of posts being written (quotes may name one before them in it) */
    private array $numbers = [];
    private ?DiscourseMarkdown $markdown = null;
    private bool $filesWithoutPath = false;

    #[Override]
    public static function key(): string
    {
        return 'discourse';
    }

    #[Override]
    public static function title(): string
    {
        return 'Discourse';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return '';
    }

    /** Discourse runs on PostgreSQL; a copy in SQLite can be read as well. */
    #[Override]
    public static function databases(): array
    {
        return ['pgsql', 'sqlite'];
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['users', 'user_emails', 'groups', 'group_users', 'categories', 'category_groups', 'topics', 'posts', 'site_settings']);
        if ($missing !== []) {
            return $missing;
        }
        if (!$this->hasColumn('posts', 'raw') || !$this->hasColumn('topics', 'archetype')) {
            return ["This database does not look like Discourse's: its posts have no \"raw\" text."];
        }
        foreach ($this->source->select("SELECT name, value FROM {$this->table('site_settings')}") as $row) {
            $this->settings[(string) $row['name']] = self::text($row['value']);
        }
        $this->loadCategories();
        $this->loadTags();
        foreach ($this->source->select("SELECT id, username FROM {$this->table('users')} WHERE id < 1") as $row) {
            $this->robots[(int) $row['id']] = (string) $row['username'];
        }
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->groups(...),
            'Emoji' => $this->customEmoji(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Sign-in accounts' => $this->accounts(...),
            'Group owners and requests' => $this->owners(...),
            'Invited members' => $this->invited(...),
            'Forums' => $this->forums(...),
            'Threads' => $this->threads(...),
            'Posts' => $this->posts(...),
            'Solutions' => $this->solutions(...),
            'Suggestions' => $this->suggestions(...),
            'Polls' => $this->polls(...),
            'Likes and reactions' => $this->reactions(...),
            'Conversations' => $this->conversations(...),
            'Suspensions' => $this->suspensions(...),
            'Silenced members' => $this->silenced(...),
            'Warnings and notes' => $this->warningsAndNotes(...),
            'Open flags' => $this->reported(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched topics, categories and tags' => $this->follows(...),
            'Muted categories' => $this->mutedCategories(...),
            'Bookmarks and ignored members' => $this->bookmarks(...),
            'Permalinks' => $this->permalinks(...),
            'Pages of websites with comments' => $this->websites(...),
        ];
    }

    private function loadCategories(): void
    {
        $solvedEverywhere = self::isOn($this->settings['allow_solved_on_all_topics'] ?? '');
        $solvedOff = isset($this->settings['solved_enabled']) && !self::isOn($this->settings['solved_enabled']);
        $solved = [];
        if (!$solvedOff && $this->hasTable('category_custom_fields')) {
            foreach ($this->source->select("SELECT category_id, value FROM {$this->table('category_custom_fields')} WHERE name = 'enable_accepted_answers'") as $row) {
                $solved[(int) $row['category_id']] = self::isOn(self::text($row['value']));
            }
        }
        foreach ($this->source->select("SELECT * FROM {$this->table('categories')} ORDER BY id") as $row) {
            $id = (int) $row['id'];
            $this->categories[$id] = [
                'name' => trim((string) $row['name']),
                'slug' => trim((string) $row['slug']),
                // Discourse keeps the description as HTML (the first paragraph of the category's "About" topic).
                'description' => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(self::text($row['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''),
                'parent' => self::int($row['parent_category_id'] ?? null),
                'position' => self::int($row['position'] ?? null),
                'restricted' => self::flag($row['read_restricted'] ?? false),
                'solved' => !$solvedOff && ($solvedEverywhere || ($solved[$id] ?? false)),
                // Markdown already, as Discourse's composer starts with it.
                'template' => trim(self::text($row['topic_template'] ?? '')),
                'sort' => match (self::text($row['sort_order'] ?? '')) {
                    'created' => ThreadSort::Created,
                    'posts' => ThreadSort::Replies,
                    'views' => ThreadSort::Views,
                    default => ThreadSort::LastPost,
                },
            ];
        }
        foreach ($this->source->select("SELECT category_id, group_id, permission_type FROM {$this->table('category_groups')}") as $row) {
            $category = (int) $row['category_id'];
            $group = (int) $row['group_id'];
            $type = self::int($row['permission_type']) ?: self::FULL;
            $this->permissions[$category][$group] = min($type, $this->permissions[$category][$group] ?? $type);
            if ($group >= 11 && $group <= 14) {
                $this->trustLevels[$group] = $group - 10;
            }
        }
    }

    /** Tags (a synonym stands for its tag), and those that tag groups showed to only some groups. */
    private function loadTags(): void
    {
        if (!$this->hasTable('tags') || !$this->hasTable('topic_tags')) {
            return;
        }
        $synonymColumn = $this->hasColumn('tags', 'target_tag_id');
        $rows = $this->source->select("SELECT * FROM {$this->table('tags')}");
        $names = array_column($rows, 'name', 'id');
        foreach ($rows as $row) {
            $target = $synonymColumn ? self::int($row['target_tag_id'] ?? null) : 0;
            $this->tagNames[(int) $row['id']] = trim((string) ($target > 0 && isset($names[$target]) ? $names[$target] : $row['name']));
        }
        if (!$this->hasTable('tag_group_permissions') || !$this->hasTable('tag_group_memberships')) {
            return;
        }
        $permissions = [];
        foreach ($this->source->select("SELECT tag_group_id, group_id FROM {$this->table('tag_group_permissions')}") as $row) {
            $permissions[(int) $row['tag_group_id']][(int) $row['group_id']] = true;
        }
        $public = [];
        $restricted = [];
        foreach ($this->source->select("SELECT tag_group_id, tag_id FROM {$this->table('tag_group_memberships')}") as $row) {
            $groups = $permissions[(int) $row['tag_group_id']] ?? null;
            if ($groups === null || isset($groups[self::EVERYONE])) {
                $public[(int) $row['tag_id']] = true;
            } else {
                $restricted[(int) $row['tag_id']] = true;
            }
        }
        $this->hiddenTags = array_diff_key($restricted, $public);
    }

    private function groups(): int
    {
        $created = 0;
        $this->atomically(function () use (&$created): void {
            foreach ($this->source->select("SELECT * FROM {$this->table('groups')} ORDER BY id") as $row) {
                $id = (int) $row['id'];
                if ($id === self::ADMINS) {
                    $this->writer->systemGroup($id, SystemGroup::Administrator);
                } elseif ($id === self::MODERATORS) {
                    $this->writer->systemGroup($id, SystemGroup::Moderator);
                } elseif (isset($this->trustLevels[$id])) {
                    // A trust level that categories are opened to: a group here, of the members at that level or above.
                    $this->writer->group($id, 'Trust level ' . $this->trustLevels[$id]);
                    $created++;
                } elseif (!self::flag($row['automatic'] ?? false) && $id > 0 && $this->map->get('group', $id) === null) {
                    $title = trim((string) ($row['full_name'] ?? ''));
                    $title = $title !== '' ? $title : (string) $row['name'];
                    $visibility = self::int($row['visibility_level'] ?? null);
                    $group = $this->writer->group($id, $title, access: match (true) {
                        $visibility >= self::SEEN_BY_MEMBERS => GroupAccess::Private,
                        self::flag($row['public_admission'] ?? false) => GroupAccess::Open,
                        self::flag($row['allow_membership_requests'] ?? false) => GroupAccess::Request,
                        // Its owners add members.
                        default => GroupAccess::Invite,
                    });
                    // Discourse's group address: /g/<name>.
                    $this->writer->name('group', mb_strtolower((string) $row['name']), $group);
                    $created++;
                    if ($visibility > self::SEEN_BY_MEMBERS) {
                        $this->report->note("Discourse showed \"{$title}\" to its owners or the staff only; here its members see it too.");
                    }
                }
            }
        });
        $this->map->preload('group');
        return $created;
    }

    private function owners(): int
    {
        foreach ($this->source->select("SELECT id, bio_raw FROM {$this->table('groups')} WHERE id > ? AND bio_raw IS NOT NULL", [self::LAST_AUTOMATIC_GROUP]) as $row) {
            $group = $this->map->get('group', (int) $row['id']);
            if ($group !== null) {
                $this->writer->groupDescription($group, $this->markdown()->convert(self::text($row['bio_raw'])));
            }
        }
        $requests = $this->hasTable('group_requests') ? $this->source->select("SELECT group_id, user_id, reason, created_at FROM {$this->table('group_requests')} ORDER BY id") : [];
        $owners = $this->hasColumn('group_users', 'owner') ? array_filter(
            $this->source->select("SELECT group_id, user_id, owner FROM {$this->table('group_users')} WHERE group_id > ? ORDER BY group_id, user_id", [self::LAST_AUTOMATIC_GROUP]),
            static fn (array $row): bool => self::flag($row['owner']),
        ) : [];
        return $this->groupRoles(
            array_map(static fn (array $row): array => [(int) $row['group_id'], (int) $row['user_id']], array_values($owners)),
            array_map(static fn (array $row): array => [
                'group' => (int) $row['group_id'], 'user' => (int) $row['user_id'], 'note' => self::text($row['reason']), 'at' => self::time($row['created_at']),
            ], $requests),
        );
    }

    private function invited(): int
    {
        if (!$this->hasTable('invited_users') || !$this->hasTable('invites')) {
            return 0;
        }
        return $this->invitedMembers((function (): iterable {
            foreach ($this->batches('invited_users', 'id', 0, 'user_id IS NOT NULL') as $rows) {
                $inviters = [];
                foreach ($this->source->select("SELECT id, invited_by_id FROM {$this->table('invites')} WHERE id IN (?)", [array_map(static fn (array $row): int => (int) $row['invite_id'], $rows)]) as $invite) {
                    $inviters[(int) $invite['id']] = (int) $invite['invited_by_id'];
                }
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'inviter' => $inviters[(int) $row['invite_id']] ?? 0, 'at' => self::time($row['redeemed_at'] ?? $row['created_at']),
                ], $rows);
            }
        })());
    }

    /** The user fields administrators added; what members entered is among their custom fields. */
    private function ownFields(): int
    {
        if ($this->missingTables(['user_fields', 'user_custom_fields']) !== []) {
            return 0;
        }
        [$yes, $no] = $this->writer->yesAndNo();
        $choices = [];
        foreach ($this->hasTable('user_field_options') ? $this->source->select("SELECT user_field_id, value FROM {$this->table('user_field_options')} ORDER BY id") : [] as $row) {
            $choices[(int) $row['user_field_id']][] = self::text($row['value']);
        }
        $fields = [];
        $boxes = [];
        $order = $this->hasColumn('user_fields', 'position') ? 'position, id' : 'id';
        foreach ($this->source->select("SELECT * FROM {$this->table('user_fields')} ORDER BY {$order}") as $row) {
            $id = (int) $row['id'];
            $type = self::text($row['field_type']);
            $boxes[$id] = $type === 'confirm';
            $fields[] = new ImportedField(
                oldId: $id,
                title: self::text($row['name'] ?? '') !== '' ? self::text($row['name']) : self::text($row['description'] ?? ''),
                type: match ($type) {
                    'dropdown', 'confirm' => 'choice',
                    'textarea' => 'textarea',
                    default => 'text',
                },
                description: trim(html_entity_decode(strip_tags(self::text($row['description'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                choices: $type === 'confirm' ? [$yes, $no] : ($type === 'dropdown' ? $choices[$id] ?? [] : []),
                // Today a number: 0 optional, 1 for everyone, 2 for new members.
                isRequired: self::int($row['requirement'] ?? null) > 0 || self::flag($row['required'] ?? false),
                audience: self::flag($row['show_on_profile'] ?? false) || self::flag($row['show_on_user_card'] ?? false) ? 'everyone' : 'staff',
            );
        }
        return $this->profileFields($fields, (function () use ($boxes, $yes): iterable {
            // Several choices are several rows: a member's rows are put together before they go on.
            $member = 0;
            /** @var array<int, string> $entered */
            $entered = [];
            foreach ($this->pairs('user_custom_fields', 'user_id', 'id', 'user_id, id, name, value', condition: "name LIKE 'user_field_%'") as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    if ((int) $row['user_id'] !== $member) {
                        array_push($batch, ...self::answersOf($member, $entered, $boxes, $yes));
                        [$member, $entered] = [(int) $row['user_id'], []];
                    }
                    $field = (int) substr((string) $row['name'], strlen('user_field_'));
                    $entered[$field] = (isset($entered[$field]) ? $entered[$field] . ', ' : '') . self::text($row['value']);
                }
                yield $batch;
            }
            yield self::answersOf($member, $entered, $boxes, $yes);
        })(), $this->hiding(...));
    }

    /**
     * Members who had hidden their profile.
     *
     * @param list<int> $members
     * @return array<int, true>
     */
    private function hiding(array $members): array
    {
        $hiding = [];
        foreach ($this->hasTable('user_options') ? $this->source->select("SELECT * FROM {$this->table('user_options')} WHERE user_id IN (?)", [$members]) : [] as $row) {
            if (self::hides($row)) {
                $hiding[(int) $row['user_id']] = true;
            }
        }
        return $hiding;
    }

    /** @param array<string, scalar|null> $options a member's; one box for the profile and whether they are online, two in later versions */
    private static function hides(array $options): bool
    {
        return self::flag($options['hide_profile_and_presence'] ?? false) || self::flag($options['hide_profile'] ?? false);
    }

    /**
     * @param array<int, string> $entered field => what the member entered
     * @param array<int, bool> $boxes the fields that were a box to tick
     * @return list<array{member: int, field: int, value: string}>
     */
    private static function answersOf(int $member, array $entered, array $boxes, string $yes): array
    {
        $answers = [];
        foreach ($entered as $field => $value) {
            $answers[] = ['member' => $member, 'field' => $field, 'value' => $boxes[$field] ?? false ? (self::isOn($value) ? $yes : '') : $value];
        }
        return $answers;
    }

    private function members(): int
    {
        $count = 0;
        $fullNames = 0;
        $staged = 0;
        $avatarsWithoutPath = false;
        $mustApprove = self::isOn($this->settings['must_approve_users'] ?? '');
        $passwordTable = $this->hasTable('user_passwords');
        $passwordColumns = !$passwordTable && $this->hasColumn('users', 'password_hash');
        $algorithmColumn = $passwordColumns && $this->hasColumn('users', 'password_algorithm');
        $profiles = $this->hasTable('user_profiles');
        $options = $this->hasTable('user_options');
        $signatures = $this->hasTable('user_custom_fields');
        foreach ($this->batches('users', 'id', $this->map->last('user'), '1 = 1', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $emails = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('user_emails')} WHERE user_id IN (?) ORDER BY id", [$ids]) as $row) {
                // The primary address, or the first.
                if (!isset($emails[(int) $row['user_id']]) || self::flag($row['primary'] ?? false)) {
                    $emails[(int) $row['user_id']] = (string) $row['email'];
                }
            }
            $passwords = [];
            if ($passwordTable) {
                foreach ($this->source->select("SELECT * FROM {$this->table('user_passwords')} WHERE user_id IN (?) AND password_expired_at IS NULL", [$ids]) as $row) {
                    $passwords[(int) $row['user_id']] = LegacyPasswords::discourse(self::text($row['password_salt']), self::text($row['password_algorithm']), self::text($row['password_hash']));
                }
            } elseif ($passwordColumns) {
                foreach ($rows as $row) {
                    // Before Discourse 3.1 every hash had 64,000 iterations.
                    $algorithm = $algorithmColumn ? self::text($row['password_algorithm'] ?? '') : '';
                    $passwords[(int) $row['id']] = LegacyPasswords::discourse(self::text($row['salt'] ?? ''), $algorithm !== '' ? $algorithm : '$pbkdf2-sha256$i=64000,l=32$', self::text($row['password_hash'] ?? ''));
                }
            }
            $profile = $profiles ? self::byUser($this->source->select("SELECT * FROM {$this->table('user_profiles')} WHERE user_id IN (?)", [$ids])) : [];
            $option = $options ? self::byUser($this->source->select("SELECT * FROM {$this->table('user_options')} WHERE user_id IN (?)", [$ids])) : [];
            $signature = [];
            if ($signatures) {
                // discourse-signatures
                foreach ($this->source->select("SELECT user_id, value FROM {$this->table('user_custom_fields')} WHERE user_id IN (?) AND name = 'signature_raw'", [$ids]) as $row) {
                    $signature[(int) $row['user_id']] = trim(self::text($row['value']));
                }
            }
            $groups = [];
            foreach ($this->source->select("SELECT user_id, group_id FROM {$this->table('group_users')} WHERE user_id IN (?)", [$ids]) as $row) {
                $groups[(int) $row['user_id']][] = (int) $row['group_id'];
            }
            $avatarIds = array_values(array_filter(array_map(static fn (array $row): int => self::int($row['uploaded_avatar_id'] ?? null), $rows)));
            $avatars = [];
            if ($avatarIds !== [] && $this->hasTable('uploads')) {
                foreach ($this->source->select("SELECT id, url FROM {$this->table('uploads')} WHERE id IN (?)", [$avatarIds]) as $row) {
                    $avatars[(int) $row['id']] = self::text($row['url']);
                }
            }
            $count += $this->atomically(function () use ($rows, $emails, $passwords, $profile, $option, $signature, $groups, $avatars, $mustApprove, &$fullNames, &$staged, &$avatarsWithoutPath): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $admin = self::flag($row['admin'] ?? false);
                    $moderator = self::flag($row['moderator'] ?? false);
                    $level = self::int($row['trust_level'] ?? 0);
                    $mapped = [];
                    foreach ($groups[$oldId] ?? [] as $group) {
                        // Discourse's own groups (admins, staff, trust levels, …) follow from the member's flags here.
                        if ($group > 14 || ($group > 3 && $group < 10)) {
                            $mapped[] = $this->map->get('group', $group);
                        }
                    }
                    foreach ($this->trustLevels as $group => $required) {
                        if ($level >= $required) {
                            $mapped[] = $this->map->get('group', $group);
                        }
                    }
                    if ($admin) {
                        $mapped[] = SystemGroup::Administrator->value;
                    }
                    if ($moderator) {
                        $mapped[] = SystemGroup::Moderator->value;
                    }
                    $mapped = array_values(array_unique(array_filter($mapped)));
                    $password = $passwords[$oldId] ?? '';
                    if ($password === '') {
                        $this->report->count('members who must set a new password');
                    }
                    $username = (string) $row['username'];
                    $fullName = trim((string) ($row['name'] ?? ''));
                    $fullNames += $fullName !== '' && mb_strtolower($fullName) !== mb_strtolower($username) ? 1 : 0;
                    $staged += self::flag($row['staged'] ?? false) ? 1 : 0;
                    $state = match (true) {
                        !self::flag($row['active'] ?? true) => 'email_pending',
                        $mustApprove && !self::flag($row['approved'] ?? true) && !$admin && !$moderator => 'moderated',
                        default => 'valid',
                    };
                    $avatar = $avatars[self::int($row['uploaded_avatar_id'] ?? null)] ?? '';
                    $avatarsWithoutPath = $avatarsWithoutPath || ($avatar !== '' && self::isLocal($avatar) && $this->from->path === '');
                    $profileRow = $profile[$oldId] ?? [];
                    $optionRow = $option[$oldId] ?? [];
                    // Everybody sees profiles here.
                    $hidden = self::hides($optionRow);
                    if ($hidden) {
                        $profileRow = [];
                        $this->report->count('profiles not everybody could see, left empty');
                    }
                    $id = $this->writer->user(
                        oldId: $oldId,
                        username: $username,
                        email: $emails[$oldId] ?? '',
                        passwordHash: $password,
                        primaryGroupId: $admin ? SystemGroup::Administrator->value : ($moderator ? SystemGroup::Moderator->value : SystemGroup::Registered->value),
                        groupIds: $mapped,
                        createdAt: self::time($row['created_at']),
                        lastActivityAt: self::time($row['last_seen_at'] ?? null),
                        state: $state,
                        signature: $signature[$oldId] ?? '',
                        website: trim(self::text($profileRow['website'] ?? '')),
                        location: trim(self::text($profileRow['location'] ?? '')),
                        timezone: trim(self::text($optionRow['timezone'] ?? '')),
                        locale: $this->writer->locale(self::text($row['locale'] ?? '') ?: ($this->settings['default_locale'] ?? 'en')),
                        showOnline: !self::flag($optionRow['hide_profile_and_presence'] ?? false) && !self::flag($optionRow['hide_presence'] ?? false),
                        allowConversations: self::flag($optionRow['allow_private_messages'] ?? true),
                        customTitle: trim(self::text($row['title'] ?? '')),
                        avatarPath: $avatar !== '' && self::isLocal($avatar) ? $this->localFile($avatar, 'avatar files missing') : null,
                        about: self::text($profileRow['bio_raw'] ?? ''),
                    );
                    // Discourse's profile address: /u/<username>, in any case.
                    $this->writer->name('user', mb_strtolower($username), $id);
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        if ($fullNames > 0) {
            $this->report->note("{$fullNames} members had a full name in Discourse; here they go by their username.");
        }
        if ($staged > 0) {
            $this->report->note("{$staged} members were staged in Discourse (they only wrote by e-mail); they can sign in after choosing a password.");
        }
        if ($avatarsWithoutPath) {
            $this->report->warn("Avatars were not imported: give Discourse's directory (--path) to bring them over.");
        }
        return $count;
    }

    /** Emoji the community added; most keep their names, so posts need no change. */
    private function customEmoji(): int
    {
        if (!$this->hasTable('custom_emojis')) {
            return 0;
        }
        $emoji = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('custom_emojis')} ORDER BY id") as $row) {
            $group = self::text($row['group'] ?? null);
            $url = self::text($this->source->scalar("SELECT url FROM {$this->table('uploads')} WHERE id = ?", [(int) $row['upload_id']]));
            $emoji[] = [
                'id' => (int) $row['id'],
                'codes' => [':' . self::text($row['name']) . ':'],
                'picture' => $url !== '' ? $url : "#{$row['id']}",
                // Files at S3 or another service are not here to be brought over.
                'path' => $this->from->path === '' ? null : $this->localFile($url, null) ?? '',
                'category' => $group === 'default' ? '' : str_replace('_', ' ', $group),
            ];
        }
        return $this->importSmilies($emoji);
    }

    /** Accounts at GitHub, Discord, Google … that members signed in with. */
    private function accounts(): int
    {
        if (!$this->hasTable('user_associated_accounts')) {
            return 0;
        }
        return $this->signInAccounts((function (): iterable {
            foreach ($this->batches('user_associated_accounts', 'id', 0, 'user_id IS NOT NULL') as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'service' => self::text($row['provider_name']), 'subject' => self::text($row['provider_uid']),
                    'at' => self::time($row['created_at'] ?? null), 'used' => self::time($row['last_used'] ?? null),
                ], $rows);
            }
        })());
    }

    private function forums(): int
    {
        $this->writer->removeDefaultForums();
        $this->reviewed = $this->reviewed();
        // Discourse's "Uncategorized" is a forum only when topics are in it.
        $uncategorized = self::int($this->settings['uncategorized_category_id'] ?? null);
        $topics = "SELECT 1 FROM {$this->table('topics')} WHERE category_id = ? AND archetype <> 'private_message' LIMIT 1";
        if ($uncategorized > 0 && $this->source->scalar($topics, [$uncategorized]) === null) {
            unset($this->categories[$uncategorized]);
        }
        $depth = function (int $id): int {
            for ($depth = 0; $depth < 5 && ($this->categories[$id]['parent'] ?? 0) > 0; $depth++) {
                $id = $this->categories[$id]['parent'];
            }
            return $depth;
        };
        $order = array_keys($this->categories);
        usort($order, fn (int $a, int $b): int => [$depth($a), $this->categories[$a]['position'], $a] <=> [$depth($b), $this->categories[$b]['position'], $b]);
        $created = 0;
        $this->atomically(function () use ($order, &$created): void {
            foreach ($order as $id) {
                $category = $this->categories[$id];
                if ($this->map->get('forum', $id) !== null) {
                    continue;
                }
                $node = $this->writer->node(
                    oldId: $id,
                    type: 'forum',
                    title: $category['name'],
                    parentId: $category['parent'] > 0 ? ($this->map->get('forum', $category['parent']) ?? 0) : 0,
                    displayOrder: $category['position'],
                    description: $category['description'],
                    threadTemplate: $category['template'],
                    sort: $category['sort'],
                );
                $this->writer->nodeAccess($node, $this->access($id));
                // Before Discourse 2.4 a category's address had no id: /c/<parent slug>/<slug>.
                $this->writer->name('forum', mb_strtolower($this->slugPath($id)), $node);
                $created++;
            }
        });
        $this->map->preload('forum');
        return $created;
    }

    private function slugPath(int $id): string
    {
        $path = [];
        for ($depth = 0; $depth < 5 && isset($this->categories[$id]); $depth++) {
            array_unshift($path, $this->categories[$id]['slug']);
            $id = $this->categories[$id]['parent'];
        }
        return implode('/', $path);
    }

    /**
     * The Discourse groups whose category permissions the members of each
     * of the board's groups have (guests: none, see access()).
     *
     * @return array<int, list<int>>
     */
    private function viewerGroups(): array
    {
        if ($this->viewerGroups !== []) {
            return $this->viewerGroups;
        }
        $base = [self::EVERYONE, self::LOGGED_IN, self::TRUST_LEVEL_0];
        $groups = [
            SystemGroup::Guest->value => [],
            SystemGroup::Registered->value => $base,
            SystemGroup::Moderator->value => [...$base, self::MODERATORS, self::STAFF],
        ];
        foreach (array_map(intval(...), $this->source->column("SELECT id FROM {$this->table('groups')}")) as $id) {
            $board = $this->map->get('group', $id);
            if ($board !== null && $id !== self::ADMINS && $id !== self::MODERATORS) {
                $groups[$board] = [...$base, $id];
            }
        }
        ksort($groups);
        return $this->viewerGroups = $groups;
    }

    /**
     * Who may see a category and its topics, reply there and start topics:
     * guests what is not restricted (and never post); members what their
     * Discourse groups were allowed (all of it where a category was open to
     * everyone without saying more).
     *
     * @return array<int, ForumAccess>
     */
    private function access(int $categoryId): array
    {
        $category = $this->categories[$categoryId] ?? ['restricted' => false];
        $permissions = $this->permissions[$categoryId] ?? [];
        $access = [];
        foreach ($this->viewerGroups() as $board => $groups) {
            if ($board === SystemGroup::Guest->value) {
                $access[$board] = new ForumAccess(view: !$category['restricted'], read: !$category['restricted'], start: false, reply: false);
                continue;
            }
            $best = !$category['restricted'] && $permissions === [] ? self::FULL : null;
            foreach ($groups as $group) {
                if (isset($permissions[$group])) {
                    $best = min($permissions[$group], $best ?? $permissions[$group]);
                }
            }
            $sees = !$category['restricted'] || $best !== null;
            $access[$board] = new ForumAccess(
                view: $sees,
                read: $sees,
                start: $best === self::FULL,
                reply: $best !== null && $best <= self::CREATE_POST,
                threadsHeld: $board !== SystemGroup::Moderator->value && ($this->reviewed[$categoryId]['topics'] ?? false),
                repliesHeld: $board !== SystemGroup::Moderator->value && ($this->reviewed[$categoryId]['replies'] ?? false),
            );
        }
        return $access;
    }

    /**
     * What waited for approval, by category: a setting of its own today, a
     * custom field before.
     *
     * @return array<int, array{topics?: bool, replies?: bool}>
     */
    private function reviewed(): array
    {
        $reviewed = [];
        foreach (['topics' => 'require_topic_approval', 'replies' => 'require_reply_approval'] as $what => $name) {
            $categories = [];
            if ($this->hasTable('category_settings') && $this->hasColumn('category_settings', $name)) {
                $categories = $this->source->column("SELECT category_id FROM {$this->table('category_settings')} WHERE {$name} = ?", [true]);
            } elseif ($this->hasTable('category_custom_fields')) {
                $categories = $this->source->column("SELECT category_id FROM {$this->table('category_custom_fields')} WHERE name = ? AND value IN ('t', 'true')", [$name]);
            }
            foreach ($categories as $category) {
                $reviewed[(int) $category][$what] = true;
            }
        }
        return $reviewed;
    }

    /** A forum for topics of no category (or one that is gone), open to everyone as Discourse's uncategorized topics were. */
    private function extraForum(): int
    {
        if ($this->extraForum > 0) {
            return $this->extraForum;
        }
        $existing = $this->writer->named('forum-extra', 'uncategorized');
        if ($existing !== null) {
            return $this->extraForum = $existing;
        }
        $id = $this->writer->node(oldId: 1, type: 'forum', title: 'Uncategorized', parentId: 0, displayOrder: 10_000, mapAs: 'forum-extra');
        $this->writer->nodeAccess($id, $this->access(0));
        $this->writer->name('forum-extra', 'uncategorized', $id);
        return $this->extraForum = $id;
    }

    private function threads(): int
    {
        $count = 0;
        $unlisted = 0;
        $tags = $this->tagNames !== [];
        foreach ($this->batches('topics', 'id', $this->map->last('thread'), "archetype <> 'private_message'") as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $tagsOf = [];
            if ($tags) {
                foreach ($this->source->select("SELECT topic_id, tag_id FROM {$this->table('topic_tags')} WHERE topic_id IN (?) ORDER BY id", [$ids]) as $row) {
                    $tag = (int) $row['tag_id'];
                    if (isset($this->hiddenTags[$tag])) {
                        $this->report->count('tags only some groups could see, left out of topics');
                    } elseif (isset($this->tagNames[$tag])) {
                        $tagsOf[(int) $row['topic_id']][] = $this->tagNames[$tag];
                    }
                }
            }
            $count += $this->atomically(function () use ($rows, $tagsOf, &$unlisted): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $category = self::int($row['category_id'] ?? null);
                    $node = $this->map->get('forum', $category) ?? $this->extraForum();
                    $user = $this->user($row['user_id'] ?? null);
                    $createdAt = self::time($row['created_at']);
                    // An unlisted topic (Discourse showed it only to those with its address) is for moderators here.
                    $state = match (true) {
                        ($row['deleted_at'] ?? null) !== null => 'deleted',
                        !self::flag($row['visible'] ?? true) => 'moderated',
                        default => 'visible',
                    };
                    $unlisted += $state === 'moderated' ? 1 : 0;
                    // A pin ends at pinned_until; Discourse unpins the topic then.
                    $pinnedUntil = ($row['pinned_until'] ?? null) !== null ? self::time($row['pinned_until']) : 0;
                    $pinned = (($row['pinned_at'] ?? null) !== null || self::flag($row['pinned_globally'] ?? false))
                        && ($pinnedUntil === 0 || $pinnedUntil > $this->writer->now());
                    $id = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: $node,
                        userId: $user,
                        username: $this->authorName($row['user_id'] ?? null, $user),
                        title: (string) $row['title'],
                        createdAt: $createdAt,
                        viewCount: self::int($row['views'] ?? 0),
                        sticky: $pinned,
                        locked: self::flag($row['closed'] ?? false) || self::flag($row['archived'] ?? false),
                        state: $state,
                        stickyUntil: $pinnedUntil,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('thread', $id, $this->user($row['deleted_by_id'] ?? null), self::time($row['deleted_at']));
                    }
                    if (isset($tagsOf[$oldId])) {
                        $this->writer->tags($id, $user, $tagsOf[$oldId], $createdAt);
                    }
                    if ($this->categories[$category]['solved'] ?? false) {
                        $this->writer->question($id);
                    }
                    // Pinned globally: shown at the top of every category until it is unpinned.
                    if ($pinned && self::flag($row['pinned_globally'] ?? false)) {
                        $this->writer->announce($id, 0, ($row['pinned_at'] ?? null) !== null ? self::time($row['pinned_at']) : $createdAt, $pinnedUntil);
                    }
                }
                return count($rows);
            });
        }
        if ($unlisted > 0) {
            $this->report->note("{$unlisted} topics were unlisted in Discourse; here they await approval, so only moderators see them.");
        }
        return $count;
    }

    private function posts(): int
    {
        $count = 0;
        $whispers = 0;
        $wikis = 0;
        $featured = $this->hasColumn('topics', 'featured_link');
        $condition = 'post_type IN (' . self::REGULAR . ', ' . self::MODERATOR_ACTION . ', ' . self::WHISPER . ')';
        foreach ($this->batches('posts', 'id', $this->map->last('post'), $condition, [], 250) as $rows) {
            $topicIds = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['topic_id'], $rows)));
            $threads = $this->map->many('thread', $topicIds);
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($threads[(int) $row['topic_id']])));
            if ($rows === []) {
                continue;
            }
            $links = [];
            if ($featured) {
                foreach ($this->source->select("SELECT id, featured_link FROM {$this->table('topics')} WHERE id IN (?) AND featured_link IS NOT NULL", [$topicIds]) as $row) {
                    $links[(int) $row['id']] = trim(self::text($row['featured_link']));
                }
            }
            $polls = $this->threadPolls($topicIds);
            [$attachments, $addresses] = $this->files($rows);
            $count += $this->atomically(function () use ($rows, $threads, $links, $polls, $attachments, $addresses, &$whispers, &$wikis): int {
                $this->numbers = [];
                foreach ($rows as $row) {
                    $oldId = (int) $row['id'];
                    $topic = (int) $row['topic_id'];
                    $user = $this->user($row['user_id'] ?? null);
                    $whisper = self::int($row['post_type']) === self::WHISPER;
                    $state = match (true) {
                        ($row['deleted_at'] ?? null) !== null => 'deleted',
                        // Whispers (for staff) and posts the community's flags hid are for moderators here.
                        $whisper, self::flag($row['hidden'] ?? false) => 'moderated',
                        default => 'visible',
                    };
                    $whispers += $whisper ? 1 : 0;
                    $wikis += self::flag($row['wiki'] ?? false) ? 1 : 0;
                    $thread = $polls[$topic] ?? null;
                    $poll = $thread !== null && $thread['post'] === $oldId ? $thread['name'] : null;
                    $message = $this->markdown()->convert(self::text($row['raw']), $attachments[$oldId] ?? [], $addresses, $poll);
                    $number = self::int($row['post_number']);
                    if ($number === 1 && ($links[$topic] ?? '') !== '' && preg_match('~^https?://\S+$~i', $links[$topic]) === 1) {
                        // A topic's featured link, shown above its first post.
                        $message = '<' . $links[$topic] . ">\n\n" . $message;
                    }
                    $version = self::int($row['version'] ?? 1);
                    $id = $this->writer->post(
                        oldId: $oldId,
                        threadId: $threads[$topic],
                        userId: $user,
                        username: $this->authorName($row['user_id'] ?? null, $user),
                        createdAt: self::time($row['created_at']),
                        message: $message,
                        attachments: isset($attachments[$oldId]) ? $this->writer->pendingAttachments(self::fileKey($oldId)) : [],
                        state: $state,
                        editCount: max(0, $version - 1),
                        lastEditAt: $version > 1 ? self::time($row['last_version_at'] ?? ($row['updated_at'] ?? null)) : 0,
                        lastEditUserId: $version > 1 ? $this->user($row['last_editor_id'] ?? null) : 0,
                    );
                    if ($state === 'deleted') {
                        $this->writer->deletion('post', $id, $this->user($row['deleted_by_id'] ?? null), self::time($row['deleted_at']));
                    }
                    // A post's address: /t/<slug>/<topic>/<number>.
                    $this->numbers[$topic . '/' . $number] = $id;
                }
                $this->writer->names('post-number', $this->numbers);
                $this->numbers = [];
                return count($rows);
            });
        }
        $this->warnAboutFiles();
        if ($whispers > 0) {
            $this->report->note("{$whispers} whispers (posts only staff saw) await approval here, so only moderators see them.");
        }
        if ($wikis > 0) {
            $this->report->note("{$wikis} wiki posts are ordinary posts here: their authors and moderators can edit them.");
        }
        return $count;
    }

    /** Says once that uploads stayed where they were: posts or personal messages show some. */
    private function warnAboutFiles(): void
    {
        if ($this->filesWithoutPath) {
            $this->filesWithoutPath = false;
            $this->report->warn("Uploads were not imported: give Discourse's directory (--path) to bring them over. What shows them links to where they were.");
        }
    }

    /**
     * The poll that becomes each topic's thread's poll here: the first of
     * its first post that has one (a thread here has one poll; ranked-choice
     * polls the board cannot hold).
     *
     * @param list<int> $topicIds
     * @return array<int, array{post: int, name: string}|null>
     */
    private function threadPolls(array $topicIds): array
    {
        $missing = array_values(array_filter($topicIds, fn (int $id): bool => !array_key_exists($id, $this->threadPolls)));
        if ($missing !== [] && $this->hasTable('polls')) {
            if (count($this->threadPolls) > 5000) {
                $this->threadPolls = [];
            }
            foreach ($missing as $id) {
                $this->threadPolls[$id] = null;
            }
            foreach ($this->source->select(
                "SELECT p.id, p.post_id, p.name, ps.topic_id FROM {$this->table('polls')} p INNER JOIN {$this->table('posts')} ps ON ps.id = p.post_id
                 WHERE ps.topic_id IN (?) AND ps.deleted_at IS NULL AND ps.post_type IN (" . self::REGULAR . ', ' . self::MODERATOR_ACTION . ') AND p.type <> ' . self::RANKED_CHOICE . '
                 ORDER BY ps.topic_id, ps.post_number, p.id',
                [$missing],
            ) as $row) {
                $this->threadPolls[(int) $row['topic_id']] ??= ['post' => (int) $row['post_id'], 'name' => (string) $row['name']];
            }
        }
        return array_intersect_key($this->threadPolls, array_flip($topicIds));
    }

    /**
     * Copies the uploads that the posts show (those Discourse stored itself;
     * files on S3 or another service stay links) before the posts are
     * written: each post claims its copies by its key. An upload several
     * posts show is copied for each.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array{array<int, array<string, int>>, array<string, string>} post => upload SHA-1 => attachment here;
     *         and where the uploads are (SHA-1 => address)
     */
    private function files(array $rows): array
    {
        $wanted = [];
        foreach ($rows as $row) {
            $uploads = $this->markdown()->uploads(self::text($row['raw']));
            if ($uploads !== []) {
                $wanted[(int) $row['id']] = $uploads;
            }
        }
        if ($wanted === [] || !$this->hasTable('uploads')) {
            return [[], []];
        }
        $known = $this->uploads(array_values(array_unique(array_merge(...array_values($wanted)))));
        $addresses = array_map(static fn (array $upload): string => self::text($upload['url']), $known);
        $local = array_filter($known, static fn (array $upload): bool => self::isLocal(self::text($upload['url'])));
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
            $key = self::fileKey($postId);
            $this->writer->discardPending($key);
            foreach (array_values(array_unique($uploads)) as $sha1) {
                $upload = $local[$sha1] ?? null;
                if ($upload === null) {
                    continue;
                }
                $attachment = $this->writer->attachment(
                    oldId: null,
                    path: $this->localFile(self::text($upload['url']), null) ?? '',
                    filename: trim(self::text($upload['original_filename'])) ?: basename(self::text($upload['url'])),
                    userId: $this->user($upload['user_id'] ?? null) ?: $this->user($authors[$postId] ?? null),
                    key: $key,
                    createdAt: self::time($upload['created_at'] ?? null),
                );
                if ($attachment !== null) {
                    $files[$postId][$sha1] = $attachment;
                }
            }
        }
        return [$files, $addresses];
    }

    /** What the files of a post wait under; a personal message is made of posts, too. */
    private static function fileKey(int $postId): string
    {
        return "import:discourse:{$postId}";
    }

    /**
     * Uploads by their SHA-1.
     *
     * @param list<string> $sha1s
     * @return array<string, array<string, scalar|null>>
     */
    private function uploads(array $sha1s): array
    {
        $known = [];
        foreach (array_chunk($sha1s, 200) as $chunk) {
            foreach ($this->source->select("SELECT * FROM {$this->table('uploads')} WHERE sha1 IN (?) ORDER BY id", [$chunk]) as $row) {
                $known[strtolower(self::text($row['sha1']))] ??= $row;
            }
        }
        return $known;
    }

    /**
     * Where an upload Discourse stored itself ("/uploads/default/original/1X/….png")
     * lies below its directory: public/uploads in a source install, uploads in
     * the shared directory of a Docker install (/var/discourse/shared/standalone).
     */
    private function localFile(string $url, ?string $missing): ?string
    {
        $position = strpos($url, '/uploads/');
        $relative = $position !== false ? self::relative(substr($url, $position + 9)) : null;
        if ($relative === null || $this->from->path === '') {
            return null;
        }
        foreach (['public/uploads/', 'uploads/', ''] as $directory) {
            $path = (string) $this->from->file($directory . $relative);
            if (is_file($path)) {
                return $path;
            }
        }
        if ($missing !== null) {
            $this->report->count($missing);
        }
        return null;
    }

    /** discourse-solved: an accepted answer makes its topic a solved question here (the first, where a topic had several). */
    private function solutions(): int
    {
        $solved = [];
        $several = 0;
        $count = 0;
        if ($this->hasTable('discourse_solved_topic_answers') && $this->hasTable('discourse_solved_solved_topics')) {
            // Since 2026 a topic may have several answers.
            foreach ($this->batches('discourse_solved_topic_answers', 'id', 0, '1 = 1', [], 1000) as $rows) {
                $topics = array_map(intval(...), $this->source->pairs(
                    "SELECT id, topic_id FROM {$this->table('discourse_solved_solved_topics')} WHERE id IN (?)",
                    [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['solved_topic_id'], $rows)))],
                ));
                $count += $this->accept(array_map(static fn (array $row): array => [$topics[(int) $row['solved_topic_id']] ?? 0, (int) $row['answer_post_id']], $rows), $solved, $several);
            }
        } elseif ($this->hasTable('discourse_solved_solved_topics') && $this->hasColumn('discourse_solved_solved_topics', 'answer_post_id')) {
            foreach ($this->batches('discourse_solved_solved_topics', 'id', 0, 'answer_post_id IS NOT NULL', [], 1000) as $rows) {
                $count += $this->accept(array_map(static fn (array $row): array => [(int) $row['topic_id'], (int) $row['answer_post_id']], $rows), $solved, $several);
            }
        } elseif ($this->hasTable('topic_custom_fields')) {
            // Before 2025 discourse-solved kept the answer in a custom field of the topic.
            foreach ($this->batches('topic_custom_fields', 'id', 0, "name = 'accepted_answer_post_id'", [], 1000) as $rows) {
                $count += $this->accept(array_map(static fn (array $row): array => [(int) $row['topic_id'], self::int($row['value'])], $rows), $solved, $several);
            }
        }
        if ($several > 0) {
            $this->report->note("{$several} further accepted answers were left out: a question here has one solution, the answer accepted first.");
        }
        return $count;
    }

    /**
     * Accepted answers as Discourse's topic and post ids: each makes its
     * thread a solved question, unless the thread already has a solution.
     *
     * @param list<array{int, int}> $answers
     * @param array<int, true> $solved the threads that have their solution, by id
     * @param int $several how many answers were left out for that
     */
    private function accept(array $answers, array &$solved, int &$several): int
    {
        return $this->atomically(function () use ($answers, &$solved, &$several): int {
            $done = 0;
            foreach ($answers as [$topic, $post]) {
                $thread = $this->map->get('thread', $topic);
                $answer = $this->map->get('post', $post);
                if ($thread === null || $answer === null) {
                    continue;
                }
                if (isset($solved[$thread])) {
                    $several++;
                    continue;
                }
                $solved[$thread] = true;
                $this->writer->question($thread, $answer);
                $done++;
            }
            return $done;
        });
    }

    /**
     * discourse-topic-voting: a category with votes is a forum for
     * suggestions here, and its topics are suggestions with the votes they
     * had, those of closed topics too.
     */
    private function suggestions(): int
    {
        // The plugin renamed its tables and its settings in 2024.
        $tables = array_find(['topic_voting', 'discourse_voting'], fn (string $prefix): bool => $this->hasTable($prefix . '_votes') && $this->hasTable($prefix . '_category_settings'));
        if ($tables === null || !self::isOn($this->settings['topic_voting_enabled'] ?? $this->settings['voting_enabled'] ?? 'true')) {
            return 0;
        }
        $categories = [];
        foreach ($this->source->select("SELECT category_id FROM {$this->table($tables . '_category_settings')}") as $row) {
            $category = self::int($row['category_id']);
            $forum = $this->map->get('forum', $category);
            if ($forum !== null) {
                $this->writer->forumMode($forum, ForumMode::Suggestions);
                $categories[] = $category;
            }
        }
        $count = 0;
        foreach ($categories !== [] ? $this->batches('topics', 'id', 0, "category_id IN (?) AND archetype <> 'private_message'", [$categories]) : [] as $rows) {
            $votes = [];
            $topics = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            foreach ($this->source->select("SELECT topic_id, user_id, created_at FROM {$this->table($tables . '_votes')} WHERE topic_id IN (?)", [$topics]) as $vote) {
                $votes[self::int($vote['topic_id'])][$this->user(self::int($vote['user_id']))] = self::time($vote['created_at']);
            }
            $count += $this->atomically(function () use ($topics, $votes): int {
                $done = 0;
                foreach ($topics as $topic) {
                    $thread = $this->map->get('thread', $topic);
                    if ($thread !== null) {
                        $this->writer->suggestion($thread, SuggestionStatus::Open, $votes[$topic] ?? []);
                        $done++;
                    }
                }
                return $done;
            });
        }
        if ($count > 0) {
            $this->report->note("Topics with votes in Discourse have no status: all {$count} suggestions are open for votes now. Their pages set another, and Admin → Batch changes sets it for many at once, those of closed threads for example.");
        }
        return $count;
    }

    /**
     * Polls (Discourse's poll plugin). A thread here has one poll: its
     * topic's first; the others stay in their posts as lists of their options.
     */
    private function polls(): int
    {
        if (!$this->hasTable('polls') || !$this->hasTable('poll_options') || !$this->hasTable('poll_votes')) {
            return 0;
        }
        $count = 0;
        $listed = 0;
        $ranked = 0;
        $staffOnly = 0;
        foreach ($this->batches('polls', 'id', 0, '1 = 1', [], 100) as $rows) {
            $postIds = array_values(array_unique(array_map(static fn (array $row): int => self::int($row['post_id']), $rows)));
            $topics = array_map(intval(...), $this->source->pairs("SELECT id, topic_id FROM {$this->table('posts')} WHERE id IN (?)", [$postIds]));
            $chosen = $this->threadPolls(array_values(array_unique(array_values($topics))));
            foreach ($rows as $row) {
                $pollId = (int) $row['id'];
                $topic = $topics[self::int($row['post_id'])] ?? 0;
                $thread = $this->map->get('thread', $topic);
                if ($thread === null || $this->map->get('poll', $pollId) !== null) {
                    continue;
                }
                $first = $chosen[$topic] ?? null;
                $mine = $first !== null && $first['post'] === self::int($row['post_id']) && $first['name'] === (string) $row['name'];
                if (!$mine) {
                    self::int($row['type'] ?? 0) === self::RANKED_CHOICE ? $ranked++ : $listed++;
                    continue;
                }
                $index = [];
                $labels = [];
                foreach ($this->source->select("SELECT id, html FROM {$this->table('poll_options')} WHERE poll_id = ? ORDER BY id", [$pollId]) as $option) {
                    $index[(int) $option['id']] = count($labels);
                    $labels[] = self::optionText(self::text($option['html']));
                }
                $createdAt = self::time($row['created_at'] ?? null);
                $votes = [];
                foreach ($this->source->select("SELECT poll_option_id, user_id, created_at FROM {$this->table('poll_votes')} WHERE poll_id = ?", [$pollId]) as $vote) {
                    $user = $this->user($vote['user_id']);
                    $option = $index[self::int($vote['poll_option_id'])] ?? null;
                    if ($user > 0 && $option !== null) {
                        $votes[] = ['user' => $user, 'option' => $option, 'at' => self::time($vote['created_at'] ?? null) ?: $createdAt];
                    }
                }
                $type = self::int($row['type'] ?? 0);
                $results = self::int($row['results'] ?? 0);
                $staffOnly += $results === 3 ? 1 : 0;
                $closed = self::int($row['status'] ?? 0) === 1;
                $title = trim(self::text($row['title'] ?? ''));
                $added = $this->atomically(function () use ($thread, $topic, $title, $labels, $votes, $type, $row, $results, $closed, $createdAt, $pollId): bool {
                    $added = $this->writer->poll(
                        threadId: $thread,
                        // A poll without a title asks what its topic asks.
                        question: $title !== '' ? $title : self::text($this->source->scalar("SELECT title FROM {$this->table('topics')} WHERE id = ?", [$topic])),
                        options: $labels,
                        votes: $votes,
                        // Multiple choice up to its maximum (any number of the options without one); else one.
                        maxChoices: $type === 1 ? (self::int($row['max'] ?? 0) ?: count($labels)) : 1,
                        changeVote: true,
                        closeAt: $closed ? (self::time($row['closed_at'] ?? null) ?: $this->writer->now()) : self::time($row['close_at'] ?? null),
                        createdAt: $createdAt,
                        results: match ($results) {
                            1 => PollResults::AfterVote,
                            2, 3 => PollResults::AfterClose,
                            default => PollResults::Always,
                        },
                    );
                    if ($added) {
                        $this->map->set('poll', $pollId, $thread);
                    }
                    return $added;
                });
                $count += $added ? 1 : 0;
            }
        }
        if ($listed > 0) {
            $this->report->note("{$listed} polls stay in their posts as lists of their options: a thread here has one poll, and their topics had another before them.");
        }
        if ($ranked > 0) {
            $this->report->note("{$ranked} ranked-choice polls stay in their posts as lists of their options: the board's polls do not rank.");
        }
        if ($staffOnly > 0) {
            $this->report->note("{$staffOnly} polls showed their results only to staff; here everyone sees them once the poll has closed.");
        }
        return $count;
    }

    /** A poll option's text: Discourse keeps it as HTML, with emoji as images (named in their "alt"). */
    private static function optionText(string $html): string
    {
        $html = preg_replace('~<img\s[^>]*?\balt="([^"]*)"[^>]*>~i', '$1', $html) ?? $html;
        return DiscourseMarkdown::emojiCharacters(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''));
    }

    /**
     * Reactions of discourse-reactions where the board has the same emoji
     * (or one close to it), then likes as the board's reaction for
     * Discourse's like (its heart). A member reacts to a post once here:
     * Discourse counted most reactions as likes too, so for those the
     * reaction is kept.
     */
    private function reactions(): int
    {
        $count = 0;
        if ($this->hasTable('discourse_reactions_reactions') && $this->hasTable('discourse_reactions_reaction_users')) {
            $reactions = [];
            $unmatched = [];
            $last = 0;
            while (true) {
                $rows = $this->source->select(
                    "SELECT ru.id, ru.post_id, ru.user_id, ru.created_at, r.reaction_value FROM {$this->table('discourse_reactions_reaction_users')} ru
                     INNER JOIN {$this->table('discourse_reactions_reactions')} r ON r.id = ru.reaction_id WHERE ru.id > ? ORDER BY ru.id LIMIT 1000",
                    [$last],
                );
                if ($rows === []) {
                    break;
                }
                $last = (int) $rows[array_key_last($rows)]['id'];
                $count += $this->react($rows, function (array $row) use (&$reactions, &$unmatched): ?int {
                    $name = trim(self::text($row['reaction_value']));
                    if (!array_key_exists($name, $reactions)) {
                        $reactions[$name] = $this->writer->reactionByName($name);
                    }
                    if ($reactions[$name] === null) {
                        $unmatched[$name] = true;
                    }
                    return $reactions[$name];
                });
            }
            if ($unmatched !== []) {
                $names = array_keys($unmatched);
                sort($names);
                $this->report->note('Reactions the board has no emoji for were left out (likes among them are likes here): ' . implode(', ', $names) . '. Add them as reactions and import again to bring them over.');
            }
        }
        if ($this->hasTable('post_actions')) {
            $like = $this->writer->reactionByName(trim($this->settings['discourse_reactions_reaction_for_like'] ?? '') ?: 'heart') ?? $this->writer->likeReaction();
            foreach ($like !== null ? $this->batches('post_actions', 'id', 0, 'post_action_type_id = ? AND deleted_at IS NULL', [self::LIKE], 1000) : [] as $rows) {
                $count += $this->react($rows, static fn (array $row): ?int => $like);
            }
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

    /**
     * Personal messages: the members they were sent to and the members of
     * the groups they were sent to (as the groups are now) take part;
     * members who wrote in one and were removed from it have left it.
     * Messages only Discourse itself or its bots took part in (welcome
     * messages, discobot's tutorial) are left out.
     */
    private function conversations(): int
    {
        $count = 0;
        $alone = 0;
        $withGroups = false;
        $condition = "archetype = 'private_message' AND deleted_at IS NULL";
        foreach ($this->batches('topics', 'id', $this->map->last('conversation'), $condition, [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            $allowed = [];
            foreach ($this->source->select("SELECT topic_id, user_id FROM {$this->table('topic_allowed_users')} WHERE topic_id IN (?)", [$ids]) as $row) {
                $allowed[(int) $row['topic_id']][(int) $row['user_id']] = true;
            }
            if ($this->hasTable('topic_allowed_groups')) {
                foreach ($this->source->select("SELECT topic_id, group_id FROM {$this->table('topic_allowed_groups')} WHERE topic_id IN (?)", [$ids]) as $row) {
                    $withGroups = true;
                    foreach ($this->groupMembers((int) $row['group_id']) as $member) {
                        $allowed[(int) $row['topic_id']][$member] = true;
                    }
                }
            }
            $posts = [];
            foreach ($this->source->select(
                "SELECT * FROM {$this->table('posts')} WHERE topic_id IN (?) AND deleted_at IS NULL AND post_type IN (" . self::REGULAR . ', ' . self::MODERATOR_ACTION . ') ORDER BY topic_id, post_number',
                [$ids],
            ) as $post) {
                $posts[(int) $post['topic_id']][] = $post;
            }
            $read = [];
            if ($this->hasTable('topic_users')) {
                foreach ($this->source->select("SELECT topic_id, user_id, last_read_post_number FROM {$this->table('topic_users')} WHERE topic_id IN (?)", [$ids]) as $row) {
                    $read[(int) $row['topic_id']][(int) $row['user_id']] = self::int($row['last_read_post_number'] ?? 0);
                }
            }
            $kept = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $stored = $posts[$id] ?? [];
                $last = max([0, ...array_map(static fn (array $post): int => self::int($post['post_number']), $stored)]);
                $authors = array_map(static fn (array $post): int => self::int($post['user_id'] ?? null), $stored);
                $participants = [];
                $left = [];
                foreach (array_unique([...array_keys($allowed[$id] ?? []), ...$authors]) as $member) {
                    $user = $this->user($member);
                    if ($user > 0) {
                        $participants[$user] = ($read[$id][$member] ?? 0) >= $last;
                        if (!isset($allowed[$id][$member])) {
                            $left[] = $user;
                        }
                    }
                }
                if ($stored === [] || count($participants) < 2) {
                    $alone++;
                    continue;
                }
                $kept[$id] = ['title' => (string) $row['title'], 'posts' => $stored, 'participants' => $participants, 'left' => $left];
            }
            [$attachments, $addresses] = $this->files(array_merge(...array_column($kept, 'posts')));
            $count += $this->atomically(function () use ($kept, $attachments, $addresses): int {
                $done = 0;
                foreach ($kept as $id => $topic) {
                    $messages = $this->messages($topic['posts'], $attachments, $addresses);
                    $done += $this->writer->conversation($id, $topic['title'], $topic['participants'], $messages, $topic['left']) !== null ? 1 : 0;
                }
                return $done;
            });
        }
        $this->warnAboutFiles();
        if ($withGroups) {
            $this->report->note('Messages sent to a group now have the members of that group as participants.');
        }
        if ($alone > 0) {
            $this->report->note("{$alone} personal messages were left out: fewer than two members took part (messages from Discourse itself or its bots).");
        }
        return $count;
    }

    /**
     * The posts of a personal message as a conversation's messages.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param array<int, array<string, int>> $attachments as files() copied them
     * @param array<string, string> $addresses where the uploads are, as files() found them
     * @return list<array{user: int, username: string, at: int, message: string, ip: string, files: string}>
     */
    private function messages(array $rows, array $attachments, array $addresses): array
    {
        $messages = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $user = $this->user($row['user_id'] ?? null);
            $messages[] = [
                'user' => $user,
                'username' => $this->authorName($row['user_id'] ?? null, $user),
                'at' => self::time($row['created_at']),
                'message' => $this->markdown()->convert(self::text($row['raw']), $attachments[$id] ?? [], $addresses),
                'ip' => '',
                'files' => isset($attachments[$id]) ? self::fileKey($id) : '',
            ];
        }
        return $messages;
    }

    /**
     * The members of a group (Discourse's ids), as the group is now.
     *
     * @return list<int>
     */
    private function groupMembers(int $groupId): array
    {
        return $this->groupMembers[$groupId] ??= array_map(self::int(...), $this->source->column("SELECT user_id FROM {$this->table('group_users')} WHERE group_id = ?", [$groupId]));
    }

    /** Suspensions still running are bans until they end, with the reason staff gave; silenced members are pointed out. */
    private function suspensions(): int
    {
        $count = 0;
        $now = $this->writer->now();
        foreach ($this->batches('users', 'id', 0, 'suspended_till IS NOT NULL') as $rows) {
            $reasons = $this->staffReasons(self::SUSPEND_USER, $rows);
            $count += $this->atomically(function () use ($rows, $reasons, $now): int {
                $done = 0;
                foreach ($rows as $row) {
                    $until = self::time($row['suspended_till']);
                    $user = $this->user($row['id']);
                    if ($user > 0 && $this->writer->ban($user, $reasons[(int) $row['id']] ?? '', self::time($row['suspended_at'] ?? null) ?: $now, $until >= self::FOREVER ? 0 : $until)) {
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** Members who may read, but not write. */
    private function silenced(): int
    {
        if (!$this->hasColumn('users', 'silenced_till')) {
            return 0;
        }
        return $this->heldMembers((function (): iterable {
            foreach ($this->batches('users', 'id', 0, 'silenced_till > ?', [gmdate('Y-m-d H:i:s', $this->writer->now())]) as $rows) {
                $reasons = $this->staffReasons(self::SILENCE_USER, $rows);
                foreach ($rows as $row) {
                    $until = self::time($row['silenced_till']);
                    yield ['member' => (int) $row['id'], 'ends' => $until >= self::FOREVER ? 0 : $until, 'reason' => $reasons[(int) $row['id']] ?? ''];
                }
            }
        })());
    }

    /**
     * Why the staff did something to members, from Discourse's log.
     *
     * @param list<array<string, scalar|null>> $members
     * @return array<int, string>
     */
    private function staffReasons(int $action, array $members): array
    {
        $reasons = [];
        foreach ($this->hasTable('user_histories') ? $this->source->select(
            "SELECT target_user_id, details FROM {$this->table('user_histories')} WHERE action = ? AND target_user_id IN (?) ORDER BY id",
            [$action, array_map(static fn (array $row): int => (int) $row['id'], $members)],
        ) : [] as $row) {
            $reasons[(int) $row['target_user_id']] = trim(self::text($row['details']));
        }
        return $reasons;
    }

    /**
     * Official warnings, which Discourse sends as messages, and what the
     * staff had noted about members (discourse-user-notes keeps a list for
     * each, as JSON; of the notes it adds itself, the import brings what
     * they are about).
     */
    private function warningsAndNotes(): int
    {
        $warnings = function (): iterable {
            foreach ($this->hasTable('user_warnings') ? $this->batches('user_warnings', 'id', 0) : [] as $rows) {
                $topics = array_map(static fn (array $row): int => (int) $row['topic_id'], $rows);
                $titles = array_column($this->source->select("SELECT id, title FROM {$this->table('topics')} WHERE id IN (?)", [$topics]), 'title', 'id');
                $texts = $this->openingPosts($topics);
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['user_id'], 'by' => self::int($row['created_by_id'] ?? null), 'at' => self::time($row['created_at'] ?? null),
                    'reason' => self::text($titles[(int) $row['topic_id']] ?? ''), 'message' => $texts[(int) $row['topic_id']] ?? '',
                ], $rows);
            }
        };
        $notes = function (): iterable {
            foreach ($this->hasTable('plugin_store_rows') ? $this->batches('plugin_store_rows', 'id', 0, "plugin_name = 'user_notes'") : [] as $rows) {
                $batch = [];
                foreach ($rows as $row) {
                    foreach (Value::list(json_decode(self::text($row['value'] ?? null), true)) as $note) {
                        if (is_array($note) && self::int($note['created_by'] ?? null) > 0) {
                            $batch[] = ['member' => self::int($note['user_id'] ?? null), 'by' => self::int($note['created_by'] ?? null), 'body' => self::text($note['raw'] ?? null), 'at' => self::time($note['created_at'] ?? null)];
                        }
                    }
                }
                yield $batch;
            }
        };
        return $this->warnings($warnings()) + $this->memberNotes($notes());
    }

    /**
     * What the first posts of some topics say.
     *
     * @param list<int> $topics
     * @return array<int, string>
     */
    private function openingPosts(array $topics): array
    {
        $texts = [];
        foreach ($topics === [] ? [] : $this->source->select("SELECT topic_id, raw FROM {$this->table('posts')} WHERE post_number = 1 AND topic_id IN (?)", [$topics]) as $row) {
            $texts[(int) $row['topic_id']] = self::text($row['raw']);
        }
        return $texts;
    }

    /** Flagged posts the staff had not reviewed. What a member had told them is the message Discourse made of it. */
    private function reported(): int
    {
        if (!$this->hasTable('reviewables') || !$this->hasTable('reviewable_scores')) {
            return 0;
        }
        return $this->openReports((function (): iterable {
            foreach ($this->batches('reviewables', 'id', 0, "status = 0 AND type = 'ReviewableFlaggedPost'") as $rows) {
                $scores = $this->source->select("SELECT * FROM {$this->table('reviewable_scores')} WHERE status = 0 AND reviewable_id IN (?) ORDER BY id", [array_map(static fn (array $row): int => (int) $row['id'], $rows)]);
                $told = $this->openingPosts(array_values(array_filter(array_map(static fn (array $row): int => self::int($row['meta_topic_id'] ?? null), $scores))));
                $reports = [];
                foreach ($scores as $row) {
                    $by = self::int($row['user_id']);
                    $reports[(int) $row['reviewable_id']][] = [
                        // Discourse itself flags as well, such as posts with watched words.
                        'by' => max(0, $by), 'name' => $by < 0 ? 'Discourse' : '', 'at' => self::time($row['created_at'] ?? null),
                        'reason' => trim($this->moderation->reason(match (self::int($row['reviewable_score_type'])) {
                            3 => 'off_topic', 4 => 'inappropriate', 8 => 'spam', 10 => 'illegal', default => '',
                        }) . "\n" . ($told[self::int($row['meta_topic_id'] ?? null)] ?? '')),
                    ];
                }
                foreach ($rows as $row) {
                    if (isset($reports[(int) $row['id']])) {
                        yield ['post' => self::int($row['target_id'] ?? null), 'reports' => $reports[(int) $row['id']]];
                    }
                }
            }
        })());
    }

    /** Names and mail domains nobody could register with; Discourse stores these settings once somebody changed them. */
    private function refused(): int
    {
        $list = static fn (string $setting): array => array_values(array_filter(array_map(trim(...), explode('|', $setting)), static fn (string $entry): bool => $entry !== ''));
        return $this->registrationRules(
            $list($this->settings['reserved_usernames'] ?? ''),
            // A domain stood for those below it, too.
            array_map(static fn (string $domain): string => '*.' . ltrim($domain, '*.@'), $list($this->settings['blocked_email_domains'] ?? $this->settings['email_domains_blacklist'] ?? '')),
        );
    }

    /**
     * Topics, categories and tags members watched (by e-mail unless they
     * turned e-mails off). Tracking and muting have no counterpart here.
     */
    private function follows(): int
    {
        $count = 0;
        if ($this->hasTable('topic_users')) {
            foreach ($this->pairs('topic_users', 'user_id', 'topic_id', 'user_id, topic_id', 1000, 'notification_level = 3') as $rows) {
                $email = $this->emails($rows);
                $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['topic_id'], $rows));
                $count += $this->atomically(function () use ($rows, $email, $threads): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $thread = $threads[(int) $row['topic_id']] ?? null;
                        if ($user > 0 && $thread !== null) {
                            $this->writer->watchThread($user, $thread, $email[(int) $row['user_id']] ?? true);
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        if ($this->hasTable('category_users')) {
            // Watching, or watching first posts: both tell of new topics.
            foreach ($this->pairs('category_users', 'user_id', 'category_id', 'user_id, category_id', 1000, 'notification_level IN (3, 4)') as $rows) {
                $email = $this->emails($rows);
                $count += $this->atomically(function () use ($rows, $email): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $node = $this->map->get('forum', (int) $row['category_id']);
                        if ($user > 0 && $node !== null) {
                            $this->writer->watchNode($user, $node, $email[(int) $row['user_id']] ?? true);
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        if ($this->tagNames !== [] && $this->hasTable('tag_users')) {
            $now = $this->writer->now();
            foreach ($this->pairs('tag_users', 'user_id', 'tag_id', 'user_id, tag_id', 1000, 'notification_level IN (3, 4)') as $rows) {
                $count += $this->atomically(function () use ($rows, $now): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $tag = (int) $row['tag_id'];
                        if ($user > 0 && isset($this->tagNames[$tag]) && !isset($this->hiddenTags[$tag]) && $this->writer->watchTag($user, $this->tagNames[$tag], $now)) {
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        // A tag's address: /tag/<name>.
        $this->atomically(function (): void {
            foreach ($this->tagNames as $tag => $name) {
                $id = isset($this->hiddenTags[$tag]) ? null : $this->writer->tagId($name);
                if ($id !== null) {
                    $this->writer->name('tag', mb_strtolower($name), $id);
                    // Since 2025 a tag's address has its number too (/tag/<name>/<id>); a synonym's leads to its tag.
                    if ($this->map->get('tag', $tag) === null) {
                        $this->map->set('tag', $tag, $id);
                    }
                }
            }
        });
        return $count;
    }

    /**
     * Whether the members in these rows get e-mails (Discourse's email_level 2 is "never").
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, bool>
     */
    private function emails(array $rows): array
    {
        if (!$this->hasColumn('user_options', 'email_level')) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['user_id'], $rows)));
        return array_map(
            static fn (mixed $level): bool => self::int($level) !== 2,
            $this->source->intPairs("SELECT user_id, email_level FROM {$this->table('user_options')} WHERE user_id IN (?)", [$ids]),
        );
    }

    /** Muted categories: their topics stay out of the latest lists and notify of nothing, as ignored forums do here. */
    private function mutedCategories(): int
    {
        if (!$this->hasTable('category_users')) {
            return 0;
        }
        $count = 0;
        foreach ($this->pairs('category_users', 'user_id', 'category_id', 'user_id, category_id', 1000, 'notification_level = 0') as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user($row['user_id']);
                    $node = $this->map->get('forum', (int) $row['category_id']);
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

    private function bookmarks(): int
    {
        $count = 0;
        if ($this->hasColumn('bookmarks', 'bookmarkable_type')) {
            foreach ($this->batches('bookmarks', 'id', 0, "bookmarkable_type IN ('Post', 'Topic')", [], 1000) as $rows) {
                $count += $this->atomically(function () use ($rows): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $topic = (string) $row['bookmarkable_type'] === 'Topic';
                        $target = $this->map->get($topic ? 'thread' : 'post', self::int($row['bookmarkable_id']));
                        if ($user > 0 && $target !== null) {
                            $topic ? $this->writer->bookmarkThread($user, $target, self::time($row['created_at'])) : $this->writer->bookmark($user, $target, self::time($row['created_at']));
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        } elseif ($this->hasColumn('bookmarks', 'post_id')) {
            // Before Discourse 2.9 a bookmark was always of a post.
            foreach ($this->batches('bookmarks', 'id', 0, '1 = 1', [], 1000) as $rows) {
                $count += $this->atomically(function () use ($rows): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $post = $this->map->get('post', self::int($row['post_id']));
                        if ($user > 0 && $post !== null) {
                            $this->writer->bookmark($user, $post, self::time($row['created_at']));
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        if ($this->hasTable('ignored_users')) {
            $now = $this->writer->now();
            foreach ($this->batches('ignored_users', 'id', 0, '1 = 1', [], 1000) as $rows) {
                $count += $this->atomically(function () use ($rows, $now): int {
                    $done = 0;
                    foreach ($rows as $row) {
                        $user = $this->user($row['user_id']);
                        $ignored = $this->user($row['ignored_user_id']);
                        // Discourse ignores for a while (up to four months); what has run out is left out.
                        if ($user > 0 && $ignored > 0 && self::time($row['expiring_at'] ?? null) > $now) {
                            $this->writer->ignore($user, $ignored, self::time($row['created_at']));
                            $done++;
                        }
                    }
                    return $done;
                });
            }
        }
        return $count;
    }

    /**
     * Discourse's permalinks: addresses of the forum before it (often
     * phpBB's or vBulletin's) that it led to a topic, post, category,
     * member or tag. Those ending in .php or .html keep leading there here.
     */
    private function permalinks(): int
    {
        if (!$this->hasTable('permalinks')) {
            return 0;
        }
        $count = 0;
        $elsewhere = 0;
        foreach ($this->batches('permalinks', 'id', 0, '1 = 1', [], 1000) as $rows) {
            $names = ['permalink-post' => [], 'permalink-thread' => [], 'permalink-forum' => [], 'permalink-user' => [], 'permalink-tag' => []];
            foreach ($rows as $row) {
                $url = mb_strtolower(ltrim(trim(self::text($row['url'])), '/'));
                $path = explode('?', $url, 2)[0];
                if ($url === '' || mb_strlen($url) > 150 || preg_match('/\.(?:php|html)$/', $path) !== 1) {
                    $elsewhere++;
                    continue;
                }
                $target = match (true) {
                    self::int($row['post_id'] ?? null) > 0 => ['permalink-post', $this->map->get('post', self::int($row['post_id']))],
                    self::int($row['topic_id'] ?? null) > 0 => ['permalink-thread', $this->map->get('thread', self::int($row['topic_id']))],
                    self::int($row['category_id'] ?? null) > 0 => ['permalink-forum', $this->map->get('forum', self::int($row['category_id']))],
                    self::int($row['user_id'] ?? null) > 0 => ['permalink-user', $this->map->get('user', self::int($row['user_id']))],
                    self::int($row['tag_id'] ?? null) > 0 => ['permalink-tag', $this->map->get('tag', self::int($row['tag_id']))],
                    default => [null, null],
                };
                if ($target[0] === null || $target[1] === null) {
                    $elsewhere++;
                    continue;
                }
                $names[$target[0]][$url] = $target[1];
                $count++;
            }
            $this->atomically(function () use ($names): void {
                foreach ($names as $type => $list) {
                    $this->writer->names($type, $list);
                }
            });
        }
        if ($elsewhere > 0) {
            $this->report->note("{$elsewhere} of Discourse's permalinks were left out: they led elsewhere, to something not imported, or were not addresses ending in .php or .html.");
        }
        return $count;
    }

    /** Websites that showed comments below their pages, and which topic holds those of each page. */
    private function websites(): int
    {
        if (!$this->hasTable('embeddable_hosts') || !$this->hasTable('topic_embeds')) {
            return 0;
        }
        $name = mb_strtolower(trim($this->settings['embed_by_username'] ?? ''));
        $author = $name === '' ? 0 : $this->user($this->source->scalar("SELECT id FROM {$this->table('users')} WHERE username_lower = ?", [$name]));
        $sites = [];
        $partly = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('embeddable_hosts')} ORDER BY id") as $row) {
            $host = mb_strtolower(trim(self::text($row['host'])));
            [$origin, $plain] = [PageAddress::origin("https://{$host}"), PageAddress::origin("http://{$host}")];
            if ($origin === null || $plain === null || isset($sites[$origin])) {
                continue;
            }
            // Discourse kept no protocol: http is allowed where it was used.
            $unsafe = $this->source->scalar("SELECT COUNT(*) FROM {$this->table('topic_embeds')} WHERE embed_url = ? OR embed_url LIKE ?", [$plain, $plain . '/%']);
            $origins = (int) $unsafe > 0 ? [$origin, $plain] : [$origin];
            $member = self::int($row['user_id'] ?? null) > 0 ? $this->user($row['user_id']) : $author;
            $forum = $this->map->get('forum', self::int($row['category_id'] ?? null)) ?? 0;
            $website = $this->atomically(fn (): int => $this->writer->website((int) $row['id'], $origins, $forum, $member, startsEarly: true));
            $sites += array_fill_keys($origins, $website);
            $partly += trim(self::text($row['allowed_paths'] ?? null)) !== '' ? 1 : 0;
        }
        $count = 0;
        foreach ($this->batches('topic_embeds', 'id', 0, $this->hasColumn('topic_embeds', 'deleted_at') ? 'deleted_at IS NULL' : '1 = 1') as $rows) {
            $threads = $this->map->many('thread', array_map(self::int(...), array_column($rows, 'topic_id')));
            $pages = [];
            foreach ($rows as $row) {
                $address = PageAddress::of(self::text($row['embed_url']));
                $website = $sites[PageAddress::origin($address ?? '') ?? ''] ?? null;
                $thread = $threads[(int) $row['topic_id']] ?? null;
                if ($address !== null && $website !== null && $thread !== null) {
                    $pages[$website][$address] = $thread;
                }
            }
            $count += $this->atomically(fn (): int => array_sum(array_map($this->writer->websitePages(...), array_keys($pages), $pages)));
        }
        if ($sites !== []) {
            $this->report->note('Websites showed comments from Discourse below their pages. They do again with this board\'s code in place of Discourse\'s: Administration, Comments for websites.');
        }
        if ($partly > 0) {
            $this->report->note("{$partly} of those websites could show comments only on some of their pages; now they can on all of them.");
        }
        return $count;
    }

    /** The board's id of a Discourse member, or 0 for members whose accounts are gone and Discourse's own accounts. */
    private function user(mixed $oldId): int
    {
        $id = self::int($oldId);
        return $id > 0 ? ($this->map->get('user', $id) ?? 0) : 0;
    }

    /** The name a post or topic shows: its author's here, Discourse's own accounts' ("system"), or "Former member". */
    private function authorName(mixed $oldId, int $user): string
    {
        if ($user > 0) {
            return $this->writer->usernameOf($user);
        }
        return $this->robots[self::int($oldId)] ?? self::FORMER_MEMBER;
    }

    private function markdown(): DiscourseMarkdown
    {
        return $this->markdown ??= new DiscourseMarkdown(
            function (int $topic, int $number): ?array {
                $post = $this->numbers[$topic . '/' . $number] ?? $this->writer->named('post-number', $topic . '/' . $number);
                $info = $post !== null ? $this->writer->postInfo($post) : null;
                return $post !== null && $info !== null ? ['id' => $post, 'username' => $info['username']] : null;
            },
            function (string $username): ?string {
                if (!array_key_exists($username, $this->memberNames)) {
                    if (count($this->memberNames) > 10_000) {
                        $this->memberNames = [];
                    }
                    $id = $this->writer->named('user', $username);
                    $this->memberNames[$username] = $id !== null ? $this->writer->usernameOf($id) : null;
                }
                return $this->memberNames[$username];
            },
            array_filter($this->smilies, static fn (string $here, string $there): bool => $here !== $there && str_starts_with($here, ':'), ARRAY_FILTER_USE_BOTH),
        );
    }

    /** Whether an upload lies with Discourse ("/uploads/…") rather than on S3 or a CDN ("//…", "https://…"). */
    private static function isLocal(string $url): bool
    {
        return str_starts_with($url, '/') && !str_starts_with($url, '//');
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, array<string, scalar|null>>
     */
    private static function byUser(array $rows): array
    {
        $byUser = [];
        foreach ($rows as $row) {
            $byUser[(int) $row['user_id']] = $row;
        }
        return $byUser;
    }

    /** A moment as Discourse stores it (in UTC, with fractions of a second), as a Unix timestamp; 0 for none. */
    private static function time(mixed $value): int
    {
        $value = self::text($value);
        if ($value === '') {
            return 0;
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'))->getTimestamp();
        } catch (\Exception) {
            return 0;
        }
    }

    /** A boolean column: PostgreSQL hands over true and false, SQLite 1 and 0. */
    private static function flag(mixed $value): bool
    {
        return is_bool($value) ? $value : in_array(strtolower(self::text($value)), ['1', 't', 'true'], true);
    }

    /** A site setting that is on ("t", "true"). */
    private static function isOn(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['t', 'true', '1'], true);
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
}
