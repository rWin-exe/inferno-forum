<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * A small XenForo 2.3 forum in SQLite, or a XenForo 1.5 one, written for the
 * importer's tests from what is publicly known about its tables: only those
 * and the columns the importer reads, and content that exercises each of its
 * rules.
 */
final class XenforoFixture
{
    public const int NOW = 1_700_000_000;

    /** @var array<string, string> table => its columns, as SQLite and MariaDB both take them */
    private const array TABLES = [
        'option' => 'option_id VARCHAR(100) PRIMARY KEY, option_value TEXT',
        'language' => 'language_id INTEGER PRIMARY KEY, language_code TEXT',
        'phrase' => 'phrase_id INTEGER PRIMARY KEY, language_id INTEGER, title TEXT, phrase_text TEXT',
        'user_group' => "user_group_id INTEGER PRIMARY KEY, title TEXT, username_css TEXT DEFAULT ''",
        'user' => "user_id INTEGER PRIMARY KEY, username TEXT, email TEXT, custom_title TEXT DEFAULT '', language_id INTEGER DEFAULT 1, timezone TEXT DEFAULT 'Europe/London', visible INTEGER DEFAULT 1, user_group_id INTEGER DEFAULT 2, secondary_group_ids TEXT DEFAULT '', register_date INTEGER, last_activity INTEGER, avatar_date INTEGER DEFAULT 0, user_state TEXT DEFAULT 'valid', is_moderator INTEGER DEFAULT 0, is_admin INTEGER DEFAULT 0, is_banned INTEGER DEFAULT 0",
        'user_profile' => "user_id INTEGER PRIMARY KEY, dob_day INTEGER DEFAULT 0, dob_month INTEGER DEFAULT 0, dob_year INTEGER DEFAULT 0, signature TEXT DEFAULT '', website TEXT DEFAULT '', location TEXT DEFAULT '', about TEXT DEFAULT ''",
        'user_option' => 'user_id INTEGER PRIMARY KEY, show_dob_year INTEGER DEFAULT 1, show_dob_date INTEGER DEFAULT 1',
        'user_privacy' => "user_id INTEGER PRIMARY KEY, allow_view_profile TEXT DEFAULT 'everyone', allow_post_profile TEXT DEFAULT 'members', allow_send_personal_conversation TEXT DEFAULT 'members'",
        'user_authenticate' => 'user_id INTEGER PRIMARY KEY, scheme_class TEXT, data TEXT',
        'moderator' => 'user_id INTEGER PRIMARY KEY, is_super_moderator INTEGER DEFAULT 0',
        'moderator_content' => 'moderator_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, user_id INTEGER',
        'user_field' => "field_id VARCHAR(100) PRIMARY KEY, display_order INTEGER, field_type TEXT, field_choices TEXT DEFAULT '', match_type TEXT DEFAULT 'none', max_length INTEGER DEFAULT 0, required INTEGER DEFAULT 0, viewable_profile INTEGER DEFAULT 1, viewable_message INTEGER DEFAULT 0",
        'user_field_value' => 'user_id INTEGER, field_id VARCHAR(100), field_value TEXT, PRIMARY KEY (user_id, field_id)',
        'user_ignored' => 'user_id INTEGER, ignored_user_id INTEGER, PRIMARY KEY (user_id, ignored_user_id)',
        'user_follow' => 'user_id INTEGER, follow_user_id INTEGER, follow_date INTEGER, PRIMARY KEY (user_id, follow_user_id)',
        'user_ban' => 'user_id INTEGER PRIMARY KEY, ban_user_id INTEGER, ban_date INTEGER, end_date BIGINT, user_reason TEXT',
        'smilie' => 'smilie_id INTEGER PRIMARY KEY, title TEXT, smilie_text TEXT, image_url TEXT, sprite_mode INTEGER DEFAULT 0, display_order INTEGER DEFAULT 10',
        'node' => "node_id INTEGER PRIMARY KEY, title TEXT, description TEXT DEFAULT '', node_name TEXT, node_type_id TEXT, parent_node_id INTEGER DEFAULT 0, lft INTEGER",
        'forum' => "node_id INTEGER PRIMARY KEY, moderate_threads INTEGER DEFAULT 0, moderate_replies INTEGER DEFAULT 0, allow_posting INTEGER DEFAULT 1, count_messages INTEGER DEFAULT 1, default_sort_order TEXT DEFAULT 'last_post_date', require_prefix INTEGER DEFAULT 0, forum_type_id TEXT DEFAULT 'discussion', type_config TEXT DEFAULT '[]'",
        'link_forum' => 'node_id INTEGER PRIMARY KEY, link_url TEXT',
        'page' => 'node_id INTEGER PRIMARY KEY',
        'template' => 'template_id INTEGER PRIMARY KEY, title TEXT, style_id INTEGER, template TEXT',
        'permission_entry' => 'permission_entry_id INTEGER PRIMARY KEY, user_group_id INTEGER, user_id INTEGER DEFAULT 0, permission_group_id TEXT, permission_id TEXT, permission_value TEXT',
        'permission_entry_content' => 'permission_entry_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, user_group_id INTEGER, user_id INTEGER DEFAULT 0, permission_group_id TEXT, permission_id TEXT, permission_value TEXT',
        'thread_prefix' => 'prefix_id INTEGER PRIMARY KEY, materialized_order INTEGER, css_class TEXT',
        'forum_prefix' => 'node_id INTEGER, prefix_id INTEGER',
        'thread' => "thread_id INTEGER PRIMARY KEY, node_id INTEGER, title TEXT, view_count INTEGER DEFAULT 0, user_id INTEGER, username TEXT, post_date INTEGER, last_post_date INTEGER, sticky INTEGER DEFAULT 0, discussion_state TEXT DEFAULT 'visible', discussion_open INTEGER DEFAULT 1, discussion_type TEXT DEFAULT 'discussion', prefix_id INTEGER DEFAULT 0",
        'thread_redirect' => 'thread_id INTEGER PRIMARY KEY, target_url TEXT, redirect_key TEXT, expiry_date BIGINT',
        'post' => "post_id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, username TEXT, post_date INTEGER, message TEXT, ip_id INTEGER DEFAULT 0, message_state TEXT DEFAULT 'visible', attach_count INTEGER DEFAULT 0, warning_message TEXT DEFAULT '', last_edit_date INTEGER DEFAULT 0, last_edit_user_id INTEGER DEFAULT 0, edit_count INTEGER DEFAULT 0",
        'edit_history' => 'edit_history_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, edit_user_id INTEGER, edit_date INTEGER, old_text TEXT',
        'ip' => 'ip_id INTEGER PRIMARY KEY, ip BLOB',
        'deletion_log' => 'content_type TEXT, content_id INTEGER, delete_date INTEGER, delete_user_id INTEGER, delete_reason TEXT',
        'attachment' => 'attachment_id INTEGER PRIMARY KEY, data_id INTEGER, content_type TEXT, content_id INTEGER, attach_date INTEGER, unassociated INTEGER DEFAULT 0, view_count INTEGER DEFAULT 0',
        'attachment_data' => 'data_id INTEGER PRIMARY KEY, user_id INTEGER, filename TEXT, file_hash TEXT',
        'tag' => 'tag_id INTEGER PRIMARY KEY, tag TEXT, tag_url TEXT',
        'tag_content' => 'tag_content_id INTEGER PRIMARY KEY, tag_id INTEGER, content_type TEXT, content_id INTEGER, add_user_id INTEGER, add_date INTEGER',
        'poll' => 'poll_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, question TEXT, max_votes INTEGER, close_date BIGINT DEFAULT 0, change_vote INTEGER DEFAULT 0, view_results_unvoted INTEGER DEFAULT 1',
        'poll_response' => 'poll_response_id INTEGER PRIMARY KEY, poll_id INTEGER, response TEXT',
        'poll_vote' => 'user_id INTEGER, poll_response_id INTEGER, poll_id INTEGER, vote_date INTEGER',
        'conversation_master' => 'conversation_id INTEGER PRIMARY KEY, title TEXT, conversation_open INTEGER DEFAULT 1',
        'conversation_message' => 'message_id INTEGER PRIMARY KEY, conversation_id INTEGER, message_date INTEGER, user_id INTEGER, username TEXT, message TEXT, attach_count INTEGER DEFAULT 0, ip_id INTEGER DEFAULT 0',
        'conversation_recipient' => "conversation_id INTEGER, user_id INTEGER, recipient_state TEXT DEFAULT 'active', last_read_date INTEGER",
        'conversation_user' => 'conversation_id INTEGER, owner_user_id INTEGER, is_starred INTEGER DEFAULT 0',
        'profile_post' => "profile_post_id INTEGER PRIMARY KEY, profile_user_id INTEGER, user_id INTEGER, username TEXT, post_date INTEGER, message TEXT, ip_id INTEGER DEFAULT 0, message_state TEXT DEFAULT 'visible'",
        'profile_post_comment' => "profile_post_comment_id INTEGER PRIMARY KEY, profile_post_id INTEGER, message TEXT, message_state TEXT DEFAULT 'visible'",
        'warning' => 'warning_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, user_id INTEGER, warning_date INTEGER, warning_user_id INTEGER, title TEXT, notes TEXT, points INTEGER, expiry_date BIGINT',
        'report' => 'report_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, content_info TEXT, first_report_date INTEGER, report_state TEXT',
        'report_comment' => 'report_comment_id INTEGER PRIMARY KEY, report_id INTEGER, comment_date INTEGER, user_id INTEGER, username TEXT, message TEXT, is_report INTEGER DEFAULT 1',
        'user_title_ladder' => 'minimum_level INTEGER PRIMARY KEY, title TEXT',
        'ban_email' => 'banned_email VARCHAR(100) PRIMARY KEY',
        'thread_reply_ban' => 'thread_reply_ban_id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER, ban_date INTEGER, expiry_date BIGINT, reason TEXT, ban_user_id INTEGER',
        'thread_watch' => 'user_id INTEGER, thread_id INTEGER, email_subscribe INTEGER, PRIMARY KEY (user_id, thread_id)',
        'forum_watch' => 'user_id INTEGER, node_id INTEGER, notify_on TEXT, send_alert INTEGER, send_email INTEGER, PRIMARY KEY (user_id, node_id)',
    ];

