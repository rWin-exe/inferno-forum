<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Closure;
use Inferno\Database\Connection;

/**
 * A small forum of Invision Community 4 in SQLite, or one of IP.Board 3,
 * written for the importer's tests from what is publicly known about their
 * tables: only those and the columns the importer reads, and content that
 * exercises each of its rules. Both hold the same but for what only one of
 * them has.
 */
final class InvisionFixture
{
    public const int NOW = 1_700_000_000;
    public const string PASSWORD = 'Sparrow & "Kettle" 7!';

    /** @var array<string, string> table, as IP.Board 3 called it => its columns, as SQLite and MariaDB both take them */
    private const array TABLES = [
        'members' => "member_id INTEGER PRIMARY KEY, name VARCHAR(255), member_group_id INTEGER, email TEXT, joined INTEGER, ip_address TEXT, language INTEGER DEFAULT 1, restrict_post VARCHAR(100) DEFAULT '0', bday_day INTEGER, bday_month INTEGER, bday_year INTEGER, last_visit INTEGER, last_activity INTEGER, mod_posts VARCHAR(100) DEFAULT '0', temp_ban VARCHAR(100) DEFAULT '0', mgroup_others VARCHAR(245) DEFAULT '', members_pass_hash TEXT, members_pass_salt TEXT, pconversation_filters TEXT, members_disable_pm INTEGER DEFAULT 0",
        'groups' => 'g_id INTEGER PRIMARY KEY, g_view_board INTEGER DEFAULT 1, g_mem_info INTEGER DEFAULT 1, g_use_pm INTEGER DEFAULT 1, g_avoid_q INTEGER DEFAULT 0, prefix TEXT, suffix TEXT, g_mod_preview INTEGER DEFAULT 0, g_view_displaynamehistory INTEGER DEFAULT 1',
        'pfields_data' => "pf_id INTEGER PRIMARY KEY, pf_content TEXT, pf_type TEXT, pf_not_null INTEGER DEFAULT 0, pf_member_hide VARCHAR(32) DEFAULT '0', pf_max_input INTEGER DEFAULT 0, pf_position INTEGER, pf_group_id INTEGER DEFAULT 1, pf_admin_only INTEGER DEFAULT 0",
        'pfields_content' => 'member_id INTEGER PRIMARY KEY, field_1 TEXT, field_2 TEXT, field_3 TEXT, field_4 TEXT, field_5 TEXT, field_6 TEXT, field_7 TEXT, field_8 TEXT',
        'permission_index' => "perm_id INTEGER PRIMARY KEY, app VARCHAR(32), perm_type VARCHAR(32), perm_type_id INTEGER, perm_view TEXT, perm_2 TEXT, perm_3 TEXT, perm_4 TEXT, perm_5 TEXT, perm_6 TEXT, perm_7 TEXT",
        'forums' => "id INTEGER PRIMARY KEY, topics INTEGER DEFAULT 0, position INTEGER, password TEXT, password_override TEXT, sort_key VARCHAR(32) DEFAULT 'last_post', show_rules INTEGER DEFAULT 0, preview_posts INTEGER DEFAULT 0, inc_postcount INTEGER DEFAULT 1, parent_id INTEGER DEFAULT -1, redirect_url TEXT, redirect_on INTEGER DEFAULT 0, sub_can_post INTEGER DEFAULT 1, min_posts_post INTEGER DEFAULT 0, min_posts_view INTEGER DEFAULT 0, can_view_others INTEGER DEFAULT 1, name_seo TEXT",
        'topics' => "tid INTEGER PRIMARY KEY, title TEXT, state VARCHAR(8) DEFAULT 'open', posts INTEGER DEFAULT 0, starter_id INTEGER, start_date INTEGER, last_post INTEGER, starter_name TEXT, poll_state VARCHAR(8) DEFAULT '0', views INTEGER DEFAULT 0, forum_id INTEGER, approved INTEGER DEFAULT 1, pinned INTEGER DEFAULT 0, moved_to VARCHAR(64), topic_firstpost INTEGER DEFAULT 0, topic_open_time INTEGER DEFAULT 0, topic_close_time INTEGER DEFAULT 0, title_seo TEXT, topic_answered_pid INTEGER DEFAULT 0",
        'posts' => "pid INTEGER PRIMARY KEY, edit_time INTEGER, author_id INTEGER, author_name TEXT, ip_address VARCHAR(46) DEFAULT '', post_date INTEGER, post TEXT, queued INTEGER DEFAULT 0, topic_id INTEGER, new_topic INTEGER DEFAULT 0, edit_name TEXT, pdelete_time INTEGER DEFAULT 0",
        'polls' => 'pid INTEGER PRIMARY KEY, start_date INTEGER, choices TEXT, starter_id INTEGER, votes INTEGER, poll_question TEXT, poll_only INTEGER DEFAULT 0, poll_view_voters INTEGER DEFAULT 0',
        'voters' => "vid INTEGER PRIMARY KEY, vote_date INTEGER, member_id INTEGER, member_choices TEXT, ip_address VARCHAR(46) DEFAULT ''",
        'attachments' => "attach_id INTEGER PRIMARY KEY, attach_file TEXT, attach_location TEXT, attach_thumb_location TEXT, attach_hits INTEGER DEFAULT 0, attach_date INTEGER, attach_member_id INTEGER",
        'reputation_index' => 'id INTEGER PRIMARY KEY, member_id INTEGER, app VARCHAR(32), type VARCHAR(32), type_id INTEGER, rep_date INTEGER, rep_rating INTEGER DEFAULT 1',
        'message_topics' => "mt_id INTEGER PRIMARY KEY, mt_date INTEGER, mt_title TEXT, mt_starter_id INTEGER, mt_is_draft INTEGER DEFAULT 0, mt_is_deleted INTEGER DEFAULT 0, mt_is_system INTEGER DEFAULT 0",
        'message_posts' => "msg_id INTEGER PRIMARY KEY, msg_topic_id INTEGER, msg_date INTEGER, msg_post TEXT, msg_author_id INTEGER, msg_ip_address VARCHAR(46) DEFAULT '0'",
        'message_topic_user_map' => "map_id INTEGER PRIMARY KEY, map_user_id INTEGER, map_topic_id INTEGER, map_folder_id VARCHAR(32) DEFAULT 'myconvo', map_read_time INTEGER DEFAULT 0, map_user_active INTEGER DEFAULT 1, map_user_banned INTEGER DEFAULT 0, map_has_unread INTEGER DEFAULT 0",
        'member_status_updates' => "status_id INTEGER PRIMARY KEY, status_member_id INTEGER, status_author_id INTEGER, status_date INTEGER, status_content TEXT, status_approved INTEGER DEFAULT 1, status_author_ip VARCHAR(46) DEFAULT ''",
        'member_status_replies' => 'reply_id INTEGER PRIMARY KEY, reply_status_id INTEGER, reply_content TEXT',
        'members_warn_logs' => "wl_id INTEGER PRIMARY KEY, wl_member INTEGER, wl_moderator INTEGER, wl_date INTEGER, wl_reason INTEGER, wl_points INTEGER, wl_note_member TEXT, wl_note_mods TEXT, wl_content_app VARCHAR(32), wl_content_id1 VARCHAR(32), wl_content_id2 VARCHAR(32), wl_expire_date INTEGER",
        'ignored_users' => 'ignore_id INTEGER PRIMARY KEY, ignore_owner_id INTEGER, ignore_ignore_id INTEGER, ignore_messages INTEGER DEFAULT 0, ignore_topics INTEGER DEFAULT 0, ignore_signatures INTEGER DEFAULT 0',
        'banfilters' => 'ban_id INTEGER PRIMARY KEY, ban_type VARCHAR(10), ban_content TEXT',
        'validating' => 'vid VARCHAR(32) PRIMARY KEY, member_id INTEGER, lost_pass INTEGER DEFAULT 0, new_reg INTEGER DEFAULT 0, user_verified INTEGER DEFAULT 0',
        'emoticons' => "id INTEGER PRIMARY KEY, typed TEXT, image TEXT, emo_set VARCHAR(64) DEFAULT 'default'",
        'topic_mmod' => "mm_id INTEGER PRIMARY KEY, mm_enabled INTEGER DEFAULT 1, topic_state VARCHAR(10) DEFAULT 'leave', topic_pin VARCHAR(10) DEFAULT 'leave', topic_move INTEGER DEFAULT 0, topic_title_st TEXT, topic_title_end TEXT, topic_reply INTEGER DEFAULT 0, topic_reply_content TEXT, mm_forums TEXT, topic_approve INTEGER DEFAULT 0",
        'core_tags' => "tag_id INTEGER PRIMARY KEY, tag_meta_app VARCHAR(200), tag_meta_area VARCHAR(200), tag_meta_id INTEGER, tag_meta_parent_id INTEGER, tag_member_id INTEGER, tag_added INTEGER, tag_prefix INTEGER DEFAULT 0, tag_text VARCHAR(255)",
        'core_soft_delete_log' => 'sdl_id INTEGER PRIMARY KEY, sdl_obj_id INTEGER, sdl_obj_key VARCHAR(128), sdl_obj_member_id INTEGER, sdl_obj_date INTEGER, sdl_obj_reason TEXT',
        'core_sys_conf_settings' => 'conf_id INTEGER PRIMARY KEY, conf_key VARCHAR(250), conf_value TEXT, conf_default TEXT',
        'core_applications' => 'app_id INTEGER PRIMARY KEY, app_directory VARCHAR(250), app_version VARCHAR(255)',
    ];

