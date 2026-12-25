<?php

declare(strict_types=1);

namespace Inferno\Import\Vanilla;

use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Inferno\Forum\ForumMode;
use Inferno\Forum\SuggestionStatus;
use Inferno\Import\ForumAccess;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\Timezones;
use Inferno\Support\Value;
use Inferno\User\LegacyPasswords;
use Inferno\User\SystemGroup;
use Inferno\Website\PageAddress;
use Override;
use SensitiveParameter;

/**
 * Imports Vanilla Forums 2 and later, up to the last open version.
 *
 * What differs from other forums:
 *
 *  - The first post of a thread is not a post of its own: it is the text of
 *    the discussion. Posts are numbered apart from discussions, so the id
 *    map keeps the opening posts as "opener".
 *  - Permissions belong to roles, everywhere or for a category; a category
 *    without permissions of its own takes those of the "default" one.
 *  - A text can be in any of eight formats (see VanillaMarkup).
 *  - Questions, ideas, polls and reactions were plugins, or parts of the
 *    paid version; their tables are read where they exist.
 *
 * Some columns hold data serialized by PHP. It is searched as text and never
 * unserialized.
 */
final class VanillaImporter extends Importer
{
    /** Shown as the author of posts by members whose accounts are gone. */
    private const string FORMER_MEMBER = 'Former member';
    /** What the roles were that Vanilla came with, from before roles had a type. */
    private const array STOCK_ROLES = [2 => 'guest', 3 => 'unconfirmed', 4 => 'applicant', 8 => 'member', 16 => 'administrator', 32 => 'moderator'];
    private const string VIEW = 'Vanilla.Discussions.View';
    private const string ADD_DISCUSSIONS = 'Vanilla.Discussions.Add';
    private const string ADD_COMMENTS = 'Vanilla.Comments.Add';
    private const string NEEDS_APPROVAL = 'Vanilla.Approval.Require';
    private const string DASHBOARD = 'Garden.Settings.Manage';
    private const string MODERATION = 'Garden.Moderation.Manage';
    /** Categories without permissions of their own have those stored under this number. */
    private const int DEFAULT_CATEGORY = -1;
    /** The board's reaction for one of Vanilla's; "" for its first one ("like"). Those not named here count as a like if Vanilla called them positive. */
    private const array REACTIONS = [
        'like' => '', 'up' => '', 'agree' => '', 'insightful' => '', 'thanks' => '', 'thank' => '', 'informative' => '', 'helpful' => '',
        'love' => '❤️', 'awesome' => '🔥', 'promote' => '🔥', 'lol' => '😂', 'funny' => '😂', 'laugh' => '😂', 'wtf' => '😮', 'wow' => '😮', 'sad' => '😢',
    ];
    /** Reactions the board has no counterpart for on purpose: nothing here speaks against a post. */
    private const array AGAINST = ['down', 'dislike', 'disagree', 'offtopic', 'spam', 'abuse', 'troll', 'facepalm', 'boo', 'flag'];

    /** @var array<int, array{name: string, type: string}> */
    private array $roles = [];
    /** @var array<int, array<int, array<string, scalar|null>>> role => category (0: the whole forum) => its row in Permission */
    private array $permissions = [];
    /** @var array<int, string> accounts of Vanilla's own, which are no members here */
    private array $robots = [];
    /** Only members could read the forum ("private community"); null when its configuration was not at hand. */
    private ?bool $private = null;
    /** @var array<string, array<string, string>> profile fields of the plugin ProfileExtender: name => what its configuration says */
    private array $extender = [];
    private bool $filesLeft = false;
    private ?VanillaMarkup $markup = null;

    #[Override]
    public static function key(): string
    {
        return 'vanilla';
    }