    /** Tables XenForo 2 has by some version. */
    private const array LATER = [
        'thread_field' => "field_id VARCHAR(100) PRIMARY KEY, display_order INTEGER, field_type TEXT, field_choices TEXT DEFAULT '', match_type TEXT DEFAULT 'none', max_length INTEGER DEFAULT 0, required INTEGER DEFAULT 0",
        'forum_field' => 'field_id TEXT, node_id INTEGER',
        'thread_field_value' => 'thread_id INTEGER, field_id TEXT, field_value TEXT',
        'rm_resource' => 'resource_id INTEGER PRIMARY KEY',
        'admin' => 'user_id INTEGER PRIMARY KEY, is_super_admin INTEGER DEFAULT 0',
        'reaction' => 'reaction_id INTEGER PRIMARY KEY, reaction_score INTEGER, emoji_shortname TEXT',
        'reaction_content' => 'reaction_content_id INTEGER PRIMARY KEY, reaction_id INTEGER, content_type TEXT, content_id INTEGER, reaction_user_id INTEGER, reaction_date INTEGER',
        'user_connected_account' => 'user_id INTEGER, provider VARCHAR(100), provider_key TEXT, PRIMARY KEY (user_id, provider)',
        'username_change' => 'change_id INTEGER PRIMARY KEY, user_id INTEGER, old_username TEXT, new_username TEXT, change_state TEXT, change_user_id INTEGER, change_date INTEGER, visible INTEGER DEFAULT 1',
        'thread_question' => 'thread_id INTEGER PRIMARY KEY, solution_post_id INTEGER',
        'content_vote' => 'vote_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, vote_user_id INTEGER, score INTEGER, vote_date INTEGER',
        'bookmark_item' => 'bookmark_id INTEGER PRIMARY KEY, user_id INTEGER, content_type TEXT, content_id INTEGER, bookmark_date INTEGER, message TEXT',
        'featured_content' => 'featured_content_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, feature_user_id INTEGER, feature_date INTEGER, snippet TEXT',
    ];