    /** Columns only version 4 has, by the same names of tables. */
    private const array LATER = [
        'members' => "timezone TEXT, members_seo_name TEXT, member_title TEXT, member_posts INTEGER DEFAULT 0, signature TEXT, pp_main_photo TEXT, pp_photo_type VARCHAR(20), pp_setting_count_comments INTEGER DEFAULT 1",
        'pfields_data' => "pf_multiple INTEGER DEFAULT 0, pf_topic_hide VARCHAR(32) DEFAULT 'hide'",
        'forums' => 'club_id INTEGER',
        'topics' => 'featured INTEGER DEFAULT 0, question_rating INTEGER, is_anon INTEGER DEFAULT 0, is_future_entry INTEGER DEFAULT 0, publish_date INTEGER DEFAULT 0',
        'polls' => 'poll_closed INTEGER DEFAULT 0, poll_close_date INTEGER DEFAULT -1',
        'voters' => 'poll INTEGER',
        'reputation_index' => 'reaction INTEGER DEFAULT 0',
    ];

    /** And only IP.Board 3. */
    private const array EARLIER = [
        'members' => "members_display_name TEXT, title TEXT, time_offset TEXT, member_banned INTEGER DEFAULT 0, org_perm_id VARCHAR(255) DEFAULT ''",
        'groups' => 'g_title TEXT, g_perm_id VARCHAR(255), g_access_cp INTEGER DEFAULT 0, g_is_supmod INTEGER DEFAULT 0, g_other_topics INTEGER DEFAULT 1, g_post_new_topics INTEGER DEFAULT 1, g_reply_other_topics INTEGER DEFAULT 1',
        'pfields_data' => 'pf_title TEXT, pf_desc TEXT, pf_key TEXT',
        'forums' => 'name TEXT, description TEXT, rules_title TEXT, rules_text TEXT',
        'topics' => 'tdelete_time INTEGER DEFAULT 0',
        'polls' => 'tid INTEGER',
        'voters' => 'tid INTEGER',
        'attachments' => 'attach_rel_module VARCHAR(100), attach_rel_id INTEGER',
        'topic_mmod' => 'mm_title TEXT',
    ];

    /** Tables only version 4 has. */
    private const array TABLES_4 = [
        'core_sys_lang' => 'lang_id INTEGER PRIMARY KEY, lang_short VARCHAR(100), lang_title TEXT, lang_default INTEGER DEFAULT 0',
        'core_sys_lang_words' => 'word_id INTEGER PRIMARY KEY, lang_id INTEGER, word_app VARCHAR(255), word_key VARCHAR(250), word_default TEXT, word_custom TEXT',
        'core_admin_permission_rows' => "row_id INTEGER, row_id_type VARCHAR(13), row_perm_cache TEXT",
        'core_moderators' => 'type VARCHAR(1), id INTEGER, perms TEXT',
        'core_clubs' => "id INTEGER PRIMARY KEY, name TEXT, created INTEGER, owner INTEGER, type VARCHAR(8), about TEXT, approved INTEGER DEFAULT 1",
        'core_clubs_memberships' => "club_id INTEGER, member_id INTEGER, joined INTEGER, status VARCHAR(25), PRIMARY KEY (club_id, member_id)",
        'core_member_history' => 'log_id INTEGER PRIMARY KEY, log_app VARCHAR(250), log_member INTEGER, log_by INTEGER, log_type VARCHAR(32), log_data TEXT, log_date DECIMAL(12, 2)',
        'core_login_methods' => 'login_id INTEGER PRIMARY KEY, login_classname TEXT',
        'core_login_links' => 'token_login_method INTEGER, token_member INTEGER, token_identifier TEXT, token_linked INTEGER, PRIMARY KEY (token_login_method, token_member)',
        'core_referrals' => 'member_id INTEGER, referred_by INTEGER',
        'core_follow' => "follow_id VARCHAR(32) PRIMARY KEY, follow_app VARCHAR(150), follow_area VARCHAR(200), follow_rel_id INTEGER, follow_member_id INTEGER, follow_added INTEGER, follow_notify_freq VARCHAR(20)",
        'core_attachments_map' => 'attachment_id INTEGER, location_key VARCHAR(255), id1 INTEGER, id2 INTEGER',
        'core_file_storage' => 'id INTEGER PRIMARY KEY, method VARCHAR(128), configuration TEXT',
        'core_anonymous_posts' => 'anonymous_member_id INTEGER, anonymous_object_class VARCHAR(100), anonymous_object_id INTEGER',
        'core_deletion_log' => 'dellog_id INTEGER PRIMARY KEY, dellog_content_class VARCHAR(255), dellog_content_id INTEGER, dellog_deleted_by INTEGER, dellog_deleted_date INTEGER',
        'core_edit_history' => 'id INTEGER PRIMARY KEY, class VARCHAR(255), comment_id INTEGER, member INTEGER, time INTEGER, old TEXT, new TEXT, public INTEGER DEFAULT 1, reason TEXT',
        'core_reactions' => 'reaction_id INTEGER PRIMARY KEY, reaction_value INTEGER, reaction_icon TEXT',
        'core_rc_index' => "id INTEGER PRIMARY KEY, class VARCHAR(255), content_id INTEGER, status VARCHAR(1), first_report_by INTEGER, first_report_date INTEGER",
        'core_rc_reports' => 'id INTEGER PRIMARY KEY, rid INTEGER, report TEXT, report_by INTEGER, date_reported INTEGER, guest_name TEXT',
        'core_member_ranks' => 'id INTEGER PRIMARY KEY, posts INTEGER, title TEXT',
        'core_content_featured' => 'feature_id INTEGER PRIMARY KEY, feature_content_id INTEGER, feature_content_class VARCHAR(50), feature_date INTEGER',
        'forums_archive_posts' => "archive_id INTEGER PRIMARY KEY, archive_author_id INTEGER, archive_author_name TEXT, archive_ip_address VARCHAR(46) DEFAULT '', archive_content_date INTEGER, archive_content TEXT, archive_queued INTEGER DEFAULT 0, archive_topic_id INTEGER, archive_edit_time INTEGER DEFAULT 0, archive_edit_name TEXT",
        'forums_answer_ratings' => 'id INTEGER PRIMARY KEY, post INTEGER, member INTEGER, rating INTEGER, date INTEGER, topic INTEGER',
        'forums_question_ratings' => 'id INTEGER PRIMARY KEY, topic INTEGER, member INTEGER, rating INTEGER, date INTEGER',
        'gallery_images' => 'image_id INTEGER PRIMARY KEY',
    ];

