<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * A small Flarum forum to import, as Flarum 1.8 (or 2.0) keeps it with the
 * extensions forums use most: tags, likes, suspensions, approval,
 * subscriptions and nicknames from Flarum itself; fof/upload, fof/polls,
 * fof/best-answer, fof/byobu, fof/user-bio, fof/reactions,
 * fof/follow-tags and fof/discussion-views; and Flarum 2's direct
 * messages. Posts are s9e XML as Flarum writes them; files lie where Flarum
 * keeps them (public/assets below its directory). It is written into
 * SQLite, or into MariaDB or PostgreSQL with a table prefix.
 */
final class FlarumFixture
{
    public const int NOW = 1_700_000_000;
    public const string SITE = 'https://flarum.example';

    /** @var list<array{string, list<string>, bool}> table, columns, unique */
    private const array INDEXES = [
        ['settings', ['key'], true],
        ['users', ['username'], true],
        ['users', ['email'], true],
        ['group_user', ['user_id', 'group_id'], true],
        ['group_permission', ['group_id', 'permission'], true],
        ['posts', ['discussion_id', 'number'], true],
        ['discussion_user', ['user_id', 'discussion_id'], true],
        ['discussion_tag', ['discussion_id', 'tag_id'], true],
        ['tag_user', ['user_id', 'tag_id'], true],
        ['tags', ['slug'], true],
        ['post_likes', ['post_id', 'user_id'], true],
        ['post_reactions', ['post_id', 'user_id'], false],
        ['recipients', ['discussion_id', 'user_id'], false],
        ['fof_upload_files', ['uuid'], false],
        ['fof_upload_files', ['url'], false],
        ['dialog_messages', ['dialog_id'], false],
        ['dialog_user', ['dialog_id', 'user_id'], true],
    ];

    private function __construct(public readonly string $directory, public readonly bool $v2)
    {
    }