    #[Override]
    public static function title(): string
    {
        return 'Vanilla Forums 2 and later';
    }

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'GDN_';
    }

    #[Override]
    public static function databases(): array
    {
        return ['mysql', 'sqlite'];
    }

    /** Without a prefix, one of them is "Group", which says whose discussions are private. */
    #[Override]
    protected function table(string $name): string
    {
        return $this->quotedTable($name);
    }

    #[Override]
    protected function check(): array
    {
        $missing = $this->missingTables(['User', 'Role', 'UserRole', 'Permission', 'Category', 'Discussion', 'Comment']);
        if ($missing !== []) {
            return $missing;
        }
        // The configuration holds the database's password as well: only these settings are looked for.
        $config = $this->from->file('conf/config.php');
        if ($config !== null && is_file($config)) {
            $text = (string) file_get_contents($config);
            $this->private = preg_match('/\[\s*[\'"]Garden[\'"]\s*\]\s*\[\s*[\'"]PrivateCommunity[\'"]\s*\]\s*=\s*[\'"]?(?:true|1)\b/i', $text) === 1;
            $this->extender = self::extenderFields($text);
        }
        foreach ($this->source->select("SELECT UserID, Name FROM {$this->table('User')} WHERE Admin = 2") as $row) {
            $this->robots[(int) $row['UserID']] = self::decode($row['Name']);
        }
        return [];
    }

    #[Override]
    protected function steps(): array
    {
        return [
            'Groups' => $this->importGroups(...),
            'Members' => $this->members(...),
            'Profile fields' => $this->ownFields(...),
            'Ignored members' => $this->ignored(...),
            'Invitations' => $this->invitations(...),
            'Forums' => $this->categories(...),
            'Threads' => $this->discussions(...),
            'Posts' => $this->comments(...),
            'Questions' => $this->questions(...),
            'Suggestions' => $this->ideas(...),
            'Polls' => $this->polls(...),
            'Reactions' => $this->reactions(...),
            'Conversations' => $this->conversations(...),
            'Profile posts' => $this->wallPosts(...),
            'Bans' => $this->bans(...),
            'Warnings and notes' => $this->warningsAndNotes(...),
            'Ranks' => $this->titles(...),
            'Reserved names and domains' => $this->refused(...),
            'Watched threads and forums' => $this->watches(...),
            'Comments for websites' => $this->websites(...),
        ];
    }

    #[Override]
    protected function dispensable(): array
    {
        return [
            'Profile fields', 'Ignored members', 'Invitations', 'Questions', 'Suggestions', 'Polls', 'Reactions', 'Conversations', 'Profile posts', 'Warnings and notes', 'Ranks', 'Reserved names and domains',
            'Watched threads and forums', 'Comments for websites',
        ];
    }

    // Roles and members

    private function importGroups(): int
    {
        foreach ($this->source->select("SELECT * FROM {$this->table('Permission')} WHERE RoleID > 0") as $row) {
            $category = match (strtolower((string) ($row['JunctionTable'] ?? ''))) {
                '' => 0,
                'category' => (int) $row['JunctionID'] ?: null,
                default => null,
            };
            if ($category !== null) {
                $this->permissions[(int) $row['RoleID']][$category] = $row;
            }
        }
        $rows = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('Role')} WHERE RoleID > 0 ORDER BY RoleID") as $row) {
            $id = (int) $row['RoleID'];
            $type = strtolower(trim((string) ($row['Type'] ?? '')));
            $this->roles[$id] = ['name' => self::decode($row['Name']), 'type' => $type !== '' || array_key_exists('Type', $row) ? $type : (self::STOCK_ROLES[$id] ?? '')];
            $rows[$id] = $row;
        }
        // Everybody with an account is a member here: Vanilla's own role for that, or the first of its kind.
        $member = $this->roleOf('member', 8);
        $moderator = $this->roleOf('moderator', 32);
        $created = 0;
        foreach ($this->roles as $id => ['name' => $name, 'type' => $type]) {
            $dashboard = $this->may($id, self::DASHBOARD);
            $system = match (true) {
                $type === 'guest' => SystemGroup::Guest,
                $type === 'unconfirmed', $type === 'applicant', $id === $member => SystemGroup::Registered,
                $type === 'administrator' && $dashboard => SystemGroup::Administrator,
                $id === $moderator => SystemGroup::Moderator,
                default => null,
            };
            if ($system !== null) {
                $this->writer->systemGroup($id, $system);
                continue;
            }
            $created += $this->map->get('group', $id) === null ? 1 : 0;
            $this->writer->group($id, $name, description: $this->markup()->plain((string) ($rows[$id]['Description'] ?? ''), 'Html'));
            if ($dashboard) {
                $this->report->note("Members of \"{$name}\" could use Vanilla's dashboard; make them administrators here if they still should be.");
            } elseif ($this->may($id, self::MODERATION)) {
                $this->report->note("Members of \"{$name}\" could moderate in Vanilla; give the group those permissions here if they still should.");
            }
        }
        return $created;
    }

    /** The role of a type that Vanilla came with, or the first one of that type. */
    private function roleOf(string $type, int $stock): int
    {
        return ($this->roles[$stock]['type'] ?? '') === $type
            ? $stock
            : (int) array_find_key($this->roles, static fn (array $role): bool => $role['type'] === $type);
    }

    /** Whether a role may do something: in the whole forum, or in the categories with these permissions. */
    private function may(int $role, string $permission, int $category = 0): bool
    {
        $row = $this->permissions[$role][$category] ?? ($category === self::DEFAULT_CATEGORY ? $this->permissions[$role][0] ?? [] : []);
        return (int) ($row[$permission] ?? 0) === 1;
    }

    /**
     * The profile fields in the configuration of ProfileExtender, one line
     * for each of their settings (and each option).
     *
     * @return array<string, array<string, string>> name => setting => value
     */
    private static function extenderFields(string $config): array
    {
        $key = '\[\s*[\'"]([^\'"]+)[\'"]\s*\]';
        $line = '/\[\s*[\'"]ProfileExtender[\'"]\s*\]\s*\[\s*[\'"]Fields[\'"]\s*\]\s*' . $key . '\s*' . $key . '\s*(?:\[[^\]]*\]\s*)?=\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|(\w+))\s*;/s';
        preg_match_all($line, $config, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $fields = [];
        foreach ($matches as $match) {
            $value = $match[3] !== null ? strtr($match[3], ["\\'" => "'", '\\\\' => '\\']) : (string) ($match[4] ?? '');
            $setting = (string) $match[2];
            $before = $fields[(string) $match[1]][$setting] ?? null;
            // Options stand on lines of their own, or all in one text.
            $fields[(string) $match[1]][$setting] = $before !== null && $setting === 'Options' ? $before . "\n" . $value : $value;
        }
        return $fields;
    }

    /**
     * Profile fields: a table in later versions, the configuration of the
     * plugin ProfileExtender before. Where neither is at hand, what members
     * entered still names its field.
     */
    private function ownFields(): int
    {
        if (!$this->hasTable('UserMeta')) {
            return 0;
        }
        $names = array_map(static fn (mixed $name): string => substr(self::decode($name), strlen('Profile.')), $this->source->column("SELECT DISTINCT Name FROM {$this->table('UserMeta')} WHERE Name LIKE 'Profile.%' ORDER BY Name"));
        [$yes, $no] = $this->writer->yesAndNo();
        $table = [];
        foreach ($this->hasTable('profileField') ? $this->source->select("SELECT * FROM {$this->table('profileField')} WHERE enabled = 1 ORDER BY sort, label") : [] as $row) {
            $table[(string) $row['apiName']] = $row;
        }
        $fields = [];
        $read = [];
        $hidden = [];
        foreach (array_values(array_unique([...array_map(strval(...), array_keys($table)), ...array_map(strval(...), array_keys($this->extender)), ...$names])) as $place => $name) {
            $row = $table[$name] ?? null;
            $set = $this->extender[$name] ?? [];
            // A birthday is no field, and Vanilla showed it to nobody else.
            if ($row === null && ($set['FormType'] ?? '') === 'DateOfBirth') {
                continue;
            }
            $title = self::decode($row['label'] ?? $set['Label'] ?? $name);
            if (($row['visibility'] ?? '') === 'internal') {
                $hidden[] = $title;
                continue;
            }
            $form = strtolower((string) ($row['formType'] ?? $set['FormType'] ?? 'text'));
            $listed = json_decode((string) ($row['dropdownOptions'] ?? ''), true);
            $choices = $form !== 'dropdown' ? [] : (is_array($listed) ? array_values(array_filter($listed, is_string(...))) : explode("\n", $set['Options'] ?? ''));
            $box = $form === 'checkbox';
            $fields[] = new ImportedField(
                oldId: $place + 1,
                title: $title,
                type: match (true) {
                    $box, $choices !== [] => 'choice',
                    $form === 'text-multiline' => 'textarea',
                    default => 'text',
                },
                description: self::decode($row['description'] ?? ''),
                choices: $box ? [$yes, $no] : $choices,
                isRequired: ($row['registrationOptions'] ?? '') === 'required' || in_array($set['Required'] ?? '', ['1', 'true'], true),
                audience: ($row['visibility'] ?? '') === 'private' || ($row === null && in_array($set['OnProfile'] ?? '1', ['', '0', 'false'], true)) ? 'staff' : 'everyone',
            );
            $read['profile.' . strtolower($name)] = [$place + 1, $box];
        }
        if ($hidden !== []) {
            $this->report->note('Profile fields that only the staff saw in Vanilla were left out, since members see everything in their own profile here: ' . implode(', ', $hidden) . '.');
        }
        return $this->profileFields($fields, (function () use ($read, $yes): iterable {
            foreach ($this->metaOf('Profile.%') as $rows) {
                $answers = [];
                foreach ($rows as $row) {
                    [$field, $box] = $read[strtolower((string) $row['Name'])] ?? [0, false];
                    $value = self::decode($row['Value']);
                    $answers[] = ['member' => (int) $row['UserID'], 'field' => $field, 'value' => $box ? (in_array($value, ['1', 'true'], true) ? $yes : '') : $value];
                }
                yield $answers;
            }
        })());
    }

    /** Members ignored with Vanilla's plugin "Ignore", which notes the date. */
    private function ignored(): int
    {
        if (!$this->hasTable('UserMeta')) {
            return 0;
        }
        return $this->ignoredMembers((function (): iterable {
            foreach ($this->metaOf('Plugin.Ignore.Blocked.User.%') as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['UserID'], 'ignored' => (int) substr((string) $row['Name'], strlen('Plugin.Ignore.Blocked.User.')), 'at' => self::time($row['Value']),
                ], $rows);
            }
        })());
    }

    /**
     * What Vanilla and its plugins kept about members under names like
     * $names, some members at a time.
     *
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    private function metaOf(string $names): Generator
    {
        foreach ($this->batches('User', 'UserID', 0) as $users) {
            $ids = array_map(static fn (array $row): int => (int) $row['UserID'], $users);
            yield $this->source->select("SELECT UserID, Name, Value FROM {$this->table('UserMeta')} WHERE UserID IN (?) AND Name LIKE ? ORDER BY UserID, Name", [$ids, $names]);
        }
    }

    private function members(): int
    {
        $count = 0;
        $avatarsLeft = false;
        $signatures = $this->hasTable('UserMeta');
        foreach ($this->batches('User', 'UserID', $this->map->last('user'), 'Deleted = 0 AND (Admin IS NULL OR Admin <> 2)', [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['UserID'], $rows);
            $roles = [];
            foreach ($this->source->select("SELECT UserID, RoleID FROM {$this->table('UserRole')} WHERE UserID IN (?)", [$ids]) as $row) {
                $roles[(int) $row['UserID']][] = (int) $row['RoleID'];
            }
            $signed = [];
            foreach ($signatures ? $this->source->select("SELECT UserID, Name, Value FROM {$this->table('UserMeta')} WHERE UserID IN (?) AND Name IN ('Plugin.Signatures.Sig', 'Plugin.Signatures.Format')", [$ids]) : [] as $row) {
                $signed[(int) $row['UserID']][(string) $row['Name']] = (string) $row['Value'];
            }
            $count += $this->atomically(function () use ($rows, $roles, $signed, &$avatarsLeft): int {
                foreach ($rows as $row) {
                    $photo = trim((string) ($row['Photo'] ?? ''));
                    $avatarsLeft = $avatarsLeft || ($photo !== '' && !str_contains($photo, ':') && $this->from->path === '');
                    $this->member($row, $roles[(int) $row['UserID']] ?? [], $signed[(int) $row['UserID']] ?? []);
                }
                return count($rows);
            });
        }
        $this->map->preload('user');
        if ($avatarsLeft) {
            $this->report->warn("Avatars were not imported: give Vanilla's directory (--path) to bring them over.");
        }
        return $count;
    }

    /**
     * @param array<string, scalar|null> $row
     * @param list<int> $roles
     * @param array<string, string> $signature
     */
    private function member(array $row, array $roles, array $signature): void
    {
        $oldId = (int) $row['UserID'];
        $types = array_map(fn (int $role): string => $this->roles[$role]['type'] ?? '', $roles);
        $groups = array_values(array_unique(array_filter(array_map(fn (int $role): ?int => $this->map->get('group', $role), $roles))));
        $primary = match (true) {
            // The account that set Vanilla up may do anything, whatever its roles are.
            (int) ($row['Admin'] ?? 0) === 1, in_array(SystemGroup::Administrator->value, $groups, true) => SystemGroup::Administrator->value,
            in_array(SystemGroup::Moderator->value, $groups, true) => SystemGroup::Moderator->value,
            default => SystemGroup::Registered->value,
        };
        $password = self::password((string) ($row['Password'] ?? ''), (string) ($row['HashMethod'] ?? ''));
        if ($password === '') {
            $this->report->count('members who must set a new password');
        }
        $name = self::decode($row['Name']);
        $id = $this->writer->user(
            oldId: $oldId,
            username: $name,
            email: (string) ($row['Email'] ?? ''),
            passwordHash: $password,
            primaryGroupId: $primary,
            groupIds: array_values(array_diff($groups, [SystemGroup::Guest->value])),
            createdAt: self::time($row['DateInserted'] ?? $row['DateFirstVisit'] ?? null),
            lastActivityAt: self::time($row['DateLastActive'] ?? null),
            state: match (true) {
                (int) ($row['Confirmed'] ?? 1) === 0 => 'email_pending',
                $types !== [] && array_diff($types, ['applicant']) === [] => 'moderated',
                default => 'valid',
            },
            signature: $this->markup()->markdown($signature['Plugin.Signatures.Sig'] ?? '', $signature['Plugin.Signatures.Format'] ?? 'Html'),
            location: self::decode($row['Location'] ?? ''),
            timezone: self::zone($row),
            locale: $this->writer->locale(''),
            customTitle: $this->markup()->plain((string) ($row['Title'] ?? ''), 'Html'),
            avatarPath: $this->avatar((string) ($row['Photo'] ?? '')),
            about: $this->markup()->plain((string) ($row['About'] ?? ''), 'Html', lines: true),
        );
        // For mentions, for quotes, and for Vanilla's profile address: /profile/<name>.
        $this->writer->name('user', mb_strtolower($name), $id);
    }

    /**
     * Vanilla hashed with phpass, and with bcrypt later on; it also kept bare
     * MD5 hashes from its first days and from forums it had imported itself.
     * Members with a hash the board cannot check choose a new password.
     */
    private static function password(#[SensitiveParameter] string $hash, string $method): string
    {
        return match (true) {
            preg_match('/^\$(?:[PH]|2[axy]?|argon2id?)\$/', $hash) === 1 => $hash,
            preg_match('/^[0-9a-f]{32}$/i', $hash) === 1 && in_array(strtolower($method), ['', 'vanilla', 'md5'], true) => LegacyPasswords::md5(strtolower($hash)),
            default => '',
        };
    }

    /**
     * The time zone the member's browser told Vanilla: its name in later
     * versions, else how many hours it is away from UTC.
     *
     * @param array<string, scalar|null> $row
     */
    private static function zone(array $row): string
    {
        $named = self::attribute($row['Attributes'] ?? null, 'TimeZone');
        $offset = (int) ($row['HourOffset'] ?? 0);
        return ($named !== '' ? Timezones::fromOffset($named) : '') ?: ($offset !== 0 ? Timezones::fromOffset((string) $offset) : '');
    }

    /** A value among the attributes of a member or discussion: JSON, or serialized by PHP. */
    private static function attribute(string|int|float|bool|null $attributes, string $name): string
    {
        $name = preg_quote($name, '~');
        return match (true) {
            preg_match("~\"{$name}\";s:\\d+:\"([^\"]*)\"~", (string) $attributes, $m) === 1 => $m[1],
            preg_match("~\"{$name}\"\\s*:\\s*(\"(?:[^\"\\\\]|\\\\.)*\")~", (string) $attributes, $m) === 1 => Value::string(json_decode($m[1])),
            default => '',
        };
    }

    /** The full-size picture of a member: "userpics/12/abc.jpg" is stored as "pabc.jpg", its small version as "nabc.jpg". */
    private function avatar(string $photo): ?string
    {
        $path = self::relative(ltrim(trim($photo), '/'));
        if ($path === null || $path === '' || str_contains($path, ':')) {
            return null;
        }
        $path = str_starts_with($path, 'uploads/') ? substr($path, 8) : $path;
        $folder = dirname($path) === '.' ? '' : dirname($path) . '/';
        foreach (['p' . basename($path), 'n' . basename($path), basename($path)] as $name) {
            $file = $this->from->file("uploads/{$folder}{$name}");
            if ($file !== null && is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    private function invitations(): int
    {
        return $this->invitedMembers((function (): Generator {
            foreach ($this->batches('User', 'UserID', 0, 'InviteUserID > 0') as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['UserID'], 'inviter' => (int) $row['InviteUserID'], 'at' => self::time($row['DateInserted'] ?? null),
                ], $rows);
            }
        })());
    }

    /** The board's id of a member, or 0 for those whose accounts are gone and for Vanilla's own accounts. */
    private function user(int|float|string|bool|null $oldId): int
    {
        return (int) $oldId > 0 ? ($this->map->get('user', (int) $oldId) ?? 0) : 0;
    }

    private function nameOf(int|float|string|bool|null $oldId, int $user): string
    {
        return $user > 0 ? $this->writer->usernameOf($user) : ($this->robots[(int) $oldId] ?? self::FORMER_MEMBER);
    }

    // Categories

    private function categories(): int
    {
        $this->writer->removeDefaultForums();
        $categories = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('Category')} WHERE CategoryID > 0 ORDER BY CategoryID") as $row) {
            $categories[(int) $row['CategoryID']] = $row;
        }
        $used = [];
        foreach ($this->source->select("SELECT CategoryID, COUNT(*) AS discussions FROM {$this->table('Discussion')} GROUP BY CategoryID") as $row) {
            $used[(int) $row['CategoryID']] = (int) $row['discussions'];
        }
        $depth = static function (int $id) use ($categories): int {
            $seen = [];
            for ($d = 0; isset($categories[$parent = (int) ($categories[$id]['ParentCategoryID'] ?? 0)]) && !isset($seen[$parent]); $d++) {
                $seen[$id] = true;
                $id = $parent;
            }
            return $d;
        };
        $position = static fn (int $id): int => (int) ($categories[$id]['Sort'] ?? $categories[$id]['TreeLeft'] ?? 0);
        $order = array_keys($categories);
        usort($order, static fn (int $a, int $b): int => [$depth($a), $position($a), $a] <=> [$depth($b), $position($b), $b]);

        $access = $this->noMoreThanBefore(
            array_map(fn (array $category): array => $this->access((int) ($category['PermissionCategoryID'] ?? self::DEFAULT_CATEGORY)), $categories),
            array_map(static fn (array $category): array => ['name' => self::decode($category['Name']), 'parent' => (int) ($category['ParentCategoryID'] ?? 0), 'threads' => true], $categories),
            $this->rolesHeld(),
        );
        $created = 0;
        $this->atomically(function () use ($order, $categories, $used, $depth, $position, $access, &$created): void {
            foreach ($order as $id) {
                if ($this->map->get('forum', $id) !== null) {
                    continue;
                }
                $category = $categories[$id];
                $display = strtolower((string) ($category['DisplayAs'] ?? ''));
                $open = (int) ($category['AllowDiscussions'] ?? 1) === 1 && $display !== 'heading' && $display !== 'categories';
                $node = $this->writer->node(
                    oldId: $id,
                    // A heading, or a category that only leads to others.
                    type: !$open && ($used[$id] ?? 0) === 0 && $depth($id) === 0 ? 'category' : 'forum',
                    title: self::decode($category['Name']),
                    parentId: $this->map->get('forum', (int) ($category['ParentCategoryID'] ?? 0)) ?? 0,
                    displayOrder: $position($id),
                    description: $this->markup()->plain((string) ($category['Description'] ?? ''), 'Html'),
                    allowPosting: $open && (int) ($category['Archived'] ?? 0) === 0,
                );
                $this->writer->nodeAccess($node, $access[$id]);
                $mode = self::mode($category);
                if ($mode !== ForumMode::Discussions) {
                    $this->writer->forumMode($node, $mode);
                }
                $code = trim((string) ($category['UrlCode'] ?? ''));
                if ($code !== '' && mb_strlen($code) <= 150) {
                    $this->writer->name('forum', mb_strtolower(rawurldecode($code)), $node);
                }
                $created++;
            }
        });
        $this->map->preload('forum');
        if ($this->private === true) {
            $this->report->note('Only members could read the forum (a private community), and it is the same here: guests see none of the imported forums.');
        } elseif ($this->private === null) {
            $this->report->warn('Whether guests could read the forum stands in Vanilla\'s conf/config.php, which was not at hand (--path). If it was a private community, close the forums to guests under Permissions before you open the board.');
        }
        return $created;
    }

    /**
     * What new threads of a category are, where it allowed only one kind.
     *
     * @param array<string, scalar|null> $category
     */
    private static function mode(array $category): ForumMode
    {
        $types = strtolower((string) ($category['AllowedDiscussionTypes'] ?? ''));
        return match (true) {
            trim((string) ($category['IdeationType'] ?? '')) !== '' => ForumMode::Suggestions,
            str_contains($types, '"question"') && !str_contains($types, '"discussion"') => ForumMode::Questions,
            default => ForumMode::Discussions,
        };
    }

    /**
     * Who may read and write in the categories with these permissions. What
     * any of a member's roles allows, the member may; so may a group here
     * that several roles became.
     *
     * @return array<int, ForumAccess>
     */
    private function access(int $category): array
    {
        $access = [];
        foreach ($this->roles as $role => ['type' => $type]) {
            $group = $this->map->get('group', $role);
            // Members waiting for something have fewer rights in Vanilla; here their account's state sees to that.
            if ($group === null || $type === 'unconfirmed' || $type === 'applicant') {
                continue;
            }
            $view = $this->may($role, self::VIEW, $category) && !($this->private === true && $group === SystemGroup::Guest->value);
            // Whether a role's posts wait for approval is said for the whole forum.
            $held = $this->may($role, self::NEEDS_APPROVAL);
            $access[$group] = new ForumAccess(
                view: $view,
                read: $view,
                start: $view && $this->may($role, self::ADD_DISCUSSIONS, $category),
                reply: $view && $this->may($role, self::ADD_COMMENTS, $category),
                threadsHeld: $held,
                repliesHeld: $held,
            )->with($access[$group] ?? null);
        }
        return $access;
    }

    /**
     * The groups here that members' roles are, once for all with the same roles.
     *
     * @return Generator<int, array{list<int>, int}>
     */
    private function rolesHeld(): Generator
    {
        $held = [];
        $roles = [];
        $member = 0;
        foreach ($this->pairs('UserRole', 'UserID', 'RoleID', 'UserID, RoleID') as $rows) {
            foreach ($rows as $row) {
                if ((int) $row['UserID'] !== $member) {
                    $held[implode(',', $roles)] = ($held[implode(',', $roles)] ?? 0) + 1;
                    [$roles, $member] = [[], (int) $row['UserID']];
                }
                $roles[] = (int) $row['RoleID'];
            }
        }
        $held[implode(',', $roles)] = ($held[implode(',', $roles)] ?? 0) + 1;
        foreach ($held as $roles => $members) {
            yield [array_values($this->map->many('group', array_map(intval(...), explode(',', (string) $roles)))), $members];
        }
    }

    // Discussions and comments

    private function discussions(): int
    {
        $tagged = $this->hasTable('Tag') && $this->hasTable('TagDiscussion');
        // Reactions and the statuses of ideas are tags of a type of their own.
        $theirs = $tagged && $this->hasColumn('Tag', 'Type') ? "(Type IS NULL OR LOWER(Type) IN ('', 'user'))" : '1 = 1';
        $hidden = $this->hiddenGroups();
        $count = 0;
        foreach ($this->batches('Discussion', 'DiscussionID', $this->map->last('thread'), '1 = 1', [], 250) as $rows) {
            $rows = array_values(array_filter($rows, fn (array $row): bool => !self::isRedirect($row) && !$this->isLeftOut($row, $hidden)));
            $ids = array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows);
            $files = $this->files('discussion', array_combine($ids, $rows));
            $tags = [];
            foreach ($tagged && $ids !== [] ? $this->source->select(
                "SELECT t.*, td.DiscussionID FROM {$this->table('TagDiscussion')} td INNER JOIN (SELECT * FROM {$this->table('Tag')} WHERE {$theirs}) t ON t.TagID = td.TagID
                 WHERE td.DiscussionID IN (?) ORDER BY t.TagID",
                [$ids],
            ) : [] as $row) {
                $tags[(int) $row['DiscussionID']][] = self::tag($row);
            }
            $count += $this->atomically(function () use ($rows, $files, $tags): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['DiscussionID'];
                    $user = $this->user($row['InsertUserID']);
                    $username = $this->nameOf($row['InsertUserID'], $user);
                    $createdAt = self::time($row['DateInserted']);
                    $thread = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: (int) $this->map->get('forum', (int) $row['CategoryID']),
                        userId: $user,
                        username: $username,
                        title: self::decode($row['Name']),
                        createdAt: $createdAt,
                        viewCount: (int) ($row['CountViews'] ?? 0),
                        sticky: (int) ($row['Announce'] ?? 0) > 0,
                        locked: (int) ($row['Closed'] ?? 0) === 1,
                        sunk: (int) ($row['Sink'] ?? 0) === 1,
                    );
                    $this->post($row, $oldId, $thread, $user, $username, $createdAt, $files[$oldId] ?? [], 'discussion');
                    if (isset($tags[$oldId])) {
                        $this->writer->tags($thread, $user, array_values(array_unique($tags[$oldId])), $createdAt);
                    }
                }
                return count($rows);
            });
        }
        foreach ($tagged ? $this->batches('Tag', 'TagID', 0, $theirs) : [] as $rows) {
            foreach ($rows as $row) {
                $name = mb_strtolower((string) $row['Name']);
                $tag = $name !== '' && mb_strlen($name) <= 150 ? $this->writer->tagId(self::tag($row)) : null;
                if ($tag !== null) {
                    $this->writer->name('tag', $name, $tag);
                }
            }
        }
        $this->redirects();
        return $count;
    }

    /**
     * A tag as members read it; "Name" is what stands in addresses.
     *
     * @param array<string, scalar|null> $row
     */
    private static function tag(array $row): string
    {
        return self::decode($row['FullName'] ?? null) ?: self::decode($row['Name']);
    }

    /**
     * @param array<string, scalar|null> $row a discussion or comment
     * @param array<string, int> $files its files as the text names them => attachment
     */
    private function post(array $row, int $oldId, int $thread, int $user, string $username, int $createdAt, array $files, string $kind): void
    {
        $edited = self::time($row['DateUpdated'] ?? null);
        $edited = $edited > $createdAt && (int) ($row['UpdateUserID'] ?? 0) > 0 ? $edited : 0;
        $this->writer->post(
            oldId: $oldId,
            threadId: $thread,
            userId: $user,
            username: $username,
            createdAt: $createdAt,
            message: $this->markup()->markdown((string) ($row['Body'] ?? ''), (string) ($row['Format'] ?? ''), $files),
            attachments: $this->writer->pendingAttachments(self::pending($kind, $oldId)),
            editCount: $edited > 0 ? 1 : 0,
            lastEditAt: $edited,
            lastEditUserId: $edited > 0 ? $this->user($row['UpdateUserID'] ?? 0) : 0,
            ip: self::ip($row['InsertIPAddress'] ?? null),
            mapAs: $kind === 'discussion' ? 'opener' : 'post',
        );
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function isRedirect(array $row): bool
    {
        return strtolower((string) ($row['Type'] ?? '')) === 'redirect';
    }

    /**
     * @param array<string, scalar|null> $row a discussion
     * @param array<int, true> $hidden groups whose discussions not everybody could read
     */
    private function isLeftOut(array $row, array $hidden): bool
    {
        if (isset($hidden[(int) ($row['GroupID'] ?? 0)])) {
            $this->report->count('threads of private social groups, left out');
            return true;
        }
        if ($this->map->get('forum', (int) $row['CategoryID']) === null) {
            $this->report->count('threads in categories that no longer exist');
            return true;
        }
        return false;
    }

    /**
     * The paid version's social groups that not everybody could read. Their
     * discussions are in an ordinary category, where the permissions say
     * nothing of that.
     *
     * @return array<int, true>
     */
    private function hiddenGroups(): array
    {
        if (!$this->hasTable('Group') || !$this->hasColumn('Discussion', 'GroupID') || !$this->hasColumn('Group', 'Privacy')) {
            return [];
        }
        return array_fill_keys(array_map(intval(...), $this->source->column("SELECT GroupID FROM {$this->table('Group')} WHERE Privacy IS NULL OR LOWER(Privacy) <> 'public'")), true);
    }

    /** Discussions that were moved or merged leave a link behind; their old addresses lead to where it went. */
    private function redirects(): void
    {
        if (!$this->hasColumn('Discussion', 'Type')) {
            return;
        }
        foreach ($this->batches('Discussion', 'DiscussionID', 0, "LOWER(Type) = 'redirect'") as $rows) {
            $this->atomically(function () use ($rows): void {
                foreach ($rows as $row) {
                    $target = preg_match('~/discussion/([1-9]\d{0,17})(?!\d)~', (string) $row['Body'], $m) === 1 ? $this->map->get('thread', (int) $m[1]) : null;
                    if ($target !== null && $this->map->get('thread', (int) $row['DiscussionID']) === null) {
                        $this->map->set('thread', (int) $row['DiscussionID'], $target);
                    }
                }
            });
        }
    }

    private function comments(): int
    {
        $count = 0;
        foreach ($this->batches('Comment', 'CommentID', $this->map->last('post'), '1 = 1', [], 250) as $rows) {
            $threads = $this->map->many('thread', array_values(array_unique(array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows))));
            $lost = count($rows);
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($threads[(int) $row['DiscussionID']])));
            $lost -= count($rows);
            if ($lost > 0) {
                $this->report->count('posts of threads that were not imported', $lost);
            }
            $files = $this->files('comment', array_combine(array_map(static fn (array $row): int => (int) $row['CommentID'], $rows), $rows));
            $count += $this->atomically(function () use ($rows, $threads, $files): int {
                foreach ($rows as $row) {
                    $oldId = (int) $row['CommentID'];
                    $user = $this->user($row['InsertUserID']);
                    $this->post($row, $oldId, $threads[(int) $row['DiscussionID']], $user, $this->nameOf($row['InsertUserID'], $user), self::time($row['DateInserted']), $files[$oldId] ?? [], 'comment');
                }
                return count($rows);
            });
        }
        return $count;
    }

    private function markup(): VanillaMarkup
    {
        return $this->markup ??= new VanillaMarkup(
            function (string $name): ?string {
                $id = mb_strlen($name) <= 150 ? $this->writer->named('user', $name) : null;
                return $id !== null ? $this->writer->usernameOf($id) : null;
            },
            function (int $member): ?string {
                $id = $this->user($member);
                return $id > 0 ? $this->writer->usernameOf($id) : null;
            },
            fn (string $kind, int $id): ?int => $this->map->get($kind === 'discussion' ? 'opener' : 'post', $id),
        );
    }

    // Files

    /** The key under which the files of a text wait until it is written. */
    private static function pending(string $kind, int $oldId): string
    {
        return 'import:vanilla:' . $kind[0] . $oldId;
    }

    /**
     * Copies the files of texts into the board: those attached to them, and
     * those the texts show (an image an editor uploaded belongs to its
     * member in Vanilla, not to the post).
     *
     * @param 'discussion'|'comment'|'message' $kind
     * @param array<int, array<string, scalar|null>> $rows by their id
     * @return array<int, array<string, int>> id => a file as the text names it => attachment here
     */
    private function files(string $kind, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $shown = array_filter(array_map(fn (array $row): array => $this->markup()->files((string) ($row['Body'] ?? ''), (string) ($row['Format'] ?? '')), $rows));
        $attached = [];
        $named = [];
        if ($this->hasTable('Media')) {
            foreach ($this->source->select("SELECT * FROM {$this->table('Media')} WHERE ForeignID IN (?) AND LOWER(ForeignTable) = ? ORDER BY MediaID", [array_keys($rows), $kind]) as $media) {
                $attached[(int) $media['ForeignID']][] = $media;
            }
            $numbers = [];
            foreach ($shown as $keys) {
                foreach ($keys as $key) {
                    $numbers += str_starts_with($key, 'media:') ? [(int) substr($key, 6) => true] : [];
                }
            }
            foreach ($numbers !== [] ? $this->source->select("SELECT * FROM {$this->table('Media')} WHERE MediaID IN (?)", [array_keys($numbers)]) : [] as $media) {
                $named[(int) $media['MediaID']] = $media;
            }
        }
        if ($this->from->path === '') {
            $this->filesLeft = $this->filesLeft || $attached !== [] || $shown !== [];
            return [];
        }
        $files = [];
        foreach (array_keys($attached + $shown) as $id) {
            $list = $this->listOf($attached[$id] ?? [], $shown[$id] ?? [], $named);
            $pending = self::pending($kind, $id);
            $this->writer->discardPending($pending);
            foreach ($list as ['path' => $path, 'name' => $name, 'as' => $as]) {
                $attachment = $this->writer->attachment(null, $path, $name, $this->user($rows[$id]['InsertUserID']), $pending, self::time($rows[$id]['DateInserted']));
                if ($attachment !== null) {
                    $files[$id] = ($files[$id] ?? []) + array_fill_keys($as, $attachment);
                }
            }
        }
        return $files;
    }

    /**
     * The files of one text, each once.
     *
     * @param list<array<string, scalar|null>> $attached rows of Media
     * @param list<string> $shown as VanillaMarkup::file() names them
     * @param array<int, array<string, scalar|null>> $named rows of Media by their number
     * @return array<string, array{path: string, name: string, as: list<string>}> by their path below uploads/
     */
    private function listOf(array $attached, array $shown, array $named): array
    {
        $files = [];
        $add = function (string $path, string $name, ?string $as, bool $expected) use (&$files): void {
            // Files in the cloud ("s3:…", "~cf/…") are not in the directory.
            $path = self::relative(ltrim(str_starts_with(ltrim($path, '/'), 'uploads/') ? substr(ltrim($path, '/'), 8) : $path, '/'));
            $file = $path === null || $path === '' || str_contains($path, ':') || str_starts_with($path, '~') ? null : $this->from->file("uploads/{$path}");
            if ($path === null || $file === null || (!is_file($file) && !$expected)) {
                $this->report->count('files not in Vanilla\'s uploads directory; links to them stay as they are');
                return;
            }
            $files[$path] ??= ['path' => $file, 'name' => $name !== '' ? $name : basename($path), 'as' => []];
            if ($as !== null) {
                $files[$path]['as'][] = $as;
            }
        };
        foreach ($attached as $media) {
            $path = ltrim((string) $media['Path'], '/');
            $add($path, self::decode($media['Name']), 'media:' . (int) $media['MediaID'], true);
        }
        foreach ($shown as $as) {
            $media = str_starts_with($as, 'media:') ? $named[(int) substr($as, 6)] ?? null : null;
            if ($media !== null) {
                $add((string) $media['Path'], self::decode($media['Name']), $as, true);
            } elseif (str_starts_with($as, 'path:')) {
                $path = substr($as, 5);
                // The same file by its number and by its address counts once.
                isset($files[$path]) ? $files[$path]['as'][] = $as : $add($path, '', $as, false);
            }
        }
        return $files;
    }

    // Questions, ideas, polls and reactions

    private function questions(): int
    {
        $byType = $this->hasColumn('Discussion', 'Type') ? "LOWER(Type) = 'question'" : null;
        $byState = $this->hasColumn('Discussion', 'QnA') ? "(QnA IS NOT NULL AND QnA <> '')" : null;
        $accepted = $this->hasColumn('Comment', 'QnA');
        $condition = implode(' OR ', array_filter([$byType, $byState]));
        if ($condition === '') {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('Discussion', 'DiscussionID', 0, $condition) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows);
            $threads = $this->map->many('thread', $ids);
            $solutions = [];
            foreach ($accepted ? $this->source->select("SELECT DiscussionID, CommentID FROM {$this->table('Comment')} WHERE DiscussionID IN (?) AND QnA = 'Accepted' ORDER BY CommentID", [$ids]) : [] as $row) {
                $solutions[(int) $row['DiscussionID']] ??= (int) $row['CommentID'];
            }
            $posts = $this->map->many('post', array_values($solutions));
            $count += $this->atomically(function () use ($threads, $solutions, $posts): int {
                foreach ($threads as $oldId => $thread) {
                    $this->writer->question($thread, $posts[$solutions[$oldId] ?? 0] ?? 0);
                }
                return count($threads);
            });
        }
        return $count;
    }

    /** Ideas of the paid version: what they became is a tag that belongs to a status, and votes for them are reactions. */
    private function ideas(): int
    {
        if (!$this->hasColumn('Discussion', 'Type')) {
            return 0;
        }
        $statuses = [];
        foreach ($this->hasTable('Status') && $this->hasColumn('Status', 'TagID') ? $this->source->select("SELECT * FROM {$this->table('Status')}") : [] as $row) {
            $statuses[(int) $row['TagID']] = $row;
        }
        $up = $this->hasTable('ReactionType') && $this->hasTable('UserTag')
            ? (int) $this->source->scalar("SELECT TagID FROM {$this->table('ReactionType')} WHERE LOWER(UrlCode) = 'up'")
            : 0;
        $dated = $up > 0 && $this->hasColumn('UserTag', 'DateInserted') ? 'DateInserted' : 'NULL';
        $count = 0;
        foreach ($this->batches('Discussion', 'DiscussionID', 0, "LOWER(Type) = 'idea'", [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows);
            $threads = $this->map->many('thread', $ids);
            $since = array_combine($ids, array_map(static fn (array $row): int => self::time($row['DateInserted']), $rows));
            $became = [];
            foreach ($statuses !== [] ? $this->source->select("SELECT DiscussionID, TagID FROM {$this->table('TagDiscussion')} WHERE DiscussionID IN (?) AND TagID IN (?)", [$ids, array_keys($statuses)]) : [] as $row) {
                $became[(int) $row['DiscussionID']] = $statuses[(int) $row['TagID']];
            }
            $votes = [];
            foreach ($up > 0 ? $this->source->select("SELECT RecordID, UserID, {$dated} AS voted FROM {$this->table('UserTag')} WHERE RecordType = 'Discussion' AND TagID = ? AND RecordID IN (?) AND Total > 0", [$up, $ids]) : [] as $row) {
                $votes[(int) $row['RecordID']][$this->user($row['UserID'])] = self::time($row['voted']) ?: ($since[(int) $row['RecordID']] ?? 0);
            }
            $count += $this->atomically(function () use ($threads, $became, $votes): int {
                foreach ($threads as $oldId => $thread) {
                    $status = $became[$oldId] ?? null;
                    $this->writer->suggestion($thread, self::status((string) ($status['Name'] ?? ''), (string) ($status['State'] ?? '')), $votes[$oldId] ?? []);
                }
                return count($threads);
            });
        }
        return $count;
    }

    /** What became of an idea, by the name an administrator gave it, or by whether it was still open. */
    private static function status(string $name, string $state): SuggestionStatus
    {
        $name = mb_strtolower($name);
        return match (true) {
            preg_match('/not planned|declin|reject|won.?t|abgelehnt/u', $name) === 1 => SuggestionStatus::Declined,
            preg_match('/duplicate|doppelt/u', $name) === 1 => SuggestionStatus::Duplicate,
            preg_match('/complet|done|implement|released|shipped|delivered|already|umgesetzt|erledigt/u', $name) === 1 => SuggestionStatus::Done,
            preg_match('/progress|started|develop|working|arbeit/u', $name) === 1 => SuggestionStatus::InProgress,
            preg_match('/plan|accepted|approved|roadmap|geplant/u', $name) === 1 => SuggestionStatus::Planned,
            strtolower($state) === 'closed' => SuggestionStatus::Declined,
            default => SuggestionStatus::Open,
        };
    }

    private function polls(): int
    {
        return ($this->hasTable('Poll') && $this->hasTable('PollOption') ? $this->ownPolls() : 0) + ($this->hasTable('DiscussionPollQuestions') ? $this->pluginPolls() : 0);
    }

    /** Polls of the paid version. */
    private function ownPolls(): int
    {
        $count = 0;
        foreach ($this->batches('Poll', 'PollID', 0, '1 = 1', [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['PollID'], $rows);
            $options = $this->source->select("SELECT * FROM {$this->table('PollOption')} WHERE PollID IN (?) ORDER BY PollOptionID", [$ids]);
            usort($options, static fn (array $a, array $b): int => [(int) ($a['Sort'] ?? 0), (int) $a['PollOptionID']] <=> [(int) ($b['Sort'] ?? 0), (int) $b['PollOptionID']]);
            $votes = $options === [] || !$this->hasTable('PollVote') ? [] : $this->source->select("SELECT * FROM {$this->table('PollVote')} WHERE PollOptionID IN (?)", [array_map(static fn (array $row): int => (int) $row['PollOptionID'], $options)]);
            $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows));
            $count += $this->atomically(function () use ($rows, $options, $votes, $threads): int {
                $done = 0;
                foreach ($rows as $row) {
                    $thread = $threads[(int) $row['DiscussionID']] ?? null;
                    $own = array_values(array_filter($options, static fn (array $option): bool => (int) $option['PollID'] === (int) $row['PollID']));
                    $done += $thread !== null && $this->poll(
                        $thread,
                        self::decode($row['Name'] ?? ''),
                        array_map(fn (array $option): string => $this->markup()->plain((string) $option['Body'], (string) ($option['Format'] ?? 'Html')), $own),
                        array_map(static fn (array $option): int => (int) $option['PollOptionID'], $own),
                        $votes,
                        'PollOptionID',
                        (int) ($row['AllowMultiple'] ?? 0) === 1,
                        self::time($row['DateClosed'] ?? null),
                        self::time($row['DateInserted'] ?? null),
                    ) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /** Polls of the plugin "Discussion Polls", which could ask several questions; a thread's poll has one here. */
    private function pluginPolls(): int
    {
        $count = 0;
        foreach ($this->batches('DiscussionPolls', 'PollID', 0, '1 = 1', [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['PollID'], $rows);
            $discussions = array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows);
            $threads = $this->map->many('thread', $discussions);
            // The plugin kept no time of its own.
            $since = $this->source->pairs("SELECT DiscussionID, DateInserted FROM {$this->table('Discussion')} WHERE DiscussionID IN (?)", [$discussions]);
            $questions = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('DiscussionPollQuestions')} WHERE PollID IN (?) ORDER BY QuestionID", [$ids]) as $row) {
                $questions[(int) $row['PollID']][] = $row;
            }
            $first = array_map(static fn (array $list): array => $list[0], $questions);
            $numbers = array_values(array_map(static fn (array $question): int => (int) $question['QuestionID'], $first));
            $options = [];
            $answers = [];
            if ($numbers !== []) {
                foreach ($this->source->select("SELECT * FROM {$this->table('DiscussionPollQuestionOptions')} WHERE QuestionID IN (?) ORDER BY OptionID", [$numbers]) as $row) {
                    $options[(int) $row['QuestionID']][(int) $row['OptionID']] = self::decode($row['Text'] ?? $row['Title'] ?? '');
                }
                $answers = $this->source->select("SELECT * FROM {$this->table('DiscussionPollAnswers')} WHERE QuestionID IN (?)", [$numbers]);
            }
            $count += $this->atomically(function () use ($rows, $threads, $since, $questions, $first, $options, $answers): int {
                $done = 0;
                foreach ($rows as $row) {
                    $poll = (int) $row['PollID'];
                    $thread = $threads[(int) $row['DiscussionID']] ?? null;
                    if ($thread === null || !isset($first[$poll])) {
                        continue;
                    }
                    $more = count($questions[$poll]) - 1;
                    if ($more > 0) {
                        $this->report->count('further questions of polls, left out', $more);
                    }
                    $own = $options[(int) $first[$poll]['QuestionID']] ?? [];
                    $done += $this->poll($thread, self::decode($first[$poll]['Text'] ?? $row['Title'] ?? ''), array_values($own), array_keys($own), $answers, 'OptionID', false, 0, self::time($since[(int) $row['DiscussionID']] ?? null)) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * @param list<string> $options
     * @param list<int> $numbers the options' numbers in Vanilla, in the same order
     * @param list<array<string, scalar|null>> $votes those of other polls among them
     */
    private function poll(int $thread, string $question, array $options, array $numbers, array $votes, string $column, bool $multiple, int $closedAt, int $createdAt): bool
    {
        $index = array_flip($numbers);
        $cast = [];
        foreach ($votes as $vote) {
            $option = $index[(int) $vote[$column]] ?? null;
            $user = $this->user($vote['UserID']);
            if ($option !== null && $user > 0) {
                $cast[] = ['user' => $user, 'option' => $option, 'at' => self::time($vote['DateInserted'] ?? null)];
            }
        }
        return $this->writer->poll($thread, $question, $options, $cast, $multiple ? max(1, count($options)) : 1, true, $closedAt, $createdAt);
    }

    private function reactions(): int
    {
        return ($this->hasTable('ReactionType') && $this->hasTable('UserTag') ? $this->ownReactions() : 0)
            + ($this->hasTable('YagaReaction') && $this->hasTable('YagaAction') ? $this->yagaReactions() : 0)
            + ($this->hasTable('Kudos') ? $this->kudos() : 0);
    }

    /** Reactions of the paid version: a tag that a member gave a post. */
    private function ownReactions(): int
    {
        $ideas = $this->hasColumn('Discussion', 'Type')
            ? "RecordID NOT IN (SELECT DiscussionID FROM {$this->table('Discussion')} WHERE LOWER(Type) = 'idea')"
            : '1 = 1';
        $count = 0;
        foreach ($this->source->select("SELECT * FROM {$this->table('ReactionType')} WHERE TagID > 0") as $type) {
            $code = strtolower((string) $type['UrlCode']);
            $reaction = $this->reactionFor($code, strtolower((string) ($type['Class'] ?? 'Positive')) === 'positive');
            foreach (['Discussion' => 'opener', 'Comment' => 'post'] as $record => $kind) {
                // Votes for ideas are votes here; those against them are left out, as anywhere.
                $which = "RecordType = '{$record}' AND TagID = " . (int) $type['TagID'] . " AND Total > 0" . ($record === 'Discussion' && $code === 'up' ? " AND {$ideas}" : '');
                if ($reaction === null) {
                    $this->reactionsLeft((int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('UserTag')} WHERE {$which}"));
                    continue;
                }
                foreach ($this->pairs('UserTag', 'RecordID', 'UserID', '*', 1000, $which) as $rows) {
                    $count += $this->react(array_map(static fn (array $row): array => [
                        'post' => (int) $row['RecordID'], 'user' => $row['UserID'], 'reaction' => $reaction, 'at' => self::time($row['DateInserted'] ?? null),
                    ], $rows), $kind);
                }
            }
        }
        return $count;
    }

    /** Reactions of the free plugin "Yaga". */
    private function yagaReactions(): int
    {
        $actions = [];
        foreach ($this->source->select("SELECT * FROM {$this->table('YagaAction')}") as $row) {
            $actions[(int) $row['ActionID']] = $this->reactionFor(strtolower(preg_replace('/[^\p{L}]+/u', '', (string) ($row['Name'] ?? '')) ?? ''), (int) ($row['AwardValue'] ?? 1) > 0);
        }
        $count = 0;
        // Members could react to what stood on somebody's profile as well.
        $this->reactionsLeft((int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('YagaReaction')} WHERE LOWER(ParentType) NOT IN ('discussion', 'comment')"));
        foreach ($this->batches('YagaReaction', 'ReactionID', 0) as $rows) {
            foreach (['discussion' => 'opener', 'comment' => 'post'] as $parent => $kind) {
                $given = [];
                foreach ($rows as $row) {
                    $reaction = $actions[(int) $row['ActionID']] ?? null;
                    if (strtolower((string) $row['ParentType']) !== $parent) {
                        continue;
                    }
                    if ($reaction === null) {
                        $this->reactionsLeft(1);
                        continue;
                    }
                    $given[] = ['post' => (int) $row['ParentID'], 'user' => $row['InsertUserID'], 'reaction' => $reaction, 'at' => self::time($row['DateInserted'] ?? null)];
                }
                $count += $this->react($given, $kind);
            }
        }
        return $count;
    }

    /** Likes of the free plugin "Kudos"; it knew dislikes too. */
    private function kudos(): int
    {
        $this->reactionsLeft((int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table('Kudos')} WHERE Action <> 1"));
        $like = $this->writer->likeReaction();
        if ($like === null) {
            return 0;
        }
        $count = 0;
        foreach (['CommentID' => ['post', 'CommentID > 0'], 'DiscussionID' => ['opener', '(CommentID IS NULL OR CommentID = 0)']] as $column => [$kind, $which]) {
            foreach ($this->pairs('Kudos', $column, 'UserID', '*', 1000, "Action = 1 AND {$which}") as $rows) {
                $count += $this->react(array_map(static fn (array $row): array => [
                    'post' => (int) $row[$column], 'user' => $row['UserID'], 'reaction' => $like, 'at' => self::time($row['DateUpdated'] ?? null),
                ], $rows), $kind);
            }
        }
        return $count;
    }

    private function reactionsLeft(int $count): void
    {
        if ($count > 0) {
            $this->report->count('reactions against a post or without a counterpart here', $count);
        }
    }

    private function reactionFor(string $name, bool $positive): ?int
    {
        if (in_array($name, self::AGAINST, true)) {
            return null;
        }
        $emoji = self::REACTIONS[$name] ?? null;
        return match (true) {
            $emoji === '' => $this->writer->likeReaction(),
            $emoji !== null => $this->writer->reactionByEmoji($emoji) ?? $this->writer->likeReaction(),
            default => $this->writer->reactionByName($name) ?? ($positive ? $this->writer->likeReaction() : null),
        };
    }

    /**
     * @param list<array{post: int, user: int|float|string|bool|null, reaction: int, at: int}> $given
     */
    private function react(array $given, string $kind): int
    {
        if ($given === []) {
            return 0;
        }
        $posts = $this->map->many($kind, array_values(array_unique(array_column($given, 'post'))));
        return $this->atomically(function () use ($given, $posts): int {
            $count = 0;
            foreach ($given as $one) {
                $user = $this->user($one['user']);
                $count += $user > 0 && isset($posts[$one['post']]) && $this->writer->reaction($posts[$one['post']], $user, $one['reaction'], $one['at']) ? 1 : 0;
            }
            return $count;
        });
    }

    // Conversations and profiles

    private function conversations(): int
    {
        if (!$this->hasTable('Conversation') || !$this->hasTable('ConversationMessage') || !$this->hasTable('UserConversation')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('Conversation', 'ConversationID', $this->map->last('conversation'), '1 = 1', [], 100) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['ConversationID'], $rows);
            $messages = [];
            $written = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('ConversationMessage')} WHERE ConversationID IN (?) ORDER BY MessageID", [$ids]) as $row) {
                $messages[(int) $row['ConversationID']][] = $row;
                $written[(int) $row['MessageID']] = $row;
            }
            $members = [];
            foreach ($this->source->select("SELECT * FROM {$this->table('UserConversation')} WHERE ConversationID IN (?)", [$ids]) as $row) {
                $members[(int) $row['ConversationID']][] = $row;
            }
            $files = $this->files('message', $written);
            $count += $this->atomically(function () use ($rows, $messages, $members, $files): int {
                $done = 0;
                foreach ($rows as $row) {
                    $id = (int) $row['ConversationID'];
                    $done += $this->conversation($id, self::decode($row['Subject'] ?? ''), $messages[$id] ?? [], $members[$id] ?? [], $files) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * @param list<array<string, scalar|null>> $messages
     * @param list<array<string, scalar|null>> $members
     * @param array<int, array<string, int>> $files by message
     */
    private function conversation(int $oldId, string $subject, array $messages, array $members, array $files): bool
    {
        $participants = [];
        $left = [];
        foreach ($members as $member) {
            $user = $this->user($member['UserID']);
            if ($user > 0) {
                $participants[$user] = (int) ($member['CountReadMessages'] ?? 0) >= count($messages);
                if ((int) ($member['Deleted'] ?? 0) === 1) {
                    $left[] = $user;
                }
            }
        }
        if ($messages === [] || count($participants) < 2) {
            $this->report->count('conversations with nobody else left in them');
            return false;
        }
        $list = [];
        foreach ($messages as $message) {
            $id = (int) $message['MessageID'];
            $user = $this->user($message['InsertUserID']);
            $list[] = [
                'user' => $user,
                'username' => $this->nameOf($message['InsertUserID'], $user),
                'at' => self::time($message['DateInserted']),
                'message' => $this->markup()->markdown((string) $message['Body'], (string) ($message['Format'] ?? ''), $files[$id] ?? []),
                'ip' => self::ip($message['InsertIPAddress'] ?? null),
                'files' => self::pending('message', $id),
            ];
        }
        return $this->writer->conversation($oldId, $subject !== '' ? $subject : self::titleFrom($list[0]['message']), $participants, $list, $left) !== null;
    }

    /** What members wrote on their own profile and on each other's: activities that everybody could see. */
    private function wallPosts(): int
    {
        if (!$this->hasTable('Activity') || !$this->hasTable('ActivityType')) {
            return 0;
        }
        $types = [];
        foreach ($this->source->select("SELECT ActivityTypeID, Name FROM {$this->table('ActivityType')}") as $row) {
            $name = strtolower((string) $row['Name']);
            if ($name === 'wallpost' || $name === 'status') {
                $types[(int) $row['ActivityTypeID']] = $name;
            }
        }
        if ($types === []) {
            return 0;
        }
        // One notifies the member too (NotifyUserID); that copy is no post of its own.
        $public = $this->hasColumn('Activity', 'NotifyUserID') ? 'NotifyUserID = -1 AND ' : '';
        $count = 0;
        foreach ($this->batches('Activity', 'ActivityID', $this->map->last('profile_post'), "{$public}ActivityTypeID IN (?)", [array_keys($types)]) as $rows) {
            $count += $this->atomically(function () use ($rows, $types): int {
                $done = 0;
                foreach ($rows as $row) {
                    $owner = $this->user($row['ActivityUserID']);
                    $author = $types[(int) $row['ActivityTypeID']] === 'wallpost' ? (($row['RegardingUserID'] ?? null) ?: ($row['InsertUserID'] ?? null)) : $row['ActivityUserID'];
                    $user = $this->user($author);
                    $message = $this->markup()->markdown((string) ($row['Story'] ?? ''), (string) ($row['Format'] ?? ''));
                    if ($owner > 0 && $message !== '') {
                        $this->writer->profilePost((int) $row['ActivityID'], $owner, $user, $this->nameOf($author, $user), $message, self::time($row['DateInserted']), self::ip($row['InsertIPAddress'] ?? null));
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
        // Each reason to ban an account (by hand, by a rule, by warnings) is a bit of its own.
        foreach ($this->batches('User', 'UserID', 0, 'Banned > 0') as $rows) {
            foreach ($rows as $row) {
                $user = $this->user($row['UserID']);
                $count += $user > 0 && $this->writer->ban($user, '', 0, 0) ? 1 : 0;
            }
        }
        return $count;
    }

    /** What moderators had noted about members, and the warnings they had given (plugin "Warnings"). */
    private function warningsAndNotes(): int
    {
        if (!$this->hasTable('UserNote')) {
            return 0;
        }
        $warnings = function (): iterable {
            foreach ($this->batches('UserNote', 'UserNoteID', 0, "Type = 'warning'") as $rows) {
                yield array_map(fn (array $row): array => [
                    'member' => (int) $row['UserID'], 'by' => (int) ($row['InsertUserID'] ?? 0), 'reason' => $this->noted($row), 'at' => self::time($row['DateInserted'] ?? null),
                    'post' => (int) ($row['RecordID'] ?? 0), 'postType' => ($row['RecordType'] ?? '') === 'Discussion' ? 'opener' : 'post',
                    'note' => preg_match('~"Points"(?:\s*:\s*"?|;(?:i:|s:\d+:"))(\d+)~', (string) ($row['Attributes'] ?? ''), $m) === 1 && (int) $m[1] > 0
                        ? $this->moderation->phrase('warnings.import_points', ['software' => 'Vanilla', 'points' => (int) $m[1]])
                        : '',
                ], $rows);
            }
        };
        $notes = function (): iterable {
            foreach ($this->batches('UserNote', 'UserNoteID', 0, "Type <> 'warning'") as $rows) {
                yield array_map(fn (array $row): array => ['member' => (int) $row['UserID'], 'by' => (int) ($row['InsertUserID'] ?? 0), 'body' => $this->noted($row), 'at' => self::time($row['DateInserted'] ?? null)], $rows);
            }
        };
        return $this->warnings($warnings()) + $this->memberNotes($notes());
    }

    /**
     * @param array<string, scalar|null> $row a note or warning
     */
    private function noted(array $row): string
    {
        return $this->markup()->plain((string) $row['Body'], (string) ($row['Format'] ?? ''), lines: true);
    }

    /** Ranks members got by the number of their posts alone. */
    private function titles(): int
    {
        $titles = [];
        $left = 0;
        foreach ($this->hasTable('Rank') ? $this->source->select("SELECT * FROM {$this->table('Rank')} ORDER BY RankID") : [] as $row) {
            // {"Criteria":{"CountPosts":"50"}}, or the same serialized by PHP.
            $criteria = preg_match('~"Criteria"(?:\s*:\s*|;a:\d+:)\{([^{}]*)\}~', (string) ($row['Attributes'] ?? ''), $m) === 1 ? $m[1] : '';
            if (preg_match('~^\s*(?:s:10:)?"CountPosts"(?:\s*:\s*"?|;(?:i:|s:\d+:"))(\d+)"?;?\s*$~', $criteria, $m) === 1) {
                $titles[(int) $m[1]] = $this->markup()->plain((string) $row['Name'], 'Html');
            } else {
                $left++;
            }
        }
        if ($left > 0) {
            $this->report->count('ranks that took more than posts, left behind', $left);
        }
        return $this->atomically(fn (): int => $this->moderation->titles($titles));
    }

    /** Names and mail addresses nobody could register with. */
    private function refused(): int
    {
        $rules = ['Name' => [], 'Email' => []];
        $left = 0;
        foreach ($this->hasTable('Ban') ? $this->source->select("SELECT BanType, BanValue FROM {$this->table('Ban')} ORDER BY BanID") : [] as $row) {
            $kind = (string) $row['BanType'];
            if (isset($rules[$kind])) {
                $rules[$kind][] = (string) $row['BanValue'];
            } else {
                $left++;
            }
        }
        if ($left > 0) {
            $this->report->count('rules that ban IP addresses, left behind', $left);
        }
        return $this->registrationRules($rules['Name'], $rules['Email']);
    }

    // Watching

    private function watches(): int
    {
        $count = $this->hasTable('UserDiscussion') ? $this->bookmarks() : 0;
        // Those with an e-mail first: a forum somebody watches already stays watched as it is.
        $count += $this->notifications();
        if ($this->hasTable('UserCategory')) {
            foreach (['Followed' => true, 'Unfollow' => false] as $column => $follows) {
                if (!$this->hasColumn('UserCategory', $column)) {
                    continue;
                }
                foreach ($this->pairs('UserCategory', 'UserID', 'CategoryID', 'UserID, CategoryID', 1000, "{$column} = 1") as $rows) {
                    $count += $this->atomically(function () use ($rows, $follows): int {
                        $done = 0;
                        foreach ($rows as $row) {
                            [$user, $forum] = [$this->user($row['UserID']), $this->map->get('forum', (int) $row['CategoryID'])];
                            if ($user > 0 && $forum !== null) {
                                $follows ? $this->writer->watchNode($user, $forum, false) : $this->writer->ignoreNode($user, $forum);
                                $done++;
                            }
                        }
                        return $done;
                    });
                }
            }
        }
        return $count;
    }

    /** Bookmarked discussions, which Vanilla told of new comments in. */
    private function bookmarks(): int
    {
        $count = 0;
        foreach ($this->pairs('UserDiscussion', 'UserID', 'DiscussionID', 'UserID, DiscussionID', 1000, 'Bookmarked = 1') as $rows) {
            $threads = $this->map->many('thread', array_values(array_unique(array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows))));
            $wishes = $this->source->pairs("SELECT UserID, Preferences FROM {$this->table('User')} WHERE UserID IN (?)", [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['UserID'], $rows)))]);
            // E-mails only for those who had asked for them.
            $mail = array_map(static fn (mixed $wish): bool => preg_match('/"Email\.BookmarkComment"(?:;(?:i:1;|b:1;|s:1:"1")|\s*:\s*(?:1|true|"1"))/', is_scalar($wish) ? (string) $wish : '') === 1, $wishes);
            $count += $this->atomically(function () use ($rows, $threads, $mail): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $thread] = [$this->user($row['UserID']), $threads[(int) $row['DiscussionID']] ?? null];
                    if ($user > 0 && $thread !== null) {
                        $this->writer->watchThread($user, $thread, $mail[(int) $row['UserID']] ?? false);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /** Categories whose new discussions members wanted to hear of: a watched forum, with an e-mail if that was the wish. */
    private function notifications(): int
    {
        if (!$this->hasTable('UserMeta')) {
            return 0;
        }
        $count = 0;
        foreach ($this->source->column("SELECT CategoryID FROM {$this->table('Category')} WHERE CategoryID > 0") as $category) {
            $forum = $this->map->get('forum', (int) $category);
            if ($forum === null) {
                continue;
            }
            $wishes = [];
            foreach (['Popup' => false, 'Email' => true] as $how => $mail) {
                foreach ($this->source->column("SELECT UserID FROM {$this->table('UserMeta')} WHERE Name = ? AND Value = '1'", ["Preferences.{$how}.NewDiscussion." . (int) $category]) as $user) {
                    $wishes[$this->user($user)] = $mail;
                }
            }
            unset($wishes[0]);
            $count += $this->atomically(function () use ($wishes, $forum): int {
                foreach ($wishes as $user => $mail) {
                    $this->writer->watchNode($user, $forum, $mail);
                }
                return count($wishes);
            });
        }
        return $count;
    }

    /** Pages of other websites that showed a discussion's comments below them. */
    private function websites(): int
    {
        $this->leftBehind();
        if (!$this->hasColumn('Discussion', 'Type') || !$this->hasColumn('Discussion', 'Attributes')) {
            return 0;
        }
        $count = 0;
        $sites = [];
        foreach ($this->batches('Discussion', 'DiscussionID', 0, "LOWER(Type) = 'page'") as $rows) {
            $count += $this->atomically(function () use ($rows, &$sites): int {
                $threads = $this->map->many('thread', array_map(static fn (array $row): int => (int) $row['DiscussionID'], $rows));
                $pages = [];
                foreach ($rows as $row) {
                    $address = PageAddress::of(self::attribute($row['Attributes'], 'ForeignUrl'));
                    $origin = PageAddress::origin($address ?? '');
                    $thread = $threads[(int) $row['DiscussionID']] ?? null;
                    if ($address === null || $origin === null || $thread === null) {
                        continue;
                    }
                    $sites[$origin] ??= $this->writer->website((int) $row['DiscussionID'], [$origin], (int) $this->map->get('forum', (int) $row['CategoryID']), $this->user($row['InsertUserID']), startsEarly: false);
                    $pages[$sites[$origin]][$address] = $thread;
                }
                return array_sum(array_map($this->writer->websitePages(...), array_keys($pages), $pages));
            });
        }
        if ($sites !== []) {
            $this->report->note('Websites showed comments from Vanilla below their pages. They do again with this board\'s code in place of Vanilla\'s: Administration, Comments for websites.');
        }
        return $count;
    }

    /** What the board has no place for: the report names it, so nobody looks for it later. */
    private function leftBehind(): void
    {
        if ($this->filesLeft) {
            $this->report->warn("Files in posts and conversations were not imported: give Vanilla's directory (--path) to bring them over. Links to them lead to the old forum.");
        }
        if ($this->hasTable('UserAuthentication')) {
            foreach ($this->source->select("SELECT ProviderKey, COUNT(*) AS members FROM {$this->table('UserAuthentication')} WHERE UserID > 0 GROUP BY ProviderKey") as $row) {
                $this->leaveSignIns((string) $row['ProviderKey'], (int) $row['members']);
            }
        }
        foreach ([
            'Draft' => 'drafts', 'ActivityComment' => 'replies to profile posts', 'UserBadge' => 'badges of members', 'Event' => 'events',
        ] as $table => $what) {
            $left = $this->hasTable($table) ? (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table($table)}") : 0;
            if ($left > 0) {
                $this->report->count("{$what}, left behind", $left);
            }
        }
    }

    /** A date and time of Vanilla's, which it keeps in UTC. */
    private static function time(int|float|string|bool|null $value): int
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return 0;
        }
        try {
            return max(0, new DateTimeImmutable($value, new DateTimeZone('UTC'))->getTimestamp());
        } catch (\Exception) {
            return 0;
        }
    }
}
