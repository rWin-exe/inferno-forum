<?php

declare(strict_types=1);

namespace Inferno\Import\WordPress;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Inferno\Import\ImportedField;
use Inferno\Import\Importer;
use Inferno\Import\SerializedArray;
use Inferno\Import\Timezones;
use Inferno\Support\Value;
use Override;

/**
 * What forums that are plugins of WordPress have in common: the accounts of
 * the website, its options, files and texts, and what members did with
 * BuddyPress beside the forum (messages, profile fields, what they wrote on
 * their profiles).
 *
 * In a network of websites the accounts, and BuddyPress's tables, are shared,
 * under a prefix without the website's number.
 */
abstract class WordPressImporter extends Importer
{
    protected const string FORMER_MEMBER = 'Former member';
    /** Plugins that can close forums, or the website, to some people in ways of their own. */
    private const array GATEKEEPERS = [
        'members' => 'Members', 'groups' => 'Groups', 'ultimate-member' => 'Ultimate Member', 'paid-memberships-pro' => 'Paid Memberships Pro', 'memberpress' => 'MemberPress',
        'restrict-content-pro' => 'Restrict Content Pro', 'restrict-content' => 'Restrict Content', 'woocommerce-memberships' => 'WooCommerce Memberships', 's2member' => 's2Member',
        'wishlist-member' => 'WishList Member', 'simple-membership' => 'Simple Membership', 'content-control' => 'Content Control', 'user-access-manager' => 'User Access Manager',
        'bbpress-private-groups' => 'bbPress Private Groups', 'bbpress-members-only' => 'bbPress Members Only', 'wp-members' => 'WP-Members', 'force-login' => 'Force Login', 'wp-force-login' => 'Force Login',
        'learndash' => 'LearnDash', 'sfwd-lms' => 'LearnDash',
    ];
    /** What of the website itself every import needs. */
    private const array WEBSITE = ['siteurl', 'home', 'upload_path', 'use_smilies', 'active_plugins', 'timezone_string', 'gmt_offset', 'WPLANG'];
    /** What BuddyPress keeps with the network's first website. */
    private const array COMMUNITY = ['bp-pages', 'bp-active-components', '_bp_community_visibility'];
    /** Who sees an answer in BuddyPress, from everybody to the administrators. */
    private const array LEVELS = ['public' => 0, 'loggedin' => 1, 'friends' => 2, 'adminsonly' => 3];

    /** The tables of the whole network begin with this. */
    protected string $network = '';
    /** @var array<string, string> */
    protected array $options = [];
    /** @var list<string> the directories of the plugins in use */
    protected array $plugins = [];
    /** @var array<array-key, mixed> the parts of BuddyPress in use, by their names; none without it */
    protected array $parts = [];
    private bool $filesLeft = false;
    /** @var array<string, string> what BuddyPress shows on a page => the page's name in addresses */
    private array $pages = [];
    private ?WordPressMarkup $markup = null;
    private ?DateTimeZone $zone = null;

    #[Override]
    public static function defaultPrefix(): string
    {
        return 'wp_';
    }

    #[Override]
    public static function databases(): array
    {
        return ['mysql', 'sqlite'];
    }

    #[Override]
    protected function table(string $name): string
    {
        return (in_array($name, ['users', 'usermeta', 'sitemeta'], true) || str_starts_with($name, 'bp_') ? $this->network : $this->from->prefix) . $name;
    }

    /**
     * What is missing of the website: these tables of its own, or its
     * accounts. If nothing is, its options are there afterwards.
     *
     * @param list<string> $tables
     * @param list<string> $options those of the forum
     * @return list<string>
     */
    protected function missingOfWebsite(array $tables, array $options): array
    {
        $this->network = $this->from->prefix;
        $missing = $this->missingTables($tables);
        if ($missing !== []) {
            return $missing;
        }
        if (!$this->hasTable('users') && preg_match('/^(.*?)\d+_$/', $this->from->prefix, $m) === 1) {
            $this->network = $m[1];
        }
        if (!$this->hasTable('users') || !$this->hasTable('usermeta')) {
            return ["WordPress's accounts are missing: there is no table {$this->network}users or {$this->network}usermeta."];
        }
        $this->readOptions($options);
        return [];
    }