    /** And only IP.Board 3. */
    private const array TABLES_3 = [
        'profile_portal' => "pp_member_id INTEGER PRIMARY KEY, signature TEXT, pp_main_photo TEXT, pp_photo_type VARCHAR(20), avatar_location TEXT, avatar_type TEXT, pp_about_me TEXT, pp_setting_count_comments INTEGER DEFAULT 1",
        'forum_perms' => 'perm_id INTEGER PRIMARY KEY, perm_name TEXT',
        'admin_permission_rows' => 'row_id INTEGER, row_id_type VARCHAR(13), row_perm_cache TEXT',
        'moderators' => 'mid INTEGER PRIMARY KEY, forum_id TEXT, member_id INTEGER, is_group INTEGER DEFAULT 0, group_id INTEGER DEFAULT 0',
        'dnames_change' => 'dname_id INTEGER PRIMARY KEY, dname_member_id INTEGER, dname_date INTEGER, dname_previous TEXT, dname_current TEXT',
        'members_warn_reasons' => 'wr_id INTEGER PRIMARY KEY, wr_name TEXT',
        'core_like' => "like_id VARCHAR(32) PRIMARY KEY, like_app VARCHAR(150), like_area VARCHAR(200), like_rel_id INTEGER, like_member_id INTEGER, like_added INTEGER, like_notify_freq VARCHAR(20)",
        'titles' => 'id INTEGER PRIMARY KEY, posts INTEGER, title TEXT, pips TEXT',
        'rc_reports_index' => 'id INTEGER PRIMARY KEY, status INTEGER',
    ];

    /** Tables of version 4 that are not the core's. */
    private const array OTHERS = ['forums' => 'forums_forums', 'topics' => 'forums_topics', 'posts' => 'forums_posts', 'topic_mmod' => 'forums_topic_mmod'];

    private int $words = 0;

    private function __construct(public readonly string $directory, public readonly bool $first)
    {
    }

