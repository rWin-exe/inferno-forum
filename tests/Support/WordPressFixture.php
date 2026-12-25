<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Inferno\Database\Connection;

/**
 * A small website with WordPress and BuddyPress: the tables and columns the
 * importers read, as those programs create them. It is one website of a
 * network, whose accounts are shared: the first one, or another with a number
 * in its prefix. The forum beside it is the subclass's.
 */
abstract class WordPressFixture
{
    public const int NOW = 1_700_000_000;
    /** The website's clock, which WordPress writes dates by, next to UTC. */
    protected const string ZONE = 'Europe/Berlin';
    protected const string SITE = 'https://camp.example';

    /** Table => its columns, as SQLite and MariaDB both take them. */
    protected const array SHARED = [
        'users' => "ID INTEGER PRIMARY KEY, user_login VARCHAR(60), user_pass TEXT, user_nicename VARCHAR(50), user_email VARCHAR(100), user_url TEXT, user_registered DATETIME, user_activation_key TEXT, user_status INTEGER DEFAULT 0, display_name TEXT, spam INTEGER DEFAULT 0, deleted INTEGER DEFAULT 0",
        'usermeta' => 'umeta_id INTEGER PRIMARY KEY, user_id INTEGER, meta_key VARCHAR(255), meta_value TEXT',
        'sitemeta' => 'meta_id INTEGER PRIMARY KEY, site_id INTEGER, meta_key VARCHAR(255), meta_value TEXT',
        'bp_groups' => "id INTEGER PRIMARY KEY, creator_id INTEGER, name TEXT, slug VARCHAR(200), description TEXT, status VARCHAR(10) DEFAULT 'public', date_created DATETIME",
        'bp_groups_members' => "id INTEGER PRIMARY KEY, group_id INTEGER, user_id INTEGER, inviter_id INTEGER DEFAULT 0, is_admin INTEGER DEFAULT 0, is_mod INTEGER DEFAULT 0, date_modified DATETIME, comments TEXT, is_confirmed INTEGER DEFAULT 1, is_banned INTEGER DEFAULT 0, invite_sent INTEGER DEFAULT 0",
        'bp_invitations' => "id INTEGER PRIMARY KEY, user_id INTEGER, inviter_id INTEGER, invitee_email TEXT, class VARCHAR(120), item_id INTEGER, type VARCHAR(12) DEFAULT 'invite', content TEXT, date_modified DATETIME, invite_sent INTEGER DEFAULT 0, accepted INTEGER DEFAULT 0",
        'bp_messages_messages' => 'id INTEGER PRIMARY KEY, thread_id INTEGER, sender_id INTEGER, subject VARCHAR(200), message TEXT, date_sent DATETIME',
        'bp_messages_recipients' => 'id INTEGER PRIMARY KEY, user_id INTEGER, thread_id INTEGER, unread_count INTEGER DEFAULT 0, sender_only INTEGER DEFAULT 0, is_deleted INTEGER DEFAULT 0',
        'bp_messages_meta' => 'id INTEGER PRIMARY KEY, message_id INTEGER, meta_key VARCHAR(255), meta_value TEXT',
        'bp_xprofile_groups' => 'id INTEGER PRIMARY KEY, name TEXT, group_order INTEGER DEFAULT 0',
        'bp_xprofile_fields' => "id INTEGER PRIMARY KEY, group_id INTEGER, parent_id INTEGER DEFAULT 0, type VARCHAR(150), name TEXT, description TEXT, is_required INTEGER DEFAULT 0, field_order INTEGER DEFAULT 0, option_order INTEGER DEFAULT 0",
        'bp_xprofile_data' => 'id INTEGER PRIMARY KEY, field_id INTEGER, user_id INTEGER, value TEXT, last_updated DATETIME',
        'bp_xprofile_meta' => 'id INTEGER PRIMARY KEY, object_id INTEGER, object_type VARCHAR(150), meta_key VARCHAR(255), meta_value TEXT',
        'bp_activity' => "id INTEGER PRIMARY KEY, user_id INTEGER, component VARCHAR(75), type VARCHAR(75), content TEXT, date_recorded DATETIME, hide_sitewide INTEGER DEFAULT 0, is_spam INTEGER DEFAULT 0",
        'bp_friends' => 'id INTEGER PRIMARY KEY, initiator_user_id INTEGER, friend_user_id INTEGER, is_confirmed INTEGER DEFAULT 0',
        'bp_follow' => "id INTEGER PRIMARY KEY, leader_id INTEGER, follower_id INTEGER, follow_type VARCHAR(75) DEFAULT '', date_recorded DATETIME",
    ];
    /** Those of one website. */
    private const array WEBSITE = [
        'options' => 'option_id INTEGER PRIMARY KEY, option_name VARCHAR(191), option_value TEXT',
        'posts' => "ID INTEGER PRIMARY KEY, post_author INTEGER DEFAULT 0, post_date DATETIME, post_date_gmt DATETIME, post_content TEXT, post_title TEXT, post_status VARCHAR(20) DEFAULT 'publish', post_password VARCHAR(255) DEFAULT '', post_name VARCHAR(200), post_modified DATETIME, post_modified_gmt DATETIME, post_parent INTEGER DEFAULT 0, menu_order INTEGER DEFAULT 0, post_type VARCHAR(20)",
        'postmeta' => 'meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key VARCHAR(255), meta_value TEXT',
        'social_users' => 'social_users_id INTEGER PRIMARY KEY, ID INTEGER, type VARCHAR(20), identifier TEXT',
    ];
    /** What the forum uses besides, in the same way. */
    protected const array OWN = [];