    public static function create(bool $v2 = false): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-flarum-' . bin2hex(random_bytes(6)), $v2);
        foreach (['avatars', 'files/2024-01-15', 'files/2024-01-16', 'files/2024-02-01'] as $folder) {
            mkdir($fixture->directory . '/board/public/assets/' . $folder, 0o777, true);
        }
        $fixture->files();
        $fixture->write(Connection::fromConfig(['driver' => 'sqlite', 'database' => $fixture->databasePath()]));
        return $fixture;
    }

    public function databasePath(): string
    {
        return $this->directory . '/flarum.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-flarum-')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** A moment as Flarum stores it: "Y-m-d H:i:s" in UTC. */
    public static function at(int $secondsAgo): string
    {
        return gmdate('Y-m-d H:i:s', self::NOW - $secondsAgo);
    }

    /** Writes Flarum's tables, with this prefix, and the forum into them. */
    public function write(Connection $db, string $prefix = ''): void
    {
        $driver = $db->driver();
        foreach ($this->schema() as $table => $columns) {
            $db->execute(self::createTable($driver, $prefix . $table, $columns));
        }
        // Flarum's keys and indexes, which its tables are read by.
        foreach (self::INDEXES as [$table, $columns, $unique]) {
            if ($this->v2 || !in_array($table, ['dialog_messages', 'dialog_user'], true)) {
                $db->execute(($unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . self::quote($driver, $prefix . $table . '_' . implode('_', $columns))
                    . ' ON ' . self::quote($driver, $prefix . $table) . ' (' . implode(', ', array_map(static fn (string $column): string => self::quote($driver, $column), $columns)) . ')');
            }
        }
        foreach ($this->data() as $table => $rows) {
            foreach ($rows as $row) {
                $quoted = implode(', ', array_map(static fn (string $column): string => self::quote($driver, $column), array_keys($row)));
                $db->execute(
                    'INSERT INTO ' . self::quote($driver, $prefix . $table) . " ({$quoted}) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')',
                    array_values($row),
                );
            }
        }
    }

    /** Removes the tables write() wrote with this prefix. */
    public function drop(Connection $db, string $prefix): void
    {
        foreach (array_keys($this->schema()) as $table) {
            $db->execute('DROP TABLE IF EXISTS ' . self::quote($db->driver(), $prefix . $table));
        }
    }

    private static function quote(string $driver, string $name): string
    {
        return $driver === 'mysql' ? '`' . $name . '`' : '"' . $name . '"';
    }

    /**
     * @param array<string, string> $columns
     */
    private static function createTable(string $driver, string $table, array $columns): string
    {
        $definitions = [];
        foreach ($columns as $name => $type) {
            $definitions[] = self::quote($driver, $name) . ' ' . match ($type) {
                'id' => match ($driver) {
                    'sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
                    'mysql' => 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                    default => 'SERIAL PRIMARY KEY',
                },
                'int' => 'INTEGER NOT NULL DEFAULT 0',
                'int?' => 'INTEGER NULL',
                'string' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'string?' => 'VARCHAR(255) NULL',
                'text?' => ($driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT') . ' NULL',
                'datetime?' => ($driver === 'pgsql' ? 'TIMESTAMP(0) WITHOUT TIME ZONE' : 'DATETIME') . ' NULL',
                'bool' => match ($driver) {
                    'pgsql' => 'BOOLEAN NOT NULL DEFAULT false',
                    'mysql' => 'TINYINT(1) NOT NULL DEFAULT 0',
                    default => 'BOOLEAN NOT NULL DEFAULT 0',
                },
                // Flarum 1 keeps preferences as a blob of JSON; Flarum 2 (the one on PostgreSQL) as JSON.
                'blob?' => ($driver === 'pgsql' ? 'JSON' : 'BLOB') . ' NULL',
                'json?' => match ($driver) {
                    'pgsql' => 'JSON',
                    'mysql' => 'LONGTEXT',
                    default => 'TEXT',
                } . ' NULL',
                default => throw new \LogicException("Unknown column type {$type}"),
            };
        }
        return 'CREATE TABLE ' . self::quote($driver, $table) . ' (' . implode(', ', $definitions) . ')';
    }

    /**
     * The tables and columns of Flarum and its extensions that the forum uses.
     *
     * @return array<string, array<string, string>>
     */
    private function schema(): array
    {
        $schema = [
            'settings' => ['key' => 'string', 'value' => 'text?'],
            'groups' => ['id' => 'id', 'name_singular' => 'string', 'name_plural' => 'string', 'color' => 'string?', 'icon' => 'string?', 'is_hidden' => 'bool', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
            'group_user' => ['user_id' => 'int', 'group_id' => 'int', 'created_at' => 'datetime?'],
            'login_providers' => ['id' => 'id', 'user_id' => 'int', 'provider' => 'string', 'identifier' => 'string', 'created_at' => 'datetime?', 'last_login_at' => 'datetime?'],
            'group_permission' => ['group_id' => 'int', 'permission' => 'string', 'created_at' => 'datetime?'],
            'users' => [
                'id' => 'id', 'username' => 'string', 'email' => 'string', 'is_email_confirmed' => 'bool', 'password' => 'string',
                'avatar_url' => 'string?', 'preferences' => 'blob?', 'joined_at' => 'datetime?', 'last_seen_at' => 'datetime?',
                'marked_all_as_read_at' => 'datetime?', 'read_notifications_at' => 'datetime?', 'discussion_count' => 'int', 'comment_count' => 'int',
                // flarum/nicknames, flarum/suspend, fof/user-bio, fof/byobu
                'nickname' => 'string?', 'suspended_until' => 'datetime?', 'suspend_reason' => 'text?', 'suspend_message' => 'text?',
                'bio' => 'text?', 'signature' => 'text?', 'blocks_byobu_pd' => 'bool',
            ],
            'discussions' => [
                'id' => 'id', 'title' => 'string', 'comment_count' => 'int', 'participant_count' => 'int', 'created_at' => 'datetime?',
                'user_id' => 'int?', 'first_post_id' => 'int?', 'last_posted_at' => 'datetime?', 'last_posted_user_id' => 'int?',
                'last_post_id' => 'int?', 'last_post_number' => 'int?', 'hidden_at' => 'datetime?', 'hidden_user_id' => 'int?',
                'slug' => 'string', 'is_private' => 'bool',
                // flarum/approval, flarum/lock, flarum/sticky, fof/best-answer, fof/discussion-views
                'is_approved' => 'bool', 'is_locked' => 'bool', 'is_sticky' => 'bool',
                'best_answer_post_id' => 'int?', 'best_answer_user_id' => 'int?', 'best_answer_set_at' => 'datetime?', 'view_count' => 'int',
            ],
            'posts' => [
                'id' => 'id', 'discussion_id' => 'int', 'number' => 'int?', 'created_at' => 'datetime?', 'user_id' => 'int?',
                'type' => 'string?', 'content' => 'text?', 'edited_at' => 'datetime?', 'edited_user_id' => 'int?',
                'hidden_at' => 'datetime?', 'hidden_user_id' => 'int?', 'ip_address' => 'string?', 'is_private' => 'bool', 'is_approved' => 'bool',
            ],
            'discussion_user' => ['user_id' => 'int', 'discussion_id' => 'int', 'last_read_at' => 'datetime?', 'last_read_post_number' => 'int?', 'subscription' => 'string?'],
            'tags' => [
                'id' => 'id', 'name' => 'string', 'slug' => 'string', 'description' => 'text?', 'color' => 'string?', 'icon' => 'string?',
                'position' => 'int?', 'parent_id' => 'int?', 'default_sort' => 'string?', 'is_restricted' => 'bool', 'is_hidden' => 'bool',
                'discussion_count' => 'int', 'last_posted_at' => 'datetime?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?',
                'is_qna' => 'bool',
            ],
            'discussion_tag' => ['discussion_id' => 'int', 'tag_id' => 'int', 'created_at' => 'datetime?'],
            'tag_user' => ['user_id' => 'int', 'tag_id' => 'int', 'marked_as_read_at' => 'datetime?', 'is_hidden' => 'bool', 'subscription' => 'string?'],
            'post_likes' => ['post_id' => 'int', 'user_id' => 'int', 'created_at' => 'datetime?'],
            'reactions' => ['id' => 'id', 'identifier' => 'string', 'type' => 'string', 'enabled' => 'bool', 'display' => 'string?'],
            'post_reactions' => ['id' => 'id', 'post_id' => 'int', 'user_id' => 'int', 'reaction_id' => 'int?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
            'recipients' => ['id' => 'id', 'discussion_id' => 'int?', 'user_id' => 'int?', 'group_id' => 'int?', 'removed_at' => 'datetime?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
            'fof_upload_files' => [
                'id' => 'id', 'actor_id' => 'int?', 'base_name' => 'string', 'path' => 'string?', 'url' => 'string', 'type' => 'string',
                'size' => 'int', 'upload_method' => 'string', 'created_at' => 'datetime?', 'remote_id' => 'string?', 'uuid' => 'string?',
                'tag' => 'string?', 'hidden' => 'bool', 'shared' => 'bool',
            ],
            'fof_upload_file_posts' => ['id' => 'id', 'file_id' => 'int', 'post_id' => 'int'],
            // fof/pages
            'pages' => ['id' => 'id', 'title' => 'string', 'slug' => 'string', 'content' => 'text?', 'is_hidden' => 'bool', 'is_restricted' => 'bool', 'is_html' => 'bool'],
            // flarum/flags, fof/moderator-warnings, fof/moderator-notes
            'flags' => ['id' => 'id', 'post_id' => 'int', 'type' => 'string', 'user_id' => 'int?', 'reason' => 'string?', 'reason_detail' => 'string?', 'created_at' => 'datetime?'],
            'warnings' => ['id' => 'id', 'user_id' => 'int', 'post_id' => 'int?', 'strikes' => 'int', 'public_comment' => 'text?', 'private_comment' => 'text?', 'created_user_id' => 'int?', 'hidden_user_id' => 'int?', 'hidden_at' => 'datetime?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
            'users_notes' => ['id' => 'id', 'user_id' => 'int', 'note' => 'text?', 'added_by_user_id' => 'int?', 'created_at' => 'datetime?'],
            // fof/masquerade, fof/ignore-users
            'fof_masquerade_fields' => ['id' => 'id', 'name' => 'string', 'description' => 'text?', 'type' => 'string?', 'required' => 'bool', 'validation' => 'text?', 'prefix' => 'string?', 'sort' => 'int?', 'on_bio' => 'bool', 'deleted_at' => 'datetime?'],
            'fof_masquerade_answers' => ['id' => 'id', 'field_id' => 'int', 'user_id' => 'int', 'content' => 'text?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
            'ignored_user' => ['user_id' => 'int', 'ignored_user_id' => 'int', 'ignored_at' => 'datetime?'],
            'poll_options' => ['id' => 'id', 'answer' => 'string', 'poll_id' => 'int', 'image_url' => 'string?', 'vote_count' => 'int', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
            'poll_votes' => ['id' => 'id', 'poll_id' => 'int', 'option_id' => 'int', 'user_id' => 'int?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'],
        ];
        if (!$this->v2) {
            // fof/polls before it attached polls to posts and kept their settings together.
            $schema['polls'] = [
                'id' => 'id', 'question' => 'string', 'discussion_id' => 'int', 'user_id' => 'int?', 'public_poll' => 'bool', 'end_date' => 'datetime?',
                'created_at' => 'datetime?', 'updated_at' => 'datetime?', 'vote_count' => 'int', 'allow_multiple_votes' => 'bool', 'max_votes' => 'int',
            ];
            return $schema;
        }
        $schema['tags']['is_primary'] = 'bool';
        $schema['polls'] = [
            'id' => 'id', 'question' => 'string', 'subtitle' => 'text?', 'image' => 'string?', 'image_alt' => 'string?', 'post_id' => 'int?',
            'user_id' => 'int?', 'end_date' => 'datetime?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?', 'vote_count' => 'int',
            'settings' => 'json?', 'poll_group_id' => 'int?', 'published_at' => 'datetime?',
        ];
        // flarum/messages
        $schema['dialogs'] = ['id' => 'id', 'first_message_id' => 'int?', 'last_message_id' => 'int?', 'last_message_at' => 'datetime?', 'last_message_user_id' => 'int?', 'type' => 'string', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'];
        $schema['dialog_messages'] = ['id' => 'id', 'dialog_id' => 'int', 'user_id' => 'int?', 'content' => 'text?', 'created_at' => 'datetime?', 'updated_at' => 'datetime?'];
        $schema['dialog_user'] = ['id' => 'id', 'dialog_id' => 'int', 'user_id' => 'int', 'joined_at' => 'datetime?', 'last_read_message_id' => 'int?', 'last_read_at' => 'datetime?'];
        return $schema;
    }

    private function files(): void
    {
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 200, 80, 40));
        $assets = $this->directory . '/board/public/assets';
        imagepng($image, $assets . '/avatars/jane-avatar.png');
        imagepng($image, $assets . '/files/2024-01-15/diagram.png');
        imagepng($image, $assets . '/files/2024-02-01/shot.png');
        file_put_contents($assets . '/files/2024-01-16/manual.pdf', "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n");
    }

    /**
     * @return array<string, list<array<string, int|string|null>>>
     */
    private function data(): array
    {
        $hash = static fn (string $password): string => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $file = static fn (string $path): string => self::SITE . '/assets/files/' . $path;
        $data = [
            'settings' => [
                ['key' => 'version', 'value' => $this->v2 ? '2.0.2' : '1.8.9'],
                ['key' => 'forum_title', 'value' => 'Old Flarum'],
            ],
            'groups' => [
                ['id' => 1, 'name_singular' => 'Admin', 'name_plural' => 'Admins', 'is_hidden' => 0],
                ['id' => 2, 'name_singular' => 'Guest', 'name_plural' => 'Guests', 'is_hidden' => 0],
                ['id' => 3, 'name_singular' => 'Member', 'name_plural' => 'Members', 'is_hidden' => 0],
                ['id' => 4, 'name_singular' => 'Mod', 'name_plural' => 'Mods', 'is_hidden' => 0],
                ['id' => 5, 'name_singular' => 'Supporter', 'name_plural' => 'Supporters', 'color' => '#c90', 'is_hidden' => 0],
                ['id' => 6, 'name_singular' => 'Insider', 'name_plural' => 'Insiders', 'is_hidden' => 1],
            ],
            'login_providers' => [
                ['id' => 1, 'user_id' => 2, 'provider' => 'github', 'identifier' => '5839201', 'created_at' => self::at(790_000), 'last_login_at' => self::at(1_000)],
                // Flarum lets a member connect two accounts of one service; the board keeps the first.
                ['id' => 2, 'user_id' => 2, 'provider' => 'github', 'identifier' => '777', 'created_at' => self::at(780_000), 'last_login_at' => null],
                ['id' => 3, 'user_id' => 3, 'provider' => 'discord', 'identifier' => '80351110224678912', 'created_at' => self::at(690_000), 'last_login_at' => self::at(2_000)],
                // What cannot be the number of an account, and services without a sign-in here.
                ['id' => 4, 'user_id' => 4, 'provider' => 'github', 'identifier' => 'octocat', 'created_at' => null, 'last_login_at' => null],
                ['id' => 5, 'user_id' => 3, 'provider' => 'twitter', 'identifier' => '42', 'created_at' => null, 'last_login_at' => null],
                ['id' => 6, 'user_id' => 4, 'provider' => 'twitter', 'identifier' => '43', 'created_at' => null, 'last_login_at' => null],
                // Of the member with the address of the administrator here.
                ['id' => 7, 'user_id' => 1, 'provider' => 'discord', 'identifier' => '666', 'created_at' => null, 'last_login_at' => null],
            ],
            'group_user' => [
                ['user_id' => 1, 'group_id' => 1], ['user_id' => 3, 'group_id' => 5], ['user_id' => 4, 'group_id' => 4],
            ],
            'group_permission' => [
                // Everyone may see the forum; the Team tag only moderators, the lounge only supporters
                // (with the name Flarum used before 1.0), the Internal tag only moderators.
                ['group_id' => 2, 'permission' => 'viewForum'],
                ['group_id' => 3, 'permission' => 'startDiscussion'],
                ['group_id' => 3, 'permission' => 'discussion.reply'],
                ['group_id' => 4, 'permission' => 'tag3.viewForum'],
                ['group_id' => 5, 'permission' => 'tag4.viewDiscussions'],
                ['group_id' => 4, 'permission' => 'tag7.viewForum'],
                // Moderators write there, too, and supporters in their lounge; Announcements are theirs to start and everyone's to answer.
                ['group_id' => 4, 'permission' => 'tag3.startDiscussion'], ['group_id' => 4, 'permission' => 'tag3.discussion.reply'],
                ['group_id' => 4, 'permission' => 'tag7.discussion.reply'],
                ['group_id' => 5, 'permission' => 'tag4.startDiscussion'], ['group_id' => 5, 'permission' => 'tag4.discussion.reply'],
                ['group_id' => 2, 'permission' => 'tag5.viewForum'], ['group_id' => 4, 'permission' => 'tag5.startDiscussion'], ['group_id' => 3, 'permission' => 'tag5.discussion.reply'],
            ],
            'users' => [
                ['id' => 1, 'username' => 'admin', 'email' => 'admin@example.test', 'is_email_confirmed' => 1, 'password' => $hash('Admin-pass-1234'),
                    'joined_at' => self::at(900_000), 'last_seen_at' => self::at(100), 'blocks_byobu_pd' => 0],
                ['id' => 2, 'username' => 'jane_doe', 'email' => 'jane@old.example', 'is_email_confirmed' => 1, 'password' => $hash('Jane-pass-1234'),
                    'avatar_url' => 'jane-avatar.png', 'nickname' => 'Jane Doe', 'bio' => 'Hi, I am Jane.', 'signature' => '<r><p>Cheers, <STRONG><s>**</s>Jane<e>**</e></STRONG></p></r>',
                    'preferences' => '{"locale":"de","discloseOnline":false,"notify_newPost_email":false,"notify_newDiscussionInTag_email":true}',
                    'joined_at' => self::at(800_000), 'last_seen_at' => self::at(1_000), 'blocks_byobu_pd' => 0],
                ['id' => 3, 'username' => 'max', 'email' => 'max@old.example', 'is_email_confirmed' => 1, 'password' => $hash('Max-pass-1234'),
                    'bio' => '<r><p>Max from <STRONG><s>**</s>Berlin<e>**</e></STRONG></p></r>',
                    'joined_at' => self::at(700_000), 'last_seen_at' => self::at(2_000), 'blocks_byobu_pd' => 0],
                ['id' => 4, 'username' => 'moderator', 'email' => 'mod@old.example', 'is_email_confirmed' => 1, 'password' => $hash('Mod-pass-1234'),
                    'joined_at' => self::at(690_000), 'blocks_byobu_pd' => 0],
                // Waiting for confirmation, suspended for a while yet, blocks private discussions; an avatar on another site.
                ['id' => 5, 'username' => 'lurker', 'email' => 'lurker@old.example', 'is_email_confirmed' => 0, 'password' => $hash('Lurker-pass-1234'),
                    'avatar_url' => 'https://gravatar.example/avatar/abc.png', 'joined_at' => self::at(600_000),
                    'suspended_until' => '2030-01-01 00:00:00', 'suspend_reason' => 'Spam links', 'blocks_byobu_pd' => 1],
                // A password the board cannot check; a suspension that has ended.
                ['id' => 6, 'username' => 'oldie', 'email' => 'oldie@old.example', 'is_email_confirmed' => 1, 'password' => 'not-a-hash',
                    'joined_at' => self::at(590_000), 'suspended_until' => self::at(100), 'blocks_byobu_pd' => 0],
                // Suspended "indefinitely".
                ['id' => 7, 'username' => 'forever', 'email' => 'forever@old.example', 'is_email_confirmed' => 1, 'password' => $hash('Forever-pass-1234'),
                    'joined_at' => self::at(580_000), 'suspended_until' => '2038-01-01 00:00:00', 'blocks_byobu_pd' => 0],
            ],
            'tags' => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'description' => 'Talk about anything.', 'position' => 0, 'is_restricted' => 0, 'is_hidden' => 0, 'is_qna' => 0],
                ['id' => 2, 'name' => 'Help', 'slug' => 'help', 'position' => 1, 'default_sort' => 'newest', 'is_restricted' => 0, 'is_hidden' => 0, 'is_qna' => 1],
                ['id' => 3, 'name' => 'Team', 'slug' => 'team', 'position' => 2, 'is_restricted' => 1, 'is_hidden' => 0, 'is_qna' => 0],
                ['id' => 4, 'name' => 'Supporters Lounge', 'slug' => 'lounge', 'position' => 3, 'is_restricted' => 1, 'is_hidden' => 0, 'is_qna' => 0],
                ['id' => 5, 'name' => 'Announcements', 'slug' => 'announcements', 'position' => 0, 'parent_id' => 1, 'is_restricted' => 1, 'is_hidden' => 0, 'is_qna' => 0],
                ['id' => 6, 'name' => 'php', 'slug' => 'php', 'is_restricted' => 0, 'is_hidden' => 0, 'is_qna' => 0],
                ['id' => 7, 'name' => 'Internal', 'slug' => 'internal', 'is_restricted' => 1, 'is_hidden' => 0, 'is_qna' => 0],
                ['id' => 8, 'name' => 'Bug report', 'slug' => 'bug-report', 'is_restricted' => 0, 'is_hidden' => 0, 'is_qna' => 0],
            ],
            'discussions' => [
                self::discussion(1, 'Welcome to the forum', 1, 600_000, ['is_sticky' => 1, 'is_locked' => 1, 'view_count' => 42]),
                self::discussion(2, 'How do I install PHP?', 2, 500_000, ['view_count' => 7, 'best_answer_post_id' => 4, 'best_answer_user_id' => 2]),
                self::discussion(3, 'Team meeting', 4, 400_000),
                self::discussion(4, 'Lounge chat', 3, 390_000),
                self::discussion(5, 'Internal bug', 4, 380_000),
                // Started by a member whose account is gone.
                self::discussion(6, 'Untagged thoughts', null, 370_000),
                self::discussion(7, 'Removed discussion', 2, 360_000, ['hidden_at' => self::at(350_000), 'hidden_user_id' => 4]),
                self::discussion(8, 'Awaiting approval', 3, 340_000, ['is_approved' => 0, 'is_private' => 1]),
                // A private discussion (fof/byobu).
                self::discussion(9, 'Private chat', 2, 330_000, ['is_private' => 1]),
                self::discussion(10, 'Which PHP version?', 2, 320_000),
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1], ['discussion_id' => 1, 'tag_id' => 5],
                ['discussion_id' => 2, 'tag_id' => 2], ['discussion_id' => 2, 'tag_id' => 6], ['discussion_id' => 2, 'tag_id' => 8],
                ['discussion_id' => 3, 'tag_id' => 3],
                ['discussion_id' => 4, 'tag_id' => 4],
                ['discussion_id' => 5, 'tag_id' => 2], ['discussion_id' => 5, 'tag_id' => 7],
                ['discussion_id' => 7, 'tag_id' => 1],
                ['discussion_id' => 8, 'tag_id' => 1],
                ['discussion_id' => 10, 'tag_id' => 1], ['discussion_id' => 10, 'tag_id' => 6],
            ],
            'posts' => [
                self::post(1, 1, 1, 1, 600_000, '<r><H4><s>#### </s>Read this first</H4>' . "\n"
                    . '<p>Hello <USERMENTION displayname="Jane Doe" id="2">@"Jane Doe"#2</USERMENTION> and <GROUPMENTION groupname="Mods" id="4">@"Mods"#g4</GROUPMENTION>! '
                    . '<EMOJI seq="1f642">:)</EMOJI> This is <STRONG><s>**</s>bold<e>**</e></STRONG>, <EM><s>*</s>italic<e>*</e></EM> and '
                    . '<COLOR color="red"><s>[color=red]</s>red<e>[/color]</e></COLOR>. A secret: <ISPOILER><s>&gt;!</s>the cake<e>!&lt;</e></ISPOILER>.</p>' . "\n"
                    . '<LIST><LI><s>- </s>Be kind</LI>' . "\n" . '<LI><s>- </s>Read the <URL url="https://example.com/rules"><s>[</s>rules<e>](https://example.com/rules)</e></URL></LI></LIST>' . "\n"
                    . '<CODE lang="php"><s>```php</s><i>' . "\n" . '</i>echo \'hi\';<i>' . "\n" . '</i><e>```</e></CODE>' . "\n"
                    . '<QUOTE><i>&gt; </i><p>Quoted words.</p></QUOTE>' . "\n"
                    . '<p><UPL-IMAGE-PREVIEW alt="diagram.png" url="' . $file('2024-01-15/diagram.png') . '" uuid="u-1">[upl-image-preview uuid=u-1 url=' . $file('2024-01-15/diagram.png') . ' alt=diagram.png]</UPL-IMAGE-PREVIEW></p></r>'),
                self::post(2, 1, 2, 3, 590_000, '<r><p>Thanks! <IMG alt="shot" src="' . $file('2024-02-01/shot.png') . '"><s>![</s>shot<e>](' . $file('2024-02-01/shot.png') . ')</e></IMG> and '
                    . '<IMG src="https://i.imgur.example/abc.png"><s>[img]</s>https://i.imgur.example/abc.png<e>[/img]</e></IMG></p></r>'),
                self::post(3, 2, 1, 2, 500_000, '<r><p>How do I install PHP 8.6? <TAGMENTION id="6" slug="php" tagname="php">#php</TAGMENTION></p></r>', ['ip_address' => '192.0.2.3']),
                self::post(4, 2, 2, 3, 490_000, '<r><p><POSTMENTION discussionid="2" displayname="Jane Doe" id="3" number="1">@"Jane Doe"#p3</POSTMENTION> Use the packages. See '
                    . '<UPL-FILE size="54 B" uuid="u-2"><s>[upl-file uuid=u-2 size=54 B]</s>manual.pdf<e>[/upl-file]</e></UPL-FILE></p></r>'),
                // An event ("renamed the discussion"), which the board has no counterpart for.
                self::post(5, 2, 3, 2, 480_000, '["How to install PHP","How do I install PHP?"]', ['type' => 'discussionRenamed']),
                self::post(6, 2, 4, 4, 470_000, '<t>Off-topic remark.</t>', ['hidden_at' => self::at(460_000), 'hidden_user_id' => 4]),
                self::post(7, 2, 5, 2, 450_000, '<r><QUOTE><i>&gt; </i><p><POSTMENTION discussionid="1" displayname="max" id="2" number="2">@"max"#p2</POSTMENTION> Thanks! '
                    . '<IMG src="' . $file('2024-02-01/shot.png') . '"><s>![</s><e>](' . $file('2024-02-01/shot.png') . ')</e></IMG></p></QUOTE>' . "\n" . '<p>Nice screenshot.</p></r>',
                    ['edited_at' => self::at(440_000), 'edited_user_id' => 2]),
                self::post(8, 3, 1, 4, 400_000, '<t>Agenda for Monday.</t>'),
                self::post(9, 4, 1, 3, 390_000, '<t>Supporters only.</t>'),
                self::post(10, 5, 1, 4, 380_000, '<t>Internal: the cache is broken.</t>'),
                self::post(11, 6, 1, null, 370_000, '<t>A thought from someone who left.</t>'),
                self::post(12, 7, 1, 2, 360_000, '<t>This was removed.</t>'),
                self::post(13, 8, 1, 3, 340_000, '<t>Please approve me.</t>', ['is_approved' => 0, 'is_private' => 1]),
                self::post(14, 9, 1, 2, 330_000, '<t>Hi Max, a private word.</t>'),
                self::post(15, 9, 2, 3, 320_000, '<r><p>Hi Jane! See <UPL-FILE size="54 B" uuid="u-2"><s>[upl-file uuid=u-2 size=54 B]</s>manual.pdf<e>[/upl-file]</e></UPL-FILE></p></r>'),
                self::post(16, 10, 1, 2, 320_000, '<t>Vote please.</t>'),
                self::post(17, 2, 6, 5, 300_000, '<t>Cheap pills here.</t>', ['is_approved' => 0, 'is_private' => 1]),
                self::post(18, 1, 3, 2, 290_000, '<r><p>Broken: <UPL-IMAGE-PREVIEW url="' . $file('2024-03-01/missing.png') . '" uuid="u-5">[upl-image-preview uuid=u-5 url=' . $file('2024-03-01/missing.png') . ']</UPL-IMAGE-PREVIEW></p></r>'),
            ],
            'fof_upload_files' => [
                self::upload(1, 'u-1', 'diagram.png', '2024-01-15/diagram.png', 'image/png', 'local', 1),
                self::upload(2, 'u-2', 'manual.pdf', '2024-01-16/manual.pdf', 'application/pdf', 'local', 3),
                self::upload(3, 'u-3', 'remote.png', 'abc.png', 'image/png', 'imgur', 3, 'https://i.imgur.example/abc.png'),
                self::upload(4, 'u-4', 'shot.png', '2024-02-01/shot.png', 'image/png', 'local', 3),
                // Its file is gone.
                self::upload(5, 'u-5', 'missing.png', '2024-03-01/missing.png', 'image/png', 'local', 2),
            ],
            'fof_masquerade_fields' => [
                ['id' => 1, 'name' => 'Tent', 'description' => 'Which kind?', 'type' => 'select', 'required' => 1, 'validation' => 'required,in:Dome,Tunnel', 'sort' => 2, 'on_bio' => 1],
                ['id' => 2, 'name' => 'Shop', 'type' => 'url', 'required' => 0, 'validation' => 'url', 'sort' => 1, 'on_bio' => 0],
                ['id' => 3, 'name' => 'Vegetarian', 'type' => 'boolean', 'required' => 0, 'validation' => 'boolean', 'sort' => 3, 'on_bio' => 0],
                ['id' => 4, 'name' => 'Old', 'type' => null, 'required' => 0, 'validation' => null, 'sort' => 4, 'on_bio' => 0, 'deleted_at' => self::at(1_000)],
                ['id' => 5, 'name' => 'Motto', 'type' => null, 'required' => 0, 'validation' => 'max:10', 'sort' => 5, 'on_bio' => 0],
            ],
            'fof_masquerade_answers' => [
                ['id' => 1, 'field_id' => 1, 'user_id' => 2, 'content' => 'Tunnel'], ['id' => 2, 'field_id' => 2, 'user_id' => 2, 'content' => 'https://shop.example/jane'],
                ['id' => 3, 'field_id' => 3, 'user_id' => 2, 'content' => '1'], ['id' => 4, 'field_id' => 4, 'user_id' => 2, 'content' => 'Gone'], ['id' => 5, 'field_id' => 5, 'user_id' => 2, 'content' => null],
                ['id' => 6, 'field_id' => 3, 'user_id' => 3, 'content' => '0'], ['id' => 7, 'field_id' => 5, 'user_id' => 3, 'content' => 'Early to bed'],
            ],
            'pages' => [
                ['id' => 1, 'title' => 'Legal notice', 'slug' => 'legal', 'content' => '<r><p>Who <STRONG><s>**</s>we<e>**</e></STRONG> are</p></r>', 'is_hidden' => 0, 'is_restricted' => 0, 'is_html' => 0],
                ['id' => 2, 'title' => 'Rules', 'slug' => 'Our Rules', 'content' => '<t>&lt;h2&gt;Be kind&lt;/h2&gt;&lt;p&gt;&lt;em&gt;Always&lt;/em&gt;.&lt;/p&gt;</t>', 'is_hidden' => 0, 'is_restricted' => 0, 'is_html' => 1],
                ['id' => 3, 'title' => 'For supporters', 'slug' => 'legal', 'content' => '<t>Thanks</t>', 'is_hidden' => 0, 'is_restricted' => 1, 'is_html' => 0],
            ],
            'flags' => [
                ['id' => 1, 'post_id' => 2, 'type' => 'user', 'user_id' => 2, 'reason' => 'off_topic', 'reason_detail' => null, 'created_at' => self::at(900)],
                ['id' => 2, 'post_id' => 2, 'type' => 'user', 'user_id' => 4, 'reason' => 'other', 'reason_detail' => 'See the picture', 'created_at' => self::at(800)],
                ['id' => 3, 'post_id' => 9, 'type' => 'approval', 'user_id' => null, 'reason' => null, 'reason_detail' => null, 'created_at' => self::at(700)],
            ],
            'warnings' => [
                ['id' => 1, 'user_id' => 3, 'post_id' => 2, 'strikes' => 2, 'public_comment' => '<r><p>Please be <STRONG><s>**</s>kind<e>**</e></STRONG>.</p></r>', 'private_comment' => '<t>Second time</t>', 'created_user_id' => 4, 'created_at' => self::at(600)],
                ['id' => 2, 'user_id' => 3, 'post_id' => null, 'strikes' => 0, 'public_comment' => '<t>Never mind</t>', 'private_comment' => null, 'created_user_id' => null, 'hidden_user_id' => 1, 'hidden_at' => self::at(400), 'created_at' => self::at(500)],
            ],
            'users_notes' => [['id' => 1, 'user_id' => 3, 'note' => '<t>Knows Jane</t>', 'added_by_user_id' => 4, 'created_at' => self::at(300)]],
            // One belongs to the team, which nobody ignores here.
            'ignored_user' => [
                ['user_id' => 2, 'ignored_user_id' => 3, 'ignored_at' => self::at(5_000)], ['user_id' => 2, 'ignored_user_id' => 4, 'ignored_at' => self::at(4_000)],
            ],
            'fof_upload_file_posts' => [
                ['id' => 1, 'file_id' => 1, 'post_id' => 1], ['id' => 2, 'file_id' => 2, 'post_id' => 4], ['id' => 3, 'file_id' => 4, 'post_id' => 2],
            ],
            'post_likes' => [
                ['post_id' => 4, 'user_id' => 2, 'created_at' => self::at(480_000)],
                ['post_id' => 4, 'user_id' => 4, 'created_at' => self::at(470_000)],
                ['post_id' => 1, 'user_id' => 3, 'created_at' => null],
                // Flarum does not let members like their own posts; one that slipped through stays out.
                ['post_id' => 3, 'user_id' => 2, 'created_at' => self::at(470_000)],
            ],
            'reactions' => [
                ['id' => 1, 'identifier' => 'thumbsup', 'type' => 'emoji', 'enabled' => 1],
                ['id' => 2, 'identifier' => 'heart', 'type' => 'emoji', 'enabled' => 1],
                ['id' => 3, 'identifier' => 'tada', 'type' => 'emoji', 'enabled' => 1],
                ['id' => 4, 'identifier' => 'fas fa-star', 'type' => 'icon', 'enabled' => 1],
                // 😆, which the board shows as its 😂.
                ['id' => 5, 'identifier' => 'laughing', 'type' => 'emoji', 'enabled' => 1],
            ],
            'post_reactions' => [
                ['id' => 1, 'post_id' => 3, 'user_id' => 3, 'reaction_id' => 2, 'created_at' => self::at(460_000)],
                ['id' => 2, 'post_id' => 3, 'user_id' => 4, 'reaction_id' => 3, 'created_at' => self::at(460_000)],
                ['id' => 3, 'post_id' => 1, 'user_id' => 2, 'reaction_id' => 1, 'created_at' => self::at(460_000)],
                ['id' => 4, 'post_id' => 1, 'user_id' => 4, 'reaction_id' => 4, 'created_at' => self::at(460_000)],
                // Jane liked this post already: a member reacts once.
                ['id' => 5, 'post_id' => 4, 'user_id' => 2, 'reaction_id' => 2, 'created_at' => self::at(460_000)],
                ['id' => 6, 'post_id' => 2, 'user_id' => 1, 'reaction_id' => 5, 'created_at' => self::at(450_000)],
            ],
            'recipients' => [
                ['id' => 1, 'discussion_id' => 9, 'user_id' => 2],
                ['id' => 2, 'discussion_id' => 9, 'user_id' => 3],
                ['id' => 3, 'discussion_id' => 9, 'user_id' => 5, 'removed_at' => self::at(325_000)],
                ['id' => 4, 'discussion_id' => 9, 'group_id' => 4],
            ],
            'discussion_user' => [
                ['user_id' => 2, 'discussion_id' => 2, 'last_read_post_number' => 5, 'subscription' => 'follow'],
                ['user_id' => 3, 'discussion_id' => 1, 'last_read_post_number' => 2, 'subscription' => 'follow'],
                ['user_id' => 4, 'discussion_id' => 2, 'last_read_post_number' => 1, 'subscription' => 'ignore'],
                ['user_id' => 2, 'discussion_id' => 9, 'last_read_post_number' => 2, 'subscription' => null],
                ['user_id' => 3, 'discussion_id' => 9, 'last_read_post_number' => 1, 'subscription' => null],
            ],
            'tag_user' => [
                ['user_id' => 2, 'tag_id' => 1, 'is_hidden' => 0, 'subscription' => 'follow'],
                ['user_id' => 3, 'tag_id' => 6, 'is_hidden' => 0, 'subscription' => 'lurk'],
                ['user_id' => 4, 'tag_id' => 2, 'is_hidden' => 0, 'subscription' => 'ignore'],
                // Hidden: a primary tag becomes an ignored forum, another tag has no counterpart.
                ['user_id' => 3, 'tag_id' => 2, 'is_hidden' => 0, 'subscription' => 'hide'],
                ['user_id' => 2, 'tag_id' => 6, 'is_hidden' => 0, 'subscription' => 'hide'],
            ],
            'poll_options' => [
                ['id' => 1, 'answer' => '8.5', 'poll_id' => 1, 'vote_count' => 1],
                ['id' => 2, 'answer' => '8.6', 'poll_id' => 1, 'vote_count' => 2],
                ['id' => 3, 'answer' => 'Not sure', 'poll_id' => 1, 'vote_count' => 0],
            ],
            'poll_votes' => [
                ['id' => 1, 'poll_id' => 1, 'option_id' => 2, 'user_id' => 3, 'created_at' => self::at(310_000)],
                ['id' => 2, 'poll_id' => 1, 'option_id' => 2, 'user_id' => 4, 'created_at' => self::at(305_000)],
                ['id' => 3, 'poll_id' => 1, 'option_id' => 1, 'user_id' => 4, 'created_at' => self::at(305_000)],
            ],
        ];
        if (!$this->v2) {
            $data['tags'] = array_map(static fn (array $tag): array => $tag + ['position' => null, 'parent_id' => null], $data['tags']);
            $data['polls'] = [
                ['id' => 1, 'question' => 'Which version do you use?', 'discussion_id' => 10, 'user_id' => 2, 'public_poll' => 0, 'end_date' => null,
                    'created_at' => self::at(320_000), 'vote_count' => 3, 'allow_multiple_votes' => 1, 'max_votes' => 2],
            ];
            return $data;
        }
        // Flarum 2 marks primary tags itself.
        $data['tags'] = array_map(static fn (array $tag): array => $tag + ['position' => null, 'parent_id' => null, 'is_primary' => isset($tag['position']) ? 1 : 0], $data['tags']);
        $settings = '{"public_poll":false,"allow_multiple_votes":true,"max_votes":2,"hide_votes":true,"allow_change_vote":false}';
        $data['polls'] = [
            ['id' => 1, 'question' => 'Which version do you use?', 'post_id' => 16, 'user_id' => 2, 'created_at' => self::at(320_000), 'vote_count' => 3, 'settings' => $settings],
            // A second poll in the same discussion, and one of no discussion (a global poll).
            ['id' => 2, 'question' => 'And which editor?', 'post_id' => 16, 'user_id' => 2, 'created_at' => self::at(319_000), 'vote_count' => 0, 'settings' => $settings],
            ['id' => 3, 'question' => 'Global question', 'post_id' => null, 'user_id' => 1, 'created_at' => self::at(318_000), 'vote_count' => 0, 'settings' => $settings],
        ];
        $data['poll_options'][] = ['id' => 4, 'answer' => 'Vim', 'poll_id' => 2, 'vote_count' => 0];
        $data['poll_options'][] = ['id' => 5, 'answer' => 'Emacs', 'poll_id' => 2, 'vote_count' => 0];
        $data['poll_options'][] = ['id' => 6, 'answer' => 'Yes', 'poll_id' => 3, 'vote_count' => 0];
        $data['poll_options'][] = ['id' => 7, 'answer' => 'No', 'poll_id' => 3, 'vote_count' => 0];
        $data['dialogs'] = [['id' => 1, 'first_message_id' => 1, 'last_message_id' => 2, 'last_message_at' => self::at(200_000), 'last_message_user_id' => 3, 'type' => 'direct', 'created_at' => self::at(210_000)]];
        $data['dialog_messages'] = [
            ['id' => 1, 'dialog_id' => 1, 'user_id' => 2, 'content' => '<t>Hi Max, are you coming on Friday?</t>', 'created_at' => self::at(210_000)],
            ['id' => 2, 'dialog_id' => 1, 'user_id' => 3, 'content' => '<r><p>Yes, <STRONG><s>**</s>of course<e>**</e></STRONG>. <UPL-FILE size="54 B" uuid="u-2"><s>[upl-file uuid=u-2 size=54 B]</s>manual.pdf<e>[/upl-file]</e></UPL-FILE></p></r>', 'created_at' => self::at(200_000)],
        ];
        $data['dialog_user'] = [
            ['id' => 1, 'dialog_id' => 1, 'user_id' => 2, 'joined_at' => self::at(210_000), 'last_read_message_id' => 2],
            ['id' => 2, 'dialog_id' => 1, 'user_id' => 3, 'joined_at' => self::at(210_000), 'last_read_message_id' => 1],
        ];
        return $data;
    }

    /**
     * @param array<string, int|string|null> $extra
     * @return array<string, int|string|null>
     */
    private static function discussion(int $id, string $title, ?int $user, int $ago, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'title' => $title, 'created_at' => self::at($ago), 'user_id' => $user, 'slug' => strtolower(str_replace(' ', '-', $title)),
            'is_private' => 0, 'is_approved' => 1, 'is_locked' => 0, 'is_sticky' => 0, 'view_count' => 0,
        ];
    }

    /**
     * @param array<string, int|string|null> $extra
     * @return array<string, int|string|null>
     */
    private static function post(int $id, int $discussion, int $number, ?int $user, int $ago, string $content, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'discussion_id' => $discussion, 'number' => $number, 'created_at' => self::at($ago), 'user_id' => $user,
            'type' => 'comment', 'content' => $content, 'ip_address' => '192.0.2.' . $id, 'is_private' => 0, 'is_approved' => 1,
        ];
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function upload(int $id, string $uuid, string $name, string $path, string $type, string $method, int $actor, ?string $url = null): array
    {
        return [
            'id' => $id, 'actor_id' => $actor, 'base_name' => $name, 'path' => $path, 'url' => $url ?? self::SITE . '/assets/files/' . $path,
            'type' => $type, 'size' => 54, 'upload_method' => $method, 'created_at' => self::at(600_000 - $id * 1_000), 'uuid' => $uuid,
            'hidden' => 0, 'shared' => 0,
        ];
    }
}