    /**
     * @param list<string> $own
     */
    private function readOptions(array $own): void
    {
        foreach ($this->source->select("SELECT option_name, option_value FROM {$this->table('options')} WHERE option_name IN (?)", [[...self::COMMUNITY, ...self::WEBSITE, ...$own]]) as $row) {
            $this->options[(string) $row['option_name']] = (string) $row['option_value'];
        }
        $files = Value::strings(SerializedArray::nested($this->option('active_plugins')));
        if ($this->network !== $this->from->prefix) {
            // BuddyPress is the network's: its settings are the first website's.
            $first = $this->source->pairs("SELECT option_name, option_value FROM {$this->network}options WHERE option_name IN (?)", [[...self::COMMUNITY, 'active_plugins']]);
            $files = [...$files, ...array_filter(Value::strings(SerializedArray::nested(Value::string($first['active_plugins'] ?? ''))), static fn (string $file): bool => str_starts_with($file, 'buddy'))];
            foreach (self::COMMUNITY as $name) {
                $this->options[$name] ??= Value::string($first[$name] ?? '');
            }
        }
        if ($this->hasTable('sitemeta')) {
            foreach ($this->source->column("SELECT meta_value FROM {$this->table('sitemeta')} WHERE meta_key = 'active_sitewide_plugins'") as $all) {
                $files = [...$files, ...array_map(strval(...), array_keys(SerializedArray::nested((string) $all)))];
            }
        }
        $this->plugins = array_values(array_unique(array_map(static fn (string $file): string => explode('/', $file)[0], $files)));
        // BuddyBoss came from BuddyPress. Administrators choose which parts to use; the tables of the others stay.
        $this->parts = $this->uses('buddypress', 'buddyboss-platform') ? SerializedArray::nested($this->option('bp-active-components')) + ['members' => 1] : [];
    }

    /** Whether the website shows a part of BuddyPress ("groups"), whose tables begin with this one. */
    protected function has(string $part, string $table): bool
    {
        return isset($this->parts[$part]) && $this->hasTable($table);
    }

    protected function option(string $name, string $usual = ''): string
    {
        $value = trim($this->options[$name] ?? '');
        return $value !== '' ? $value : $usual;
    }

    /** An option that is on unless somebody switched it off. */
    protected function isOn(string $name): bool
    {
        return !in_array($this->options[$name] ?? '1', ['', '0'], true);
    }

    protected function uses(string ...$plugins): bool
    {
        return array_intersect($plugins, $this->plugins) !== [];
    }

    /** Says which plugins may have kept people out of forums unnoticed by the import. */
    protected function reportGatekeepers(): void
    {
        $gates = array_values(array_unique(array_values(array_intersect_key(self::GATEKEEPERS, array_flip($this->plugins)))));
        if ($gates !== []) {
            $this->report->warn('The website used ' . implode(', ', $gates) . ', which can keep people out of forums in ways the import does not know. Look through who may see which forum under Permissions before you open the board.');
        }
    }

    // Accounts

    /**
     * What WordPress and its plugins keep about members, under these names.
     *
     * @param list<int> $users
     * @param list<string> $names
     * @return array<int, array<string, string>> member => name => value
     */
    protected function metaOf(array $users, array $names): array
    {
        $meta = [];
        foreach ($users === [] ? [] : $this->source->select("SELECT user_id, meta_key, meta_value FROM {$this->table('usermeta')} WHERE user_id IN (?) AND meta_key IN (?) ORDER BY umeta_id", [$users, $names]) as $row) {
            $meta[(int) $row['user_id']][(string) $row['meta_key']] ??= (string) $row['meta_value'];
        }
        return $meta;
    }