    /** @param bool $first whether it is one of IP.Board 3 */
    public static function create(bool $first = false): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-invision-' . bin2hex(random_bytes(6)), $first);
        foreach (['board/uploads/monthly_2023_10', 'board/uploads/emoticons', 'board/uploads/profile', 'board/public/style_emoticons/default', 'target'] as $directory) {
            mkdir($fixture->directory . '/' . $directory, 0o777, true);
        }
        $image = imagecreatetruecolor(64, 64);
        imagejpeg($image, $fixture->directory . '/board/uploads/profile/photo-2.jpg');
        imagepng($image, $fixture->directory . '/board/' . ($first ? 'public/style_emoticons/default/camp.png' : 'uploads/emoticons/camp.png'));
        imagepng($image, $fixture->directory . '/board/uploads/monthly_2023_10/tent.png.0a1b');
        file_put_contents($fixture->directory . '/board/uploads/monthly_2023_10/plan.txt', "Notes\n");
        file_put_contents($fixture->directory . '/board/conf_global.php', $first
            ? "<?php\n\$INFO['board_url'] = 'https://old.example/forum';\n\$INFO['sql_pass'] = 'secret';\n"
            : "<?php\n\n\$INFO = array (\n  'sql_pass' => 'secret',\n  'board_url' => 'https://old.example/forum/',\n);");
        $fixture->write($fixture->connection());
        return $fixture;
    }

    public function name(string $table): string
    {
        return 'ibf_' . ($this->first || str_starts_with($table, 'core_') || str_starts_with($table, 'forums_') || $table === 'gallery_images' ? $table : (self::OTHERS[$table] ?? "core_{$table}"));
    }

    /** @return array<string, string> table => its columns */
    private function tables(): array
    {
        $tables = [];
        foreach (self::TABLES as $table => $columns) {
            $more = ($this->first ? self::EARLIER : self::LATER)[$table] ?? '';
            $tables[$this->name($table)] = $columns . ($more !== '' ? ", {$more}" : '');
        }
        foreach ($this->first ? self::TABLES_3 : self::TABLES_4 as $table => $columns) {
            $tables["ibf_{$table}"] = $columns;
        }
        return $tables;
    }

    /** The tables, in SQLite or MariaDB. */
    public function write(Connection $db): void
    {
        foreach ($this->tables() as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $add = function (string $table, array ...$rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert($this->name($table), $row, idColumn: null);
            }
        };
        $this->words = 0;
        $this->people($add);
        $this->first ? $this->peopleOfThree($add) : $this->peopleOfFour($add);
        $this->forums($add);
        $this->content($add);
        $this->first ? $this->contentOfThree($add) : $this->contentOfFour($add);
        $this->team($add);
    }

    /** Removes the forum's tables from a database it shares. */
    public function drop(Connection $db): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $db->execute("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function databasePath(): string
    {
        return $this->directory . '/invision.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-invision-') || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * A word of version 4's languages.
     *
     * @param Closure(string, array<string, mixed>...): void $add
     */
    private function word(Closure $add, string $key, string $text, string $custom = '', int $language = 1): void
    {
        $add('core_sys_lang_words', ['word_id' => ++$this->words, 'lang_id' => $language, 'word_app' => 'core', 'word_key' => $key, 'word_default' => $text, 'word_custom' => $custom]);
    }

    /** A list as this version stores it. */
    private function stored(mixed $value): string
    {
        return $this->first ? serialize($value) : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function people(Closure $add): void
    {
        $add('core_applications', ['app_id' => 1, 'app_directory' => 'core', 'app_version' => $this->first ? '3.4.9' : '4.7.20']);
        foreach (['guest_group' => '2', 'member_group' => '3', 'auth_group' => '1', 'banned_group' => '', 'profile_birthday_type' => 'public'] as $key => $value) {
            $add('core_sys_conf_settings', ['conf_id' => crc32($key) % 100_000, 'conf_key' => $key, 'conf_value' => $value, 'conf_default' => $key === 'banned_group' ? '5' : '']);
        }
        // 8 was a reader who may do less than members, 7 friends of the team.
        $groups = [1 => 'Validating', 2 => 'Guests', 3 => 'Members', 4 => 'Administrators', 5 => 'Banned', 6 => 'Moderators', 7 => 'Friends &amp; family', 8 => 'Readers', 9 => 'Editors'];
        foreach ($groups as $id => $title) {
            $add('groups', [
                'g_id' => $id, 'g_view_board' => $id === 5 ? 0 : 1, 'g_avoid_q' => $id === 7 ? 1 : 0, 'prefix' => $id === 7 ? '<span style="color:#cc0000;font-weight:bold">' : '', 'suffix' => $id === 7 ? '</span>' : '',
            ] + ($this->first ? ['g_title' => $title, 'g_perm_id' => (string) ($id + 10), 'g_access_cp' => in_array($id, [4, 9], true) ? 1 : 0, 'g_is_supmod' => $id === 6 ? 1 : 0] : []));
            if (!$this->first) {
                $this->word($add, "core_group_{$id}", $title);
                $this->word($add, "core_group_{$id}", "Gruppe {$id}", language: 2);
            }
        }
        $old = md5(md5('s&lt') . md5('Sparrow &amp; &quot;Kettle&quot; 7&#33;'));
        $later = self::NOW + 86_400 * 1200;
        $people = [
            1 => ['Ada', 4, ''],
            2 => ['Mira', 3, ',7,'],
            3 => ['Björn', 3, ''],
            4 => ['Troll', 3, ''],
            5 => ['Rita', 8, ''],
            6 => ['Moe', 6, ''],
            7 => ['Eddie', 9, ''],
            8 => ['New one', $this->first ? 1 : 3, ''],
            9 => ['Waiting', $this->first ? 1 : 3, ''],
            10 => ['Late', 3, ''],
            11 => ['Barred', 5, ''],
        ];
        // Somebody who never got further than that.
        $add('members', ['member_id' => 90, 'name' => '', 'email' => 'half@old.example', 'member_group_id' => 3, 'joined' => self::NOW, 'last_visit' => 0, 'last_activity' => 0]);
        foreach ($people as $id => [$name, $group, $others]) {
            $add('members', [
                'member_id' => $id, 'name' => $this->first ? strtolower($name) . $id : $name, 'member_group_id' => $group, 'mgroup_others' => $others, 'email' => "member{$id}@old.example", 'joined' => self::NOW - 100_000 + $id, 'ip_address' => '192.0.2.1',
                'language' => $id === 3 ? 2 : 1, 'bday_day' => $id === 2 ? 14 : 0, 'bday_month' => $id === 2 ? 7 : 0, 'bday_year' => $id === 2 ? 1990 : 0, 'last_visit' => self::NOW - 600, 'last_activity' => self::NOW - 500,
                'members_pass_hash' => $id === 2 ? $old : ($id === 3 ? password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]) : ''), 'members_pass_salt' => $id === 2 ? 's&lt' : '',
                'temp_ban' => match ($id) {
                    4 => $this->first ? '0' : '-1',
                    10 => $this->first ? self::NOW . ":{$later}:30:d" : (string) $later,
                    default => '0',
                },
                'mod_posts' => $id === 5 ? ($this->first ? '1' : '-1') : '0', 'restrict_post' => $id === 6 ? '1600000000' : '0', 'members_disable_pm' => $id === 3 ? 1 : 0,
                'pconversation_filters' => $id !== 2 ? null : ($this->first ? serialize(['myconvo' => ['id' => 'myconvo', 'real' => 'My conversations', 'count' => 2], 'dir_1' => ['id' => 'dir_1', 'real' => 'Trips', 'count' => 1]]) : '{"dir_1":"Trips"}'),
            ] + ($this->first
                ? ['members_display_name' => $name, 'title' => $id === 2 ? 'Camper &amp; cook' : '', 'time_offset' => '1', 'member_banned' => $id === 4 ? 1 : 0]
                : [
                    'timezone' => 'Europe/Berlin', 'member_title' => $id === 2 ? 'Camper & cook' : '', 'signature' => $id === 2 ? '<p>See <strong>you</strong></p>' : '', 'pp_main_photo' => $id === 2 ? 'profile/photo-2.jpg' : ($id === 3 ? 'letter/b.png' : ''),
                    'pp_photo_type' => $id === 2 ? 'custom' : ($id === 3 ? 'letter' : 'none'), 'pp_setting_count_comments' => $id === 3 ? 0 : 1,
                ]));
        }
        if ($this->first) {
            // One whose permissions were not those of their group.
            $add('members', ['member_id' => 12, 'name' => 'quiet12', 'members_display_name' => 'Quiet', 'member_group_id' => 3, 'mgroup_others' => ',7,', 'email' => 'member12@old.example', 'joined' => self::NOW - 90_000, 'last_visit' => 0, 'last_activity' => self::NOW - 900, 'org_perm_id' => '20', 'members_pass_hash' => '', 'members_pass_salt' => '']);
        }
        $add('validating', ['vid' => 'a', 'member_id' => 8, 'new_reg' => 1], ['vid' => 'b', 'member_id' => 9, 'new_reg' => 1, 'user_verified' => 1], ['vid' => 'c', 'member_id' => 3, 'lost_pass' => 1]);
        $add('ignored_users', ['ignore_id' => 1, 'ignore_owner_id' => 2, 'ignore_ignore_id' => 4, 'ignore_topics' => 1], ['ignore_id' => 2, 'ignore_owner_id' => 3, 'ignore_ignore_id' => 5, 'ignore_signatures' => 1]);
        $add('emoticons', ['id' => 1, 'typed' => ':)', 'image' => $this->first ? 'smile.png' : 'emoticons/smile.png'], ['id' => 2, 'typed' => ':camp:', 'image' => $this->first ? 'camp.png' : 'emoticons/camp.png']);
        $fields = [1 => ['Location', 'Text', 'location'], 2 => ['Website URL', 'Url', 'website'], 3 => ['Tent', $this->first ? 'drop' : 'Select', 'tent'], 4 => ['Notes', $this->first ? 'textarea' : 'Editor', 'notes'], 5 => ['Team only', 'Text', 'secret'], 6 => ['Skype', 'Text', 'skype'], 7 => ['Born', 'Date', 'born']] + ($this->first ? [] : [8 => ['About Me', 'Editor', '']]);
        foreach ($fields as $id => [$name, $type, $key]) {
            $add('pfields_data', [
                'pf_id' => $id, 'pf_type' => $type, 'pf_position' => $id, 'pf_content' => $id === 3 ? ($this->first ? 'd=Dome|t=Tunnel &amp; more' : '["Dome","Tunnel &amp; more"]') : '', 'pf_not_null' => $id === 3 ? 1 : 0,
                'pf_member_hide' => $id === 5 ? ($this->first ? '1' : 'staff') : ($this->first ? '0' : 'all'),
            ] + ($this->first ? ['pf_title' => $name, 'pf_desc' => $id === 3 ? 'What do you sleep in?' : '', 'pf_key' => $key] : ['pf_topic_hide' => $id === 3 ? 'all' : 'hide']));
            if (!$this->first) {
                $this->word($add, "core_pfield_{$id}", $name);
            }
        }
        if (!$this->first) {
            $this->word($add, 'core_pfield_3_desc', 'What do you sleep in?');
        }
        $add('pfields_content', ['member_id' => 2, 'field_1' => 'Lake &amp; hills', 'field_2' => 'http://mira.example/', 'field_3' => $this->first ? 't' : 'Tunnel & more', 'field_4' => $this->first ? 'Two<br />lines' : '<p>Two</p><p>lines</p>', 'field_5' => 'Pays late', 'field_6' => 'mira.s', 'field_7' => '486864000', 'field_8' => '<p>I <b>camp</b>.</p>']);
        $add('banfilters', ['ban_id' => 1, 'ban_type' => 'name', 'ban_content' => 'Boss'], ['ban_id' => 2, 'ban_type' => 'email', 'ban_content' => '*@spam.example'], ['ban_id' => 3, 'ban_type' => 'ip', 'ban_content' => '192.0.2.9']);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function peopleOfFour(Closure $add): void
    {
        $add('core_sys_lang', ['lang_id' => 1, 'lang_short' => 'en_US', 'lang_title' => 'English', 'lang_default' => 1], ['lang_id' => 2, 'lang_short' => 'de_DE.UTF-8', 'lang_title' => 'Deutsch', 'lang_default' => 0]);
        $add('core_admin_permission_rows', ['row_id' => 4, 'row_id_type' => 'group', 'row_perm_cache' => '*'], ['row_id' => 7, 'row_id_type' => 'member', 'row_perm_cache' => '{"applications":{"forums":"*"}}']);
        $add('core_moderators', ['type' => 'g', 'id' => 6, 'perms' => '*'], ['type' => 'm', 'id' => 3, 'perms' => '{"forums":[2]}']);
        $add('core_clubs', ['id' => 1, 'name' => 'Lake club', 'created' => self::NOW, 'owner' => 2, 'type' => 'closed', 'about' => '<p>For the <b>lake</b></p>'], ['id' => 2, 'name' => 'Not yet', 'created' => self::NOW, 'owner' => 3, 'type' => 'open', 'about' => '', 'approved' => 0]);
        $add('core_clubs_memberships', ['club_id' => 1, 'member_id' => 2, 'joined' => self::NOW, 'status' => 'leader'], ['club_id' => 1, 'member_id' => 3, 'joined' => self::NOW, 'status' => 'member'], ['club_id' => 1, 'member_id' => 10, 'joined' => self::NOW, 'status' => 'requested'], ['club_id' => 1, 'member_id' => 6, 'joined' => self::NOW, 'status' => 'invited'], ['club_id' => 1, 'member_id' => 4, 'joined' => self::NOW, 'status' => 'banned']);
        $add('core_member_history', ['log_id' => 1, 'log_app' => 'core', 'log_member' => 2, 'log_by' => 2, 'log_type' => 'display_name', 'log_data' => '{"old":"Miriam","new":"Mira"}', 'log_date' => self::NOW - 40.5], ['log_id' => 2, 'log_app' => 'core', 'log_member' => 2, 'log_by' => 2, 'log_type' => 'email_change', 'log_data' => '{"old":"a@old.example","new":"b@old.example"}', 'log_date' => self::NOW - 30]);
        $add('core_login_methods', ['login_id' => 1, 'login_classname' => 'IPS\\Login\\Handler\\Standard'], ['login_id' => 2, 'login_classname' => 'IPS\\Login\\Handler\\OAuth2\\Google'], ['login_id' => 3, 'login_classname' => 'IPS\\Login\\Handler\\OAuth2\\Facebook']);
        $add('core_login_links', ['token_login_method' => 2, 'token_member' => 2, 'token_identifier' => '10293847', 'token_linked' => 1], ['token_login_method' => 3, 'token_member' => 3, 'token_identifier' => '555', 'token_linked' => 1], ['token_login_method' => 2, 'token_member' => 4, 'token_identifier' => '999', 'token_linked' => 0]);
        $add('core_referrals', ['member_id' => 3, 'referred_by' => 2]);
        $add('core_member_ranks', ['id' => 1, 'posts' => 0, 'title' => 'Newbie'], ['id' => 2, 'posts' => 30, 'title' => 'Regular']);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function peopleOfThree(Closure $add): void
    {
        foreach ([11 => 'Validating set', 12 => 'Guest set', 13 => 'Member set', 14 => 'Admin set', 15 => 'Banned set', 16 => 'Moderator set', 17 => 'Friends set', 18 => 'Reader set', 19 => 'Editor set', 20 => 'Quarantine'] as $id => $name) {
            $add('forum_perms', ['perm_id' => $id, 'perm_name' => $name]);
        }
        $add('admin_permission_rows', ['row_id' => 9, 'row_id_type' => 'group', 'row_perm_cache' => 'a:0:{}']);
        $add('moderators', ['mid' => 1, 'forum_id' => ',2,', 'member_id' => 3]);
        foreach (range(1, 11) as $id) {
            $add('profile_portal', ['pp_member_id' => $id, 'signature' => $id === 2 ? 'See [b]you[/b]' : '', 'pp_main_photo' => $id === 2 ? 'profile/photo-2.jpg' : '', 'pp_photo_type' => $id === 2 ? 'custom' : 'none', 'pp_about_me' => $id === 2 ? 'I <b>camp</b>.' : '', 'avatar_type' => '', 'avatar_location' => '', 'pp_setting_count_comments' => $id === 3 ? 0 : 5]);
        }
        $add('dnames_change', ['dname_id' => 1, 'dname_member_id' => 2, 'dname_date' => self::NOW - 40, 'dname_previous' => 'Miriam', 'dname_current' => 'Mira']);
        $add('titles', ['id' => 1, 'posts' => 0, 'title' => 'Newbie', 'pips' => '1'], ['id' => 2, 'posts' => 30, 'title' => 'Regular', 'pips' => '2']);
    }

    /**
     * A list of groups as this version writes it: by their numbers, or by
     * those of the permissions they have.
     *
     * @param list<int> $groups
     */
    private function who(array $groups): string
    {
        return ',' . implode(',', array_map(fn (int $group): int => $this->first ? $group + 10 : $group, $groups)) . ',';
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function forums(Closure $add): void
    {
        $all = [2, 3, 4, 6, 7, 8, 9];
        $members = [3, 4, 6, 7, 9];
        $forums = [
            1 => ['Main &amp; more', '*', '*', [], [], ['sub_can_post' => 0, 'position' => 1]],
            2 => ['General', $all, $all, $members, $members, ['parent_id' => 1, 'position' => 1, 'sort_key' => 'start_date', 'show_rules' => 2]],
            // Members answer what the team begins.
            3 => ['News', $all, $all, [4, 6], $members, ['parent_id' => 1, 'position' => 2, 'inc_postcount' => 0, 'preview_posts' => 3]],
            4 => ['Team', [4, 6], [4, 6], [4, 6], [4, 6], ['parent_id' => 1, 'position' => 3]],
            5 => ['Shop', '*', '*', [], [], ['redirect_on' => 1, 'redirect_url' => 'https://shop.example/', 'position' => 2]],
            6 => ['Applications', $members, $members, $members, $members, ['can_view_others' => 0, 'position' => 3]],
            7 => ['Behind a password', $all, $all, $members, $members, ['password' => 'x', 'password_override' => '7', 'position' => 4]],
            8 => ['Questions', $all, $all, $members, $members, ['preview_posts' => 2, 'position' => 5]],
            9 => ['Old hands', $members, $members, $members, $members, ['min_posts_view' => 50, 'position' => 6]],
        ];
        foreach ($forums as $id => [$name, $view, $read, $start, $reply, $more]) {
            $lists = array_map(fn (array|string $who): string => is_string($who) ? $who : ($who === [] ? '' : $this->who($who)), [$view, $read, $start, $reply]);
            $add('forums', ['id' => $id, 'name_seo' => strtolower($name)] + $more + ($this->first ? ['name' => $name, 'description' => $id === 2 ? 'All &amp; <b>nothing</b>' : '', 'rules_title' => $id === 2 ? 'Be kind' : '', 'rules_text' => $id === 2 ? 'No [b]spam[/b]' : ''] : []));
            $add('permission_index', ['perm_id' => $id, 'app' => 'forums', 'perm_type' => 'forum', 'perm_type_id' => $id, 'perm_view' => $lists[0], 'perm_2' => $lists[1], $this->first ? 'perm_4' : 'perm_3' => $lists[2], $this->first ? 'perm_3' : 'perm_4' => $lists[3]]);
            if (!$this->first) {
                $this->word($add, "forums_forum_{$id}", 'unnamed', $name);
                $this->word($add, "forums_forum_{$id}", "Forum {$id} auf Deutsch", language: 2);
            }
        }
        if (!$this->first) {
            foreach (['forums_forum_2_desc' => '<p>All &amp; <b>nothing</b></p>', 'forums_forum_2_rulestitle' => 'Be kind', 'forums_forum_2_rules' => '<p>No <strong>spam</strong></p>', 'forums_forum_10' => 'Boats'] as $key => $text) {
                $this->word($add, $key, $text);
            }
            // Everybody sees that it is there, which a closed club does not mean.
            $add('forums', ['id' => 10, 'name_seo' => 'boats', 'club_id' => 1, 'position' => 7]);
            $add('permission_index', ['perm_id' => 10, 'app' => 'forums', 'perm_type' => 'forum', 'perm_type_id' => 10, 'perm_view' => '*', 'perm_2' => 'c1,cm', 'perm_3' => 'c1,cm', 'perm_4' => 'c1,cm']);
        }
        // The same number of another application's.
        $add('permission_index', ['perm_id' => 90, 'app' => 'gallery', 'perm_type' => 'category', 'perm_type_id' => 4, 'perm_view' => '*', 'perm_2' => '*']);
        $add('topic_mmod', ['mm_id' => 1, 'topic_state' => 'close', 'topic_pin' => 'unpin', 'topic_reply' => 1, 'topic_reply_content' => $this->first ? 'Done [b]here[/b]' : '<p>Done <strong>here</strong></p>', 'mm_forums' => '2,3'] + ($this->first ? ['mm_title' => 'Finish'] : []));
        $add('topic_mmod', ['mm_id' => 2, 'topic_state' => 'close', 'topic_title_end' => '[Closed]', 'mm_forums' => '*'] + ($this->first ? ['mm_title' => 'Mark'] : []));
        if (!$this->first) {
            $this->word($add, 'forums_mmod_1', 'Finish');
            $this->word($add, 'forums_mmod_2', 'Mark');
        }
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function content(Closure $add): void
    {
        $now = self::NOW;
        $topics = [
            1 => ['Welcome &amp; hello', 2, 2, 'Mira', 1000, ['pinned' => 1, 'views' => 42, 'poll_state' => $this->first ? 'open' : '5']],
            2 => ['A closed one', 2, 0, 'A visitor', 900, ['state' => 'closed', 'topic_open_time' => $now + 86_400 * 1209]],
            3 => ['Hidden', 2, 4, 'Troll', 800, ['approved' => -1]],
            4 => ['Waits', 2, 3, 'Björn', 700, ['approved' => 0]],
            5 => ['Moved away', 3, 2, 'Mira', 1000, ['state' => 'link', 'moved_to' => '1&2']],
            6 => ['How do I pitch it?', 8, 3, 'Björn', 600, ['topic_answered_pid' => 12]],
            7 => ['Closes soon', 2, 2, 'Mira', 500, ['topic_close_time' => $now + 86_400 * 1207]],
            8 => ['Let me in', 6, 3, 'Björn', 400, []],
        ];
        foreach ($topics as $id => [$title, $forum, $starter, $name, $ago, $more]) {
            $add('topics', ['tid' => $id, 'title' => $title, 'forum_id' => $forum, 'starter_id' => $starter, 'starter_name' => $name, 'start_date' => $now - $ago, 'last_post' => $now - $ago] + $more);
        }
        $first = $this->first
            ? "Welcome to the <strong class='bbc'>new</strong> board <img src='https://old.example/forum/public/style_emoticons/default/smile.png' class='bbc_emoticon' alt=':)' /> :camp:<br /><br />[list][*]one[*]two[/list][attachment=21:tent.png]<br />[media]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/media]"
            : '<p>Welcome to the <strong>new</strong> board <img alt=":)" data-emoticon="" src="<fileStore.core_Emoticons>/emoticons/smile.png" title=":)" width="20"> <img alt=":camp:" data-emoticon="" src="<fileStore.core_Emoticons>/emoticons/camp.png" title=":camp:"></p><ul><li>one</li><li>two</li></ul><p><a class="ipsAttachLink ipsAttachLink_image" data-fileid="21" href="<fileStore.core_Attachment>/monthly_2023_10/tent.png.0a1b"><img class="ipsImage" data-fileid="21" src="<fileStore.core_Attachment>/monthly_2023_10/tent.thumb.png.0a1c" alt="tent.png"></a></p><div class="ipsEmbeddedVideo"><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ?feature=oembed"></iframe></div>';
        $quote = $this->first
            ? "[quote name='Mira' post='1' timestamp='1699999000']Welcome[/quote]Thank you, see [topic='6']the question[/topic]"
            : '<blockquote class="ipsQuote" data-ipsquote="" data-ipsquote-contentapp="forums" data-ipsquote-contentcommentid="1" data-ipsquote-contentid="1" data-ipsquote-username="Mira"><div class="ipsQuote_citation">Mira said:</div><div class="ipsQuote_contents"><p>Welcome</p></div></blockquote><p>Thank you, <a data-mentionid="2" href="<___base_url___>/profile/2-mira/">@Mira</a>, see <a href="<___base_url___>/topic/6-how/">the question</a></p>';
        $text = fn (string $words): string => $this->first ? $words : "<p>{$words}</p>";
        $posts = [
            1 => [1, 2, 'Mira', $first, 1000, ['new_topic' => 1, 'edit_time' => $now - 950, 'edit_name' => 'Ada', 'ip_address' => '192.0.2.7']],
            2 => [1, 3, 'Björn', $quote, 990, []],
            3 => [1, 5, 'Rita', $text('May I?'), 980, ['queued' => 1]],
            4 => [1, 4, 'Troll', $text('Buy'), 970, ['queued' => $this->first ? 2 : -1]],
            5 => [1, 0, 'Passer-by', $text('Nice'), 960, []],
            6 => [2, 0, 'A visitor', $text('Closed'), 900, ['new_topic' => 1]],
            7 => [3, 4, 'Troll', $text('Hidden'), 800, ['new_topic' => 1, 'queued' => $this->first ? 0 : 2]],
            8 => [4, 3, 'Björn', $text('Waits'), 700, ['new_topic' => 1]],
            11 => [6, 3, 'Björn', $text('How?'), 600, ['new_topic' => 1]],
            12 => [6, 2, 'Mira', $text('So.'), 590, []],
            13 => [7, 2, 'Mira', $text('Soon'), 500, ['new_topic' => 1]],
            14 => [8, 3, 'Björn', $text('Me'), 400, ['new_topic' => 1]],
        ];
        foreach ($posts as $id => [$topic, $author, $name, $message, $ago, $more]) {
            $add('posts', ['pid' => $id, 'topic_id' => $topic, 'author_id' => $author, 'author_name' => $name, 'post' => $message, 'post_date' => $now - $ago] + $more);
        }
        $add('core_soft_delete_log', ['sdl_id' => 1, 'sdl_obj_id' => 3, 'sdl_obj_key' => $this->first ? 'topic' : 'hide-topic', 'sdl_obj_member_id' => 1, 'sdl_obj_date' => $now - 790, 'sdl_obj_reason' => 'Off &amp; gone'], ['sdl_id' => 2, 'sdl_obj_id' => 4, 'sdl_obj_key' => $this->first ? 'post' : 'hide-post', 'sdl_obj_member_id' => 6, 'sdl_obj_date' => $now - 965, 'sdl_obj_reason' => 'Advertising']);
        $area = $this->first ? 'topics' : 'forums';
        $add('core_tags',
            ['tag_id' => 1, 'tag_meta_app' => 'forums', 'tag_meta_area' => $area, 'tag_meta_id' => 1, 'tag_meta_parent_id' => 2, 'tag_member_id' => 2, 'tag_added' => $now - 1000, 'tag_text' => 'First steps'],
            ['tag_id' => 2, 'tag_meta_app' => 'forums', 'tag_meta_area' => $area, 'tag_meta_id' => 6, 'tag_meta_parent_id' => 8, 'tag_member_id' => 3, 'tag_added' => $now - 600, 'tag_prefix' => 1, 'tag_text' => 'Help'],
            ['tag_id' => 3, 'tag_meta_app' => 'gallery', 'tag_meta_area' => 'images', 'tag_meta_id' => 1, 'tag_meta_parent_id' => 2, 'tag_member_id' => 2, 'tag_added' => $now, 'tag_text' => 'picture'],
        );
        $add('attachments',
            ['attach_id' => 21, 'attach_file' => 'tent.png', 'attach_location' => 'monthly_2023_10/tent.png.0a1b', 'attach_thumb_location' => 'monthly_2023_10/tent.thumb.png.0a1c', 'attach_hits' => 7, 'attach_date' => $now - 1001, 'attach_member_id' => 2] + ($this->first ? ['attach_rel_module' => 'post', 'attach_rel_id' => 1] : []),
            ['attach_id' => 22, 'attach_file' => 'plan.txt', 'attach_location' => 'monthly_2023_10/plan.txt', 'attach_thumb_location' => '', 'attach_date' => $now - 300, 'attach_member_id' => 3] + ($this->first ? ['attach_rel_module' => 'msg', 'attach_rel_id' => 2] : []),
        );
        $add('polls', [
            'pid' => 5, 'start_date' => $now - 1000, 'starter_id' => 2, 'votes' => 3, 'poll_question' => 'Which tent?', 'choices' => $this->stored([
                1 => ['question' => 'Best tent &amp; why', 'multi' => 1, 'choice' => [1 => 'Dome', 2 => 'Tunnel', 3 => 'None'], 'votes' => [1 => 2, 2 => 1, 3 => 0]],
                2 => ['question' => 'Colour?', 'multi' => 0, 'choice' => [1 => 'Red'], 'votes' => [1 => 0]],
            ]),
        ] + ($this->first ? ['tid' => 1] : ['poll_closed' => 1, 'poll_close_date' => -1]));
        $vote = $this->first ? ['tid' => 1] : ['poll' => 5];
        $add('voters', ['vid' => 1, 'vote_date' => $now - 800, 'member_id' => 2, 'member_choices' => $this->stored([1 => [1, 2]])] + $vote, ['vid' => 2, 'vote_date' => $now - 700, 'member_id' => 3, 'member_choices' => $this->stored([1 => $this->first ? ['1'] : '1'])] + $vote, ['vid' => 3, 'vote_date' => $now - 600, 'member_id' => 5, 'member_choices' => null] + $vote);
        $reaction = fn (int $kind): array => $this->first ? [] : ['reaction' => $kind];
        $add('reputation_index',
            ['id' => 1, 'member_id' => 3, 'app' => 'forums', 'type' => 'pid', 'type_id' => 1, 'rep_date' => $now - 900] + $reaction(1),
            ['id' => 2, 'member_id' => 1, 'app' => 'forums', 'type' => 'pid', 'type_id' => 1, 'rep_date' => $now - 890] + $reaction(3),
            ['id' => 3, 'member_id' => 5, 'app' => 'forums', 'type' => 'pid', 'type_id' => 2, 'rep_date' => $now - 880, 'rep_rating' => $this->first ? -1 : 0] + $reaction(4),
            ['id' => 4, 'member_id' => 1, 'app' => 'gallery', 'type' => 'image_id', 'type_id' => 1, 'rep_date' => $now] + $reaction(1),
        );
        $add('message_topics', ['mt_id' => 1, 'mt_date' => $now - 310, 'mt_title' => 'Trip &amp; tent', 'mt_starter_id' => 2], ['mt_id' => 2, 'mt_date' => $now, 'mt_title' => 'Unsent', 'mt_starter_id' => 2, 'mt_is_draft' => 1], ['mt_id' => 3, 'mt_date' => $now, 'mt_title' => 'Gone', 'mt_starter_id' => 2, 'mt_is_deleted' => 1]);
        $add('message_posts', ['msg_id' => 1, 'msg_topic_id' => 1, 'msg_date' => $now - 310, 'msg_post' => $text('Coming?'), 'msg_author_id' => 2, 'msg_ip_address' => '192.0.2.8'], ['msg_id' => 2, 'msg_topic_id' => 1, 'msg_date' => $now - 300, 'msg_post' => $this->first ? 'Yes [attachment=22:plan.txt]' : '<p>Yes <a class="ipsAttachLink" data-fileid="22" href="<___base_url___>/applications/core/interface/file/attachment.php?id=22">plan.txt</a></p>', 'msg_author_id' => 3]);
        $add('message_topic_user_map', ['map_id' => 1, 'map_user_id' => 2, 'map_topic_id' => 1, 'map_folder_id' => 'dir_1', 'map_read_time' => $now - 310, 'map_has_unread' => 1], ['map_id' => 2, 'map_user_id' => 3, 'map_topic_id' => 1, 'map_read_time' => $now - 300], ['map_id' => 3, 'map_user_id' => 5, 'map_topic_id' => 1, 'map_user_active' => 0]);
        $add('member_status_updates', ['status_id' => 1, 'status_member_id' => 2, 'status_author_id' => 2, 'status_date' => $now - 200, 'status_content' => $text('At the lake')], ['status_id' => 2, 'status_member_id' => 2, 'status_author_id' => 3, 'status_date' => $now - 190, 'status_content' => $text('Me too')], ['status_id' => 3, 'status_member_id' => 2, 'status_author_id' => 4, 'status_date' => $now - 180, 'status_content' => $text('Buy'), 'status_approved' => 0]);
        $add('member_status_replies', ['reply_id' => 1, 'reply_status_id' => 1, 'reply_content' => $text('Have fun')]);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function contentOfFour(Closure $add): void
    {
        $now = self::NOW;
        foreach ([1 => 'Like', 2 => 'Thanks', 3 => 'Haha', 4 => 'Confused', 5 => 'Sad'] as $id => $name) {
            $add('core_reactions', ['reaction_id' => $id, 'reaction_value' => 1, 'reaction_icon' => 'reactions/react_' . strtolower($name) . '.png']);
            $this->word($add, "reaction_title_{$id}", $name);
        }
        $add('core_file_storage', ['id' => 1, 'method' => 'FileSystem', 'configuration' => '{"dir":"{root}\/uploads","url":"uploads"}']);
        // Whoever quoted the picture had it in their post, too.
        $add('core_attachments_map', ['attachment_id' => 21, 'location_key' => 'forums_Forums', 'id1' => 12, 'id2' => 17], ['attachment_id' => 21, 'location_key' => 'forums_Forums', 'id1' => 1, 'id2' => 1], ['attachment_id' => 22, 'location_key' => 'core_Messaging', 'id1' => 1, 'id2' => 2], ['attachment_id' => 21, 'location_key' => 'gallery_Images', 'id1' => 4, 'id2' => null]);
        // One of the archive, one to come, one without a name, and one of a club.
        $add('topics',
            ['tid' => 9, 'title' => 'Long ago', 'forum_id' => 2, 'starter_id' => 2, 'starter_name' => 'Mira', 'start_date' => $now - 90_000, 'last_post' => $now - 89_000],
            ['tid' => 10, 'title' => 'To come', 'forum_id' => 2, 'starter_id' => 2, 'starter_name' => 'Mira', 'start_date' => $now + 86_400 * 1200, 'is_future_entry' => 1, 'publish_date' => $now + 86_400 * 1200],
            ['tid' => 11, 'title' => 'Between us', 'forum_id' => 2, 'starter_id' => 3, 'starter_name' => 'Björn', 'start_date' => $now - 300, 'is_anon' => 1],
            ['tid' => 12, 'title' => 'Boats out', 'forum_id' => 10, 'starter_id' => 2, 'starter_name' => 'Mira', 'start_date' => $now - 250, 'featured' => 1],
        );
        $add('forums_archive_posts', ['archive_id' => 9, 'archive_topic_id' => 9, 'archive_author_id' => 2, 'archive_author_name' => 'Mira', 'archive_content_date' => $now - 90_000, 'archive_content' => '<p>Once</p>'], ['archive_id' => 10, 'archive_topic_id' => 9, 'archive_author_id' => 3, 'archive_author_name' => 'Björn', 'archive_content_date' => $now - 89_000, 'archive_content' => '<p>Upon a time</p>']);
        $add('posts',
            ['pid' => 15, 'topic_id' => 10, 'author_id' => 2, 'author_name' => 'Mira', 'post' => '<p>Soon more</p>', 'post_date' => $now + 86_400 * 1200, 'new_topic' => 1],
            ['pid' => 16, 'topic_id' => 11, 'author_id' => 3, 'author_name' => 'Björn', 'post' => '<p>Not my name</p>', 'post_date' => $now - 300, 'new_topic' => 1, 'ip_address' => '192.0.2.33'],
            ['pid' => 17, 'topic_id' => 12, 'author_id' => 2, 'author_name' => 'Mira', 'post' => '<blockquote class="ipsQuote" data-ipsquote-contentapp="forums" data-ipsquote-contentcommentid="1" data-ipsquote-username="Mira"><p><img data-fileid="21" src="<fileStore.core_Attachment>/monthly_2023_10/tent.thumb.png.0a1c"></p></blockquote><p>Afloat</p>', 'post_date' => $now - 250, 'new_topic' => 1],
        );
        $add('core_anonymous_posts', ['anonymous_member_id' => 3, 'anonymous_object_class' => 'IPS\\forums\\Topic\\Post', 'anonymous_object_id' => 16], ['anonymous_member_id' => 2, 'anonymous_object_class' => 'IPS\\blog\\Entry\\Comment', 'anonymous_object_id' => 2]);
        $add('core_edit_history',
            ['id' => 1, 'class' => 'IPS\\forums\\Topic\\Post', 'comment_id' => 1, 'member' => 2, 'time' => $now - 980, 'old' => '<p>Wellcome</p>', 'new' => '<p>Welcome</p>'],
            ['id' => 2, 'class' => 'IPS\\forums\\Topic\\Post', 'comment_id' => 1, 'member' => 1, 'time' => $now - 950, 'old' => '<p>Welcome</p>', 'new' => '…'],
            ['id' => 3, 'class' => 'IPS\\core\\Statuses\\Status', 'comment_id' => 1, 'member' => 2, 'time' => $now, 'old' => '<p>x</p>', 'new' => '<p>y</p>'],
        );
        $add('forums_answer_ratings', ['id' => 1, 'post' => 12, 'member' => 3, 'rating' => 1, 'date' => $now - 500, 'topic' => 6], ['id' => 2, 'post' => 12, 'member' => 4, 'rating' => -1, 'date' => $now - 490, 'topic' => 6]);
        $add('forums_question_ratings', ['id' => 1, 'topic' => 6, 'member' => 2, 'rating' => 1, 'date' => $now - 480]);
        $add('core_content_featured', ['feature_id' => 1, 'feature_content_id' => 12, 'feature_content_class' => 'IPS\\forums\\Topic', 'feature_date' => $now - 50]);
        $add('core_follow',
            ['follow_id' => 'a', 'follow_app' => 'forums', 'follow_area' => 'topic', 'follow_rel_id' => 1, 'follow_member_id' => 2, 'follow_added' => $now, 'follow_notify_freq' => 'immediate'],
            ['follow_id' => 'b', 'follow_app' => 'forums', 'follow_area' => 'topic', 'follow_rel_id' => 1, 'follow_member_id' => 3, 'follow_added' => $now, 'follow_notify_freq' => 'daily'],
            ['follow_id' => 'c', 'follow_app' => 'forums', 'follow_area' => 'topic', 'follow_rel_id' => 1, 'follow_member_id' => 5, 'follow_added' => $now, 'follow_notify_freq' => 'none'],
            ['follow_id' => 'd', 'follow_app' => 'forums', 'follow_area' => 'forum', 'follow_rel_id' => 2, 'follow_member_id' => 2, 'follow_added' => $now, 'follow_notify_freq' => 'weekly'],
            ['follow_id' => 'e', 'follow_app' => 'core', 'follow_area' => 'member', 'follow_rel_id' => 2, 'follow_member_id' => 3, 'follow_added' => $now, 'follow_notify_freq' => 'immediate'],
        );
        $add('gallery_images', ['image_id' => 1], ['image_id' => 2]);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function contentOfThree(Closure $add): void
    {
        $add('core_like',
            ['like_id' => 'a', 'like_app' => 'forums', 'like_area' => 'topics', 'like_rel_id' => 1, 'like_member_id' => 2, 'like_added' => self::NOW, 'like_notify_freq' => 'immediate'],
            ['like_id' => 'b', 'like_app' => 'forums', 'like_area' => 'topics', 'like_rel_id' => 1, 'like_member_id' => 3, 'like_added' => self::NOW, 'like_notify_freq' => 'daily'],
            ['like_id' => 'd', 'like_app' => 'forums', 'like_area' => 'forums', 'like_rel_id' => 2, 'like_member_id' => 2, 'like_added' => self::NOW, 'like_notify_freq' => 'weekly'],
        );
        $add('rc_reports_index', ['id' => 1, 'status' => 1]);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function team(Closure $add): void
    {
        $now = self::NOW;
        $html = fn (string $text): string => $this->first ? $text : "<p>{$text}</p>";
        $add('members_warn_logs',
            ['wl_id' => 1, 'wl_member' => 3, 'wl_moderator' => 1, 'wl_date' => $now - 400, 'wl_reason' => 1, 'wl_points' => 3, 'wl_note_member' => $html('Stop it'), 'wl_note_mods' => $html('Second time'), 'wl_content_app' => 'forums', 'wl_content_id1' => '1', 'wl_content_id2' => '2', 'wl_expire_date' => -1],
            ['wl_id' => 2, 'wl_member' => 4, 'wl_moderator' => 99, 'wl_date' => $now - 390, 'wl_reason' => 0, 'wl_points' => 1, 'wl_note_member' => '', 'wl_note_mods' => '', 'wl_content_app' => '', 'wl_content_id1' => '', 'wl_content_id2' => '', 'wl_expire_date' => $now + 86_400 * 1200],
        );
        if ($this->first) {
            $add('members_warn_reasons', ['wr_id' => 1, 'wr_name' => 'Spamming']);
            return;
        }
        $this->word($add, 'core_warn_reason_1', 'Spamming');
        $add('core_rc_index', ['id' => 1, 'class' => 'IPS\\forums\\Topic\\Post', 'content_id' => 2, 'status' => '1', 'first_report_by' => 2, 'first_report_date' => $now - 100], ['id' => 2, 'class' => 'IPS\\forums\\Topic\\Post', 'content_id' => 5, 'status' => '3', 'first_report_by' => 2, 'first_report_date' => $now - 99], ['id' => 3, 'class' => 'IPS\\core\\Messenger\\Message', 'content_id' => 1, 'status' => '2', 'first_report_by' => 2, 'first_report_date' => $now - 98]);
        $add('core_rc_reports', ['id' => 1, 'rid' => 1, 'report' => '<p>Rude</p>', 'report_by' => 2, 'date_reported' => $now - 100], ['id' => 2, 'rid' => 1, 'report' => '<p>Me too</p>', 'report_by' => 0, 'date_reported' => $now - 90, 'guest_name' => 'Reader']);
    }
}
