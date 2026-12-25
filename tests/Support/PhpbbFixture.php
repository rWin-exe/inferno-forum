<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;
use Inferno\Import\ImportSource;

/**
 * A small phpBB 3.3 board to import: the tables and columns phpBB has (only
 * those the importer reads), in SQLite, with posts in phpBB's own XML and
 * files where phpBB keeps them.
 */
final class PhpbbFixture
{
    public const int NOW = 1_700_000_000;
    public const string AVATAR_SALT = 'f00dsalt';

    private function __construct(public readonly string $directory)
    {
    }

    public static function create(): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-phpbb-' . bin2hex(random_bytes(6)));
        mkdir($fixture->directory . '/board/files', 0o777, true);
        mkdir($fixture->directory . '/board/images/avatars/upload', 0o777, true);
        $fixture->files();
        $fixture->database();
        return $fixture;
    }

    public function source(): ImportSource
    {
        return new ImportSource(['driver' => 'sqlite', 'database' => $this->directory . '/phpbb.sqlite'], 'phpbb_', $this->directory . '/board');
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->directory . '/phpbb.sqlite']);
    }

    /** Smilies: two codes of a picture phpBB comes with, two of the board's own, one whose picture is gone and a drawing. */
    public function addSmilies(): void
    {
        $directory = $this->directory . '/board/images/smilies';
        mkdir($directory . '/fun', 0o777, true);
        foreach (['campfire.png' => 200, 'fun/yes-sir.png' => 90] as $file => $colour) {
            $image = imagecreatetruecolor(20, 20);
            imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, $colour, 80, 40));
            imagepng($image, $directory . '/' . $file);
        }
        // phpBB 3.3's own look and others are drawings GD cannot read.
        file_put_contents($directory . '/drawn.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $db = $this->connection();
        $db->insert('phpbb_config', ['config_name' => 'smilies_path', 'config_value' => 'images/smilies'], idColumn: null);
        $db->execute('CREATE TABLE phpbb_smilies (smiley_id INTEGER PRIMARY KEY, code VARCHAR(50), emotion VARCHAR(255), smiley_url VARCHAR(50), smiley_order INTEGER, display_on_posting INTEGER)');
        foreach ([[1, ':)', 'Smile', 'icon_e_smile.gif'], [2, ':happy_me:', 'Smile', 'icon_e_smile.gif'], [3, ':camp_fire:', 'Around the &quot;fire&quot;', 'campfire.png'], [4, ':fire_place:', 'Fire', 'campfire.png'], [5, '&lt;yes&gt;', 'Yes', 'fun/yes-sir.png'], [6, ':gone:', 'Gone', 'gone.gif'], [7, ':drawn:', 'Drawn', 'drawn.svg']] as [$id, $code, $emotion, $file]) {
            $db->insert('phpbb_smilies', ['smiley_id' => $id, 'code' => $code, 'emotion' => $emotion, 'smiley_url' => $file, 'smiley_order' => $id, 'display_on_posting' => 1], idColumn: null);
        }
        $db->update('phpbb_posts', ['post_text' => '<r>Glad to be here<E>:camp_fire:</E><E>:fire_place:</E> <E>:happy_me:</E> <E>&lt;yes&gt;</E> <E>:gone:</E> <E>:drawn:</E> <B><s>[b]</s><E>:camp_fire:</E><e>[/b]</e></B> <CODE><s>[code]</s>:camp_fire:<e>[/code]</e></CODE></r>'], ['post_id' => 9]);
        $old = static fn (string $code, string $file): string => "<!-- s{$code} --><img src=\"{SMILIES_PATH}/{$file}\" alt=\"{$code}\" title=\"\" /><!-- s{$code} -->";
        $db->update('phpbb_posts', ['post_text' => 'Be nice ' . $old(':camp_fire:', 'campfire.png') . ' ' . $old('&lt;yes&gt;', 'fun/yes-sir.png') . $old(':gone:', 'gone.gif') . ' and :camp_fire: typed'], ['post_id' => 10]);
        $db->update('phpbb_forums', ['forum_desc' => 'All ' . $old(':camp_fire:', 'campfire.png') . ' talk', 'forum_desc_uid' => ''], ['forum_id' => 2]);
    }

    /** Profile fields of every type, friends and foes, as phpBB 3.1 and later keep them. */
    public function addProfiles(): void
    {
        $db = $this->connection();
        foreach ([
            'CREATE TABLE phpbb_lang (lang_id INTEGER PRIMARY KEY, lang_iso VARCHAR(30))',
            'CREATE TABLE phpbb_profile_fields (field_id INTEGER PRIMARY KEY, field_name VARCHAR(255), field_type VARCHAR(100), field_ident VARCHAR(20), field_length VARCHAR(20), field_maxlen VARCHAR(255), field_novalue VARCHAR(255), field_required INTEGER, field_show_on_vt INTEGER, field_hide INTEGER, field_no_view INTEGER, field_active INTEGER, field_order INTEGER, field_is_contact INTEGER, field_contact_url VARCHAR(255))',
            'CREATE TABLE phpbb_profile_lang (field_id INTEGER, lang_id INTEGER, lang_name VARCHAR(255), lang_explain TEXT)',
            'CREATE TABLE phpbb_profile_fields_lang (field_id INTEGER, lang_id INTEGER, option_id INTEGER, field_type VARCHAR(100), lang_value VARCHAR(255))',
            'CREATE TABLE phpbb_zebra (user_id INTEGER, zebra_id INTEGER, friend INTEGER, foe INTEGER)',
            ...array_map(static fn (string $ident): string => "ALTER TABLE phpbb_profile_fields_data ADD COLUMN pf_{$ident} TEXT", ['phpbb_interests', 'phpbb_icq', 'phpbb_twitter', 'phpbb_youtube', 'tent', 'vegetarian', 'since', 'remarks', 'kids', 'old', 'shop']),
        ] as $statement) {
            $db->execute($statement);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('phpbb_' . $table, $row, idColumn: null);
            }
        };
        $insert('config', [['config_name' => 'default_lang', 'config_value' => 'de']]);
        $insert('lang', [['lang_id' => 1, 'lang_iso' => 'en'], ['lang_id' => 2, 'lang_iso' => 'de']]);
        $field = static fn (int $id, string $type, string $ident, int $order, array $extra = []): array => [
            'field_id' => $id, 'field_name' => $ident, 'field_type' => "profilefields.type.{$type}", 'field_ident' => $ident, 'field_length' => '20', 'field_maxlen' => '40', 'field_novalue' => '',
            'field_required' => 0, 'field_show_on_vt' => 0, 'field_hide' => 0, 'field_no_view' => 0, 'field_active' => 1, 'field_order' => $order, 'field_is_contact' => 0, 'field_contact_url' => '', ...$extra,
        ];
        $insert('profile_fields', [
            $field(1, 'url', 'phpbb_website', 1), $field(2, 'string', 'phpbb_location', 2), $field(3, 'text', 'phpbb_interests', 3, ['field_maxlen' => '1000']),
            $field(4, 'string', 'phpbb_icq', 4), $field(5, 'string', 'phpbb_twitter', 5, ['field_is_contact' => 1, 'field_contact_url' => 'https://x.com/%s', 'field_show_on_vt' => 1]),
            // phpBB's own that nobody filled in.
            $field(6, 'string', 'phpbb_youtube', 6, ['field_is_contact' => 1, 'field_contact_url' => 'https://youtube.com/%s']),
            // Added by the administrators: a list (whose first entry means "no answer"), a box, a date, a number, a page elsewhere.
            $field(10, 'dropdown', 'tent', 7, ['field_novalue' => '1', 'field_required' => 1, 'field_show_on_vt' => 1]),
            $field(11, 'bool', 'vegetarian', 8, ['field_length' => '2']),
            $field(12, 'date', 'since', 9, ['field_novalue' => ' 0- 0-   0']),
            $field(13, 'text', 'remarks', 10, ['field_hide' => 1, 'field_maxlen' => '500']),
            $field(14, 'int', 'kids', 11, ['field_novalue' => '0', 'field_no_view' => 1]),
            $field(15, 'string', 'old', 12, ['field_active' => 0]),
            $field(16, 'url', 'shop', 13),
        ]);
        $insert('profile_lang', [
            ['field_id' => 3, 'lang_id' => 1, 'lang_name' => 'INTERESTS', 'lang_explain' => ''],
            ['field_id' => 10, 'lang_id' => 1, 'lang_name' => 'Tent', 'lang_explain' => 'Which kind?'], ['field_id' => 10, 'lang_id' => 2, 'lang_name' => 'Zelt &amp; Tarp', 'lang_explain' => 'Welche Art?'],
            ['field_id' => 11, 'lang_id' => 1, 'lang_name' => 'Vegetarian', 'lang_explain' => ''], ['field_id' => 12, 'lang_id' => 2, 'lang_name' => 'Dabei seit', 'lang_explain' => ''],
            ['field_id' => 13, 'lang_id' => 2, 'lang_name' => 'Notizen', 'lang_explain' => ''], ['field_id' => 14, 'lang_id' => 2, 'lang_name' => 'Kinder', 'lang_explain' => ''], ['field_id' => 16, 'lang_id' => 2, 'lang_name' => 'Laden', 'lang_explain' => ''],
        ]);
        $option = static fn (int $field, int $language, int $id, string $text): array => ['field_id' => $field, 'lang_id' => $language, 'option_id' => $id, 'field_type' => 'profilefields.type.dropdown', 'lang_value' => $text];
        $insert('profile_fields_lang', [
            $option(10, 1, 0, 'None'), $option(10, 1, 1, 'Dome'), $option(10, 1, 2, 'Tunnel'), $option(10, 2, 0, 'Keins'), $option(10, 2, 1, 'Kuppel'), $option(10, 2, 2, 'Tunnel &amp; Tarp'),
            $option(11, 1, 0, 'No'), $option(11, 1, 1, 'Yes'),
        ]);
        $db->update('phpbb_profile_fields_data', [
            'pf_phpbb_interests' => 'Tents &amp; stars', 'pf_phpbb_icq' => '12345678', 'pf_phpbb_twitter' => 'mira_x', 'pf_tent' => '3', 'pf_vegetarian' => '1',
            'pf_since' => ' 7-11-1999', 'pf_remarks' => "Left\nhanded", 'pf_kids' => '2', 'pf_old' => 'gone', 'pf_shop' => 'mira.example/shop',
        ], ['user_id' => 3]);
        $insert('profile_fields_data', [['user_id' => 4, 'pf_tent' => '1', 'pf_vegetarian' => '0', 'pf_since' => ' 0- 0-   0', 'pf_kids' => '0', 'pf_shop' => 'no address']]);
        $insert('zebra', [
            ['user_id' => 3, 'zebra_id' => 5, 'friend' => 0, 'foe' => 1], ['user_id' => 3, 'zebra_id' => 8, 'friend' => 1, 'foe' => 0],
            // Nobody ignores the team here; and one who is gone.
            ['user_id' => 3, 'zebra_id' => 4, 'friend' => 0, 'foe' => 1], ['user_id' => 3, 'zebra_id' => 99, 'friend' => 0, 'foe' => 1],
        ]);
    }

    /** Warnings, moderators' notes, reports, ranks, and what nobody could register with. */
    public function addModeration(): void
    {
        $db = $this->connection();
        foreach ([
            'CREATE TABLE phpbb_warnings (warning_id INTEGER PRIMARY KEY, user_id INTEGER, post_id INTEGER, log_id INTEGER, warning_time INTEGER)',
            'CREATE TABLE phpbb_log (log_id INTEGER PRIMARY KEY, log_type INTEGER, user_id INTEGER, forum_id INTEGER, topic_id INTEGER, reportee_id INTEGER, log_ip VARCHAR(40), log_time INTEGER, log_operation TEXT, log_data TEXT)',
            'CREATE TABLE phpbb_reports (report_id INTEGER PRIMARY KEY, reason_id INTEGER, post_id INTEGER, pm_id INTEGER, user_id INTEGER, user_notify INTEGER, report_closed INTEGER, report_time INTEGER, report_text TEXT, reported_post_text TEXT, reported_post_uid VARCHAR(8))',
            'CREATE TABLE phpbb_reports_reasons (reason_id INTEGER PRIMARY KEY, reason_title VARCHAR(255), reason_description TEXT, reason_order INTEGER)',
            'CREATE TABLE phpbb_ranks (rank_id INTEGER PRIMARY KEY, rank_title VARCHAR(255), rank_min INTEGER, rank_special INTEGER, rank_image VARCHAR(255))',
            // The extensions "Thanks for posts" and "Pages".
            'CREATE TABLE phpbb_thanks (post_id INTEGER, poster_id INTEGER, user_id INTEGER, topic_id INTEGER, forum_id INTEGER, thanks_time INTEGER)',
            'CREATE TABLE phpbb_pages (page_id INTEGER PRIMARY KEY, page_order INTEGER, page_title VARCHAR(200), page_description TEXT, page_route VARCHAR(100), page_content TEXT, page_content_bbcode_uid VARCHAR(8), page_content_allow_html INTEGER, page_display INTEGER, page_display_to_guests INTEGER)',
            'CREATE TABLE phpbb_disallow (disallow_id INTEGER PRIMARY KEY, disallow_username VARCHAR(255))',
            'ALTER TABLE phpbb_users ADD COLUMN user_rank INTEGER DEFAULT 0',
        ] as $statement) {
            $db->execute($statement);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('phpbb_' . $table, $row, idColumn: null);
            }
        };
        $log = static fn (int $id, int $by, int $member, int $time, string $operation, string ...$data): array => [
            'log_id' => $id, 'log_type' => 3, 'user_id' => $by, 'forum_id' => 0, 'topic_id' => 0, 'reportee_id' => $member, 'log_ip' => '192.0.2.9', 'log_time' => $time, 'log_operation' => $operation, 'log_data' => serialize($data),
        ];
        // Nearly 14 years: those of 2023 still run, the one of 2008 is over.
        $insert('config', [['config_name' => 'warnings_expire_days', 'config_value' => '5000']]);
        $insert('warnings', [
            ['warning_id' => 1, 'user_id' => 5, 'post_id' => 2, 'log_id' => 11, 'warning_time' => self::NOW - 2000],
            // Its entry in the log was pruned.
            ['warning_id' => 2, 'user_id' => 5, 'post_id' => 0, 'log_id' => 99, 'warning_time' => self::NOW - 1000],
        ]);
        $insert('log', [
            $log(10, 4, 5, 1_200_000_000, 'LOG_USER_WARNING_BODY', 'An old one'),
            $log(11, 4, 5, self::NOW - 2000, 'LOG_USER_WARNING_BODY', "Please stay &quot;calm&quot; &#128512;\n\nThe &lt;team&gt;"),
            $log(12, 4, 5, self::NOW - 1500, 'LOG_USER_WARNING_BODY', 'Taken back'),
            $log(13, 77, 5, self::NOW - 900, 'LOG_USER_GENERAL', 'Knows &quot;Mira&quot;'),
            $log(14, 4, 99, self::NOW - 800, 'LOG_USER_GENERAL', 'About one who is gone'),
            $log(15, 4, 5, self::NOW - 700, 'LOG_USER_FEEDBACK', 'Lena'),
        ]);
        $insert('reports_reasons', [
            ['reason_id' => 1, 'reason_title' => 'spam', 'reason_description' => 'The post is an advertisement.', 'reason_order' => 1],
            ['reason_id' => 2, 'reason_title' => 'other', 'reason_description' => 'Anything else.', 'reason_order' => 2],
            ['reason_id' => 3, 'reason_title' => 'Off &amp; on', 'reason_description' => 'Not used', 'reason_order' => 3],
        ]);
        $report = static fn (int $id, int $reason, int $post, int $member, string $text, array $extra = []): array => [
            'report_id' => $id, 'reason_id' => $reason, 'post_id' => $post, 'pm_id' => 0, 'user_id' => $member, 'user_notify' => 0, 'report_closed' => 0, 'report_time' => self::NOW - 1000 + $id,
            'report_text' => $text, 'reported_post_text' => '', 'reported_post_uid' => '', ...$extra,
        ];
        $insert('reports', [
            $report(1, 1, 9, 3, '', ['reported_post_text' => '<r>Buy <B><s>[b]</s>pills<e>[/b]</e></B></r>']), $report(2, 3, 2, 99, 'Look &amp; see'),
            $report(3, 2, 1, 3, 'Dealt with', ['report_closed' => 1]), $report(4, 2, 0, 3, 'A message', ['pm_id' => 1]), $report(5, 2, 999, 3, 'A post that is gone'),
        ]);
        $insert('ranks', [
            ['rank_id' => 1, 'rank_title' => 'Site Admin', 'rank_min' => 0, 'rank_special' => 1, 'rank_image' => ''], ['rank_id' => 2, 'rank_title' => 'Tent &amp; pole', 'rank_min' => 50, 'rank_special' => 0, 'rank_image' => ''],
            ['rank_id' => 3, 'rank_title' => 'Beginner', 'rank_min' => 0, 'rank_special' => 0, 'rank_image' => ''],
        ]);
        $db->update('phpbb_users', ['user_rank' => 1], ['user_id' => 2]);
        $thanks = static fn (int $post, int $author, int $by): array => ['post_id' => $post, 'poster_id' => $author, 'user_id' => $by, 'topic_id' => 1, 'forum_id' => 2, 'thanks_time' => self::NOW - 500];
        $insert('thanks', [$thanks(1, 3, 4), $thanks(1, 3, 5), $thanks(1, 3, 99), $thanks(999, 3, 4)]);
        $page = static fn (int $id, string $title, string $route, string $content, bool $html = false, bool $shown = true, bool $guests = true): array => [
            'page_id' => $id, 'page_order' => $id, 'page_title' => $title, 'page_description' => '', 'page_route' => $route, 'page_content' => $content, 'page_content_bbcode_uid' => '',
            'page_content_allow_html' => (int) $html, 'page_display' => (int) $shown, 'page_display_to_guests' => (int) $guests,
        ];
        $insert('pages', [
            $page(1, 'Impressum &amp; mehr', 'impressum', '<r>Who <B><s>[b]</s>we<e>[/b]</e></B> are</r>'), $page(2, 'Rules', 'rules', '<t>&lt;p&gt;Be &lt;em&gt;kind&lt;/em&gt;&lt;/p&gt;</t>', html: true, guests: false),
            $page(3, 'Later', 'rules', '<t>Not yet</t>', shown: false),
        ]);
        $insert('disallow', [['disallow_id' => 1, 'disallow_username' => 'Boss'], ['disallow_id' => 2, 'disallow_username' => '%moderation%'], ['disallow_id' => 3, 'disallow_username' => 'Admin'], ['disallow_id' => 4, 'disallow_username' => 'a%z']]);
        $ban = static fn (int $id, string $address, array $extra = []): array => ['ban_id' => $id, 'ban_userid' => 0, 'ban_start' => self::NOW, 'ban_end' => 0, 'ban_exclude' => 0, 'ban_reason' => '', 'ban_email' => $address, ...$extra];
        $insert('banlist', [
            $ban(20, '*@Spam.example'), $ban(21, '*@*.junk.example'), $ban(22, 'someone@good.example'), $ban(23, '*.zz'), $ban(24, '*@over.example', ['ban_end' => self::NOW]), $ban(25, '*@kept.example', ['ban_exclude' => 1]), $ban(26, '*@mail.*'),
        ]);
    }

    /** phpBB's extension "Ideas", its forum (a copy of General) and six ideas; the topic of the last is gone. */
    public function addIdeas(): void
    {
        $db = $this->connection();
        $db->execute('CREATE TABLE phpbb_ideas_ideas (idea_id INTEGER PRIMARY KEY, idea_author INTEGER, idea_title VARCHAR(255), idea_date INTEGER, idea_votes_up INTEGER, idea_votes_down INTEGER, idea_status INTEGER, topic_id INTEGER, ticket_id INTEGER, duplicate_id INTEGER, rfc_link VARCHAR(255), implemented_version VARCHAR(255))');
        $db->execute('CREATE TABLE phpbb_ideas_votes (idea_id INTEGER, user_id INTEGER, vote_value INTEGER)');
        $copy = static function (string $table, string $key, int $id, array $changes) use ($db): void {
            foreach ($db->select("SELECT * FROM phpbb_{$table} WHERE {$key} = ?", [$id]) as $row) {
                $db->insert('phpbb_' . $table, [...$row, ...$changes], idColumn: null);
            }
        };
        $db->insert('phpbb_config', ['config_name' => 'ideas_forum_id', 'config_value' => '20'], idColumn: null);
        $copy('forums', 'forum_id', 2, ['forum_id' => 20, 'forum_name' => 'Ideas', 'forum_desc' => '', 'forum_rules' => '', 'left_id' => 3]);
        $copy('acl_groups', 'forum_id', 2, ['forum_id' => 20]);
        // New, implemented, a duplicate of the first, invalid, in progress.
        foreach ([[1, 3, 'A dark theme', 1, 0], [2, 4, 'Attachments', 3, 0], [3, 5, 'Night mode', 4, 1], [4, 3, 'Free pizza', 5, 0], [5, 4, 'Polls', 2, 0], [6, 3, 'Forgotten', 1, 0]] as [$idea, $author, $title, $status, $original]) {
            $date = self::NOW - 1000 * $idea;
            $db->insert('phpbb_ideas_ideas', [
                'idea_id' => $idea, 'idea_author' => $author, 'idea_title' => $title, 'idea_date' => $date, 'idea_votes_up' => 0, 'idea_votes_down' => 0,
                'idea_status' => $status, 'topic_id' => 30 + $idea, 'ticket_id' => 0, 'duplicate_id' => $original, 'rfc_link' => '', 'implemented_version' => '',
            ], idColumn: null);
            if ($idea < 6) {
                $copy('topics', 'topic_id', 5, ['topic_id' => 30 + $idea, 'forum_id' => 20, 'topic_poster' => $author, 'topic_title' => $title, 'topic_time' => $date, 'topic_type' => 0, 'topic_time_limit' => 0]);
                $copy('posts', 'post_id', 7, ['post_id' => 30 + $idea, 'topic_id' => 30 + $idea, 'forum_id' => 20, 'poster_id' => $author, 'post_time' => $date, 'post_text' => "<t>{$title}, please.</t>"]);
            }
        }
        // For the first: its author, two members, one who is gone, and one against it.
        foreach ([[1, 3, 1], [1, 4, 1], [1, 5, 1], [1, 99, 1], [1, 8, 0], [2, 3, 1], [3, 5, 1], [3, 3, 1], [6, 4, 1]] as [$idea, $member, $value]) {
            $db->insert('phpbb_ideas_votes', ['idea_id' => $idea, 'user_id' => $member, 'vote_value' => $value], idColumn: null);
        }
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-phpbb-')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    private function files(): void
    {
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 200, 80, 40));
        imagepng($image, $this->directory . '/board/files/2_photo0abc');
        imagepng($image, $this->directory . '/board/images/avatars/upload/' . self::AVATAR_SALT . '_3.png');
        file_put_contents($this->directory . '/board/files/2_archive0abc', "Rar!\x1a\x07\x00 not really");
    }

    private function database(): void
    {
        $db = $this->connection();
        foreach (self::SCHEMA as $sql) {
            $db->execute($sql);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('phpbb_' . $table, $row, idColumn: null);
            }
        };

        $insert('config', [
            ['config_name' => 'version', 'config_value' => '3.3.15'],
            ['config_name' => 'avatar_salt', 'config_value' => self::AVATAR_SALT],
            ['config_name' => 'avatar_path', 'config_value' => 'images/avatars/upload'],
            ['config_name' => 'upload_path', 'config_value' => 'files'],
            ['config_name' => 'display_order', 'config_value' => '0'],
        ]);
        $insert('groups', [
            ['group_id' => 1, 'group_type' => 3, 'group_name' => 'GUESTS'],
            ['group_id' => 2, 'group_type' => 3, 'group_name' => 'REGISTERED'],
            ['group_id' => 3, 'group_type' => 3, 'group_name' => 'REGISTERED_COPPA'],
            ['group_id' => 4, 'group_type' => 3, 'group_name' => 'GLOBAL_MODERATORS', 'group_colour' => '00AA00'],
            ['group_id' => 5, 'group_type' => 3, 'group_name' => 'ADMINISTRATORS', 'group_colour' => 'AA0000'],
            ['group_id' => 6, 'group_type' => 3, 'group_name' => 'BOTS'],
            ['group_id' => 7, 'group_type' => 3, 'group_name' => 'NEWLY_REGISTERED'],
            ['group_id' => 8, 'group_type' => 0, 'group_name' => 'Team &amp; Friends', 'group_colour' => '006600',
                'group_desc' => '<r>For <B><s>[b]</s>friends<e>[/b]</e></B> &amp; helpers.</r>'],
            // One group of each other kind, and one whose members moderate.
            ['group_id' => 9, 'group_type' => 1, 'group_name' => 'Jury'],
            ['group_id' => 10, 'group_type' => 2, 'group_name' => 'Secret circle'],
            ['group_id' => 11, 'group_type' => 4, 'group_name' => 'Photo club'],
            ['group_id' => 12, 'group_type' => 0, 'group_name' => 'Event helpers'],
        ]);
        $user = static fn (int $id, int $type, int $group, string $name, string $email, string $password, array $extra = []): array => [
            'user_id' => $id, 'user_type' => $type, 'group_id' => $group, 'username' => $name, 'username_clean' => mb_strtolower($name),
            'user_email' => $email, 'user_password' => $password, 'user_regdate' => self::NOW - 86400 * 400 + $id, 'user_lastvisit' => self::NOW - 3600,
            'user_inactive_reason' => 0, 'user_lang' => 'en', 'user_timezone' => 'Europe/Berlin', 'user_allow_pm' => 1, 'user_allow_viewonline' => 1,
            'user_avatar' => '', 'user_avatar_type' => '', 'user_sig' => '', 'user_sig_bbcode_uid' => '', ...$extra,
        ];
        $insert('users', [
            $user(1, 2, 1, 'Anonymous', '', ''),
            $user(2, 3, 5, 'Admin', 'founder@old.example', password_hash('Founder-pass-123', PASSWORD_BCRYPT, ['cost' => 4])),
            $user(3, 0, 2, 'Mira', 'mira@old.example', password_hash('Mira-pass-1234', PASSWORD_BCRYPT, ['cost' => 4]), [
                'user_sig' => '<r><I><s>[i]</s>Cheers, Mira<e>[/i]</e></I></r>', 'user_lang' => 'de',
                'user_avatar' => '3_1700000000.png', 'user_avatar_type' => 'avatar.driver.upload',
            ]),
            // A phpBB 3.0 member: phpass hash ("test12345").
            $user(4, 0, 4, 'Jonas', 'jonas@old.example', '$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0'),
            $user(5, 0, 2, 'Lena', 'lena@old.example', '$CP$unknownscheme'),
            $user(6, 2, 6, 'Googlebot [Bot]', '', ''),
            $user(7, 1, 2, 'Sleepy', 'sleepy@old.example', password_hash('Sleepy-pass-123', PASSWORD_BCRYPT, ['cost' => 4]), ['user_inactive_reason' => 1]),
            $user(8, 0, 2, 'Twin', 'MIRA@old.example', password_hash('Twin-pass-12345', PASSWORD_BCRYPT, ['cost' => 4])),
            // The administrator of the new board, who had an account on the old one too.
            $user(9, 0, 2, 'Keeper', 'ADMIN@example.test', password_hash('Keeper-pass-123', PASSWORD_BCRYPT, ['cost' => 4])),
        ]);
        $insert('user_group', [
            ['group_id' => 5, 'user_id' => 2, 'user_pending' => 0, 'group_leader' => 1], ['group_id' => 2, 'user_id' => 2, 'user_pending' => 0],
            ['group_id' => 2, 'user_id' => 3, 'user_pending' => 0], ['group_id' => 8, 'user_id' => 3, 'user_pending' => 0, 'group_leader' => 1],
            ['group_id' => 4, 'user_id' => 4, 'user_pending' => 0], ['group_id' => 2, 'user_id' => 4, 'user_pending' => 0],
            ['group_id' => 2, 'user_id' => 5, 'user_pending' => 0], ['group_id' => 8, 'user_id' => 5, 'user_pending' => 1],
            ['group_id' => 2, 'user_id' => 7, 'user_pending' => 0], ['group_id' => 2, 'user_id' => 8, 'user_pending' => 0],
            ['group_id' => 2, 'user_id' => 9, 'user_pending' => 0],
            ['group_id' => 10, 'user_id' => 3, 'user_pending' => 0], ['group_id' => 8, 'user_id' => 8, 'user_pending' => 1],
            ['group_id' => 12, 'user_id' => 3, 'user_pending' => 0, 'group_leader' => 1], ['group_id' => 12, 'user_id' => 5, 'user_pending' => 1],
        ]);
        // Google comes with phpBB, like Facebook; GitHub only with an extension.
        $insert('oauth_accounts', [
            ['user_id' => 3, 'provider' => 'google', 'oauth_provider_id' => '110248495921238986420'],
            ['user_id' => 3, 'provider' => 'facebook', 'oauth_provider_id' => '10158'],
            ['user_id' => 5, 'provider' => 'Google', 'oauth_provider_id' => '110248495921238986421'],
            ['user_id' => 4, 'provider' => 'github', 'oauth_provider_id' => 'jonas'],
            // Of the member with the address of the administrator here.
            ['user_id' => 9, 'provider' => 'google', 'oauth_provider_id' => '666'],
        ]);
        $insert('profile_fields_data', [['user_id' => 3, 'pf_phpbb_website' => 'https://mira.example', 'pf_phpbb_location' => 'Hamburg']]);

        $forum = static fn (int $id, int $parent, int $type, string $name, int $left, array $extra = []): array => [
            'forum_id' => $id, 'parent_id' => $parent, 'left_id' => $left, 'right_id' => $left + 1, 'forum_type' => $type,
            'forum_name' => $name, 'forum_desc' => '', 'forum_desc_uid' => '', 'forum_link' => '', 'forum_status' => 0,
            'forum_rules' => '', 'forum_rules_uid' => '', 'forum_rules_link' => '', ...$extra,
        ];
        $insert('forums', [
            $forum(1, 0, 0, 'Main &amp; More', 1),
            $forum(2, 1, 1, 'General', 2, ['forum_desc' => '<t>Talk about &lt;anything&gt;</t>', 'forum_rules' => '<r><B><s>[b]</s>No spam<e>[/b]</e></B>, please.</r>', 'forum_rules_link' => 'https://example.test/rules']),
            $forum(3, 1, 1, 'Staff room', 4),
            $forum(4, 0, 2, 'Our shop', 6, ['forum_link' => 'https://shop.example']),
            $forum(5, 1, 1, 'News', 5),
            $forum(6, 0, 1, 'Applications', 8),
        ]);
        $insert('acl_options', [
            ['auth_option_id' => 1, 'auth_option' => 'f_'], ['auth_option_id' => 2, 'auth_option' => 'f_list'],
            ['auth_option_id' => 3, 'auth_option' => 'f_read'], ['auth_option_id' => 4, 'auth_option' => 'f_post'],
            ['auth_option_id' => 5, 'auth_option' => 'm_'], ['auth_option_id' => 6, 'auth_option' => 'm_edit'], ['auth_option_id' => 7, 'auth_option' => 'a_'],
            ['auth_option_id' => 8, 'auth_option' => 'f_reply'], ['auth_option_id' => 9, 'auth_option' => 'f_noapprove'], ['auth_option_id' => 10, 'auth_option' => 'f_postcount'],
        ]);
        $insert('acl_roles_data', [
            ['role_id' => 14, 'auth_option_id' => 2, 'auth_setting' => 1], ['role_id' => 14, 'auth_option_id' => 3, 'auth_setting' => 1], ['role_id' => 14, 'auth_option_id' => 4, 'auth_setting' => 1],
            ['role_id' => 15, 'auth_option_id' => 2, 'auth_setting' => 1], ['role_id' => 15, 'auth_option_id' => 3, 'auth_setting' => 1], ['role_id' => 15, 'auth_option_id' => 4, 'auth_setting' => 1],
            ['role_id' => 16, 'auth_option_id' => 1, 'auth_setting' => 0],
            ['role_id' => 17, 'auth_option_id' => 2, 'auth_setting' => 1], ['role_id' => 17, 'auth_option_id' => 3, 'auth_setting' => 1],
            ...array_map(static fn (array $may): array => ['role_id' => $may[0], 'auth_option_id' => $may[1], 'auth_setting' => 1], [[14, 8], [14, 9], [14, 10], [15, 8], [15, 9], [15, 10]]),
            // Members of this role start topics that wait for approval, and do not reply.
            ...array_map(static fn (int $may): array => ['role_id' => 18, 'auth_option_id' => $may, 'auth_setting' => 1], [2, 3, 4]),
            // A moderator's role, and one that says No to it.
            ['role_id' => 10, 'auth_option_id' => 5, 'auth_setting' => 1], ['role_id' => 10, 'auth_option_id' => 6, 'auth_setting' => 1],
            ['role_id' => 13, 'auth_option_id' => 6, 'auth_setting' => 0],
        ]);
        $acl = [];
        foreach ([1, 2, 4] as $forumId) {
            $acl[] = ['group_id' => 1, 'forum_id' => $forumId, 'auth_option_id' => 0, 'auth_role_id' => 17, 'auth_setting' => 0];
            $acl[] = ['group_id' => 2, 'forum_id' => $forumId, 'auth_option_id' => 0, 'auth_role_id' => 15, 'auth_setting' => 0];
            $acl[] = ['group_id' => 4, 'forum_id' => $forumId, 'auth_option_id' => 0, 'auth_role_id' => 14, 'auth_setting' => 0];
            $acl[] = ['group_id' => 5, 'forum_id' => $forumId, 'auth_option_id' => 0, 'auth_role_id' => 14, 'auth_setting' => 0];
        }
        // The staff room: no access for guests and members, full access for the team.
        $acl[] = ['group_id' => 1, 'forum_id' => 3, 'auth_option_id' => 0, 'auth_role_id' => 16, 'auth_setting' => 0];
        $acl[] = ['group_id' => 2, 'forum_id' => 3, 'auth_option_id' => 0, 'auth_role_id' => 16, 'auth_setting' => 0];
        $acl[] = ['group_id' => 4, 'forum_id' => 3, 'auth_option_id' => 0, 'auth_role_id' => 14, 'auth_setting' => 0];
        $acl[] = ['group_id' => 5, 'forum_id' => 3, 'auth_option_id' => 0, 'auth_role_id' => 14, 'auth_setting' => 0];
        // News is written by the team; anybody may read it. Applications wait for approval, unless friends of the team hand them in.
        foreach ([[1, 5, 17], [2, 5, 17], [4, 5, 14], [5, 5, 14], [1, 6, 16], [2, 6, 18], [4, 6, 14], [5, 6, 14], [8, 6, 15]] as [$group, $forumId, $role]) {
            $acl[] = ['group_id' => $group, 'forum_id' => $forumId, 'auth_option_id' => 0, 'auth_role_id' => $role, 'auth_setting' => 0];
        }
        // Never for the newly registered in General (members of REGISTERED still may).
        $acl[] = ['group_id' => 7, 'forum_id' => 2, 'auth_option_id' => 3, 'auth_role_id' => 0, 'auth_setting' => 0];
        // The event helpers moderate General; the photo club moderates nothing.
        $acl[] = ['group_id' => 12, 'forum_id' => 2, 'auth_option_id' => 0, 'auth_role_id' => 10, 'auth_setting' => 0];
        $acl[] = ['group_id' => 11, 'forum_id' => 2, 'auth_option_id' => 0, 'auth_role_id' => 13, 'auth_setting' => 0];
        $acl[] = ['group_id' => 5, 'forum_id' => 0, 'auth_option_id' => 7, 'auth_role_id' => 0, 'auth_setting' => 1];
        $insert('acl_groups', $acl);

        $topic = static fn (int $id, int $forum, int $poster, string $name, string $title, int $time, array $extra = []): array => [
            'topic_id' => $id, 'forum_id' => $forum, 'topic_poster' => $poster, 'topic_first_poster_name' => $name, 'topic_title' => $title,
            'topic_time' => $time, 'topic_views' => 0, 'topic_status' => 0, 'topic_type' => 0, 'topic_time_limit' => 0, 'topic_moved_id' => 0, 'topic_visibility' => 1,
            'topic_delete_time' => 0, 'topic_delete_reason' => '', 'topic_delete_user' => 0,
            'poll_title' => '', 'poll_start' => 0, 'poll_length' => 0, 'poll_max_options' => 1, 'poll_last_vote' => 0, 'poll_vote_change' => 0, ...$extra,
        ];
        $insert('topics', [
            $topic(1, 2, 3, 'Mira', 'Welcome &amp; hello!', self::NOW - 5000, ['topic_views' => 42, 'poll_title' => 'Favourite colour?', 'poll_start' => self::NOW - 5000, 'poll_vote_change' => 1, 'poll_last_vote' => self::NOW - 4000]),
            $topic(2, 2, 2, 'Admin', 'Old announcement', self::NOW - 90000, ['topic_type' => 1, 'topic_status' => 1]),
            $topic(3, 2, 3, 'Mira', 'Welcome &amp; hello!', self::NOW - 5000, ['topic_status' => 2, 'topic_moved_id' => 1]),
            // A sticky whose time limit has passed; a global announcement (phpBB 3.1+) for 3000 days, past the import.
            $topic(4, 2, 5, 'Lena', 'Buy now', self::NOW - 3000, ['topic_type' => 1, 'topic_time_limit' => 600, 'topic_visibility' => 2, 'topic_delete_user' => 2, 'topic_delete_time' => self::NOW - 2000, 'topic_delete_reason' => 'Spam']),
            $topic(5, 3, 4, 'Jonas', 'Staff only', self::NOW - 1000, ['topic_type' => 3, 'topic_time_limit' => 3000 * 86400]),
            $topic(6, 99, 3, 'Mira', 'In a forum that is gone', self::NOW - 900),
            // phpBB 3.0 kept global announcements in no forum.
            $topic(7, 0, 2, 'Admin', 'Rules for everyone', self::NOW - 80000, ['topic_type' => 3]),
        ]);
        $post = static fn (int $id, int $topic, int $poster, int $time, string $text, array $extra = []): array => [
            'post_id' => $id, 'topic_id' => $topic, 'forum_id' => 2, 'poster_id' => $poster, 'poster_ip' => '192.0.2.' . $id, 'post_time' => $time,
            'post_username' => '', 'post_subject' => '', 'post_text' => $text, 'bbcode_uid' => '', 'post_visibility' => 1, 'post_edit_time' => 0,
            'post_edit_user' => 0, 'post_edit_count' => 0, 'post_delete_time' => 0, 'post_delete_reason' => '', 'post_delete_user' => 0, ...$extra,
        ];
        $insert('posts', [
            $post(1, 1, 3, self::NOW - 5000, '<r>Welcome to the <B><s>[b]</s>new<e>[/b]</e></B> board <E>:)</E><br/>' . "\n"
                . 'See <URL url="https://example.com/a_b"><s>[url=https://example.com/a_b]</s>our site<e>[/url]</e></URL>:<br/>' . "\n"
                . '<ATTACHMENT filename="photo.png" index="1"><s>[attachment=1]</s>photo.png<e>[/attachment]</e></ATTACHMENT></r>'),
            $post(2, 1, 4, self::NOW - 4500, '<r><QUOTE author="Mira" post_id="1" time="1699995000" user_id="3"><s>[quote="Mira" post_id=1 time=1699995000 user_id=3]</s>Welcome to the new board<e>[/quote]</e></QUOTE>' . "\n"
                . 'Thanks! Code:<br/>' . "\n" . '<CODE><s>[code]</s>echo "[b]not bold[/b]";<e>[/code]</e></CODE>' . "\n"
                . '<LIST><s>[list]</s><LI><s>[*]</s>one</LI><LI><s>[*]</s>two</LI><e>[/list]</e></LIST></r>', ['post_edit_count' => 2, 'post_edit_time' => self::NOW - 4400, 'post_edit_user' => 4]),
            $post(3, 1, 1, self::NOW - 4000, '<t>Hello from a visitor with *stars* and [b]literal[/b]</t>', ['post_username' => 'Visitor']),
            $post(4, 2, 2, self::NOW - 90000, '[b:abc12345]Old bold[/b:abc12345] text <!-- s:) --><img src="{SMILIES_PATH}/icon_e_smile.gif" alt=":)" title="Smile" /><!-- s:) --> and <!-- m --><a class="postlink" href="http://old.example.com/x">http://old.example.com/x</a><!-- m --> &amp; more', ['bbcode_uid' => 'abc12345']),
            $post(5, 1, 4, self::NOW - 3500, '<t>Rude words</t>', ['post_visibility' => 2, 'post_delete_user' => 2, 'post_delete_time' => self::NOW - 3400, 'post_delete_reason' => 'Rude']),
            $post(6, 4, 5, self::NOW - 3000, '<t>Cheap pills</t>'),
            $post(7, 5, 4, self::NOW - 1000, '<t>Secret team plans</t>', ['forum_id' => 3]),
            $post(8, 6, 3, self::NOW - 900, '<t>Lost</t>', ['forum_id' => 99]),
            $post(9, 1, 9, self::NOW - 3200, '<t>Glad to be here</t>'),
            $post(10, 7, 2, self::NOW - 80000, '<t>Be nice.</t>', ['forum_id' => 0]),
        ]);
        $insert('attachments', [
            ['attach_id' => 1, 'post_msg_id' => 1, 'topic_id' => 1, 'in_message' => 0, 'poster_id' => 3, 'is_orphan' => 0, 'physical_filename' => '2_photo0abc', 'real_filename' => 'photo.png', 'download_count' => 7, 'filetime' => self::NOW - 5000],
            ['attach_id' => 2, 'post_msg_id' => 2, 'topic_id' => 1, 'in_message' => 0, 'poster_id' => 4, 'is_orphan' => 0, 'physical_filename' => '2_archive0abc', 'real_filename' => 'archive.rar', 'download_count' => 0, 'filetime' => self::NOW - 4500],
            ['attach_id' => 3, 'post_msg_id' => 1, 'topic_id' => 1, 'in_message' => 0, 'poster_id' => 3, 'is_orphan' => 0, 'physical_filename' => '2_gone0abc', 'real_filename' => 'gone.png', 'download_count' => 0, 'filetime' => self::NOW - 5000],
            // Of a private message whose id is a post's, too.
            ['attach_id' => 4, 'post_msg_id' => 2, 'topic_id' => 0, 'in_message' => 1, 'poster_id' => 4, 'is_orphan' => 0, 'physical_filename' => '2_photo0abc', 'real_filename' => 'garden.png', 'download_count' => 1, 'filetime' => self::NOW - 700],
        ]);
        $insert('poll_options', [
            ['poll_option_id' => 1, 'topic_id' => 1, 'poll_option_text' => '<t>Red</t>', 'poll_option_total' => 1],
            ['poll_option_id' => 2, 'topic_id' => 1, 'poll_option_text' => '<t>Blue</t>', 'poll_option_total' => 1],
        ]);
        $insert('poll_votes', [
            ['topic_id' => 1, 'poll_option_id' => 1, 'vote_user_id' => 3], ['topic_id' => 1, 'poll_option_id' => 2, 'vote_user_id' => 4],
        ]);
        $insert('privmsgs', [
            ['msg_id' => 1, 'root_level' => 0, 'author_id' => 3, 'author_ip' => '192.0.2.50', 'message_time' => self::NOW - 800, 'message_subject' => 'Hello Jonas', 'message_text' => '<t>How are you?</t>', 'bbcode_uid' => ''],
            ['msg_id' => 2, 'root_level' => 1, 'author_id' => 4, 'author_ip' => '192.0.2.51', 'message_time' => self::NOW - 700, 'message_subject' => 'Re: Hello Jonas', 'message_text' => '<r><B><s>[b]</s>Fine<e>[/b]</e></B>, thanks: <ATTACHMENT filename="garden.png" index="0"><s>[attachment=0]</s>garden.png<e>[/attachment]</e></ATTACHMENT></r>', 'bbcode_uid' => ''],
        ]);
        $insert('privmsgs_to', [
            ['msg_id' => 1, 'user_id' => 4, 'author_id' => 3, 'pm_unread' => 0, 'folder_id' => 7], ['msg_id' => 1, 'user_id' => 3, 'author_id' => 3, 'pm_unread' => 0, 'folder_id' => -1],
            ['msg_id' => 2, 'user_id' => 3, 'author_id' => 4, 'pm_unread' => 1, 'folder_id' => 0], ['msg_id' => 2, 'user_id' => 4, 'author_id' => 4, 'pm_unread' => 0, 'folder_id' => -1],
        ]);
        $insert('privmsgs_folder', [['folder_id' => 7, 'user_id' => 4, 'folder_name' => 'Old &amp; new friends', 'pm_count' => 1]]);
        $insert('banlist', [
            ['ban_id' => 1, 'ban_userid' => 5, 'ban_start' => self::NOW - 100, 'ban_end' => 4_000_000_000, 'ban_exclude' => 0, 'ban_reason' => 'Spam &amp; ads'],
            ['ban_id' => 2, 'ban_userid' => 7, 'ban_start' => self::NOW - 100000, 'ban_end' => self::NOW - 50000, 'ban_exclude' => 0, 'ban_reason' => 'Long over'],
        ]);
        $insert('topics_watch', [['topic_id' => 1, 'user_id' => 4, 'notify_status' => 0]]);
        $insert('forums_watch', [['forum_id' => 2, 'user_id' => 3, 'notify_status' => 0]]);
        $insert('bookmarks', [['topic_id' => 1, 'user_id' => 5]]);
    }

    /** The columns the importer reads, named and typed as phpBB 3.3 names them. */
    private const array SCHEMA = [
        'CREATE TABLE phpbb_config (config_name VARCHAR(255) PRIMARY KEY, config_value VARCHAR(255), is_dynamic INTEGER DEFAULT 0)',
        'CREATE TABLE phpbb_groups (group_id INTEGER PRIMARY KEY, group_type INTEGER, group_name VARCHAR(255), group_desc TEXT DEFAULT \'\', group_desc_uid VARCHAR(8) DEFAULT \'\', group_colour VARCHAR(6) DEFAULT \'\')',
        'CREATE TABLE phpbb_users (user_id INTEGER PRIMARY KEY, user_type INTEGER, group_id INTEGER, username VARCHAR(255), username_clean VARCHAR(255), user_email VARCHAR(100), user_password VARCHAR(255), user_regdate INTEGER, user_lastvisit INTEGER, user_inactive_reason INTEGER, user_lang VARCHAR(30), user_timezone VARCHAR(100), user_allow_pm INTEGER, user_allow_viewonline INTEGER, user_avatar VARCHAR(255), user_avatar_type VARCHAR(255), user_sig TEXT, user_sig_bbcode_uid VARCHAR(8))',
        'CREATE TABLE phpbb_user_group (group_id INTEGER, user_id INTEGER, group_leader INTEGER DEFAULT 0, user_pending INTEGER)',
        'CREATE TABLE phpbb_oauth_accounts (user_id INTEGER, provider VARCHAR(255), oauth_provider_id TEXT, PRIMARY KEY (user_id, provider))',
        'CREATE TABLE phpbb_profile_fields_data (user_id INTEGER PRIMARY KEY, pf_phpbb_website VARCHAR(255), pf_phpbb_location VARCHAR(255))',
        'CREATE TABLE phpbb_forums (forum_id INTEGER PRIMARY KEY, parent_id INTEGER, left_id INTEGER, right_id INTEGER, forum_type INTEGER, forum_name VARCHAR(255), forum_desc TEXT, forum_desc_uid VARCHAR(8), forum_link VARCHAR(255), forum_status INTEGER, forum_rules TEXT, forum_rules_uid VARCHAR(8), forum_rules_link VARCHAR(255))',
        'CREATE TABLE phpbb_acl_options (auth_option_id INTEGER PRIMARY KEY, auth_option VARCHAR(50))',
        'CREATE TABLE phpbb_acl_roles_data (role_id INTEGER, auth_option_id INTEGER, auth_setting INTEGER)',
        'CREATE TABLE phpbb_acl_groups (group_id INTEGER, forum_id INTEGER, auth_option_id INTEGER, auth_role_id INTEGER, auth_setting INTEGER)',
        'CREATE TABLE phpbb_topics (topic_id INTEGER PRIMARY KEY, forum_id INTEGER, topic_poster INTEGER, topic_first_poster_name VARCHAR(255), topic_title VARCHAR(255), topic_time INTEGER, topic_views INTEGER, topic_status INTEGER, topic_type INTEGER, topic_time_limit INTEGER, topic_moved_id INTEGER, topic_visibility INTEGER, topic_delete_time INTEGER, topic_delete_reason VARCHAR(255), topic_delete_user INTEGER, poll_title VARCHAR(255), poll_start INTEGER, poll_length INTEGER, poll_max_options INTEGER, poll_last_vote INTEGER, poll_vote_change INTEGER)',
        'CREATE TABLE phpbb_posts (post_id INTEGER PRIMARY KEY, topic_id INTEGER, forum_id INTEGER, poster_id INTEGER, poster_ip VARCHAR(40), post_time INTEGER, post_username VARCHAR(255), post_subject VARCHAR(255), post_text TEXT, bbcode_uid VARCHAR(8), post_visibility INTEGER, post_edit_time INTEGER, post_edit_user INTEGER, post_edit_count INTEGER, post_delete_time INTEGER, post_delete_reason VARCHAR(255), post_delete_user INTEGER)',
        'CREATE TABLE phpbb_attachments (attach_id INTEGER PRIMARY KEY, post_msg_id INTEGER, topic_id INTEGER, in_message INTEGER, poster_id INTEGER, is_orphan INTEGER, physical_filename VARCHAR(255), real_filename VARCHAR(255), download_count INTEGER, filetime INTEGER)',
        'CREATE TABLE phpbb_poll_options (poll_option_id INTEGER, topic_id INTEGER, poll_option_text TEXT, poll_option_total INTEGER)',
        'CREATE TABLE phpbb_poll_votes (topic_id INTEGER, poll_option_id INTEGER, vote_user_id INTEGER)',
        'CREATE TABLE phpbb_privmsgs (msg_id INTEGER PRIMARY KEY, root_level INTEGER, author_id INTEGER, author_ip VARCHAR(40), message_time INTEGER, message_subject VARCHAR(255), message_text TEXT, bbcode_uid VARCHAR(8))',
        'CREATE TABLE phpbb_privmsgs_to (msg_id INTEGER, user_id INTEGER, author_id INTEGER, pm_unread INTEGER, folder_id INTEGER)',
        'CREATE TABLE phpbb_privmsgs_folder (folder_id INTEGER PRIMARY KEY, user_id INTEGER, folder_name VARCHAR(255), pm_count INTEGER)',
        'CREATE TABLE phpbb_banlist (ban_id INTEGER PRIMARY KEY, ban_userid INTEGER, ban_start INTEGER, ban_end INTEGER, ban_exclude INTEGER, ban_reason VARCHAR(255), ban_email VARCHAR(100) DEFAULT \'\')',
        'CREATE TABLE phpbb_topics_watch (topic_id INTEGER, user_id INTEGER, notify_status INTEGER)',
        'CREATE TABLE phpbb_forums_watch (forum_id INTEGER, user_id INTEGER, notify_status INTEGER)',
        'CREATE TABLE phpbb_bookmarks (topic_id INTEGER, user_id INTEGER)',
    ];
}