    /** @return list<string> the roles in "a:2:{s:10:"subscriber";b:1;s:15:"bbp_participant";b:1;}" */
    protected static function rolesIn(string $capabilities): array
    {
        return array_map(strval(...), array_keys(array_filter(SerializedArray::nested($capabilities), static fn (mixed $has): bool => Value::bool($has))));
    }

    /**
     * Whether an account was marked as a spammer's, or deleted.
     *
     * @param array<string, scalar|null> $row
     */
    protected static function isGone(array $row): bool
    {
        return self::isSpammer($row) || self::isDeleted($row);
    }

    /**
     * @param array<string, scalar|null> $row
     */
    protected static function isSpammer(array $row): bool
    {
        return (int) ($row['user_status'] ?? 0) === 1 || (int) ($row['spam'] ?? 0) === 1;
    }

    /**
     * @param array<string, scalar|null> $row
     */
    protected static function isDeleted(array $row): bool
    {
        return (int) ($row['user_status'] ?? 0) === 2 || (int) ($row['deleted'] ?? 0) === 1;
    }

    /**
     * The name others saw. WordPress shows somebody who registered with an
     * e-mail address under all of it until they choose a name.
     *
     * @param array<string, scalar|null> $row
     */
    protected static function shownName(array $row): string
    {
        $name = trim(self::decode($row['display_name'] ?? '')) ?: self::decode($row['user_nicename'] ?? '');
        return filter_var($name, FILTER_VALIDATE_EMAIL) !== false ? substr($name, 0, (int) strrpos($name, '@')) : $name;
    }

    /**
     * What avatar() reads of an account.
     *
     * @return list<string>
     */
    protected function avatarNames(): array
    {
        return [$this->from->prefix . 'user_avatar', 'simple_local_avatar', 'profile_photo'];
    }

    /**
     * The picture of a member, from BuddyPress or a plugin for that; those of Gravatar stay there.
     *
     * @param array<string, string> $meta
     */
    protected function avatar(int $user, array $meta): ?string
    {
        // By the member's number, and not below the directory of one website in a network.
        $folder = $this->parts !== [] ? $this->from->file("wp-content/uploads/avatars/{$user}") : null;
        $full = $folder !== null && is_dir($folder) ? array_values(array_filter(scandir($folder) ?: [], static fn (string $file): bool => str_contains($file, '-bpfull.'))) : [];
        if ($full !== []) {
            return $folder . '/' . $full[array_key_last($full)];
        }
        $local = $this->uses('simple-local-avatars') ? SerializedArray::nested($meta['simple_local_avatar'] ?? '') : [];
        $kept = $this->uses('wp-user-avatar', 'one-user-avatar') ? (int) ($meta[$this->from->prefix . 'user_avatar'] ?? 0) : 0;
        $photo = $this->uses('ultimate-member') ? basename($meta['profile_photo'] ?? '') : '';
        $file = match (true) {
            $local !== [] => $this->markup()->file(Value::string($local['full'] ?? '')),
            $kept > 0 => $this->attachedFiles([$kept])[$kept] ?? null,
            $photo !== '' => "ultimatemember/{$user}/{$photo}",
            default => null,
        };
        $path = $file !== null ? $this->uploaded($file) : null;
        return $path !== null && is_file($path) ? $path : null;
    }

    /** The board's id of an account, or 0 for those who are gone and for guests. */
    protected function user(int|float|string|bool|null $oldId): int
    {
        return (int) $oldId > 0 ? ($this->map->get('user', (int) $oldId) ?? 0) : 0;
    }

    protected function nameOf(int $user, string $guest = ''): string
    {
        return $user > 0 ? $this->writer->usernameOf($user) : (trim(self::decode($guest)) ?: self::FORMER_MEMBER);
    }

