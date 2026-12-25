<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * A small Discourse forum to import, as Discourse keeps it in PostgreSQL:
 * automatic and custom groups, members with their passwords, avatars and
 * profiles, categories with group permissions, topics and posts in
 * Discourse's Markdown with uploads (on disk where Discourse keeps them,
 * one on S3, one gone), tags with a synonym and a tag group only staff
 * see, and the plugins forums use most: polls, discourse-solved and
 * discourse-reactions. Personal messages, suspensions, watched topics,
 * categories and tags, bookmarks, ignored members and permalinks too.
 *
 * Three versions: "2026" (passwords in user_passwords, several accepted
 * answers per topic, polymorphic bookmarks), "2025" (passwords in users
 * with their algorithm, the accepted answer in discourse_solved's table)
 * and "2022" (passwords in users with 64,000 iterations, the accepted
 * answer in a custom field, bookmarks of posts only, no reactions plugin).
 * It is written into SQLite, or into PostgreSQL with a table prefix.
 */
final class DiscourseFixture
{
    public const int NOW = 1_700_000_000;
    /** A moment long past and one far ahead, for what ends (suspensions, ignoring) whatever the clock says. */
    public const string BEFORE = '2000-01-01 00:00:00';
    public const string LATER = '2099-01-01 00:00:00';
    /** Discourse suspends "forever" for a thousand years. */
    public const string FOREVER = '3023-11-14 22:13:20';
    public const string PDF = "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n";

    /** @var array<string, string> password, salt and iterations => Discourse's hash (computing one takes a while) */
    private static array $hashes = [];
    /** @var array<string, string> upload => the SHA-1 of its file */
    public array $sha1 = [];

    private function __construct(public readonly string $directory, public readonly string $version, private readonly bool $voting)
    {
    }

    /** @param bool $voting whether members vote for the topics of General (the plugin discourse-topic-voting) */
    public static function create(string $version = '2026', bool $voting = false): self
    {
        if (!in_array($version, ['2026', '2025', '2022'], true)) {
            throw new \InvalidArgumentException("Unknown Discourse version {$version}");
        }
        $fixture = new self(sys_get_temp_dir() . '/inferno-discourse-' . bin2hex(random_bytes(6)), $version, $voting);
        mkdir($fixture->directory . '/board/public/uploads/default/original/1X', 0o777, true);
        $fixture->files();
        $fixture->write(Connection::fromConfig(['driver' => 'sqlite', 'database' => $fixture->databasePath()]));
        return $fixture;
    }

    public function databasePath(): string
    {
        return $this->directory . '/discourse.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    /** Emoji the community added: one that keeps its name, one that cannot, one the board has anyway and one at S3. */
    public function addEmoji(): void
    {
        $db = $this->connection();
        $db->execute('CREATE TABLE custom_emojis (id INTEGER PRIMARY KEY, name VARCHAR, upload_id INTEGER, "group" VARCHAR(20))');
        foreach ([[1, 'camp_fire', 'default', 200], [2, '2024', 'the_years', 90], [3, 'tada', 'default', 30], [4, 'far_away', 'default', 0]] as [$id, $name, $group, $colour]) {
            $url = '//bucket.s3.example/original/1X/' . $name . '.png';
            if ($colour > 0) {
                $image = imagecreatetruecolor(20, 20);
                imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, $colour, 80, 40));
                imagepng($image, $this->directory . '/board/public/uploads/default/original/1X/' . $name . '.png');
                $url = '/uploads/default/original/1X/' . $name . '.png';
            }
            $db->insert('uploads', self::upload(900 + $id, 2, $name . '.png', $url, sha1($name)), idColumn: null);
            $db->insert('custom_emojis', ['id' => $id, 'name' => $name, 'upload_id' => 900 + $id, 'group' => $group], idColumn: null);
        }
        $db->update('posts', ['raw' => 'Use it :camp_fire: :2024: :tada: :far_away: :camp_fire:t2: `:2024:`'], ['id' => 102]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-discourse-') || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** A moment as Discourse stores it: "Y-m-d H:i:s" in UTC (often with fractions of a second). */
    public static function at(int $secondsAgo, bool $fraction = false): string
    {
        return gmdate('Y-m-d H:i:s', self::NOW - $secondsAgo) . ($fraction ? '.123456' : '');
    }

    /** Discourse's short address of an upload: its SHA-1 in base 62. */
    public static function short(string $sha1): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $digits = array_map(hexdec(...), str_split($sha1));
        $out = '';
        while ($digits !== []) {
            $remainder = 0;
            $next = [];
            foreach ($digits as $digit) {
                $value = $remainder * 16 + (int) $digit;
                $quotient = intdiv($value, 62);
                $remainder = $value % 62;
                if ($next !== [] || $quotient > 0) {
                    $next[] = $quotient;
                }
            }
            $out = $alphabet[$remainder] . $out;
            $digits = $next;
        }
        return $out;
    }

    /** Where Discourse keeps an upload of its own. */
    public function url(string $upload, string $extension = 'png'): string
    {
        return '/uploads/default/original/1X/' . $this->sha1[$upload] . '.' . $extension;
    }

    /** Writes Discourse's tables, with this prefix, and the forum into them. */
    public function write(Connection $db, string $prefix = ''): void
    {
        $driver = $db->driver();
        foreach ($this->schema() as $table => $columns) {
            $db->execute(self::createTable($driver, $prefix . $table, $columns));
        }
        foreach ($this->data() as $table => $rows) {
            foreach ($rows as $row) {
                $quoted = implode(', ', array_map(static fn (string $column): string => '"' . $column . '"', array_keys($row)));
                $db->execute('INSERT INTO "' . $prefix . $table . "\" ({$quoted}) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
            }
        }
    }

    /** Removes the tables write() wrote with this prefix. */
    public function drop(Connection $db, string $prefix): void
    {
        foreach (array_keys($this->schema()) as $table) {
            $db->execute('DROP TABLE IF EXISTS "' . $prefix . $table . '"');
        }
    }

    private function files(): void
    {
        $directory = $this->directory . '/board/public/uploads/default/original/1X/';
        // Images of their own colours, so each has its own SHA-1 (as Discourse names its files).
        foreach (['avatar' => [40, 120, 200], 'diagram' => [200, 80, 40], 'photo' => [30, 160, 90], 'gone' => [90, 90, 90], 's3' => [250, 200, 0]] as $name => [$red, $green, $blue]) {
            $image = imagecreatetruecolor(64, 48);
            imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, $red, $green, $blue));
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();
            $this->sha1[$name] = sha1($png);
            // The upload that is gone and the one on S3 are not on disk.
            if ($name !== 'gone' && $name !== 's3') {
                file_put_contents($directory . $this->sha1[$name] . '.png', $png);
            }
        }
        $this->sha1['manual'] = sha1(self::PDF);
        file_put_contents($directory . $this->sha1['manual'] . '.pdf', self::PDF);
    }

    /**
     * @param array<string, string> $columns
     */
    private static function createTable(string $driver, string $table, array $columns): string
    {
        $definitions = [];
        foreach ($columns as $name => $type) {
            $definitions[] = '"' . $name . '" ' . match ($type) {
                // Discourse's own accounts (system, discobot) have ids below 1.
                'id' => 'INTEGER PRIMARY KEY',
                'int' => 'INTEGER NOT NULL DEFAULT 0',
                'int?' => 'INTEGER NULL',
                'string' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'string?' => 'VARCHAR(1000) NULL',
                'text?' => 'TEXT NULL',
                'datetime' => ($driver === 'pgsql' ? 'TIMESTAMP WITHOUT TIME ZONE' : 'DATETIME') . ' NOT NULL',
                'datetime?' => ($driver === 'pgsql' ? 'TIMESTAMP WITHOUT TIME ZONE' : 'DATETIME') . ' NULL',
                'bool' => $driver === 'pgsql' ? 'BOOLEAN NOT NULL DEFAULT false' : 'BOOLEAN NOT NULL DEFAULT 0',
                'bool?' => 'BOOLEAN NULL',
                default => throw new \LogicException("Unknown column type {$type}"),
            };
        }
        return 'CREATE TABLE "' . $table . '" (' . implode(', ', $definitions) . ')';
    }

    /**
     * The tables and columns of Discourse and its plugins that the forum uses.
     *
     * @return array<string, array<string, string>>
     */
    private function schema(): array
    {
        $now = ['created_at' => 'datetime?', 'updated_at' => 'datetime?'];
        $users = [
            'id' => 'id', 'username' => 'string', 'username_lower' => 'string', 'name' => 'string?', 'admin' => 'bool', 'moderator' => 'bool',
            'trust_level' => 'int', 'active' => 'bool', 'approved' => 'bool', 'staged' => 'bool', 'title' => 'string?', 'locale' => 'string?',
            'uploaded_avatar_id' => 'int?', 'last_seen_at' => 'datetime?', 'suspended_at' => 'datetime?', 'suspended_till' => 'datetime?',
            'silenced_till' => 'datetime?', 'ip_address' => 'string?', 'created_at' => 'datetime', 'updated_at' => 'datetime?',
        ];
        if ($this->version !== '2026') {
            $users += ['password_hash' => 'string?', 'salt' => 'string?'];
        }
        if ($this->version === '2025') {
            $users['password_algorithm'] = 'string?';
        }
        $options = ['user_id' => 'id', 'email_level' => 'int', 'timezone' => 'string?', 'hide_profile_and_presence' => 'bool', 'allow_private_messages' => 'bool'];
        if ($this->version === '2026') {
            $options += ['hide_profile' => 'bool', 'hide_presence' => 'bool'];
        }
        $schema = [
            'site_settings' => ['id' => 'id', 'name' => 'string', 'data_type' => 'int', 'value' => 'text?', ...$now],
            'groups' => ['id' => 'id', 'name' => 'string', 'full_name' => 'string?', 'automatic' => 'bool', 'visibility_level' => 'int', 'bio_raw' => 'text?',
                'public_admission' => 'bool', 'allow_membership_requests' => 'bool', ...$now],
            'group_requests' => ['id' => 'id', 'group_id' => 'int', 'user_id' => 'int', 'reason' => 'text?', ...$now],
            'invites' => ['id' => 'id', 'invite_key' => 'string', 'email' => 'string?', 'invited_by_id' => 'int', ...$now],
            'invited_users' => ['id' => 'id', 'user_id' => 'int?', 'invite_id' => 'int', 'redeemed_at' => 'datetime?', ...$now],
            'group_users' => ['id' => 'id', 'group_id' => 'int', 'user_id' => 'int', 'owner' => 'bool', ...$now],
            'users' => $users,
            'user_emails' => ['id' => 'id', 'user_id' => 'int', 'email' => 'string', 'primary' => 'bool', ...$now],
            'user_profiles' => ['user_id' => 'id', 'location' => 'string?', 'website' => 'string?', 'bio_raw' => 'text?', 'bio_cooked' => 'text?'],
            'user_options' => $options,
            'user_custom_fields' => ['id' => 'id', 'user_id' => 'int', 'name' => 'string', 'value' => 'text?', ...$now],
            'user_fields' => ['id' => 'id', 'name' => 'string', 'field_type' => 'string', 'description' => 'string', 'position' => 'int?', 'required' => 'bool', 'show_on_profile' => 'bool', 'show_on_user_card' => 'bool', ...$now],
            'user_field_options' => ['id' => 'id', 'user_field_id' => 'int', 'value' => 'string', ...$now],
            'user_warnings' => ['id' => 'id', 'topic_id' => 'int', 'user_id' => 'int', 'created_by_id' => 'int', ...$now],
            'plugin_store_rows' => ['id' => 'id', 'plugin_name' => 'string', 'key' => 'string', 'type_name' => 'string', 'value' => 'text?'],
            'reviewables' => ['id' => 'id', 'type' => 'string', 'status' => 'int', 'created_by_id' => 'int', 'target_id' => 'int?', 'target_type' => 'string?', 'target_created_by_id' => 'int?', ...$now],
            'reviewable_scores' => ['id' => 'id', 'reviewable_id' => 'int', 'user_id' => 'int', 'reviewable_score_type' => 'int', 'status' => 'int', 'meta_topic_id' => 'int?', ...$now],
            'user_associated_accounts' => ['id' => 'id', 'provider_name' => 'string', 'provider_uid' => 'string', 'user_id' => 'int?', 'last_used' => 'datetime', 'info' => 'text?', ...$now],
            'user_histories' => ['id' => 'id', 'action' => 'int', 'acting_user_id' => 'int?', 'target_user_id' => 'int?', 'details' => 'text?', ...$now],
            'uploads' => [
                'id' => 'id', 'user_id' => 'int', 'original_filename' => 'string', 'filesize' => 'int', 'width' => 'int?', 'height' => 'int?',
                'url' => 'string', 'sha1' => 'string?', 'extension' => 'string?', ...$now,
            ],
            'categories' => [
                'id' => 'id', 'name' => 'string', 'name_lower' => 'string', 'slug' => 'string', 'description' => 'text?', 'color' => 'string',
                'parent_category_id' => 'int?', 'position' => 'int?', 'read_restricted' => 'bool', 'topic_count' => 'int', 'user_id' => 'int',
                'topic_template' => 'text?', 'sort_order' => 'string?', ...$now,
            ],
            'category_groups' => ['id' => 'id', 'category_id' => 'int', 'group_id' => 'int', 'permission_type' => 'int?', ...$now],
            'category_custom_fields' => ['id' => 'id', 'category_id' => 'int', 'name' => 'string', 'value' => 'text?', ...$now],
            'category_users' => ['id' => 'id', 'category_id' => 'int', 'user_id' => 'int', 'notification_level' => 'int', 'last_seen_at' => 'datetime?'],
            'topics' => [
                'id' => 'id', 'title' => 'string', 'slug' => 'string?', 'archetype' => 'string', 'category_id' => 'int?', 'user_id' => 'int?',
                'last_post_user_id' => 'int', 'views' => 'int', 'posts_count' => 'int', 'highest_post_number' => 'int', 'visible' => 'bool',
                'closed' => 'bool', 'archived' => 'bool', 'pinned_at' => 'datetime?', 'pinned_globally' => 'bool', 'pinned_until' => 'datetime?', 'featured_link' => 'string?',
                'deleted_at' => 'datetime?', 'deleted_by_id' => 'int?', 'bumped_at' => 'datetime?', ...$now,
            ],
            'posts' => [
                'id' => 'id', 'user_id' => 'int?', 'topic_id' => 'int', 'post_number' => 'int', 'raw' => 'text?', 'cooked' => 'text?',
                'post_type' => 'int', 'reply_to_post_number' => 'int?', 'version' => 'int', 'last_version_at' => 'datetime?', 'last_editor_id' => 'int?',
                'hidden' => 'bool', 'wiki' => 'bool', 'deleted_at' => 'datetime?', 'deleted_by_id' => 'int?', ...$now,
            ],
            'topic_users' => [
                'id' => 'id', 'user_id' => 'int', 'topic_id' => 'int', 'posted' => 'bool', 'last_read_post_number' => 'int?', 'notification_level' => 'int?',
            ],
            'topic_allowed_users' => ['id' => 'id', 'user_id' => 'int', 'topic_id' => 'int', ...$now],
            'topic_allowed_groups' => ['id' => 'id', 'group_id' => 'int', 'topic_id' => 'int'],
            'topic_custom_fields' => ['id' => 'id', 'topic_id' => 'int', 'name' => 'string', 'value' => 'text?', ...$now],
            'tags' => ['id' => 'id', 'name' => 'string', 'public_topic_count' => 'int', ...$now],
            'topic_tags' => ['id' => 'id', 'topic_id' => 'int', 'tag_id' => 'int', ...$now],
            'tag_groups' => ['id' => 'id', 'name' => 'string', ...$now],
            'tag_group_memberships' => ['id' => 'id', 'tag_id' => 'int', 'tag_group_id' => 'int', ...$now],
            'tag_group_permissions' => ['id' => 'id', 'tag_group_id' => 'int', 'group_id' => 'int', 'permission_type' => 'int', ...$now],
            'tag_users' => ['id' => 'id', 'tag_id' => 'int', 'user_id' => 'int', 'notification_level' => 'int', ...$now],
            'post_actions' => ['id' => 'id', 'post_id' => 'int', 'user_id' => 'int', 'post_action_type_id' => 'int', 'deleted_at' => 'datetime?', ...$now],
            'polls' => [
                'id' => 'id', 'post_id' => 'int', 'name' => 'string', 'close_at' => 'datetime?', 'type' => 'int', 'status' => 'int', 'results' => 'int',
                'visibility' => 'int', 'min' => 'int?', 'max' => 'int?', 'step' => 'int?', 'title' => 'string?', 'closed_at' => 'datetime?', ...$now,
            ],
            'poll_options' => ['id' => 'id', 'poll_id' => 'int', 'digest' => 'string', 'html' => 'text?', ...$now],
            'poll_votes' => ['poll_id' => 'int', 'poll_option_id' => 'int', 'user_id' => 'int', 'rank' => 'int', ...$now],
            'ignored_users' => ['id' => 'id', 'user_id' => 'int', 'ignored_user_id' => 'int', 'expiring_at' => 'datetime?', ...$now],
            'permalinks' => [
                'id' => 'id', 'url' => 'string', 'topic_id' => 'int?', 'post_id' => 'int?', 'category_id' => 'int?', 'tag_id' => 'int?',
                'user_id' => 'int?', 'external_url' => 'string?', ...$now,
            ],
            'embeddable_hosts' => ['id' => 'id', 'host' => 'string', 'category_id' => 'int?', 'allowed_paths' => 'string?', ...$now],
            'topic_embeds' => ['id' => 'id', 'topic_id' => 'int', 'post_id' => 'int', 'embed_url' => 'string', 'content_sha1' => 'string?', ...$now],
        ];
        // Who starts the threads could be chosen per website later on, and embeds that are gone are kept.
        if ($this->version !== '2022') {
            $schema['embeddable_hosts']['user_id'] = 'int?';
            $schema['topic_embeds'] += ['deleted_at' => 'datetime?'];
        }
        $schema['tags'] += $this->version !== '2022' ? ['target_tag_id' => 'int?'] : [];
        $schema['bookmarks'] = $this->version === '2022'
            ? ['id' => 'id', 'user_id' => 'int', 'post_id' => 'int', 'name' => 'string?', ...$now]
            : ['id' => 'id', 'user_id' => 'int', 'bookmarkable_id' => 'int', 'bookmarkable_type' => 'string', 'name' => 'string?', ...$now];
        if ($this->version === '2026') {
            $schema['user_passwords'] = [
                'id' => 'id', 'user_id' => 'int', 'password_hash' => 'string', 'password_salt' => 'string', 'password_algorithm' => 'string',
                'password_expired_at' => 'datetime?', ...$now,
            ];
            $schema['discourse_solved_solved_topics'] = ['id' => 'id', 'topic_id' => 'int', 'topic_timer_id' => 'int?', ...$now];
            $schema['discourse_solved_topic_answers'] = ['id' => 'id', 'solved_topic_id' => 'int', 'answer_post_id' => 'int', 'accepter_user_id' => 'int', ...$now];
        }
        if ($this->version === '2025') {
            $schema['discourse_solved_solved_topics'] = ['id' => 'id', 'topic_id' => 'int', 'answer_post_id' => 'int', 'accepter_user_id' => 'int', 'topic_timer_id' => 'int?', ...$now];
        }
        if ($this->version !== '2022') {
            $schema['discourse_reactions_reactions'] = [
                'id' => 'id', 'post_id' => 'int', 'reaction_type' => 'int', 'reaction_value' => 'string', 'reaction_users_count' => 'int', ...$now,
            ];
            $schema['discourse_reactions_reaction_users'] = ['id' => 'id', 'reaction_id' => 'int', 'user_id' => 'int', 'post_id' => 'int', ...$now];
        }
        if ($this->voting) {
            $schema[$this->votingTables() . '_votes'] = ['id' => 'id', 'topic_id' => 'int?', 'user_id' => 'int?', 'archive' => 'bool', ...$now];
            $schema[$this->votingTables() . '_category_settings'] = ['id' => 'id', 'category_id' => 'int?', ...$now];
        }
        return $schema;
    }

    /** What the names of the voting plugin's tables start with; it renamed them in 2024. */
    private function votingTables(): string
    {
        return $this->version === '2022' ? 'discourse_voting' : 'topic_voting';
    }

    /**
     * An account at another service, as Discourse notes it.
     *
     * @return array<string, int|string|null>
     */
    private static function account(int $id, string $service, string $number, ?int $user, int $connected, int $used): array
    {
        return ['id' => $id, 'provider_name' => $service, 'provider_uid' => $number, 'user_id' => $user, 'last_used' => self::at($used), 'info' => '{"nickname":"someone"}', 'created_at' => self::at($connected)];
    }

    /**
     * Discourse's hash of a password: PBKDF2-HMAC-SHA256, 32 bytes, in hex.
     */
    private static function hash(string $password, string $salt, int $iterations): string
    {
        return self::$hashes["{$password}\0{$salt}\0{$iterations}"] ??= hash_pbkdf2('sha256', $password, $salt, $iterations, 64);
    }

    /**
     * @return array<string, list<array<string, int|string|null>>>
     */
    private function data(): array
    {
        $current = $this->version === '2026';
        $old = $this->version === '2022';
        $upload = fn (string $name, string $extension = 'png'): string => 'upload://' . self::short($this->sha1[$name]) . '.' . $extension;
        $data = [
            'site_settings' => [
                ['id' => 1, 'name' => 'title', 'data_type' => 1, 'value' => 'Old Discourse'],
                ['id' => 2, 'name' => 'default_locale', 'data_type' => 7, 'value' => 'en'],
                ['id' => 3, 'name' => 'must_approve_users', 'data_type' => 5, 'value' => 't'],
                ['id' => 4, 'name' => 'uncategorized_category_id', 'data_type' => 3, 'value' => '1'],
                ['id' => 5, 'name' => 'embed_by_username', 'data_type' => 12, 'value' => 'Jane_Doe'],
                ['id' => 6, 'name' => 'reserved_usernames', 'data_type' => 8, 'value' => 'admin|webmaster|boss*'], ['id' => 7, 'name' => 'blocked_email_domains', 'data_type' => 8, 'value' => 'spam.example|junk.example'],
            ],
            'groups' => [
                ['id' => 0, 'name' => 'everyone', 'automatic' => 1, 'visibility_level' => 0],
                ['id' => 1, 'name' => 'admins', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 2, 'name' => 'moderators', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 3, 'name' => 'staff', 'automatic' => 1, 'visibility_level' => 1],
                ...($current ? [
                    ['id' => 4, 'name' => 'anonymous_users', 'automatic' => 1, 'visibility_level' => 1],
                    ['id' => 5, 'name' => 'logged_in_users', 'automatic' => 1, 'visibility_level' => 1],
                ] : []),
                ['id' => 10, 'name' => 'trust_level_0', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 11, 'name' => 'trust_level_1', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 12, 'name' => 'trust_level_2', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 13, 'name' => 'trust_level_3', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 14, 'name' => 'trust_level_4', 'automatic' => 1, 'visibility_level' => 1],
                ['id' => 41, 'name' => 'Beta-testers', 'full_name' => 'Beta testers', 'automatic' => 0, 'visibility_level' => 0, 'allow_membership_requests' => 1,
                    'bio_raw' => 'For **early** birds: ask @jane_doe.'],
                ['id' => 42, 'name' => 'translators', 'full_name' => null, 'automatic' => 0, 'visibility_level' => 0, 'public_admission' => 1],
                // One its owners add members to, one only its members see, and one only its owners see.
                ['id' => 43, 'name' => 'jury', 'full_name' => 'Jury', 'automatic' => 0, 'visibility_level' => 1],
                ['id' => 44, 'name' => 'insiders', 'full_name' => 'Insiders', 'automatic' => 0, 'visibility_level' => 2, 'public_admission' => 1],
                ['id' => 45, 'name' => 'watchlist', 'full_name' => 'Watch list', 'automatic' => 0, 'visibility_level' => 4],
            ],
            'group_requests' => [
                ['id' => 1, 'group_id' => 41, 'user_id' => 4, 'reason' => 'I love new things', 'created_at' => self::at(5_000)],
                // Let in since, by an administrator.
                ['id' => 2, 'group_id' => 41, 'user_id' => 2, 'reason' => 'Me?', 'created_at' => self::at(6_000)],
            ],
            // Max came with an invitation from Jane; one is still unused, and the inviter of one is gone.
            'invites' => [
                ['id' => 1, 'invite_key' => 'k1', 'invited_by_id' => 2, 'created_at' => self::at(691_000)],
                ['id' => 2, 'invite_key' => 'k2', 'email' => 'friend@old.example', 'invited_by_id' => 2, 'created_at' => self::at(10_000)],
                ['id' => 3, 'invite_key' => 'k3', 'invited_by_id' => 999, 'created_at' => self::at(9_000)],
            ],
            'invited_users' => [
                ['id' => 1, 'user_id' => 4, 'invite_id' => 1, 'redeemed_at' => self::at(690_000), 'created_at' => self::at(690_500)],
                ['id' => 2, 'user_id' => null, 'invite_id' => 2, 'redeemed_at' => null, 'created_at' => self::at(10_000)],
                ['id' => 3, 'user_id' => 3, 'invite_id' => 3, 'redeemed_at' => null, 'created_at' => self::at(8_000)],
            ],
            'group_users' => [
                // Discourse's automatic memberships (which follow from the members' flags and levels here), and custom ones.
                ['id' => 1, 'group_id' => 1, 'user_id' => 1], ['id' => 2, 'group_id' => 3, 'user_id' => 1], ['id' => 3, 'group_id' => 14, 'user_id' => 1],
                ['id' => 4, 'group_id' => 2, 'user_id' => 3], ['id' => 5, 'group_id' => 3, 'user_id' => 3], ['id' => 6, 'group_id' => 11, 'user_id' => 2],
                ['id' => 7, 'group_id' => 12, 'user_id' => 2], ['id' => 8, 'group_id' => 41, 'user_id' => 2, 'owner' => 1], ['id' => 9, 'group_id' => 42, 'user_id' => 4],
                ['id' => 10, 'group_id' => 11, 'user_id' => 4],
            ],
            'users' => [
                self::user(-1, 'system', ['name' => 'system', 'admin' => 1, 'moderator' => 1, 'trust_level' => 4]),
                self::user(-2, 'discobot', ['name' => 'discobot', 'trust_level' => 4]),
                self::user(1, 'admin', ['name' => 'Admin', 'admin' => 1, 'trust_level' => 4, 'created_at' => self::at(900_000), 'last_seen_at' => self::at(100)]),
                // A full name, German, a title, an avatar of her own.
                self::user(2, 'jane_doe', ['name' => 'Jane Doe', 'trust_level' => 2, 'locale' => 'de', 'title' => 'Helper', 'uploaded_avatar_id' => 1,
                    'created_at' => self::at(800_000, true), 'last_seen_at' => self::at(1_000, true)]),
                self::user(3, 'moderator', ['moderator' => 1, 'trust_level' => 3, 'created_at' => self::at(700_000)]),
                self::user(4, 'Max', ['name' => 'max', 'trust_level' => 1, 'created_at' => self::at(690_000), 'last_seen_at' => self::at(2_000)]),
                // Not yet confirmed; waiting for approval (with a password that has expired); staged (wrote only by e-mail).
                self::user(5, 'pending_pat', ['active' => 0, 'created_at' => self::at(600_000)]),
                self::user(6, 'waiting_will', ['approved' => 0, 'created_at' => self::at(500_000)]),
                self::user(7, 'staged_sam', ['active' => 0, 'staged' => 1, 'created_at' => self::at(400_000)]),
                // Suspended forever; suspended for a while yet and silenced too; a suspension that has ended.
                self::user(8, 'spammer', ['created_at' => self::at(300_000), 'suspended_at' => self::at(200_000), 'suspended_till' => self::FOREVER]),
                self::user(9, 'hothead', ['trust_level' => 1, 'created_at' => self::at(300_000), 'suspended_at' => self::at(100_000), 'suspended_till' => self::LATER,
                    'silenced_till' => self::LATER]),
                self::user(10, 'reformed', ['trust_level' => 1, 'created_at' => self::at(300_000), 'suspended_at' => self::at(900_000), 'suspended_till' => self::BEFORE]),
            ],
            'user_emails' => [
                ['id' => 1, 'user_id' => -1, 'email' => 'no_email', 'primary' => 1], ['id' => 2, 'user_id' => -2, 'email' => 'discobot_email', 'primary' => 1],
                ['id' => 3, 'user_id' => 1, 'email' => 'admin@example.test', 'primary' => 1],
                // A second address before the primary one.
                ['id' => 4, 'user_id' => 2, 'email' => 'jane.second@old.example', 'primary' => 0], ['id' => 5, 'user_id' => 2, 'email' => 'jane@old.example', 'primary' => 1],
                ['id' => 6, 'user_id' => 3, 'email' => 'mod@old.example', 'primary' => 1], ['id' => 7, 'user_id' => 4, 'email' => 'max@old.example', 'primary' => 1],
                ['id' => 8, 'user_id' => 5, 'email' => 'pat@old.example', 'primary' => 1], ['id' => 9, 'user_id' => 6, 'email' => 'will@old.example', 'primary' => 1],
                ['id' => 10, 'user_id' => 7, 'email' => 'sam@old.example', 'primary' => 1], ['id' => 11, 'user_id' => 8, 'email' => 'spam@old.example', 'primary' => 1],
                ['id' => 12, 'user_id' => 9, 'email' => 'hot@old.example', 'primary' => 1], ['id' => 13, 'user_id' => 10, 'email' => 'reformed@old.example', 'primary' => 1],
            ],
            'user_profiles' => [
                ['user_id' => 2, 'location' => 'Hamburg', 'website' => 'https://jane.example', 'bio_raw' => "Hi, I am **Jane**.\nI like PHP.", 'bio_cooked' => '<p>Hi</p>'],
                ['user_id' => 4, 'location' => 'Behind the hills', 'website' => 'https://max.example', 'bio_raw' => 'Rather not', 'bio_cooked' => '<p>Rather not</p>'],
            ],
            'user_options' => [
                ['user_id' => 2, 'email_level' => 1, 'timezone' => 'Europe/Berlin', 'hide_profile_and_presence' => 0, 'allow_private_messages' => 1],
                // Hides his profile and presence, never wants e-mails, takes no personal messages.
                ['user_id' => 4, 'email_level' => 2, 'timezone' => 'America/New_York', 'hide_profile_and_presence' => $current ? 0 : 1, 'allow_private_messages' => 0]
                    + ($current ? ['hide_profile' => 1, 'hide_presence' => 1] : []),
            ],
            'user_associated_accounts' => [
                self::account(1, 'github', '5839201', 2, 790_000, 1_000),
                self::account(2, 'google_oauth2', '110248495921238986420', 2, 780_000, 700_000),
                self::account(3, 'discord', '80351110224678912', 4, 690_000, 2_000),
                // A service without a sign-in here, and someone who never finished registering.
                self::account(4, 'facebook', '10158', 3, 600_000, 500_000),
                self::account(5, 'github', '99', null, 400_000, 400_000),
                // Of the member with the address of the administrator here.
                self::account(6, 'github', '666', 1, 400_000, 400_000),
            ],
            'user_custom_fields' => [
                ['id' => 1, 'user_id' => 2, 'name' => 'signature_raw', 'value' => 'Jane from **Hamburg**'],
                ['id' => 2, 'user_id' => 2, 'name' => 'see_signatures', 'value' => 'true'],
                // Two choices are two rows.
                ['id' => 3, 'user_id' => 2, 'name' => 'user_field_1', 'value' => 'Tunnel'], ['id' => 4, 'user_id' => 2, 'name' => 'user_field_2', 'value' => 'Lake'],
                ['id' => 5, 'user_id' => 4, 'name' => 'user_field_1', 'value' => 'Dome'], ['id' => 6, 'user_id' => 2, 'name' => 'user_field_2', 'value' => 'Forest'],
                ['id' => 7, 'user_id' => 2, 'name' => 'user_field_3', 'value' => 'true'], ['id' => 8, 'user_id' => 4, 'name' => 'user_field_3', 'value' => 'false'], ['id' => 9, 'user_id' => 4, 'name' => 'user_field_4', 'value' => 'Pays late'],
            ],
            'user_fields' => [
                ['id' => 1, 'name' => 'Tent', 'field_type' => 'dropdown', 'description' => 'Which <b>kind</b>?', 'position' => 2, 'required' => 1, 'show_on_profile' => 1, 'show_on_user_card' => 0],
                ['id' => 2, 'name' => 'Seen at', 'field_type' => 'multiselect', 'description' => '', 'position' => 1, 'required' => 0, 'show_on_profile' => 0, 'show_on_user_card' => 1],
                ['id' => 3, 'name' => 'Vegetarian', 'field_type' => 'confirm', 'description' => 'I eat no meat', 'position' => 3, 'required' => 0, 'show_on_profile' => 1, 'show_on_user_card' => 0],
                ['id' => 4, 'name' => 'Remarks', 'field_type' => 'text', 'description' => 'For the staff', 'position' => 4, 'required' => 0, 'show_on_profile' => 0, 'show_on_user_card' => 0],
            ],
            'user_field_options' => [['id' => 1, 'user_field_id' => 1, 'value' => 'Dome'], ['id' => 2, 'user_field_id' => 1, 'value' => 'Tunnel']],
            // A warning is a message, too.
            'user_warnings' => [['id' => 1, 'topic_id' => 20, 'user_id' => 4, 'created_by_id' => 3, 'created_at' => self::at(300_000)]],
            'plugin_store_rows' => [
                ['id' => 1, 'plugin_name' => 'user_notes', 'key' => 'notes:4', 'type_name' => 'JSON', 'value' => json_encode([
                    ['id' => 'a1', 'user_id' => 4, 'raw' => 'Knows Jane', 'created_by' => 3, 'created_at' => '2023-11-01T10:00:00Z'],
                    ['id' => 'b2', 'user_id' => 4, 'raw' => 'Official warning', 'created_by' => -1, 'created_at' => '2023-11-02T10:00:00Z'],
                ], JSON_THROW_ON_ERROR)],
                ['id' => 2, 'plugin_name' => 'poll', 'key' => 'notes:4', 'type_name' => 'JSON', 'value' => '[{"user_id":4,"created_by":3,"raw":"Not a note"}]'],
            ],
            'reviewables' => [
                ['id' => 1, 'type' => 'ReviewableFlaggedPost', 'status' => 0, 'created_by_id' => 2, 'target_id' => 124, 'target_type' => 'Post', 'target_created_by_id' => 4],
                ['id' => 2, 'type' => 'ReviewableFlaggedPost', 'status' => 1, 'created_by_id' => 2, 'target_id' => 102, 'target_type' => 'Post', 'target_created_by_id' => 4],
                ['id' => 3, 'type' => 'ReviewableUser', 'status' => 0, 'created_by_id' => -1, 'target_id' => 5, 'target_type' => 'User', 'target_created_by_id' => null],
            ],
            'reviewable_scores' => [
                ['id' => 1, 'reviewable_id' => 1, 'user_id' => 2, 'reviewable_score_type' => 8, 'status' => 0, 'meta_topic_id' => null, 'created_at' => self::at(900)],
                // Said in a message to the moderators.
                ['id' => 2, 'reviewable_id' => 1, 'user_id' => 1, 'reviewable_score_type' => 7, 'status' => 0, 'meta_topic_id' => 21, 'created_at' => self::at(800)],
                ['id' => 3, 'reviewable_id' => 1, 'user_id' => -1, 'reviewable_score_type' => 4, 'status' => 0, 'meta_topic_id' => null, 'created_at' => self::at(700)],
                ['id' => 4, 'reviewable_id' => 2, 'user_id' => 2, 'reviewable_score_type' => 8, 'status' => 1, 'meta_topic_id' => null, 'created_at' => self::at(900)],
            ],
            'user_histories' => [
                ['id' => 1, 'action' => 10, 'acting_user_id' => 1, 'target_user_id' => 8, 'details' => 'Spam links', 'created_at' => self::at(200_000)],
                ['id' => 2, 'action' => 10, 'acting_user_id' => 3, 'target_user_id' => 9, 'details' => 'Cooling off', 'created_at' => self::at(100_000)],
                ['id' => 4, 'action' => 30, 'acting_user_id' => 3, 'target_user_id' => 9, 'details' => 'Too loud', 'created_at' => self::at(80_000)],
                // Another action: unsuspending someone else.
                ['id' => 3, 'action' => 11, 'acting_user_id' => 3, 'target_user_id' => 9, 'details' => 'Not this one', 'created_at' => self::at(90_000)],
            ],
            'uploads' => [
                self::upload(1, 2, 'avatar.png', $this->url('avatar'), $this->sha1['avatar']),
                self::upload(2, 2, 'diagram.png', $this->url('diagram'), $this->sha1['diagram']),
                self::upload(3, 4, 'manual.pdf', $this->url('manual', 'pdf'), $this->sha1['manual']),
                self::upload(4, 4, 'photo.png', $this->url('photo'), $this->sha1['photo']),
                // A file on S3, and one whose file is gone.
                self::upload(5, 4, 'cloud.png', '//bucket.s3.example.com/original/1X/' . $this->sha1['s3'] . '.png', $this->sha1['s3']),
                self::upload(6, 2, 'gone.png', $this->url('gone'), $this->sha1['gone']),
            ],
            'categories' => [
                self::category(1, 'Uncategorized', 'uncategorized', 0),
                self::category(2, 'General', 'general', 1, ['description' => '<p>Talk about <strong>anything</strong> &amp; everything.</p>']),
                self::category(3, 'Announcements', 'announcements', 2, ['sort_order' => 'created']),
                self::category(4, 'Help', 'help', 3, ['description' => 'Ask for help', 'topic_template' => "**What happened:**\n\n**What I expected:**"]),
                self::category(5, 'Staff', 'staff', 4, ['read_restricted' => 1]),
                self::category(6, 'Beta', 'beta', 0, ['parent_category_id' => 2, 'read_restricted' => 1]),
            ],
            'category_groups' => [
                // Announcements: everyone reads, staff writes. Help: everyone reads, trust level 1 starts topics.
                ['id' => 1, 'category_id' => 3, 'group_id' => 0, 'permission_type' => 3], ['id' => 2, 'category_id' => 3, 'group_id' => 3, 'permission_type' => 1],
                ['id' => 3, 'category_id' => 4, 'group_id' => 0, 'permission_type' => 3], ['id' => 4, 'category_id' => 4, 'group_id' => 11, 'permission_type' => 1],
                // Staff: only staff. Beta: beta testers reply, staff writes.
                ['id' => 5, 'category_id' => 5, 'group_id' => 3, 'permission_type' => 1],
                ['id' => 6, 'category_id' => 6, 'group_id' => 41, 'permission_type' => 2], ['id' => 7, 'category_id' => 6, 'group_id' => 3, 'permission_type' => 1],
            ],
            'category_custom_fields' => [
                ['id' => 1, 'category_id' => 4, 'name' => 'enable_accepted_answers', 'value' => 'true'],
                ['id' => 2, 'category_id' => 2, 'name' => 'enable_accepted_answers', 'value' => 'false'],
                // The staff looks at new topics in General and at replies in Help first.
                ['id' => 3, 'category_id' => 2, 'name' => 'require_topic_approval', 'value' => 'true'], ['id' => 4, 'category_id' => 4, 'name' => 'require_reply_approval', 'value' => 't'],
                ['id' => 5, 'category_id' => 3, 'name' => 'require_reply_approval', 'value' => 'false'],
            ],
            'category_users' => [
                ['id' => 1, 'category_id' => 4, 'user_id' => 2, 'notification_level' => 3],
                // Watching first posts; muted.
                ['id' => 2, 'category_id' => 2, 'user_id' => 4, 'notification_level' => 4],
                ['id' => 3, 'category_id' => 3, 'user_id' => 3, 'notification_level' => 0],
                // Muting a category while watching one inside it: the watch wins.
                ['id' => 4, 'category_id' => 2, 'user_id' => 2, 'notification_level' => 0],
                ['id' => 5, 'category_id' => 6, 'user_id' => 2, 'notification_level' => 3],
            ],
            'topics' => [
                self::topic(10, 'How do I install PHP 8.6?', 4, 2, 500_000, ['views' => 120, 'posts_count' => 4, 'highest_post_number' => 5]),
                // Pinned in every category until long after the import; pinned in its own only until a day before the old board's time.
                self::topic(11, 'Release notes 2.0', 3, 1, 480_000, ['pinned_at' => self::at(480_000), 'pinned_globally' => 1, 'pinned_until' => self::at(-200_000_000), 'closed' => 1, 'highest_post_number' => 2]),
                self::topic(12, 'Welcome to General', 2, 4, 470_000, ['pinned_at' => self::at(470_000), 'pinned_until' => self::at(86_400), 'featured_link' => 'https://example.org/welcome', 'highest_post_number' => 6]),
                self::topic(13, 'Staff only plans', 5, 3, 460_000),
                self::topic(14, 'Beta feedback', 6, 2, 450_000),
                // Unlisted; deleted; in a category that is gone; with a ranked-choice poll.
                self::topic(15, 'Unlisted topic', 2, 4, 440_000, ['visible' => 0]),
                self::topic(16, 'Deleted topic', 2, 2, 430_000, ['deleted_at' => self::at(420_000), 'deleted_by_id' => 3]),
                self::topic(17, 'Orphaned topic', 99, 2, 410_000),
                self::topic(18, 'Pick your favourite', 2, 4, 400_000),
                // Personal messages: between Jane and Max, to the beta testers, from Discourse itself.
                self::topic(20, 'Hi Max', null, 2, 300_000, ['archetype' => 'private_message', 'highest_post_number' => 2]),
                self::topic(21, 'Group message to beta testers', null, 3, 290_000, ['archetype' => 'private_message']),
                self::topic(22, 'Greetings!', null, -2, 280_000, ['archetype' => 'private_message']),
            ],
            'posts' => [
                self::post(101, 10, 1, 2, 500_000, "I want to install **PHP 8.6** on Debian. Here is my setup:\n\n![diagram|690x388](" . $upload('diagram') . ")\n\n```\nsudo apt install php8.6 [quote]\n```"),
                self::post(102, 10, 2, 4, 490_000, "[quote=\"jane_doe, post:1, topic:10\"]\nI want to install **PHP 8.6** on Debian.\n[/quote]\nUse the packages. See [manual.pdf|attachment](" . $upload('manual', 'pdf') . ") (54 Bytes) @jane_doe :slight_smile:"),
                self::post(103, 10, 3, 2, 480_000, 'Thanks! That worked :tada:', ['version' => 2, 'last_version_at' => self::at(470_000), 'last_editor_id' => 2]),
                // "closed the topic" (a small action), and a whisper for staff.
                self::post(104, 10, 4, -1, 470_000, '', ['post_type' => 3]),
                self::post(105, 10, 5, 3, 460_000, 'Staff note: answer is fine.', ['post_type' => 4]),
                self::post(111, 11, 1, 1, 480_000, "We released **2.0**.\n\n[poll type=regular results=on_vote public=true chartType=bar]\n# What do you think?\n* Great\n* Fine :+1:\n* Bad\n[/poll]\n\n[poll name=second type=multiple max=2]\n# Which features?\n* Search\n* Tags\n[/poll]"),
                self::post(112, 11, 2, 2, 470_000, "Congrats!\n[details=\"Changelog\"]\n- Faster\n- Smaller\n[/details]\nSee you."),
                self::post(121, 12, 1, 4, 470_000, "Welcome everyone! Read the [b]rules[/b] <kbd>Ctrl</kbd>.\n\n<details>\n<summary>Spoiler</summary>\nThe cake is a lie.\n</details>\n\nMeeting: [date=2025-01-15 time=10:00:00 timezone=\"Europe/Berlin\"]\n\n![photo|500x500](" . $upload('photo') . ') ![cloud](' . $upload('s3') . ')'),
                self::post(122, 12, 2, 2, 460_000, '<b>Bold</b> and a file that is gone ![gone|20x20](' . $upload('gone') . ') and [Jane says](' . $this->url('diagram') . ')'),
                self::post(123, 12, 3, 2, 450_000, 'Deleted reply', ['deleted_at' => self::at(440_000), 'deleted_by_id' => 3]),
                self::post(124, 12, 4, 4, 440_000, 'Flagged reply', ['hidden' => 1]),
                self::post(125, 12, 5, 2, 430_000, 'A wiki post', ['wiki' => 1]),
                self::post(126, 12, 6, 3, 420_000, 'Thanks @max and @Unknown_User and @beta-testers.'),
                self::post(131, 13, 1, 3, 460_000, 'Plans for next year.'),
                self::post(141, 14, 1, 2, 450_000, "Feedback here.\n\n[poll results=staff_only status=closed]\n* Works\n* Broken\n[/poll]"),
                self::post(151, 15, 1, 4, 440_000, 'Not listed.'),
                self::post(161, 16, 1, 2, 430_000, 'Gone.'),
                self::post(171, 17, 1, 2, 410_000, 'Its category is gone.'),
                self::post(181, 18, 1, 4, 400_000, "[poll type=ranked_choice]\n* Tea\n* Coffee\n[/poll]"),
                self::post(201, 20, 1, 2, 300_000, 'Hi Max, are you coming on Friday?'),
                self::post(202, 20, 2, 4, 290_000, 'Yes! Here is the map: ![map|100x100](' . $upload('photo') . ')'),
                self::post(211, 21, 1, 3, 290_000, 'Thanks for testing.'),
                self::post(221, 22, 1, -2, 280_000, 'Hi! I am discobot.'),
            ],
            'topic_users' => [
                ['id' => 1, 'user_id' => 2, 'topic_id' => 10, 'posted' => 1, 'last_read_post_number' => 5, 'notification_level' => 3],
                ['id' => 2, 'user_id' => 4, 'topic_id' => 12, 'posted' => 1, 'last_read_post_number' => 6, 'notification_level' => 3],
                // Tracking: no counterpart here.
                ['id' => 3, 'user_id' => 2, 'topic_id' => 11, 'posted' => 1, 'last_read_post_number' => 2, 'notification_level' => 2],
                ['id' => 4, 'user_id' => 2, 'topic_id' => 20, 'posted' => 1, 'last_read_post_number' => 2, 'notification_level' => 3],
                ['id' => 5, 'user_id' => 4, 'topic_id' => 20, 'posted' => 1, 'last_read_post_number' => 1, 'notification_level' => 3],
            ],
            'topic_allowed_users' => [
                ['id' => 1, 'user_id' => 2, 'topic_id' => 20], ['id' => 2, 'user_id' => 4, 'topic_id' => 20],
                ['id' => 3, 'user_id' => 3, 'topic_id' => 21],
                ['id' => 4, 'user_id' => -2, 'topic_id' => 22], ['id' => 5, 'user_id' => 5, 'topic_id' => 22],
            ],
            'topic_allowed_groups' => [['id' => 1, 'group_id' => 41, 'topic_id' => 21]],
            'topic_custom_fields' => $old ? [['id' => 1, 'topic_id' => 10, 'name' => 'accepted_answer_post_id', 'value' => '102']] : [],
            'tags' => [
                ['id' => 1, 'name' => 'php', 'public_topic_count' => 2], ['id' => 2, 'name' => 'install', 'public_topic_count' => 1],
                ['id' => 3, 'name' => 'php-lang', 'public_topic_count' => 0] + ($old ? [] : ['target_tag_id' => 1]),
                ['id' => 4, 'name' => 'secret', 'public_topic_count' => 0], ['id' => 5, 'name' => 'release', 'public_topic_count' => 1],
            ],
            'topic_tags' => [
                ['id' => 1, 'topic_id' => 10, 'tag_id' => 1], ['id' => 2, 'topic_id' => 10, 'tag_id' => 2],
                ['id' => 3, 'topic_id' => 11, 'tag_id' => 3], ['id' => 4, 'topic_id' => 11, 'tag_id' => 4], ['id' => 5, 'topic_id' => 11, 'tag_id' => 5],
            ],
            'tag_groups' => [['id' => 1, 'name' => 'Staff tags'], ['id' => 2, 'name' => 'Releases']],
            'tag_group_memberships' => [['id' => 1, 'tag_id' => 4, 'tag_group_id' => 1], ['id' => 2, 'tag_id' => 5, 'tag_group_id' => 2]],
            'tag_group_permissions' => [
                ['id' => 1, 'tag_group_id' => 1, 'group_id' => 3, 'permission_type' => 1],
                ['id' => 2, 'tag_group_id' => 2, 'group_id' => 0, 'permission_type' => 1],
            ],
            'tag_users' => [
                ['id' => 1, 'tag_id' => 2, 'user_id' => 2, 'notification_level' => 3],
                // Tracking; a tag only staff saw.
                ['id' => 2, 'tag_id' => 1, 'user_id' => 4, 'notification_level' => 2],
                ['id' => 3, 'tag_id' => 4, 'user_id' => 3, 'notification_level' => 3],
            ],
            'post_actions' => [
                ['id' => 1, 'post_id' => 101, 'user_id' => 4, 'post_action_type_id' => 2, 'created_at' => self::at(480_000)],
                ['id' => 2, 'post_id' => 102, 'user_id' => 2, 'post_action_type_id' => 2, 'created_at' => self::at(470_000)],
                ['id' => 3, 'post_id' => 102, 'user_id' => 3, 'post_action_type_id' => 2, 'created_at' => self::at(460_000)],
                // A like taken back, a like of one's own post, a flag.
                ['id' => 4, 'post_id' => 103, 'user_id' => 4, 'post_action_type_id' => 2, 'created_at' => self::at(460_000), 'deleted_at' => self::at(450_000)],
                ['id' => 5, 'post_id' => 121, 'user_id' => 4, 'post_action_type_id' => 2, 'created_at' => self::at(460_000)],
                ['id' => 6, 'post_id' => 124, 'user_id' => 2, 'post_action_type_id' => 8, 'created_at' => self::at(430_000)],
            ],
            'polls' => [
                ['id' => 1, 'post_id' => 111, 'name' => 'poll', 'type' => 0, 'status' => 0, 'results' => 1, 'visibility' => 1, 'title' => 'What do you think?', 'created_at' => self::at(480_000)],
                ['id' => 2, 'post_id' => 111, 'name' => 'second', 'type' => 1, 'status' => 0, 'results' => 0, 'visibility' => 0, 'max' => 2, 'title' => 'Which features?', 'created_at' => self::at(480_000)],
                ['id' => 3, 'post_id' => 141, 'name' => 'poll', 'type' => 0, 'status' => 1, 'results' => 3, 'visibility' => 0, 'closed_at' => self::at(300_000), 'created_at' => self::at(450_000)],
                ['id' => 4, 'post_id' => 181, 'name' => 'poll', 'type' => 3, 'status' => 0, 'results' => 0, 'visibility' => 0, 'created_at' => self::at(400_000)],
            ],
            'poll_options' => [
                ['id' => 1, 'poll_id' => 1, 'digest' => 'a1', 'html' => 'Great'],
                ['id' => 2, 'poll_id' => 1, 'digest' => 'a2', 'html' => 'Fine <img src="/images/emoji/twitter/+1.png?v=12" title=":+1:" class="emoji" alt=":+1:" loading="lazy" width="20" height="20">'],
                ['id' => 3, 'poll_id' => 1, 'digest' => 'a3', 'html' => 'Bad &amp; ugly'],
                ['id' => 4, 'poll_id' => 2, 'digest' => 'b1', 'html' => 'Search'], ['id' => 5, 'poll_id' => 2, 'digest' => 'b2', 'html' => 'Tags'],
                ['id' => 6, 'poll_id' => 3, 'digest' => 'c1', 'html' => 'Works'], ['id' => 7, 'poll_id' => 3, 'digest' => 'c2', 'html' => 'Broken'],
                ['id' => 8, 'poll_id' => 4, 'digest' => 'd1', 'html' => 'Tea'], ['id' => 9, 'poll_id' => 4, 'digest' => 'd2', 'html' => 'Coffee'],
            ],
            'poll_votes' => [
                ['poll_id' => 1, 'poll_option_id' => 1, 'user_id' => 2, 'rank' => 0, 'created_at' => self::at(470_000)],
                ['poll_id' => 1, 'poll_option_id' => 2, 'user_id' => 4, 'rank' => 0, 'created_at' => self::at(460_000)],
                ['poll_id' => 1, 'poll_option_id' => 1, 'user_id' => 3, 'rank' => 0, 'created_at' => self::at(450_000)],
                ['poll_id' => 3, 'poll_option_id' => 6, 'user_id' => 2, 'rank' => 0, 'created_at' => self::at(440_000)],
                ['poll_id' => 4, 'poll_option_id' => 8, 'user_id' => 2, 'rank' => 1, 'created_at' => self::at(390_000)],
            ],
            'ignored_users' => [
                ['id' => 1, 'user_id' => 4, 'ignored_user_id' => 6, 'expiring_at' => self::LATER, 'created_at' => self::at(200_000)],
                // Run out.
                ['id' => 2, 'user_id' => 2, 'ignored_user_id' => 7, 'expiring_at' => self::BEFORE, 'created_at' => self::at(200_000)],
            ],
            'permalinks' => [
                ['id' => 1, 'url' => 'viewtopic.php?t=123', 'topic_id' => 10],
                ['id' => 2, 'url' => '/viewtopic.php?p=456', 'post_id' => 102],
                ['id' => 3, 'url' => 'forum/viewforum.php?f=7', 'category_id' => 4],
                ['id' => 4, 'url' => 'memberlist.php?mode=viewprofile&u=9', 'user_id' => 2],
                ['id' => 5, 'url' => 'archive/T-55.html', 'topic_id' => 12],
                ['id' => 6, 'url' => 'tags.php?tag=php', 'tag_id' => 1],
                // An address of another kind, one leading elsewhere, one to a topic that was not imported.
                ['id' => 7, 'url' => 'old/forum/12', 'topic_id' => 12],
                ['id' => 8, 'url' => 'links.php?id=3', 'external_url' => 'https://example.org/links'],
                ['id' => 9, 'url' => 'viewtopic.php?t=124', 'topic_id' => 13],
            ],
            'embeddable_hosts' => [
                ['id' => 1, 'host' => 'Blog.example', 'category_id' => 4],
                ['id' => 2, 'host' => 'news.example:8443', 'category_id' => null, 'allowed_paths' => '/articles/.*', ...($old ? [] : ['user_id' => 3])],
                // Allowed twice, and one that is no address.
                ['id' => 3, 'host' => 'blog.example', 'category_id' => 2],
                ['id' => 4, 'host' => 'our blog', 'category_id' => 2],
            ],
            // Discourse keeps addresses in small letters and without a slash at their end.
            'topic_embeds' => [
                ['id' => 1, 'topic_id' => 10, 'post_id' => 101, 'embed_url' => 'https://blog.example/2024/install-php'],
                ['id' => 2, 'topic_id' => 12, 'post_id' => 112, 'embed_url' => 'http://blog.example/welcome'],
                // Of a topic that was not imported, and of a website that is not allowed any more.
                ['id' => 3, 'topic_id' => 999, 'post_id' => 999, 'embed_url' => 'https://blog.example/gone'],
                ['id' => 4, 'topic_id' => 10, 'post_id' => 101, 'embed_url' => 'https://elsewhere.example/install-php'],
                ...($old ? [] : [['id' => 5, 'topic_id' => 12, 'post_id' => 112, 'embed_url' => 'https://blog.example/removed', 'deleted_at' => self::at(100_000)]]),
            ],
        ];
        $data['bookmarks'] = $old
            ? [
                ['id' => 1, 'user_id' => 2, 'post_id' => 102, 'created_at' => self::at(400_000)],
                ['id' => 2, 'user_id' => 4, 'post_id' => 101, 'created_at' => self::at(390_000)],
            ]
            : [
                ['id' => 1, 'user_id' => 2, 'bookmarkable_id' => 102, 'bookmarkable_type' => 'Post', 'created_at' => self::at(400_000)],
                ['id' => 2, 'user_id' => 4, 'bookmarkable_id' => 10, 'bookmarkable_type' => 'Topic', 'created_at' => self::at(390_000)],
                // Of a chat message, which the board has not.
                ['id' => 3, 'user_id' => 2, 'bookmarkable_id' => 5, 'bookmarkable_type' => 'Chat::Message', 'created_at' => self::at(380_000)],
            ];
        // Passwords: Jane's hashed as Discourse does now (600,000 iterations), the others from before.
        $passwords = [1 => 'Admin-pass-1234', 2 => 'Jane-pass-1234', 3 => 'Mod-pass-1234', 4 => 'Max-pass-1234', 6 => 'Will-pass-1234'];
        foreach ($passwords as $user => $password) {
            $salt = substr(md5('salt' . $user), 0, 32);
            $iterations = $old ? 64_000 : ($user === 2 ? 600_000 : 64_000);
            $algorithm = '$pbkdf2-sha256$i=' . $iterations . ',l=32$';
            if ($current) {
                $data['user_passwords'][] = ['id' => $user, 'user_id' => $user, 'password_hash' => self::hash($password, $salt, $iterations), 'password_salt' => $salt,
                    'password_algorithm' => $algorithm, 'password_expired_at' => $user === 6 ? self::at(1_000) : null];
                continue;
            }
            foreach ($data['users'] as $i => $row) {
                if ($row['id'] === $user) {
                    $data['users'][$i] += ['password_hash' => self::hash($password, $salt, $iterations), 'salt' => $salt] + ($old ? [] : ['password_algorithm' => $algorithm]);
                }
            }
        }
        if ($current) {
            $data['discourse_solved_solved_topics'] = [['id' => 1, 'topic_id' => 10, 'created_at' => self::at(470_000)]];
            // Two accepted answers: the board keeps the first.
            $data['discourse_solved_topic_answers'] = [
                ['id' => 1, 'solved_topic_id' => 1, 'answer_post_id' => 102, 'accepter_user_id' => 2, 'created_at' => self::at(470_000)],
                ['id' => 2, 'solved_topic_id' => 1, 'answer_post_id' => 103, 'accepter_user_id' => 3, 'created_at' => self::at(460_000)],
            ];
        } elseif (!$old) {
            $data['discourse_solved_solved_topics'] = [['id' => 1, 'topic_id' => 10, 'answer_post_id' => 102, 'accepter_user_id' => 2, 'created_at' => self::at(470_000)]];
        }
        if ($this->voting) {
            $data[$this->votingTables() . '_category_settings'] = [['id' => 1, 'category_id' => 2, 'created_at' => self::at(900_000)]];
            // The author's own, two members', one by nobody any more; one given back since its topic was closed; one in a category without votes.
            $data[$this->votingTables() . '_votes'] = array_map(
                static fn (array $vote): array => ['id' => $vote[0], 'topic_id' => $vote[1], 'user_id' => $vote[2], 'archive' => $vote[3], 'created_at' => self::at(300_000 - $vote[0])],
                [[1, 12, 4, 0], [2, 12, 2, 0], [3, 12, 3, 0], [4, 12, 98, 0], [5, 18, 2, 1], [6, 10, 4, 0]],
            );
        }
        if (!$old) {
            $data['discourse_reactions_reactions'] = [
                ['id' => 1, 'post_id' => 111, 'reaction_type' => 0, 'reaction_value' => 'laughing', 'reaction_users_count' => 1],
                ['id' => 2, 'post_id' => 111, 'reaction_type' => 0, 'reaction_value' => 'clap', 'reaction_users_count' => 1],
                ['id' => 3, 'post_id' => 112, 'reaction_type' => 0, 'reaction_value' => 'fire', 'reaction_users_count' => 1],
            ];
            $data['discourse_reactions_reaction_users'] = [
                ['id' => 1, 'reaction_id' => 1, 'user_id' => 2, 'post_id' => 111, 'created_at' => self::at(470_000)],
                ['id' => 2, 'reaction_id' => 2, 'user_id' => 4, 'post_id' => 111, 'created_at' => self::at(465_000)],
                ['id' => 3, 'reaction_id' => 3, 'user_id' => 4, 'post_id' => 112, 'created_at' => self::at(460_000)],
            ];
        }
        return $data;
    }

    /**
     * @param array<string, int|string|null> $extra
     * @return array<string, int|string|null>
     */
    private static function user(int $id, string $username, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'username' => $username, 'username_lower' => strtolower($username), 'name' => null, 'admin' => 0, 'moderator' => 0, 'trust_level' => 0,
            'active' => 1, 'approved' => 1, 'staged' => 0, 'created_at' => self::at(950_000), 'ip_address' => '192.0.2.' . max(1, $id),
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function upload(int $id, int $user, string $name, string $url, string $sha1): array
    {
        return [
            'id' => $id, 'user_id' => $user, 'original_filename' => $name, 'filesize' => 54, 'url' => $url, 'sha1' => $sha1,
            'extension' => pathinfo($name, PATHINFO_EXTENSION), 'created_at' => self::at(600_000 - $id * 1_000),
        ];
    }

    /**
     * @param array<string, int|string|null> $extra
     * @return array<string, int|string|null>
     */
    private static function category(int $id, string $name, string $slug, int $position, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'name' => $name, 'name_lower' => strtolower($name), 'slug' => $slug, 'color' => '0088CC', 'parent_category_id' => null,
            'position' => $position, 'read_restricted' => 0, 'user_id' => -1, 'created_at' => self::at(950_000),
        ];
    }

    /**
     * @param array<string, int|string|null> $extra
     * @return array<string, int|string|null>
     */
    private static function topic(int $id, string $title, ?int $category, int $user, int $ago, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'title' => $title, 'slug' => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'), 'archetype' => 'regular',
            'category_id' => $category, 'user_id' => $user, 'last_post_user_id' => $user, 'views' => 0, 'posts_count' => 1, 'highest_post_number' => 1,
            'visible' => 1, 'closed' => 0, 'archived' => 0, 'pinned_globally' => 0, 'created_at' => self::at($ago, true), 'bumped_at' => self::at($ago),
        ];
    }

    /**
     * @param array<string, int|string|null> $extra
     * @return array<string, int|string|null>
     */
    private static function post(int $id, int $topic, int $number, int $user, int $ago, string $raw, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'user_id' => $user, 'topic_id' => $topic, 'post_number' => $number, 'raw' => $raw, 'cooked' => '<p>…</p>', 'post_type' => 1,
            'version' => 1, 'hidden' => 0, 'wiki' => 0, 'created_at' => self::at($ago, true), 'updated_at' => self::at($ago),
        ];
    }
}