    final protected function __construct(public readonly string $directory, public readonly string $prefix)
    {
    }

    protected static function newDirectory(string $forum): string
    {
        return sys_get_temp_dir() . "/inferno-{$forum}-" . bin2hex(random_bytes(6));
    }

    protected function uploads(): string
    {
        return $this->directory . '/board/wp-content/uploads' . (preg_match('/(\d+)_$/', $this->prefix, $m) === 1 ? "/sites/{$m[1]}" : '');
    }

    public function databasePath(): string
    {
        return $this->directory . '/wordpress.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** The tables, in SQLite or MariaDB. */
    public function write(Connection $db): void
    {
        if ($db->driver() === 'mysql') {
            // WordPress keeps "0000-00-00 00:00:00" for a date it does not know, which stricter servers refuse.
            $db->execute("SET SESSION sql_mode = ''");
        }
        foreach ($this->tables() as $table => $columns) {
            $db->execute("CREATE TABLE {$table} (" . ($db->driver() === 'mysql' ? preg_replace('/^(\w+) INTEGER PRIMARY KEY/', '$1 BIGINT PRIMARY KEY AUTO_INCREMENT', $columns) : $columns) . ')');
        }
        $this->fill($db);
    }

    abstract protected function fill(Connection $db): void;

    /** Removes the website's tables from a database it shares. */
    public function drop(Connection $db): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $db->execute("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @return array<string, string> */
    protected function tables(): array
    {
        $tables = [];
        foreach ([[self::SHARED, 'wp_'], [self::WEBSITE + static::OWN, $this->prefix]] as [$list, $prefix]) {
            foreach ($list as $table => $columns) {
                $tables[$prefix . $table] = $columns;
            }
        }
        // The first website of the network has its options, too.
        $tables['wp_options'] ??= self::WEBSITE['options'];
        return $tables;
    }

    /** @param array<string, scalar|null> ...$rows */
    protected function add(Connection $db, string $table, array ...$rows): void
    {
        foreach ($rows as $row) {
            $db->insert((isset(self::SHARED[$table]) ? 'wp_' : $this->prefix) . $table, $row, idColumn: null);
        }
    }

    public function option(Connection $db, string $name, mixed $value): void
    {
        // BuddyPress keeps its own with the network's first website.
        $table = (str_starts_with($name, 'bp-') ? 'wp_' : $this->prefix) . 'options';
        $db->execute("DELETE FROM {$table} WHERE option_name = ?", [$name]);
        $db->insert($table, ['option_name' => $name, 'option_value' => is_array($value) ? serialize($value) : (string) $value], idColumn: null);
    }

    public function userMeta(Connection $db, int $user, string $key, mixed $value): void
    {
        $this->add($db, 'usermeta', ['user_id' => $user, 'meta_key' => $key, 'meta_value' => is_array($value) ? serialize($value) : (string) $value]);
    }

    public function postMeta(Connection $db, int $post, string $key, mixed $value): void
    {
        $this->add($db, 'postmeta', ['post_id' => $post, 'meta_key' => $key, 'meta_value' => is_array($value) ? serialize($value) : (string) $value]);
    }

    protected static function date(int $time, string $zone = 'UTC'): string
    {
        return new DateTimeImmutable("@{$time}")->setTimezone(new DateTimeZone($zone))->format('Y-m-d H:i:s');
    }

    /** @param array<string, scalar|null> $more */
    public function post(Connection $db, int $id, string $type, string $title, string $text, int $author, int $at, array $more = []): void
    {
        $this->add($db, 'posts', $more + [
            'ID' => $id, 'post_type' => $type, 'post_title' => $title, 'post_content' => $text, 'post_author' => $author, 'post_name' => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'),
            'post_date' => self::date($at, self::ZONE), 'post_date_gmt' => self::date($at), 'post_modified' => self::date($at, self::ZONE), 'post_modified_gmt' => self::date($at),
        ]);
    }

    /** @param list<string> $roles */
    protected function person(Connection $db, int $id, string $login, string $name, string $password, array $roles, array $more = []): void
    {
        $this->add($db, 'users', $more + [
            'ID' => $id, 'user_login' => $login, 'user_pass' => $password, 'user_nicename' => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), 'user_email' => strtolower($login) . '@old.example',
            'user_url' => '', 'user_registered' => self::date(self::NOW - 1000 * 86400 + $id), 'display_name' => $name, 'user_status' => 0,
        ]);
        if ($roles !== []) {
            $this->userMeta($db, $id, $this->prefix . 'capabilities', array_fill_keys($roles, true));
        }
    }
}