    /** The name in addresses of the page that shows BuddyPress's members or groups. */
    protected function page(string $component): string
    {
        if (!isset($this->pages[$component])) {
            $page = Value::int(SerializedArray::nested($this->option('bp-pages'))[$component] ?? 0);
            $name = $page > 0 ? (string) ($this->source->scalar("SELECT post_name FROM {$this->table('posts')} WHERE ID = ?", [$page]) ?? '') : '';
            $this->pages[$component] = $name !== '' ? $name : $component;
        }
        return $this->pages[$component];
    }

    /** Names and mail domains nobody could register with in a network of websites. */
    protected function refused(): int
    {
        $rules = ['illegal_names' => [], 'banned_email_domains' => []];
        foreach ($this->hasTable('sitemeta') ? $this->source->select("SELECT meta_key, meta_value FROM {$this->table('sitemeta')} WHERE meta_key IN ('illegal_names', 'banned_email_domains') ORDER BY meta_id") : [] as $row) {
            $rules[(string) $row['meta_key']] = Value::strings(SerializedArray::nested((string) $row['meta_value']));
        }
        return $this->registrationRules($rules['illegal_names'], $rules['banned_email_domains']);
    }

    /** Those the website's team marked as spammers, of whom something came along. */
    protected function spammers(): int
    {
        $count = 0;
        $marked = $this->hasColumn('users', 'spam') ? 'user_status = 1 OR spam = 1' : 'user_status = 1';
        foreach ($this->batches('users', 'ID', 0, $marked) as $rows) {
            foreach ($rows as $row) {
                $user = $this->user($row['ID']);
                $count += $user > 0 && $this->writer->ban($user, $this->moderation->reason('spam'), 0, 0) ? 1 : 0;
            }
        }
        return $count;
    }

    // What BuddyPress knows about members