    /** Those XenForo 1 had in their place. */
    private const array EARLIER = [
        'resource' => 'resource_id INTEGER PRIMARY KEY',
        'admin' => 'user_id INTEGER PRIMARY KEY',
        'admin_permission' => 'admin_permission_id VARCHAR(100) PRIMARY KEY',
        'admin_permission_entry' => 'user_id INTEGER, admin_permission_id VARCHAR(100), PRIMARY KEY (user_id, admin_permission_id)',
        'liked_content' => 'like_id INTEGER PRIMARY KEY, content_type TEXT, content_id INTEGER, like_user_id INTEGER, like_date INTEGER',
        'user_external_auth' => 'user_id INTEGER, provider VARCHAR(100), provider_key TEXT, PRIMARY KEY (user_id, provider)',
    ];

    private function __construct(public readonly string $directory, public readonly bool $first)
    {
    }

    /** @param bool $first whether it is one of XenForo 1.5 */
    public static function create(bool $first = false): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-xenforo-' . bin2hex(random_bytes(6)), $first);
        foreach (['board/data/avatars/o/0', 'board/data/avatars/l/0', 'board/data/smilies', 'board/internal_data/attachments/0', 'target'] as $directory) {
            mkdir($fixture->directory . '/' . $directory, 0o777, true);
        }
        $image = imagecreatetruecolor(64, 64);
        imagejpeg($image, $fixture->directory . '/board/data/avatars/' . ($first ? 'l' : 'o') . '/0/2.jpg');
        imagepng($image, $fixture->directory . '/board/data/smilies/camp.png');
        imagepng($image, $fixture->directory . '/board/internal_data/attachments/0/31-aaa.data');
        file_put_contents($fixture->directory . '/board/internal_data/attachments/0/32-bbb.data', "Notes\n");
        $fixture->write($fixture->connection());
        return $fixture;
    }

    /** The tables, in SQLite or MariaDB. */
    public function write(Connection $db): void
    {
        foreach ($this->tables() as $table => $columns) {
            if ($db->driver() === 'mysql') {
                // MySQL gives no default to texts of any length, unlike MariaDB.
                $columns = preg_replace('/\bTEXT( NOT NULL)? DEFAULT\b/', 'VARCHAR(500)$1 DEFAULT', $columns);
            }
            $db->execute("CREATE TABLE xf_{$table} ({$columns})");
        }
        $add = static function (string $table, array ...$rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert("xf_{$table}", $row, idColumn: null);
            }
        };
        $this->people($add);
        $this->forums($add);
        $this->content($add);
        $this->team($add);
    }

    /** Removes the forum's tables from a database it shares. */
    public function drop(Connection $db): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $db->execute("DROP TABLE IF EXISTS xf_{$table}");
        }
    }

    /** @return array<string, string> */
    private function tables(): array
    {
        return self::TABLES + ($this->first ? self::EARLIER : self::LATER);
    }

    public function databasePath(): string
    {
        return $this->directory . '/xenforo.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-xenforo-') || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * Lists as XenForo 1 stores them, serialized by PHP, or as XenForo 2 does.
     *
     * @param array<array-key, mixed> $list
     */
    private function stored(array $list): string
    {
        return $this->first ? serialize($list) : json_encode($list, JSON_THROW_ON_ERROR);
    }

    private function people(\Closure $add): void
    {
        $options = [
            'currentVersionId' => $this->first ? '1050970' : '2030470', 'defaultLanguageId' => '1', 'userTitleLadderField' => 'message_count',
            'usernameValidation' => $this->stored(['disallowedNames' => "Boss\nadmin", 'matchRegex' => '']),
        ];
        $add('option', ...array_map(static fn (string $name, string $value): array => ['option_id' => $name, 'option_value' => $value], array_keys($options), $options));
        $add('language', ['language_id' => 1, 'language_code' => 'en-US'], ['language_id' => 2, 'language_code' => 'de-DE']);
        $second = [
            'user_field_title.tent' => 'Tent', 'user_field_desc.tent' => 'Which kind?', 'user_field_title.seen' => 'Seen at', 'thread_prefix.3' => 'Solved', 'thread_prefix.4' => 'Done', 'thread_prefix.5' => 'Rejected',
            'thread_field_title.price' => 'Price', 'thread_field_title.size' => 'Size', 'thread_field_desc.size' => 'How many sleep in it?', 'thread_field_title.extras' => 'Extras', 'thread_field_title.since' => 'Bought',
            'reaction_title.1' => 'Like', 'reaction_title.2' => 'Love', 'reaction_title.9' => 'Marshmallow',
        ];
        $first = [
            'user_field_tent' => 'Tent', 'user_field_tent_desc' => 'Which kind?', 'user_field_seen' => 'Seen at', 'thread_prefix_3' => 'Solved', 'thread_prefix_4' => 'Done', 'thread_prefix_5' => 'Rejected',
        ];
        $id = 0;
        foreach ($this->first ? $first : $second as $title => $text) {
            $add('phrase', ['phrase_id' => ++$id, 'language_id' => 0, 'title' => $title, 'phrase_text' => $text]);
        }
        // The forum's own language says one of them otherwise; another language does not matter.
        $add('phrase', ['phrase_id' => ++$id, 'language_id' => 1, 'title' => $this->first ? 'thread_prefix_3' : 'thread_prefix.3', 'phrase_text' => 'Solved!'], ['phrase_id' => ++$id, 'language_id' => 2, 'title' => $this->first ? 'thread_prefix_3' : 'thread_prefix.3', 'phrase_text' => 'Gelöst']);

        $add(
            'user_group',
            ['user_group_id' => 1, 'title' => 'Unregistered'],
            ['user_group_id' => 2, 'title' => 'Registered'],
            ['user_group_id' => 3, 'title' => 'Administrative'],
            ['user_group_id' => 4, 'title' => 'Moderating'],
            ['user_group_id' => 5, 'title' => 'Friends', 'username_css' => 'color: #2e7d32;'],
        );
        $user = static fn (int $id, string $name, array $extra = []): array => ['user_id' => $id, 'username' => $name, 'email' => strtolower($name) . '@old.example', 'register_date' => self::NOW - 100_000 + $id, 'last_activity' => self::NOW - 1000, ...$extra];
        $add(
            'user',
            $user(1, 'Admin', ['email' => 'founder@old.example', 'is_admin' => 1, 'is_moderator' => 1, 'secondary_group_ids' => '3,4']),
            $user(2, 'Mira', ['custom_title' => 'Night owl', 'language_id' => 2, 'timezone' => 'Europe/Berlin', 'secondary_group_ids' => '5', 'avatar_date' => self::NOW]),
            $user(3, 'Jonas', ['is_moderator' => 1, 'secondary_group_ids' => '4']),
            // Some powers of an administrator, and none but in one forum of a moderator.
            $user(4, 'Lena', ['is_admin' => 1, 'secondary_group_ids' => '3', 'visible' => 0]),
            $user(5, 'Sleepy', ['user_state' => 'email_confirm', 'user_group_id' => 1]),
            $user(6, 'Spammer', ['is_banned' => 1]),
            $user(7, 'Waiting', ['user_state' => 'moderated', 'is_moderator' => 1, 'secondary_group_ids' => '4']),
        );
        if ($this->first) {
            $add('admin', ['user_id' => 1], ['user_id' => 4]);
            $add('admin_permission', ['admin_permission_id' => 'node'], ['admin_permission_id' => 'option']);
            $add('admin_permission_entry', ['user_id' => 1, 'admin_permission_id' => 'node'], ['user_id' => 1, 'admin_permission_id' => 'option'], ['user_id' => 4, 'admin_permission_id' => 'node']);
        } else {
            $add('admin', ['user_id' => 1, 'is_super_admin' => 1], ['user_id' => 4, 'is_super_admin' => 0]);
        }
        $add('moderator', ['user_id' => 1, 'is_super_moderator' => 1], ['user_id' => 3, 'is_super_moderator' => 1], ['user_id' => 7, 'is_super_moderator' => 0]);
        $add('moderator_content', ['moderator_id' => 1, 'content_type' => 'node', 'content_id' => 2, 'user_id' => 7]);
        $add(
            'user_profile',
            ['user_id' => 2, 'dob_day' => 7, 'dob_month' => 11, 'dob_year' => 1990, 'signature' => '[B]Early[/B] to bed :)', 'website' => 'https://mira.example/', 'location' => 'Hamburg', 'about' => "[I]Tents[/I]\nand stars"],
            ['user_id' => 3, 'dob_day' => 1, 'dob_month' => 2, 'dob_year' => 1980],
            ['user_id' => 4, 'dob_day' => 3, 'dob_month' => 4, 'dob_year' => 1985],
            ['user_id' => 7, 'dob_day' => 5, 'dob_month' => 6, 'dob_year' => 1970, 'signature' => 'Patience', 'website' => 'https://waiting.example/', 'location' => 'At home', 'about' => 'Shy'],
        );
        $add('user_option', ['user_id' => 2], ['user_id' => 3, 'show_dob_date' => 0], ['user_id' => 4, 'show_dob_year' => 0], ['user_id' => 7]);
        $add('user_privacy', ['user_id' => 2, 'allow_post_profile' => 'followed'], ['user_id' => 3, 'allow_post_profile' => 'none', 'allow_send_personal_conversation' => 'none'], ['user_id' => 7, 'allow_view_profile' => 'members']);
        $core = $this->first ? 'XenForo_Authentication_Core12' : 'XF:Core12';
        $bcrypt = static fn (string $password): string => str_replace('$2y$', '$2a$', password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]));
        $add(
            'user_authenticate',
            ['user_id' => 1, 'scheme_class' => $core, 'data' => $this->stored(['hash' => $bcrypt('Founder-pass-123')])],
            ['user_id' => 2, 'scheme_class' => $core, 'data' => $this->stored(['hash' => $bcrypt('Mira-pass-1234')])],
            // As XenForo 1.0 made them, and as a forum brought them that had been one of vBulletin's.
            ['user_id' => 3, 'scheme_class' => 'XenForo_Authentication_Core', 'data' => $this->stored(['hash' => hash('sha256', hash('sha256', 'Jonas-pass-123') . 's4lt'), 'salt' => 's4lt', 'hashFunc' => 'sha256'])],
            ['user_id' => 4, 'scheme_class' => $this->first ? 'XenForo_Authentication_vBulletin' : 'XF:vBulletin', 'data' => $this->stored(['hash' => md5(md5('Lena-pass-1234') . 'x:"y'), 'salt' => 'x:"y'])],
            ['user_id' => 6, 'scheme_class' => $this->first ? 'XenForo_Authentication_NoPassword' : 'XF:NoPassword', 'data' => $this->stored([])],
        );
        $add(
            'user_field',
            ['field_id' => 'tent', 'display_order' => 20, 'field_type' => 'select', 'field_choices' => $this->stored(['dome' => 'Dome', 'tunnel' => 'Tunnel & tarp']), 'required' => 1, 'viewable_message' => 1],
            ['field_id' => 'seen', 'display_order' => 10, 'field_type' => 'checkbox', 'field_choices' => $this->stored(['lake' => 'Lake', 'wood' => 'Forest'])],
            ['field_id' => 'notes', 'display_order' => 30, 'field_type' => 'bbcode', 'viewable_profile' => 0],
            ['field_id' => 'icq', 'display_order' => 40, 'field_type' => 'textbox'],
            ['field_id' => 'twitter', 'display_order' => 50, 'field_type' => 'textbox'],
        );
        $value = static fn (int $userId, string $field, string $text): array => ['user_id' => $userId, 'field_id' => $field, 'field_value' => $text];
        $add('user_field_value', $value(2, 'tent', 'tunnel'), $value(2, 'seen', $this->stored(['lake' => 'lake', 'wood' => 'wood'])), $value(2, 'notes', "Pays [B]late[/B]"), $value(2, 'icq', '123'), $value(2, 'twitter', ''), $value(3, 'tent', 'hammock'), $value(7, 'tent', 'dome'), $value(7, 'seen', $this->stored(['lake' => 'lake'])), $value(7, 'notes', 'Shy'));
        $add('user_ignored', ['user_id' => 2, 'ignored_user_id' => 6], ['user_id' => 2, 'ignored_user_id' => 1], ['user_id' => 2, 'ignored_user_id' => 99]);
        $add('user_follow', ['user_id' => 2, 'follow_user_id' => 3, 'follow_date' => self::NOW - 500]);
        $accounts = [['user_id' => 2, 'provider' => 'github', 'provider_key' => '5839201'], ['user_id' => 3, 'provider' => 'facebook', 'provider_key' => '777']];
        $add($this->first ? 'user_external_auth' : 'user_connected_account', ...$accounts);
        $add(
            'smilie',
            ['smilie_id' => 1, 'title' => 'Smile', 'smilie_text' => ":)\n:-)\n(:", 'image_url' => 'styles/default/xenforo/xenforo-smilies-sprite.png', 'sprite_mode' => 1],
            ['smilie_id' => 2, 'title' => 'Camp', 'smilie_text' => ":camp:\n[camp]", 'image_url' => 'data/smilies/camp.png'],
        );
        if (!$this->first) {
            $change = static fn (int $id, int $of, string $old, string $new, int $by, array $extra = []): array => ['change_id' => $id, 'user_id' => $of, 'old_username' => $old, 'new_username' => $new, 'change_state' => 'approved', 'change_user_id' => $by, 'change_date' => self::NOW - 800 + $id, ...$extra];
            $add('username_change', $change(1, 2, 'Miriam', 'Mira', 2), $change(2, 3, 'Jonas', 'Boss', 3, ['change_state' => 'rejected']), $change(3, 4, 'Lena Real-Name', 'Lena', 1, ['visible' => 0]));
        }
    }

    private function forums(\Closure $add): void
    {
        $node = static fn (int $id, string $title, string $type, int $parent, int $order, array $extra = []): array => ['node_id' => $id, 'title' => $title, 'node_type_id' => $type, 'parent_node_id' => $parent, 'lft' => $order, ...$extra];
        $add(
            'node',
            $node(1, 'Main', 'Category', 0, 1),
            $node(2, 'General & more', 'Forum', 1, 2, ['description' => '<b>Talk</b> about &lt;anything&gt;']),
            $node(3, 'Staff room', 'Forum', 1, 4),
            $node(4, 'Below the staff room', 'Forum', 3, 5),
            $node(5, 'Shop', 'LinkForum', 0, 10),
            $node(6, 'Market', 'Forum', 0, 12),
            $node(7, 'Help', 'Forum', 0, 14),
            $node(8, 'Ideas', 'Forum', 0, 16),
            $node(9, 'Blog', 'Forum', 0, 18),
            $node(10, 'Legal & notice', 'Page', 0, 20, ['node_name' => 'legal']),
            $node(11, 'Applications', 'Forum', 0, 22),
            $node(12, 'Unanswered', 'SearchForum', 0, 24),
        );
        $kind = fn (string $type): string => $this->first ? 'discussion' : $type;
        $add(
            'forum',
            ['node_id' => 2],
            ['node_id' => 3],
            ['node_id' => 4],
            ['node_id' => 6, 'require_prefix' => 1, 'default_sort_order' => 'post_date'],
            ['node_id' => 7, 'forum_type_id' => $kind('question')],
            ['node_id' => 8, 'forum_type_id' => $kind('suggestion'), 'type_config' => $this->stored(['allow_voting' => true, 'implemented_prefix_ids' => [4], 'closed_prefix_ids' => [5]])],
            ['node_id' => 9, 'forum_type_id' => $kind('article'), 'allow_posting' => 0],
            ['node_id' => 11, 'moderate_threads' => 1, 'moderate_replies' => 1, 'count_messages' => 0],
        );
        $add('link_forum', ['node_id' => 5, 'link_url' => 'https://shop.example/']);
        $add('page', ['node_id' => 10]);
        $add('template', ['template_id' => 1, 'title' => '_page_node.10', 'style_id' => 0, 'template' => $this->first
            ? "<xen:title>Legal</xen:title><h2>Who we are</h2>\n<p>Mira, <strong>Hamburg</strong> {xen:phrase x}</p>"
            : "<xf:title>Legal</xf:title><h2>Who we are</h2>\n<p>Mira, <strong>Hamburg</strong> {{ phrase('x') }}<xf:js src=\"a.js\" /></p>"]);

        $id = 0;
        $entry = static function (int $group, string $permission, string $value, ?int $nodeId = null) use ($add, &$id): void {
            [$of, $name] = explode('.', $permission);
            $row = ['permission_entry_id' => ++$id, 'user_group_id' => $group, 'user_id' => 0, 'permission_group_id' => $of, 'permission_id' => $name, 'permission_value' => $value];
            $nodeId === null ? $add('permission_entry', $row) : $add('permission_entry_content', $row + ['content_type' => 'node', 'content_id' => $nodeId]);
        };
        foreach ([1, 2, 5] as $group) {
            foreach (['general.view', 'general.viewNode', 'forum.viewOthers', 'forum.viewContent'] as $permission) {
                $entry($group, $permission, 'allow');
            }
        }
        foreach (['forum.postThread', 'forum.postReply', $this->first ? 'general.followModerationRules' : 'general.submitWithoutApproval'] as $permission) {
            $entry(2, $permission, 'allow');
        }
        // The staff room is private: nobody sees it but whom it names, whatever their groups see elsewhere, and what
        // is below it goes with it.
        $entry(0, 'general.viewNode', 'reset', 3);
        $entry(4, 'general.viewNode', 'content_allow', 3);
        // The market: friends of the team alone sell, and guests see only that there are threads.
        $entry(2, 'forum.postThread', 'reset', 6);
        $entry(5, 'forum.postThread', 'content_allow', 6);
        $entry(1, 'forum.viewContent', 'deny', 6);
        // Everybody sees only their own applications.
        $entry(2, 'forum.viewOthers', 'reset', 11);
        // Single members: one may sell, and one moderates the first forum.
        foreach ([[3, 6, 'postThread'], [7, 2, 'approveUnapprove']] as [$by, $nodeId, $permission]) {
            $add('permission_entry_content', ['permission_entry_id' => ++$id, 'content_type' => 'node', 'content_id' => $nodeId, 'user_group_id' => 0, 'user_id' => $by, 'permission_group_id' => 'forum', 'permission_id' => $permission, 'permission_value' => 'content_allow']);
        }

        $add(
            'thread_prefix',
            ['prefix_id' => 3, 'materialized_order' => 1, 'css_class' => $this->first ? 'prefix prefixGreen' : 'label label--green'],
            ['prefix_id' => 4, 'materialized_order' => 2, 'css_class' => 'label label--skyBlue'],
            ['prefix_id' => 5, 'materialized_order' => 3, 'css_class' => ''],
        );
        $add('forum_prefix', ['node_id' => 6, 'prefix_id' => 3], ['node_id' => 8, 'prefix_id' => 4], ['node_id' => 8, 'prefix_id' => 5]);
        if ($this->first) {
            return;
        }
        $add(
            'thread_field',
            ['field_id' => 'price', 'display_order' => 1, 'field_type' => 'textbox', 'match_type' => 'number', 'required' => 1],
            ['field_id' => 'size', 'display_order' => 2, 'field_type' => 'radio', 'field_choices' => $this->stored(['one' => 'One', 'two' => 'Two or more'])],
            ['field_id' => 'extras', 'display_order' => 3, 'field_type' => 'checkbox', 'field_choices' => $this->stored(['pegs' => 'Pegs', 'tarp' => 'Tarp', 'lamp' => 'Lamp'])],
            ['field_id' => 'since', 'display_order' => 4, 'field_type' => 'date'],
        );
        $add('forum_field', ...array_map(static fn (string $field): array => ['field_id' => $field, 'node_id' => 6], ['price', 'size', 'extras', 'since']));
    }

    private function content(\Closure $add): void
    {
        $thread = static fn (int $id, int $node, int $by, string $name, string $title, array $extra = []): array => ['thread_id' => $id, 'node_id' => $node, 'user_id' => $by, 'username' => $name, 'title' => $title, 'post_date' => self::NOW - 5000 + $id, 'last_post_date' => self::NOW - 4000, ...$extra];
        $kind = fn (string $type): array => ['discussion_type' => $this->first ? '' : $type];
        $add(
            'thread',
            $thread(1, 2, 2, 'Mira', 'Welcome & <hello>!', ['view_count' => 42, 'sticky' => 1, 'discussion_type' => 'poll']),
            $thread(2, 2, 0, 'A visitor', 'Closed', ['discussion_open' => 0]),
            $thread(3, 6, 2, 'Mira', 'My tent', ['prefix_id' => 3]),
            $thread(4, 3, 1, 'Admin', 'Plans'),
            $thread(5, 2, 6, 'Spammer', 'Cheap pills', ['discussion_state' => 'deleted']),
            $thread(6, 11, 3, 'Jonas', 'Let me in', ['discussion_state' => 'moderated']),
            $thread(7, 2, 2, 'Mira', 'Moved', ['discussion_type' => 'redirect']),
            $thread(8, 7, 2, 'Mira', 'How do I pitch it?', $kind('question')),
            $thread(9, 8, 2, 'Mira', 'A lake', ['prefix_id' => 4, ...$kind('suggestion')]),
            $thread(10, 8, 3, 'Jonas', 'No rain', ['prefix_id' => 5, ...$kind('suggestion')]),
            $thread(11, 9, 1, 'Admin', 'Season opening', $kind('article')),
        );
        $add('thread_redirect', ['thread_id' => 7, 'target_url' => 'threads/1/', 'redirect_key' => 'thread-1-2-', 'expiry_date' => 0]);
        $said = static fn (string $field, string $text): array => ['thread_id' => 3, 'field_id' => $field, 'field_value' => $text];
        $this->first || $add('thread_field_value', $said('price', '49,90'), $said('size', 'two'), $said('extras', $this->stored(['pegs' => 'pegs', 'lamp' => 'lamp'])), $said('since', '2021-02-30'));

        $post = static fn (int $id, int $threadId, int $by, string $name, string $text, array $extra = []): array => ['post_id' => $id, 'thread_id' => $threadId, 'user_id' => $by, 'username' => $name, 'message' => $text, 'post_date' => self::NOW - 4900 + $id * 10, ...$extra];
        $add(
            'post',
            $post(1, 1, 2, 'Mira', "Welcome to the [B]new[/B] board :) :camp:\n[LIST]\n[*]one\n[*]two\n[/LIST]\n[ATTACH=full]21[/ATTACH] [PLAIN][B]as it is[/B][/PLAIN] [ISPOILER]secret[/ISPOILER]\n[MEDIA=youtube]dQw4w9WgXcQ[/MEDIA]", ['attach_count' => 2, 'ip_id' => 1]),
            $post(2, 1, 3, 'Jonas', "[QUOTE=\"Mira, post: 1, member: 2\"]Welcome to the [B]new[/B] board[/QUOTE]\nThanks [USER=2]@Mira[/USER]! [ICODE]x[/ICODE]", ['edit_count' => 2, 'last_edit_date' => self::NOW - 4000, 'last_edit_user_id' => 1, 'ip_id' => 2, 'warning_message' => 'Mind your tone']),
            $post(3, 2, 0, 'A visitor', 'How do I sign up?'),
            $post(4, 1, 6, 'Spammer', 'Buy', ['message_state' => 'deleted']),
            $post(5, 3, 2, 'Mira', 'As new'),
            $post(6, 4, 1, 'Admin', 'Secret plans'),
            $post(7, 5, 6, 'Spammer', 'Pills'),
            $post(8, 6, 3, 'Jonas', 'Please'),
            $post(9, 999, 2, 'Mira', 'Its thread is gone'),
            $post(10, 8, 2, 'Mira', 'It falls down'),
            $post(11, 8, 3, 'Jonas', 'Use the pegs'),
            $post(12, 9, 2, 'Mira', 'We want one'),
            $post(13, 10, 3, 'Jonas', 'Never again'),
            $post(14, 11, 1, 'Admin', 'It begins.'),
            $post(15, 1, 99, 'Whoever left', 'Awaiting approval', ['message_state' => 'moderated']),
        );
        $add('ip', ['ip_id' => 1, 'ip' => (string) inet_pton('192.0.2.1')], ['ip_id' => 2, 'ip' => (string) inet_pton('2001:db8::2')]);
        $add('deletion_log', ['content_type' => 'post', 'content_id' => 4, 'delete_date' => self::NOW - 300, 'delete_user_id' => 3, 'delete_reason' => 'Spam'], ['content_type' => 'thread', 'content_id' => 5, 'delete_date' => self::NOW - 200, 'delete_user_id' => 1, 'delete_reason' => '']);
        $add(
            'edit_history',
            ['edit_history_id' => 1, 'content_type' => 'post', 'content_id' => 2, 'edit_user_id' => 3, 'edit_date' => self::NOW - 4500, 'old_text' => '[B]Thank[/B]'],
            ['edit_history_id' => 2, 'content_type' => 'post', 'content_id' => 2, 'edit_user_id' => 1, 'edit_date' => self::NOW - 4000, 'old_text' => 'Thanks'],
            ['edit_history_id' => 3, 'content_type' => 'conversation_message', 'content_id' => 1, 'edit_user_id' => 1, 'edit_date' => self::NOW, 'old_text' => 'No'],
        );
        $file = static fn (int $id, int $data, string $type, int $content): array => ['attachment_id' => $id, 'data_id' => $data, 'content_type' => $type, 'content_id' => $content, 'attach_date' => self::NOW - 4800, 'view_count' => 7];
        $add('attachment', $file(21, 31, 'post', 1), $file(22, 33, 'post', 1), $file(23, 32, 'conversation_message', 1));
        $add('attachment_data', ['data_id' => 31, 'user_id' => 2, 'filename' => 'tent.png', 'file_hash' => 'aaa'], ['data_id' => 33, 'user_id' => 2, 'filename' => 'gone.png', 'file_hash' => 'ccc'], ['data_id' => 32, 'user_id' => 2, 'filename' => 'notes.txt', 'file_hash' => 'bbb']);
        $add('tag', ['tag_id' => 1, 'tag' => 'camping', 'tag_url' => 'camping'], ['tag_id' => 2, 'tag' => 'first steps', 'tag_url' => 'first-steps']);
        $add('tag_content', ['tag_content_id' => 1, 'tag_id' => 2, 'content_type' => 'thread', 'content_id' => 1, 'add_user_id' => 2, 'add_date' => self::NOW], ['tag_content_id' => 2, 'tag_id' => 1, 'content_type' => 'resource', 'content_id' => 1, 'add_user_id' => 2, 'add_date' => self::NOW]);
        $add('poll', ['poll_id' => 1, 'content_type' => 'thread', 'content_id' => 1, 'question' => 'Which tent?', 'max_votes' => 2, 'close_date' => 4_000_000_000, 'change_vote' => 1, 'view_results_unvoted' => 0]);
        $add('poll_response', ['poll_response_id' => 11, 'poll_id' => 1, 'response' => 'Dome'], ['poll_response_id' => 12, 'poll_id' => 1, 'response' => 'Tunnel & tarp']);
        $vote = static fn (int $by, int $answer): array => ['user_id' => $by, 'poll_response_id' => $answer, 'poll_id' => 1, 'vote_date' => self::NOW - 4000];
        $add('poll_vote', $vote(2, 11), $vote(2, 12), $vote(3, 12), $vote(99, 11));

        $add('conversation_master', ['conversation_id' => 1, 'title' => 'Tents', 'conversation_open' => 0], ['conversation_id' => 2, 'title' => 'Left alone'], ['conversation_id' => 3, 'title' => 'Gone for all']);
        $message = static fn (int $id, int $conversation, int $by, string $name, string $text, array $extra = []): array => ['message_id' => $id, 'conversation_id' => $conversation, 'user_id' => $by, 'username' => $name, 'message' => $text, 'message_date' => self::NOW - 900 + $id, ...$extra];
        $add('conversation_message', $message(1, 1, 2, 'Mira', "Do you have [B]one[/B]? :)\n[ATTACH]23[/ATTACH]", ['attach_count' => 1, 'ip_id' => 1]), $message(2, 1, 3, 'Jonas', "[QUOTE=\"Mira, post: 1, member: 2\"]one[/QUOTE]\nTwo"), $message(3, 2, 2, 'Mira', 'Hello?'), $message(4, 3, 2, 'Mira', 'Nothing'));
        $with = static fn (int $conversation, int $by, int $read, string $state = 'active'): array => ['conversation_id' => $conversation, 'user_id' => $by, 'recipient_state' => $state, 'last_read_date' => $read];
        $add('conversation_recipient', $with(1, 2, self::NOW - 899), $with(1, 3, self::NOW), $with(1, 4, self::NOW, 'deleted_ignored'), $with(2, 2, self::NOW, 'deleted'), $with(2, 3, 0), $with(3, 2, self::NOW, 'deleted_ignored'), $with(3, 3, self::NOW, 'deleted'));
        $add('conversation_user', ['conversation_id' => 1, 'owner_user_id' => 3, 'is_starred' => 1], ['conversation_id' => 1, 'owner_user_id' => 2, 'is_starred' => 0]);
        $add('profile_post', ['profile_post_id' => 1, 'profile_user_id' => 2, 'user_id' => 3, 'username' => 'Jonas', 'post_date' => self::NOW - 800, 'message' => 'Happy [B]birthday[/B]!', 'ip_id' => 2], ['profile_post_id' => 2, 'profile_user_id' => 2, 'user_id' => 6, 'username' => 'Spammer', 'post_date' => self::NOW - 700, 'message' => 'Buy', 'message_state' => 'deleted'], ['profile_post_id' => 3, 'profile_user_id' => 7, 'user_id' => 3, 'username' => 'Jonas', 'post_date' => self::NOW - 600, 'message' => 'Between us']);
        $add('profile_post_comment', ['profile_post_comment_id' => 1, 'profile_post_id' => 1, 'message' => 'Thanks'], ['profile_post_comment_id' => 2, 'profile_post_id' => 1, 'message' => 'Buy', 'message_state' => 'deleted']);
        $add($this->first ? 'resource' : 'rm_resource', ['resource_id' => 1]);
        $add('thread_watch', ['user_id' => 2, 'thread_id' => 1, 'email_subscribe' => 1], ['user_id' => 3, 'thread_id' => 1, 'email_subscribe' => 0]);
        $add('forum_watch', ['user_id' => 2, 'node_id' => 2, 'notify_on' => 'message', 'send_alert' => 1, 'send_email' => 1], ['user_id' => 3, 'node_id' => 2, 'notify_on' => 'thread', 'send_alert' => 1, 'send_email' => 0], ['user_id' => 3, 'node_id' => 6, 'notify_on' => '', 'send_alert' => 0, 'send_email' => 0]);

        if ($this->first) {
            $add('liked_content', ['like_id' => 1, 'content_type' => 'post', 'content_id' => 1, 'like_user_id' => 3, 'like_date' => self::NOW - 300], ['like_id' => 2, 'content_type' => 'profile_post', 'content_id' => 1, 'like_user_id' => 2, 'like_date' => self::NOW]);
            return;
        }
        $add('reaction', ['reaction_id' => 1, 'reaction_score' => 1, 'emoji_shortname' => ':thumbsup:'], ['reaction_id' => 2, 'reaction_score' => 1, 'emoji_shortname' => ''], ['reaction_id' => 9, 'reaction_score' => 0, 'emoji_shortname' => '']);
        $reaction = static fn (int $id, int $kindId, string $type, int $content, int $by): array => ['reaction_content_id' => $id, 'reaction_id' => $kindId, 'content_type' => $type, 'content_id' => $content, 'reaction_user_id' => $by, 'reaction_date' => self::NOW - 300];
        $add('reaction_content', $reaction(1, 1, 'post', 1, 3), $reaction(2, 2, 'post', 1, 4), $reaction(3, 9, 'post', 2, 2), $reaction(4, 1, 'profile_post', 1, 2));
        $add('thread_question', ['thread_id' => 8, 'solution_post_id' => 11]);
        $voteFor = static fn (int $id, string $type, int $content, int $by, int $score = 1): array => ['vote_id' => $id, 'content_type' => $type, 'content_id' => $content, 'vote_user_id' => $by, 'score' => $score, 'vote_date' => self::NOW - 250];
        $add('content_vote', $voteFor(1, 'thread', 9, 3), $voteFor(2, 'thread', 9, 4), $voteFor(3, 'thread', 9, 2), $voteFor(4, 'thread', 10, 2, -1), $voteFor(5, 'post', 11, 2), $voteFor(6, 'post', 11, 3));
        $add('bookmark_item', ['bookmark_id' => 1, 'user_id' => 2, 'content_type' => 'post', 'content_id' => 11, 'bookmark_date' => self::NOW - 200, 'message' => 'For the next storm'], ['bookmark_id' => 2, 'user_id' => 2, 'content_type' => 'thread', 'content_id' => 11, 'bookmark_date' => self::NOW - 100, 'message' => '']);
        $add('featured_content', ['featured_content_id' => 1, 'content_type' => 'thread', 'content_id' => 11, 'feature_user_id' => 1, 'feature_date' => self::NOW - 50, 'snippet' => 'Come [B]along[/B]']);
    }

    private function team(\Closure $add): void
    {
        $add('user_ban', ['user_id' => 6, 'ban_user_id' => 1, 'ban_date' => self::NOW - 100, 'end_date' => 0, 'user_reason' => 'Spam & ads'], ['user_id' => 4, 'ban_user_id' => 1, 'ban_date' => self::NOW - 1000, 'end_date' => self::NOW, 'user_reason' => 'Over']);
        $add(
            'warning',
            ['warning_id' => 1, 'content_type' => 'post', 'content_id' => 2, 'user_id' => 3, 'warning_date' => self::NOW - 600, 'warning_user_id' => 1, 'title' => 'Tone', 'notes' => 'Second time', 'points' => 2, 'expiry_date' => 4_000_000_000],
            ['warning_id' => 2, 'content_type' => 'user', 'content_id' => 3, 'user_id' => 3, 'warning_date' => self::NOW - 500, 'warning_user_id' => 99, 'title' => 'Name', 'notes' => '', 'points' => 1, 'expiry_date' => self::NOW],
        );
        $report = fn (int $id, string $type, int $content, string $state, array $info): array => ['report_id' => $id, 'content_type' => $type, 'content_id' => $content, 'content_info' => $this->stored($info), 'first_report_date' => self::NOW - 400 + $id, 'report_state' => $state];
        $add('report', $report(1, 'post', 2, 'open', ['message' => 'As it [B]was[/B]', 'node_id' => 2]), $report(2, 'user', 6, 'assigned', ['username' => 'Spammer']), $report(3, 'post', 1, 'resolved', []), $report(4, 'conversation_message', 1, 'open', ['message' => 'x']));
        $comment = static fn (int $id, int $reportId, int $by, string $name, string $text, int $isReport = 1): array => ['report_comment_id' => $id, 'report_id' => $reportId, 'comment_date' => self::NOW - 390 + $id, 'user_id' => $by, 'username' => $name, 'message' => $text, 'is_report' => $isReport];
        $add('report_comment', $comment(1, 1, 2, 'Mira', 'Not <nice>'), $comment(2, 1, 99, 'Whoever left', 'Agreed'), $comment(3, 1, 1, 'Admin', 'I look at it', 0), $comment(4, 2, 2, 'Mira', 'Spam'));
        $add('user_title_ladder', ['minimum_level' => 0, 'title' => 'New member'], ['minimum_level' => 25, 'title' => 'Member']);
        $add('ban_email', ['banned_email' => '*@spam.example'], ['banned_email' => 'one@good.example']);
        $add('thread_reply_ban', ['thread_reply_ban_id' => 1, 'thread_id' => 1, 'user_id' => 4, 'ban_date' => self::NOW - 100, 'expiry_date' => null, 'reason' => 'Off topic', 'ban_user_id' => 1], ['thread_reply_ban_id' => 2, 'thread_id' => 1, 'user_id' => 6, 'ban_date' => self::NOW - 1000, 'expiry_date' => self::NOW, 'reason' => 'Over', 'ban_user_id' => 1]);
    }
}