    protected function ownFields(): int
    {
        if (!$this->has('xprofile', 'bp_xprofile_fields')) {
            return 0;
        }
        $levels = [];
        foreach ($this->source->select("SELECT object_id, meta_key, meta_value FROM {$this->table('bp_xprofile_meta')} WHERE object_type = 'field' AND meta_key IN ('default_visibility', 'allow_custom_visibility')") as $row) {
            $levels[(int) $row['object_id']][(string) $row['meta_key']] = (string) $row['meta_value'];
        }
        $choices = [];
        foreach ($this->source->select("SELECT parent_id, name FROM {$this->table('bp_xprofile_fields')} WHERE parent_id > 0 AND type = 'option' ORDER BY parent_id, option_order, id") as $row) {
            $choices[(int) $row['parent_id']][] = self::shown($row['name']);
        }
        // Community pages can be for members alone (since BuddyPress 12).
        $open = (SerializedArray::nested($this->option('_bp_community_visibility'))['global'] ?? 'anyone') === 'anyone' ? 'everyone' : 'members';
        $fields = [];
        $level = [];
        foreach ($this->source->select(
            "SELECT f.* FROM {$this->table('bp_xprofile_fields')} f LEFT JOIN {$this->table('bp_xprofile_groups')} g ON g.id = f.group_id WHERE f.parent_id = 0 ORDER BY g.group_order, f.group_id, f.field_order, f.id",
        ) as $row) {
            [$id, $type] = [(int) $row['id'], (string) $row['type']];
            // The first is the name, and some show what WordPress itself knows about a member.
            if ($id === 1 || str_starts_with($type, 'wordpress')) {
                continue;
            }
            $level[$id] = $levels[$id]['default_visibility'] ?? 'public';
            $fields[] = new ImportedField(
                oldId: $id,
                title: self::shown($row['name']),
                type: match (true) {
                    in_array($type, ['selectbox', 'radio'], true) && isset($choices[$id]) => 'choice',
                    $type === 'textarea' => 'textarea',
                    $type === 'url' => 'url',
                    default => 'text',
                },
                description: $this->markup()->plain(stripslashes((string) $row['description'])),
                choices: in_array($type, ['selectbox', 'radio'], true) ? $choices[$id] ?? [] : [],
                isRequired: (int) $row['is_required'] === 1,
                audience: match ($level[$id]) {
                    'public' => $open,
                    'loggedin' => 'members',
                    default => 'staff',
                },
            );
        }
        return $this->profileFields($fields, (function () use ($level, $levels): iterable {
            foreach ($this->batches('bp_xprofile_data', 'id', 0) as $rows) {
                $chosen = $this->metaOf(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['user_id'], $rows))), ['bp_xprofile_visibility_levels']);
                $answers = [];
                foreach ($rows as $row) {
                    [$user, $field] = [(int) $row['user_id'], (int) $row['field_id']];
                    $usual = $level[$field] ?? 'adminsonly';
                    $own = ($levels[$field]['allow_custom_visibility'] ?? '') === 'disabled' ? $usual : Value::string(SerializedArray::nested($chosen[$user]['bp_xprofile_visibility_levels'] ?? '')[$field] ?? $usual);
                    if ((self::LEVELS[$own] ?? 3) > (self::LEVELS[$usual] ?? 3)) {
                        $this->report->count('profile answers fewer people could see than others of the same field, left behind');
                        continue;
                    }
                    $answers[] = ['member' => $user, 'field' => $field, 'value' => $this->answer((string) $row['value'])];
                }
                yield $answers;
            }
        })());
    }

    /** What a member entered: a text, several choices as a list, or a day. */
    private function answer(string $value): string
    {
        $several = SerializedArray::nested($value);
        if ($several !== []) {
            return implode(', ', array_filter(array_map(self::shown(...), Value::strings($several)), static fn (string $one): bool => $one !== ''));
        }
        $value = str_starts_with($value, 'a:0:') ? '' : $value;
        return preg_match('/^(\d{4}-\d\d-\d\d) 00:00:00$/', $value, $m) === 1 ? $m[1] : $this->markup()->plain(stripslashes($value), lines: true);
    }

    /** A line of BuddyPress's as it shows it: older versions stored a backslash before quotation marks. */
    protected static function shown(int|float|string|bool|null $text): string
    {
        return trim(self::decode(stripslashes((string) $text)));
    }

    /** Members who came by the invitation of another (since BuddyPress 8). */
    protected function invited(): int
    {
        if (!$this->has('members', 'bp_invitations')) {
            return 0;
        }
        return $this->invitedMembers((function (): Generator {
            foreach ($this->batches('usermeta', 'umeta_id', 0, "meta_key = 'accepted_members_invitation'") as $rows) {
                $accepted = array_map(static fn (array $row): int => (int) $row['meta_value'], $rows);
                $invitations = $this->source->keyed("SELECT id, inviter_id, date_modified FROM {$this->table('bp_invitations')} WHERE id IN (?)", [$accepted]);
                $came = [];
                foreach ($rows as $row) {
                    $invitation = $invitations[(int) $row['meta_value']] ?? null;
                    if ($invitation !== null) {
                        $came[] = ['member' => (int) $row['user_id'], 'inviter' => (int) $invitation['inviter_id'], 'at' => self::time($invitation['date_modified'])];
                    }
                }
                yield $came;
            }
        })());
    }

    /** Whom members follow, with BuddyPress's plugin for that. */
    protected function followed(): int
    {
        if (!$this->has('members', 'bp_follow')) {
            return 0;
        }
        $members = $this->hasColumn('bp_follow', 'follow_type') ? "(follow_type IS NULL OR follow_type = '')" : '1 = 1';
        $count = 0;
        foreach ($this->batches('bp_follow', 'id', 0, $members) as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    [$user, $leader] = [$this->user($row['follower_id']), $this->user($row['leader_id'])];
                    $done += $user > 0 && $leader > 0 && $this->writer->follow($user, $leader, self::time($row['date_recorded'] ?? null)) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    protected function messages(): int
    {
        if (!$this->has('messages', 'bp_messages_messages')) {
            return 0;
        }
        $count = 0;
        $last = $this->map->last('conversation');
        while (true) {
            $threads = $this->source->ints("SELECT DISTINCT thread_id FROM {$this->table('bp_messages_messages')} WHERE thread_id > ? ORDER BY thread_id LIMIT 100", [$last]);
            if ($threads === []) {
                return $count;
            }
            $last = $threads[array_key_last($threads)];
            [$messages, $people, $numbers] = [[], [], []];
            foreach ($this->source->select("SELECT * FROM {$this->table('bp_messages_messages')} WHERE thread_id IN (?) ORDER BY id", [$threads]) as $row) {
                $messages[(int) $row['thread_id']][] = $row;
                $numbers[(int) $row['id']] = (int) $row['thread_id'];
            }
            foreach ($this->source->select("SELECT * FROM {$this->table('bp_messages_recipients')} WHERE thread_id IN (?) ORDER BY id", [$threads]) as $row) {
                $people[(int) $row['thread_id']][] = $row;
            }
            $stars = [];
            foreach ($this->hasTable('bp_messages_meta') ? $this->source->select("SELECT message_id, meta_value FROM {$this->table('bp_messages_meta')} WHERE meta_key = 'starred_by_user' AND message_id IN (?)", [array_keys($numbers)]) : [] as $row) {
                $stars[$numbers[(int) $row['message_id']]][] = $this->user($row['meta_value']);
            }
            $count += $this->atomically(function () use ($threads, $messages, $people, $stars): int {
                $done = 0;
                foreach ($threads as $thread) {
                    $done += $this->conversation($thread, $messages[$thread], $people[$thread] ?? [], $stars[$thread] ?? []) ? 1 : 0;
                }
                return $done;
            });
        }
    }

    /**
     * @param non-empty-list<array<string, scalar|null>> $messages
     * @param list<array<string, scalar|null>> $people
     * @param list<int> $stars
     */
    private function conversation(int $oldId, array $messages, array $people, array $stars): bool
    {
        [$participants, $left] = [[], []];
        foreach ($people as $row) {
            $user = $this->user($row['user_id']);
            if ($user > 0) {
                $participants[$user] = (int) ($row['unread_count'] ?? 0) === 0;
                $left = [...$left, ...((int) ($row['is_deleted'] ?? 0) === 1 ? [$user] : [])];
            }
        }
        if (count($participants) < 2) {
            $this->report->count('conversations with nobody else left in them');
            return false;
        }
        $list = [];
        foreach ($messages as $row) {
            $user = $this->user($row['sender_id']);
            $list[] = ['user' => $user, 'username' => $this->nameOf($user), 'at' => self::time($row['date_sent']), 'message' => $this->markup()->markdown(stripslashes((string) $row['message'])), 'ip' => ''];
        }
        $subject = self::decode(strip_tags(stripslashes((string) $messages[0]['subject'])));
        return $this->writer->conversation($oldId, trim($subject) !== '' ? $subject : self::titleFrom($list[0]['message']), $participants, $list, $left, starred: $stars) !== null;
    }

    /** What members wrote on their own profiles for everybody ("What's new, Jane?"). */
    protected function updates(): int
    {
        if (!$this->has('activity', 'bp_activity')) {
            return 0;
        }
        $count = 0;
        foreach ($this->batches('bp_activity', 'id', $this->map->last('profile_post'), "component = 'activity' AND type = 'activity_update' AND hide_sitewide = 0 AND is_spam = 0") as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $done = 0;
                foreach ($rows as $row) {
                    $user = $this->user($row['user_id']);
                    $message = $this->markup()->markdown(stripslashes((string) $row['content']));
                    if ($user > 0 && $message !== '') {
                        $this->writer->profilePost((int) $row['id'], $user, $user, $this->nameOf($user), $message, self::time($row['date_recorded']));
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    // Texts and files

    protected function markup(): WordPressMarkup
    {
        if ($this->markup !== null) {
            return $this->markup;
        }
        $hosts = array_map(static fn (string $address): string => preg_replace('/^www\./', '', strtolower((string) parse_url($address, PHP_URL_HOST))) ?? '', [$this->option('siteurl'), $this->option('home')]);
        return $this->markup = new WordPressMarkup(
            member: function (string $name): ?string {
                $id = $this->writer->named('user', $name);
                return $id !== null ? $this->writer->usernameOf($id) : null;
            },
            post: $this->quoted(...),
            author: fn (int $post): string => $this->writer->postInfo($post)['username'] ?? '',
            uploads: $this->uploads(),
            hosts: array_values(array_unique(array_filter($hosts))),
            codes: $this->codes(),
            smilies: $this->isOn('use_smilies'),
        );
    }

    /** The post here that a text names by its number there. */
    protected function quoted(int $post): ?int
    {
        return $this->map->get('post', $post);
    }

    /**
     * Makes plain HTML of what the forum or a plugin wrote in ways of its
     * own ("[quote]"); null where nothing did, so it was text.
     *
     * @return (Closure(string): string)|null
     */
    protected function codes(): ?Closure
    {
        return null;
    }

    /** Where WordPress keeps files, below its directory. */
    protected function uploads(): string
    {
        $chosen = $this->option('upload_path');
        // An absolute path was one of the old server's.
        if ($chosen !== '' && self::relative($chosen) !== null) {
            return trim((string) self::relative($chosen), '/');
        }
        $website = (int) substr($this->from->prefix, strlen($this->network));
        return 'wp-content/uploads' . ($website > 1 ? "/sites/{$website}" : '');
    }

    /** A file WordPress keeps, by its path below the uploads. */
    protected function uploaded(string $path): ?string
    {
        $path = self::relative($path);
        return $path !== null ? $this->from->file($this->uploads() . '/' . $path) : null;
    }

    /**
     * Copies the files of a text into the board: those attached to it, and
     * the website's own images it shows.
     *
     * @param list<string> $attached by their paths below the uploads
     * @param string $key under which they wait until the text is written
     * @return array<string, int> a file as WordPressMarkup::files() names it => attachment here
     */
    protected function filesIn(string $text, array $attached, string $key, int $user, int $at): array
    {
        $shown = $this->markup()->files($text);
        if ($shown === [] && $attached === []) {
            return [];
        }
        if ($this->from->path === '') {
            $this->filesLeft = true;
            return [];
        }
        $this->writer->discardPending($key);
        $files = [];
        foreach ($this->filesOf($attached, $shown) as ['path' => $path, 'name' => $name, 'as' => $as]) {
            $attachment = $this->writer->attachment(null, $path, $name, $user, $key, min($at, $this->writer->now()));
            if ($attachment !== null) {
                $files += array_fill_keys($as, $attachment);
            }
        }
        return $files;
    }

    /**
     * The files of one text, each once: WordPress makes copies of a large
     * image ("tent-scaled.jpg") and smaller ones ("tent-300x200.jpg"), and
     * texts show those.
     *
     * @param list<string> $attached
     * @param list<string> $shown
     * @return list<array{path: string, name: string, as: list<string>}>
     */
    private function filesOf(array $attached, array $shown): array
    {
        $original = static fn (string $name): string => preg_replace('/-scaled(?=\.[a-z0-9]+$)/i', '', $name) ?? $name;
        $files = [];
        foreach ($attached as $name) {
            $path = $this->uploaded($name);
            if ($path === null || !is_file($path)) {
                $this->report->count('attachment files missing');
                continue;
            }
            $files[$original($name)] = ['path' => $path, 'name' => $this->fileName(basename($original($name))), 'as' => [$name]];
        }
        foreach (array_diff($shown, $attached) as $name) {
            $whole = preg_replace('/-\d{1,5}x\d{1,5}(?=\.[a-z0-9]+$)/i', '', $name) ?? $name;
            $image = array_find([$original($name), $original($whole)], static fn (string $one): bool => isset($files[$one])) ?? $original($whole);
            if (!isset($files[$image])) {
                $path = array_find(array_map($this->uploaded(...), array_unique([$whole, $name])), static fn (?string $path): bool => $path !== null && is_file($path));
                if ($path === null) {
                    $this->report->count("images and files not in WordPress's uploads; the posts still show them from the old website");
                    continue;
                }
                $files[$image] = ['path' => $path, 'name' => $this->fileName(basename($path)), 'as' => []];
            }
            $files[$image]['as'][] = $name;
        }
        return array_values($files);
    }

    /** What a file is called here, by its name on the disk. */
    protected function fileName(string $name): string
    {
        return $name;
    }

    /**
     * Where the files of WordPress's attachments lie, below its uploads.
     *
     * @param list<int> $attachments
     * @return array<int, string>
     */
    protected function attachedFiles(array $attachments): array
    {
        return array_filter(array_map(static fn (array $meta): string => $meta['_wp_attached_file'][0] ?? '', $this->postMeta($attachments, ['_wp_attached_file'])));
    }

    /**
     * What WordPress and its plugins keep with posts, under these names.
     *
     * @param list<int> $posts
     * @param list<string> $names
     * @return array<int, array<string, list<string>>> post => name => values
     */
    protected function postMeta(array $posts, array $names): array
    {
        $meta = [];
        foreach (array_chunk($posts, 500) as $chunk) {
            foreach ($this->source->select("SELECT post_id, meta_key, meta_value FROM {$this->table('postmeta')} WHERE post_id IN (?) AND meta_key IN (?) ORDER BY meta_id", [$chunk, $names]) as $row) {
                $meta[(int) $row['post_id']][(string) $row['meta_key']][] = (string) $row['meta_value'];
            }
        }
        return $meta;
    }

    protected function isLost(string $what): bool
    {
        $this->report->count($what);
        return false;
    }

    /** What the board has no place for: the report names it, so nobody looks for it later. */
    protected function leftBehind(): void
    {
        if ($this->filesLeft) {
            $this->report->warn("Files and images of posts were not imported: give WordPress's directory (--path) to bring them over. Images in texts still come from the old website.");
        }
        foreach ($this->hasTable('social_users') ? $this->source->select("SELECT type, COUNT(*) AS members FROM {$this->table('social_users')} GROUP BY type") : [] as $row) {
            $this->leaveSignIns((string) $row['type'], (int) $row['members']);
        }
        foreach (['bp_friends' => ['friends', 'friendships', 'is_confirmed = 1'], 'bp_activity' => ['activity', 'replies to profile posts', "type = 'activity_comment' AND is_spam = 0"]] as $table => [$part, $what, $which]) {
            $left = $this->has($part, $table) ? (int) $this->source->scalar("SELECT COUNT(*) FROM {$this->table($table)} WHERE {$which}") : 0;
            if ($left > 0) {
                $this->report->count("{$what}, left behind", $left);
            }
        }
    }

    // Times and numbers

    /** A date and time by the website's own clock. */
    protected function local(int|float|string|bool|null $value): int
    {
        if ($this->zone === null) {
            $name = $this->option('timezone_string') ?: Timezones::fromOffset($this->option('gmt_offset', '0'));
            $this->zone = in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? new DateTimeZone($name) : new DateTimeZone('UTC');
        }
        return self::time($value, $this->zone);
    }

    protected static function time(int|float|string|bool|null $value, ?DateTimeZone $zone = null): int
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000')) {
            return 0;
        }
        try {
            return max(0, new DateTimeImmutable($value, $zone ?? new DateTimeZone('UTC'))->getTimestamp());
        } catch (\Exception) {
            return 0;
        }
    }

    /**
     * The numbers in a list, serialized by PHP or with commas.
     *
     * @return list<int>
     */
    protected static function numbers(string $list): array
    {
        $values = str_starts_with($list, 'a:') ? SerializedArray::nested($list) : explode(',', $list);
        return array_values(array_unique(array_filter(array_map(static fn (mixed $value): int => Value::int(is_string($value) ? trim($value) : $value), $values), static fn (int $number): bool => $number > 0)));
    }
}
