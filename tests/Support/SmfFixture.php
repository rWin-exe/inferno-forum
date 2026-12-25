<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * A small SMF board to import, as SMF 2.1 or 2.0 keeps it: the tables and
 * columns SMF has (only those the importer reads), in SQLite, with text
 * HTML-escaped and line breaks as <br>, and files where SMF keeps them.
 */
final class SmfFixture
{
    public const int NOW = 1_700_000_000;

    /** Where SMF was installed, as its settings say. */
    private const string ROOT = '/srv/smf';

    private function __construct(public readonly string $directory, public readonly bool $v20)
    {
    }

    public static function create(bool $v20 = false): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-smf-' . bin2hex(random_bytes(6)), $v20);
        foreach (['attachments', 'attachments_2', 'custom_avatar', 'avatars/Actors'] as $folder) {
            mkdir($fixture->directory . '/board/' . $folder, 0o777, true);
        }
        $fixture->files();
        $fixture->database();
        return $fixture;
    }

    public function databasePath(): string
    {
        return $this->directory . '/smf.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    /** Profile fields of every type, and ignore lists. */
    public function addProfiles(): void
    {
        $db = $this->connection();
        $v20 = $this->v20;
        $db->execute('CREATE TABLE smf_custom_fields (id_field INTEGER PRIMARY KEY, col_name VARCHAR(12), field_name VARCHAR(40), field_desc VARCHAR(255), field_type VARCHAR(8), field_length INTEGER,
            field_options TEXT, show_reg INTEGER, show_display INTEGER, private INTEGER, active INTEGER, bbc INTEGER' . ($v20 ? '' : ', field_order INTEGER') . ')');
        $field = static fn (int $id, string $column, string $name, string $type, array $extra = []): array => [
            'id_field' => $id, 'col_name' => $column, 'field_name' => $name, 'field_desc' => '', 'field_type' => $type, 'field_length' => 255, 'field_options' => '',
            'show_reg' => 0, 'show_display' => 0, 'private' => 0, 'active' => 1, 'bbc' => 0, ...($v20 ? [] : ['field_order' => $id]), ...$extra,
        ];
        foreach ([
            // SMF 2.1's own: the location is part of every profile here, ICQ is gone.
            ...($v20 ? [] : [
                $field(1, 'cust_icq', 'ICQ', 'text'), $field(2, 'cust_loca', '{location}', 'text'),
                $field(3, 'cust_gender', '{gender}', 'radio', ['field_options' => '{gender_0},{gender_1},{gender_2}', 'field_desc' => '{gender_desc}', 'show_display' => 1]),
            ]),
            $field(4, 'cust_tent', 'Tent &amp; tarp', 'select', ['field_options' => 'Dome,Tunnel &amp; Co,None', 'field_desc' => 'Which &quot;kind&quot;?', 'show_reg' => 2]),
            $field(5, 'cust_veggie', 'Vegetarian', 'check'),
            $field(6, 'cust_notes', 'Notes', 'textarea', ['private' => 2, 'bbc' => 1, 'field_length' => 100]),
            $field(7, 'cust_secret', 'For the team', 'text', ['private' => 3]),
            $field(8, 'cust_old', 'Old', 'text', ['active' => 0]),
        ] as $row) {
            $db->insert('smf_custom_fields', $row, idColumn: null);
        }
        foreach ([[2, 'cust_icq', '123456'], [2, 'cust_gender', '{gender_2}'], [2, 'cust_tent', 'Tunnel &amp; Co'], [2, 'cust_veggie', '1'], [2, 'cust_notes', '[b]Pays[/b] late'], [2, 'cust_secret', 'Watch her'],
            [3, 'cust_tent', 'Hammock'], [3, 'cust_veggie', '0'], [3, 'cust_old', 'Something']] as [$member, $column, $value]) {
            $db->insert('smf_themes', ['id_member' => $member, 'id_theme' => 1, 'variable' => $column, 'value' => $value], idColumn: null);
        }
        $db->update('smf_members', ['pm_ignore_list' => '10,3,99', 'buddy_list' => '7', 'ignore_boards' => ',3,99'], ['id_member' => 2]);
        $db->insert('smf_settings', ['variable' => 'allow_ignore_boards', 'value' => '1'], idColumn: null);
    }

    /** Changes of members' warning levels, reports, and what nobody could register with. */
    public function addModeration(): void
    {
        $db = $this->connection();
        foreach ([
            'CREATE TABLE smf_log_comments (id_comment INTEGER PRIMARY KEY, id_member INTEGER, member_name VARCHAR(80), comment_type VARCHAR(8), id_recipient INTEGER, recipient_name VARCHAR(255), log_time INTEGER, id_notice INTEGER, counter INTEGER, body TEXT)',
            'CREATE TABLE smf_log_member_notices (id_notice INTEGER PRIMARY KEY, subject VARCHAR(255), body TEXT)',
            'CREATE TABLE smf_log_reported (id_report INTEGER PRIMARY KEY, id_msg INTEGER, id_topic INTEGER, id_board INTEGER, id_member INTEGER, membername VARCHAR(255), subject VARCHAR(255), body TEXT, time_started INTEGER, time_updated INTEGER, num_reports INTEGER, closed INTEGER, ignore_all INTEGER)',
            'CREATE TABLE smf_log_reported_comments (id_comment INTEGER PRIMARY KEY, id_report INTEGER, id_member INTEGER, membername VARCHAR(255), comment VARCHAR(255), time_sent INTEGER)',
        ] as $statement) {
            $db->execute($statement);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('smf_' . $table, $row, idColumn: null);
            }
        };
        $comment = static fn (int $id, int $by, string $type, int $percent, string $text, int $notice = 0): array => [
            'id_comment' => $id, 'id_member' => $by, 'member_name' => $by === 99 ? 'Old &amp; gone' : 'Jonas', 'comment_type' => $type, 'id_recipient' => 4, 'recipient_name' => 'Lena', 'log_time' => self::NOW - 1000 + $id, 'id_notice' => $notice, 'counter' => $percent, 'body' => $text,
        ];
        $insert('log_member_notices', [['id_notice' => 7, 'subject' => 'Your post', 'body' => 'Please [b]stop[/b].<br>The team']]);
        $insert('log_comments', [
            $comment(1, 3, 'warning', 20, 'Rude &quot;words&quot;', 7), $comment(2, 99, 'warning', 0, 'Only told'), $comment(3, 3, 'warning', -10, 'Better now'), $comment(4, 3, 'warntpl', 0, 'A template'),
        ]);
        // Levels from 35 on held posts back, and sink by 5 a day.
        $insert('settings', [['variable' => 'warning_settings', 'value' => '1,20,5'], ['variable' => 'warning_moderate', 'value' => '35'], ['variable' => 'warning_mute', 'value' => '60']]);
        $db->update('smf_members', ['warning' => 30], ['id_member' => 4]);
        $db->update('smf_members', ['warning' => 46], ['id_member' => 7]);
        $report = static fn (int $id, int $message, array $extra = []): array => [
            'id_report' => $id, 'id_msg' => $message, 'id_topic' => 1, 'id_board' => 1, 'id_member' => 3, 'membername' => 'Jonas', 'subject' => 'Re', 'body' => 'As it was [b]then[/b]', 'time_started' => self::NOW - 1000 + $id, 'time_updated' => self::NOW, 'num_reports' => 1, 'closed' => 0, 'ignore_all' => 0, ...$extra,
        ];
        $insert('log_reported', [$report(1, 2), $report(2, 0, ['id_member' => 4]), $report(3, 1, ['closed' => 1]), $report(4, 9, ['ignore_all' => 1])]);
        $insert('log_reported_comments', [
            ['id_comment' => 1, 'id_report' => 1, 'id_member' => 2, 'membername' => 'Mira', 'comment' => 'Not &quot;nice&quot;', 'time_sent' => self::NOW - 900],
            ['id_comment' => 2, 'id_report' => 1, 'id_member' => 0, 'membername' => 'Visitor', 'comment' => 'Me too', 'time_sent' => self::NOW - 800],
            ['id_comment' => 3, 'id_report' => 2, 'id_member' => 2, 'membername' => 'Mira', 'comment' => 'Her name', 'time_sent' => self::NOW - 700],
        ]);
        $insert('settings', [['variable' => 'reserveNames', 'value' => "Admin\nWebmaster\nBoss &amp; co"]]);
        $insert('ban_items', [
            ['id_ban' => 20, 'id_ban_group' => 4, 'id_member' => 0, 'email_address' => '%@spam.example'], ['id_ban' => 21, 'id_ban_group' => 4, 'id_member' => 0, 'email_address' => 'one@good.example'],
            // Over, and only kept from posting.
            ['id_ban' => 22, 'id_ban_group' => 2, 'id_member' => 0, 'email_address' => '%@over.example'], ['id_ban' => 23, 'id_ban_group' => 3, 'id_member' => 0, 'email_address' => '%@mute.example'],
        ]);
    }

    /** Smileys of the forum's own: one SMF comes with, two others, and one whose picture is gone. */
    public function addSmileys(): void
    {
        $directory = $this->directory . '/board/Smileys/ours';
        mkdir($directory, 0o777, true);
        foreach (['campfire.png' => 200, 'yes-sir.png' => 90] as $file => $colour) {
            $image = imagecreatetruecolor(20, 20);
            imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, $colour, 80, 40));
            imagepng($image, $directory . '/' . $file);
        }
        $db = $this->connection();
        $db->update('smf_settings', ['value' => '1'], ['variable' => 'smiley_enable']);
        $db->insert('smf_settings', ['variable' => 'smileys_dir', 'value' => self::ROOT . '/Smileys'], idColumn: null);
        $db->insert('smf_settings', ['variable' => 'smiley_sets_default', 'value' => 'ours'], idColumn: null);
        $db->execute('CREATE TABLE smf_smileys (id_smiley INTEGER PRIMARY KEY, code VARCHAR(30), ' . ($this->v20 ? 'filename VARCHAR(48), ' : '') . 'description VARCHAR(80), smiley_row INTEGER, smiley_order INTEGER, hidden INTEGER)');
        if (!$this->v20) {
            $db->execute('CREATE TABLE smf_smiley_files (id_smiley INTEGER, smiley_set VARCHAR(48), filename VARCHAR(48))');
        }
        foreach ([[1, ':)', 'Smiley', 'smiley.gif'], [2, ':camp_fire:', 'Around the &quot;fire&quot;', 'campfire.png'], [3, '&lt;yes&gt;', 'Yes', 'yes-sir.png'], [4, ':gone:', 'Gone', 'gone.gif']] as [$id, $code, $description, $file]) {
            $db->insert('smf_smileys', ['id_smiley' => $id, 'code' => $code, 'description' => $description, 'smiley_row' => 0, 'smiley_order' => $id, 'hidden' => 0, ...($this->v20 ? ['filename' => $file] : [])], idColumn: null);
            foreach ($this->v20 ? [] : ['default' => 'other.gif', 'ours' => $file] as $set => $name) {
                $db->insert('smf_smiley_files', ['id_smiley' => $id, 'smiley_set' => $set, 'filename' => $name], idColumn: null);
            }
        }
        $db->update('smf_messages', ['body' => 'Glad to be here :camp_fire: &lt;yes&gt; :gone: :) :D'], ['id_msg' => 9]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-smf-')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** A password as SMF stores it: bcrypt (2.1) or sha1 (2.0) of the lower-case sign-in name and the password. */
    public function password(string $memberName, string $password): string
    {
        return $this->v20
            ? sha1(strtolower($memberName) . $password)
            : password_hash(mb_strtolower($memberName) . $password, PASSWORD_BCRYPT, ['cost' => 4]);
    }

    /** The name SMF 2.1 gives an attachment's file ("1_abc.dat"); 2.0 leaves out ".dat". */
    public function attachmentName(int $id, string $hash): string
    {
        return $id . '_' . $hash . ($this->v20 ? '' : '.dat');
    }

    private function files(): void
    {
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 40, 120, 200));
        $board = $this->directory . '/board';
        imagepng($image, $board . '/attachments/' . $this->attachmentName(1, 'aaaa1111'));
        imagepng($image, $board . ($this->v20 ? '/attachments/' : '/attachments_2/') . $this->attachmentName(2, 'bbbb2222'));
        file_put_contents($board . '/attachments/' . $this->attachmentName(7, 'cccc3333'), "Rar!\x1a\x07\x00 not really");
        // A file from before SMF 2.0, named after the attachment.
        imagepng($image, $board . '/attachments/8_old_photo_png' . md5('old_photo.png'));
        imagepng($image, $board . '/custom_avatar/avatar_2_1700000000.png');
        imagepng($image, $board . '/avatars/Actors/jonas.png');
    }

    private function database(): void
    {
        $db = $this->connection();
        foreach ($this->schema() as $sql) {
            $db->execute($sql);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('smf_' . $table, $row, idColumn: null);
            }
        };
        $v20 = $this->v20;
        $br = $v20 ? '<br />' : '<br>';
        $ip = static fn (string $address): string => $v20 ? $address : (string) inet_pton($address);

        $settings = [
            'smfVersion' => $v20 ? '2.0.19' : '2.1.6',
            'global_character_set' => 'UTF-8',
            'attachmentUploadDir' => $v20 ? self::ROOT . '/attachments' : json_encode(['1' => self::ROOT . '/attachments', '2' => self::ROOT . '/attachments_2']),
            'currentAttachmentUploadDir' => '1',
            'custom_avatar_dir' => self::ROOT . '/custom_avatar',
            'avatar_directory' => self::ROOT . '/avatars',
            'recycle_enable' => '1',
            'recycle_board' => '6',
            'deny_boards_access' => '1',
            'default_timezone' => $v20 ? 'UTC' : 'Europe/Berlin',
            'time_offset' => '0',
            'language' => 'english',
            'smiley_enable' => '0',
        ];
        $insert('settings', array_map(static fn (string $name, string $value): array => ['variable' => $name, 'value' => $value], array_keys($settings), $settings));

        $group = static fn (int $id, string $name, int $minPosts = -1, string $colour = '', array $extra = []): array => ['id_group' => $id, 'group_name' => $name, 'min_posts' => $minPosts, 'online_color' => $colour, ...$extra];
        $insert('membergroups', [
            $group(1, 'Administrator', -1, '#FF0000'), $group(2, 'Global Moderator', -1, '#0000FF'), $group(3, 'Moderator'),
            $group(4, 'Newbie', 0), $group(5, 'Jr. Member', 50), $group(6, 'Full Member', 100),
            $group(9, 'Team &amp; Friends', -1, '#C71585', ['group_type' => 2, 'description' => 'For [friends] &amp; helpers']), $group(10, 'Helpers', extra: ['group_type' => 2]),
            $group(11, 'VIP', -1, 'gray', ['group_type' => 1]),
            // One group of each other kind.
            $group(12, 'Photo club', extra: ['group_type' => 3]), $group(13, 'Jury'), $group(14, 'Secret circle', extra: ['group_type' => 3, 'hidden' => 2]), $group(15, 'Donors'),
        ]);
        $insert('group_moderators', [
            ['id_group' => 9, 'id_member' => 2], ['id_group' => 13, 'id_member' => 3], ['id_group' => 10, 'id_member' => 2], ['id_group' => 1, 'id_member' => 1],
        ]);
        $request = static fn (int $id, int $member, int $group, string $reason, int $status = 0): array => [
            'id_request' => $id, 'id_member' => $member, 'id_group' => $group, 'time_applied' => self::NOW - 1000 + $id, 'reason' => $reason, ...($v20 ? [] : ['status' => $status]),
        ];
        $insert('log_group_requests', [
            $request(1, 7, 9, 'I know &quot;everyone&quot;'), $request(2, 7, 10, 'Me too'),
            // SMF 2.1 keeps what was answered.
            ...($v20 ? [] : [$request(3, 11, 9, 'Please', 2)]),
        ]);
        $insert('permissions', [['id_group' => 10, 'permission' => 'moderate_forum', 'add_deny' => 1], ['id_group' => 9, 'permission' => 'post_reply_any', 'add_deny' => 1]]);

        $member = fn (int $id, string $login, string $name, string $email, string $password, array $extra = []): array => [
            'id_member' => $id, 'member_name' => $login, 'real_name' => $name, 'passwd' => $this->password($login, $password),
            'email_address' => $email, 'id_group' => 0, 'additional_groups' => '', 'id_post_group' => 4, 'date_registered' => self::NOW - 86400 * 400 + $id,
            'last_login' => self::NOW - 3600, 'is_activated' => 1, 'lngfile' => '', 'signature' => '', 'website_url' => '', 'avatar' => '', 'usertitle' => '',
            'show_online' => 1, 'pm_receive_from' => 1, 'time_offset' => 0, 'member_ip' => $ip('192.0.2.200'),
            ...($v20 ? ['location' => '', 'message_labels' => ''] : ['timezone' => '']),
            ...$extra,
        ];
        $insert('members', [
            $member(1, 'admin', 'Admin', 'founder@old.example', 'Founder-pass-123', ['id_group' => 1]),
            // Signs in as "mira_login", shown as "Mira".
            $member(2, 'mira_login', 'Mira', 'mira@old.example', 'Mira-pass-1234', [
                'additional_groups' => '9', 'id_post_group' => 6, 'lngfile' => 'german_informal', 'website_url' => 'https://mira.example',
                'signature' => '[i]Cheers, Mira[/i] :)', 'usertitle' => 'Night &amp; owl', 'show_online' => 0,
                ...($v20 ? ['location' => 'Hamburg', 'time_offset' => 1, 'message_labels' => 'Home,Work &amp; more'] : ['timezone' => 'America/Toronto']),
            ]),
            $member(3, 'jonas', 'Jonas', 'jonas@old.example', 'test12345', [
                ...($v20 ? ['message_labels' => 'Secret'] : []),
                'id_group' => 2, 'avatar' => 'Actors/jonas.png', 'time_offset' => -3.5, ...($v20 ? [] : ['timezone' => 'UTC']),
                // SMF 2.1 replaces a 2.0 hash when the member next signs in, which Jonas had not.
                'passwd' => sha1('jonas' . 'test12345'),
            ]),
            $member(4, 'lena', 'Lena', 'lena@old.example', 'Lena-pass-1234', ['is_activated' => 11, 'additional_groups' => '9', 'avatar' => 'https://elsewhere.example/a.png']),
            $member(5, 'sleepy', 'Sleepy', 'sleepy@old.example', 'Sleepy-pass-123', ['is_activated' => 0]),
            $member(6, 'waiting', 'Waiting', 'waiting@old.example', 'Waiting-pass-123', ['is_activated' => 3]),
            $member(7, 'twin', 'Twin', 'MIRA@old.example', 'Twin-pass-12345'),
            // The administrator of the new board, who had an account on the old one too.
            $member(8, 'keeper', 'Keeper', 'ADMIN@example.test', 'Keeper-pass-123'),
            $member(9, 'empty', 'Empty', 'empty@old.example', 'unused', ['passwd' => '']),
            $member(10, 'pardoned', 'Pardoned', 'pardoned@old.example', 'Pardoned-pass-1'),
            $member(11, 'helper', 'Helper', 'helper@old.example', 'Helper-pass-123', ['id_group' => 10]),
            $member(12, 'muted', 'Muted', 'muted@old.example', 'Muted-pass-1234'),
            $member(13, 'leaving', 'Leaving', 'leaving@old.example', 'Leaving-pass-123', ['is_activated' => 4]),
        ]);
        $insert('themes', [
            ['id_member' => 0, 'id_theme' => 1, 'variable' => 'theme_dir', 'value' => self::ROOT . '/Themes/default'],
            ...($v20 ? [] : [['id_member' => 2, 'id_theme' => 1, 'variable' => 'cust_loca', 'value' => 'Hamburg']]),
        ]);

        $insert('categories', [
            ['id_cat' => 1, 'cat_order' => 1, 'name' => 'Main &amp; More', ...($v20 ? [] : ['description' => ''])],
            ['id_cat' => 2, 'cat_order' => 2, 'name' => 'Elsewhere', ...($v20 ? [] : ['description' => 'Other places'])],
        ]);
        $board = static fn (int $id, int $category, int $parent, int $level, int $order, string $name, string $groups, array $extra = []): array => [
            'id_board' => $id, 'id_cat' => $category, 'id_parent' => $parent, 'child_level' => $level, 'board_order' => $order, 'name' => $name,
            'description' => '', 'member_groups' => $groups, 'id_profile' => 1, 'redirect' => '', ...($v20 ? [] : ['deny_member_groups' => '']), ...$extra,
        ];
        $insert('boards', [
            $board(1, 1, 0, 0, 1, 'General', '-1,0,2', ['description' => '<b>Talk</b> about &lt;anything&gt;']),
            $board(2, 1, 0, 0, 2, 'Staff room', '2'),
            $board(3, 1, 2, 1, 3, 'Staff archive', '2'),
            $board(4, 2, 0, 0, 7, 'Our shop', '0', ['redirect' => 'https://shop.example', ...($v20 ? [] : ['deny_member_groups' => '-1'])]),
            $board(5, 1, 0, 0, 4, 'Seniors', '6'),
            $board(6, 2, 0, 0, 6, 'Recycle Bin', '2'),
            $board(7, 1, 0, 0, 5, 'Lounge', '0,11', ['count_posts' => 1, ...($v20 ? [] : ['deny_member_groups' => '9'])]),
            $board(8, 1, 0, 0, 8, 'News', '-1,0,2,9', ['id_profile' => 4]),
            $board(9, 1, 0, 0, 9, 'Applications', '0,2,9', ['id_profile' => 5]),
        ]);
        // The default profile, "read only" and one of the forum's own: topics that wait for approval, replies to one's own.
        $may = static fn (int $profile, int $group, array $permissions, int $granted = 1): array => array_map(
            static fn (string $permission): array => ['id_group' => $group, 'id_profile' => $profile, 'permission' => $permission, 'add_deny' => $granted],
            $permissions,
        );
        $insert('board_permissions', [
            ...array_merge(...array_map(static fn (int $group): array => $may(1, $group, ['post_new', 'post_reply_any', 'post_reply_own', 'poll_vote']), [0, 2, 9, 11])),
            ...$may(4, 2, ['post_new', 'post_reply_any']), ...$may(4, 0, ['poll_vote']),
            ...$may(5, 0, ['post_unapproved_topics', 'post_reply_own']), ...$may(5, 2, ['post_new', 'post_reply_any']),
            // Friends of the team may answer in the news; one permission was given and denied again.
            ...$may(4, 9, ['post_reply_any', 'post_new']), ...$may(4, 9, ['post_new'], 0),
        ]);
        $insert('moderators', [['id_board' => 1, 'id_member' => 11]]);

        $topic = static fn (int $id, int $board, int $first, int $last, int $starter, array $extra = []): array => [
            'id_topic' => $id, 'id_board' => $board, 'id_first_msg' => $first, 'id_last_msg' => $last, 'id_member_started' => $starter,
            'is_sticky' => 0, 'locked' => 0, 'num_views' => 0, 'id_poll' => 0, 'id_previous_board' => 0, 'id_previous_topic' => 0, 'approved' => 1,
            ...($v20 ? [] : ['id_redirect_topic' => 0, 'redirect_expires' => 0]), ...$extra,
        ];
        $insert('topics', [
            $topic(1, 1, 1, 14, 2, ['num_views' => 42, 'id_poll' => 1]),
            $topic(2, 1, 4, 4, 1, ['is_sticky' => 1, 'locked' => 1, 'id_poll' => 2]),
            // The notice SMF 2.1 leaves where a topic was moved from (in 2.0 it is a topic like any other).
            $topic(3, 7, 15, 15, 2, $v20 ? [] : ['locked' => 1, 'id_redirect_topic' => 1]),
            // A whole topic in the recycle bin, and posts recycled one by one from topic 1.
            $topic(4, 6, 6, 6, 4, ['id_previous_board' => 1]),
            $topic(5, 2, 7, 7, 3),
            $topic(6, 99, 8, 8, 2),
            $topic(7, 6, 5, 5, 3, ['id_previous_topic' => 1]),
            $topic(8, 1, 12, 12, 2, ['approved' => 0]),
            // In the recycle bin, from nowhere known.
            $topic(9, 6, 10, 10, 1),
        ]);
        $message = static fn (int $id, int $topic, int $board, int $poster, string $name, int $time, string $subject, string $body, array $extra = []): array => [
            'id_msg' => $id, 'id_topic' => $topic, 'id_board' => $board, 'id_member' => $poster, 'poster_name' => $name, 'poster_time' => $time,
            'subject' => $subject, 'body' => $body, 'poster_ip' => $ip('192.0.2.' . $id), 'smileys_enabled' => 1, 'modified_time' => 0,
            'modified_name' => '', 'approved' => 1, ...$extra,
        ];
        $quote = $v20 ? 'link=topic=1.msg1#msg1' : 'link=msg=1';
        $insert('messages', [
            $message(1, 1, 1, 2, 'Mira', self::NOW - 5000, 'Welcome &amp; hello!', "Welcome to the [b]new[/b] board :){$br}See [url=https://example.com/a_b]our site[/url]:{$br}[attach id=1]photo.png[/attach]"),
            $message(2, 1, 1, 3, 'Jonas', self::NOW - 4500, 'Re: Welcome &amp; hello!',
                "[quote author=Mira {$quote} date=1699995000]Welcome to the new board[/quote]{$br}Thanks! Code:{$br}"
                . "[code]echo &quot;[b]not bold[/b]&quot;;{$br}&nbsp; indented[/code]{$br}[list]{$br}[li]one[/li]{$br}[li]two[/li]{$br}[/list]",
                ['modified_time' => self::NOW - 4400, 'modified_name' => 'Jonas']),
            $message(3, 1, 1, 0, 'Visitor', self::NOW - 4000, 'Re: Welcome', 'Hello from a visitor with *stars* and &lt;b&gt;literal&lt;/b&gt; &#9829; &#128512;', ['poster_ip' => $ip('2001:db8::3')]),
            $message(4, 2, 1, 1, 'Admin', self::NOW - 90000, 'Old announcement', "[me=Admin]waves[/me]{$br}[s]Old[/s] text :D and http://old.example.com/x &amp; more"),
            $message(5, 7, 6, 3, 'Jonas', self::NOW - 3500, 'Re: Welcome', 'Rude words'),
            $message(6, 4, 6, 4, 'Lena', self::NOW - 3000, 'Buy now', 'Cheap pills'),
            $message(7, 5, 2, 3, 'Jonas', self::NOW - 1000, 'Staff only', 'Secret team plans'),
            $message(8, 6, 99, 2, 'Mira', self::NOW - 900, 'Gone', 'Lost'),
            $message(9, 1, 1, 8, 'Keeper', self::NOW - 3200, 'Re: Welcome', 'Glad to be here'),
            $message(10, 9, 6, 1, 'Admin', self::NOW - 2900, 'Old junk', 'Nobody knows where this came from'),
            $message(11, 1, 1, 2, 'Mira', self::NOW - 3100, 'Re: Welcome', 'Awaiting approval', ['approved' => 0]),
            $message(12, 8, 1, 2, 'Mira', self::NOW - 700, 'Waiting thread', 'Waiting thread post', ['approved' => 0]),
            $message(13, 1, 1, 2, 'Mira', self::NOW - 3000, 'Re: Welcome', 'No smiley :)', ['smileys_enabled' => 0]),
            $message(14, 1, 1, 2, 'Mira', self::NOW - 2800, 'Re: Welcome',
                "[member=3]Jonas[/member], see [time]1700000000[/time]:&nbsp; ;D :-[ 8){$br}[nobbc]&#91;b&#93;raw&#91;/b&#93;[/nobbc]{$br}"
                . "[youtube]dQw4w9WgXcQ[/youtube]{$br}[attach id=2]second.png[/attach]{$br}[member=999]Ghost[/member]"),
            $message(15, 3, 7, 2, 'Mira', self::NOW - 2700, 'MOVED: Welcome', 'This topic has been moved to [iurl]https://old.example/index.php?topic=1.0[/iurl].'),
        ]);

        $attachment = fn (int $id, int $message, string $name, string $hash, array $extra = []): array => [
            'id_attach' => $id, 'id_msg' => $message, 'id_member' => 0, 'id_folder' => 1, 'attachment_type' => 0, 'filename' => $name,
            'file_hash' => $hash, 'downloads' => 0, 'approved' => 1, ...$extra,
        ];
        $insert('attachments', [
            $attachment(1, 1, 'photo.png', 'aaaa1111', ['downloads' => 7]),
            $attachment(2, 14, 'second.png', 'bbbb2222', ['id_folder' => $v20 ? 1 : 2]),
            $attachment(3, 1, 'gone.png', 'dddd4444'),
            $attachment(4, 2, 'waiting.png', 'aaaa1111', ['approved' => 0]),
            // The thumbnail SMF made of the photo.
            $attachment(5, 1, 'photo.png_thumb', 'eeee5555', ['attachment_type' => 3]),
            // Mira's uploaded avatar.
            $attachment(6, 0, 'avatar_2_1700000000.png', '', ['id_member' => 2, 'attachment_type' => 1]),
            $attachment(7, 2, 'archive.rar', 'cccc3333'),
            $attachment(8, 9, 'old photo.png', ''),
        ]);

        $insert('polls', [
            ['id_poll' => 1, 'question' => 'Favourite [b]colour[/b]?', 'voting_locked' => 0, 'max_votes' => 2, 'expire_time' => 0, 'hide_results' => 1,
                'change_vote' => 1, 'guest_vote' => 1, 'num_guest_voters' => 3, 'id_member' => 2, 'poster_name' => 'Mira'],
            ['id_poll' => 2, 'question' => 'Keep the old rules?', 'voting_locked' => 1, 'max_votes' => 1, 'expire_time' => 0, 'hide_results' => 2,
                'change_vote' => 0, 'guest_vote' => 0, 'num_guest_voters' => 0, 'id_member' => 1, 'poster_name' => 'Admin'],
        ]);
        $insert('poll_choices', [
            ['id_poll' => 1, 'id_choice' => 0, 'label' => 'Red', 'votes' => 5],
            ['id_poll' => 1, 'id_choice' => 1, 'label' => 'Blue &amp; grey', 'votes' => 1],
            ['id_poll' => 1, 'id_choice' => 2, 'label' => 'Green', 'votes' => 0],
            ['id_poll' => 2, 'id_choice' => 0, 'label' => 'Yes', 'votes' => 1],
            ['id_poll' => 2, 'id_choice' => 1, 'label' => 'No', 'votes' => 0],
        ]);
        $insert('log_polls', [
            ['id_poll' => 1, 'id_member' => 2, 'id_choice' => 0],
            ['id_poll' => 1, 'id_member' => 3, 'id_choice' => 0],
            ['id_poll' => 1, 'id_member' => 3, 'id_choice' => 1],
            ['id_poll' => 2, 'id_member' => 3, 'id_choice' => 0],
        ]);

        $pm = static fn (int $id, int $head, int $from, string $name, string $subject, string $body, int $time, int $deleted = 0): array => [
            'id_pm' => $id, 'id_pm_head' => $head, 'id_member_from' => $from, 'from_name' => $name, 'subject' => $subject, 'body' => $body,
            'msgtime' => $time, 'deleted_by_sender' => $deleted,
        ];
        $insert('personal_messages', [
            $pm(1, 1, 2, 'Mira', 'Hello Jonas', 'How are you?', self::NOW - 800),
            $pm(2, 1, 3, 'Jonas', 'Re: Hello Jonas', '[b]Fine[/b], thanks', self::NOW - 700),
            $pm(3, 3, 1, 'Admin', 'Team meeting', 'Tomorrow at ten.', self::NOW - 600),
            $pm(4, 4, 1, 'Admin', 'Three of us', 'Hello both.', self::NOW - 500),
            // Deleted by everyone who had it: gone.
            $pm(5, 5, 1, 'Admin', 'Gone', 'Nobody kept this.', self::NOW - 400, 1),
            // From SMF itself.
            $pm(6, 6, 0, 'SMF', 'Welcome', 'Welcome to the board', self::NOW - 300),
        ]);
        $recipient = static fn (int $pm, int $member, int $read, int $bcc = 0, int $deleted = 0, string $labels = '-1'): array => [
            'id_pm' => $pm, 'id_member' => $member, 'bcc' => $bcc, 'is_read' => $read, 'deleted' => $deleted, ...($v20 ? ['labels' => $labels] : []),
        ];
        $insert('pm_recipients', [
            $recipient(1, 3, 1), $recipient(2, 2, 0),
            $recipient(3, 2, 1, labels: '-1,1'), $recipient(3, 3, 0, bcc: 1, labels: '0'),
            $recipient(4, 2, 1), $recipient(4, 3, 1, deleted: 1),
            $recipient(5, 4, 1, deleted: 1),
            $recipient(6, 2, 0),
        ]);
        if (!$v20) {
            $insert('pm_labels', [['id_label' => 1, 'id_member' => 2, 'name' => 'Home'], ['id_label' => 2, 'id_member' => 2, 'name' => 'Work &amp; more'], ['id_label' => 3, 'id_member' => 3, 'name' => 'Secret']]);
            $insert('pm_labeled_messages', [['id_label' => 2, 'id_pm' => 3], ['id_label' => 3, 'id_pm' => 3]]);
        }

        $insert('ban_groups', [
            ['id_ban_group' => 1, 'name' => 'spammer', 'ban_time' => self::NOW - 100, 'expire_time' => null, 'cannot_access' => 1, 'cannot_login' => 0, 'cannot_post' => 0, 'reason' => 'Spam &amp; ads'],
            ['id_ban_group' => 2, 'name' => 'past', 'ban_time' => self::NOW - 100000, 'expire_time' => self::NOW - 50000, 'cannot_access' => 1, 'cannot_login' => 0, 'cannot_post' => 0, 'reason' => 'Long over'],
            ['id_ban_group' => 3, 'name' => 'mute', 'ban_time' => self::NOW - 100, 'expire_time' => null, 'cannot_access' => 0, 'cannot_login' => 0, 'cannot_post' => 1, 'reason' => 'Calm down'],
            ['id_ban_group' => 4, 'name' => 'address', 'ban_time' => self::NOW - 100, 'expire_time' => null, 'cannot_access' => 1, 'cannot_login' => 0, 'cannot_post' => 0, 'reason' => ''],
        ]);
        $insert('ban_items', [
            ['id_ban' => 1, 'id_ban_group' => 1, 'id_member' => 4],
            ['id_ban' => 2, 'id_ban_group' => 2, 'id_member' => 10],
            ['id_ban' => 3, 'id_ban_group' => 3, 'id_member' => 12],
            ['id_ban' => 4, 'id_ban_group' => 4, 'id_member' => 0],
        ]);

        $insert('log_notify', [
            ['id_member' => 3, 'id_topic' => 1, 'id_board' => 0],
            ['id_member' => 2, 'id_topic' => 2, 'id_board' => 0],
            ['id_member' => 2, 'id_topic' => 0, 'id_board' => 1],
            ['id_member' => 3, 'id_topic' => 0, 'id_board' => 1],
        ]);
        if (!$v20) {
            $insert('user_alerts_prefs', [
                ['id_member' => 0, 'alert_pref' => 'topic_notify', 'alert_value' => 1],
                ['id_member' => 0, 'alert_pref' => 'board_notify', 'alert_value' => 1],
                ['id_member' => 0, 'alert_pref' => 'msg_notify_pref', 'alert_value' => 1],
                // Jonas wanted e-mails about topics; Mira about the General board.
                ['id_member' => 3, 'alert_pref' => 'topic_notify', 'alert_value' => 3],
                ['id_member' => 2, 'alert_pref' => 'board_notify_1', 'alert_value' => 2],
            ]);
            $insert('user_likes', [
                ['id_member' => 3, 'content_type' => 'msg', 'content_id' => 1, 'like_time' => self::NOW - 4400],
                ['id_member' => 8, 'content_type' => 'msg', 'content_id' => 1, 'like_time' => self::NOW - 4300],
                ['id_member' => 2, 'content_type' => 'msg', 'content_id' => 2, 'like_time' => self::NOW - 4200],
                ['id_member' => 2, 'content_type' => 'event', 'content_id' => 2, 'like_time' => self::NOW - 4100],
            ]);
        }
    }

    /**
     * The columns the importer reads, named as SMF names them.
     *
     * @return list<string>
     */
    private function schema(): array
    {
        $v20 = $this->v20;
        return [
            'CREATE TABLE smf_settings (variable VARCHAR(255) PRIMARY KEY, value TEXT)',
            'CREATE TABLE smf_membergroups (id_group INTEGER PRIMARY KEY, group_name VARCHAR(80), description TEXT DEFAULT \'\', min_posts INTEGER, online_color VARCHAR(20) DEFAULT \'\',
                group_type INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0)',
            'CREATE TABLE smf_group_moderators (id_group INTEGER, id_member INTEGER)',
            'CREATE TABLE smf_log_group_requests (id_request INTEGER PRIMARY KEY, id_member INTEGER, id_group INTEGER, time_applied INTEGER, reason TEXT' . ($v20 ? '' : ', status INTEGER') . ')',
            'CREATE TABLE smf_permissions (id_group INTEGER, permission VARCHAR(30), add_deny INTEGER)',
            'CREATE TABLE smf_board_permissions (id_group INTEGER, id_profile INTEGER, permission VARCHAR(30), add_deny INTEGER)',
            'CREATE TABLE smf_members (id_member INTEGER PRIMARY KEY, member_name VARCHAR(80), real_name VARCHAR(255), passwd VARCHAR(64), email_address VARCHAR(255),
                id_group INTEGER, additional_groups VARCHAR(255), id_post_group INTEGER, date_registered INTEGER, last_login INTEGER, is_activated INTEGER,
                lngfile VARCHAR(255), signature TEXT, website_url VARCHAR(255), avatar VARCHAR(255), usertitle VARCHAR(255), show_online INTEGER,
                pm_receive_from INTEGER, pm_ignore_list VARCHAR(255) DEFAULT \'\', warning INTEGER DEFAULT 0, ignore_boards TEXT DEFAULT \'\', buddy_list TEXT DEFAULT \'\', time_offset FLOAT, member_ip ' . ($v20 ? 'VARCHAR(255)' : 'BLOB') . ($v20 ? ', location VARCHAR(255), message_labels TEXT' : ', timezone VARCHAR(80)') . ')',
            'CREATE TABLE smf_themes (id_member INTEGER, id_theme INTEGER, variable VARCHAR(255), value TEXT)',
            'CREATE TABLE smf_categories (id_cat INTEGER PRIMARY KEY, cat_order INTEGER, name VARCHAR(255)' . ($v20 ? '' : ', description TEXT') . ')',
            'CREATE TABLE smf_boards (id_board INTEGER PRIMARY KEY, id_cat INTEGER, child_level INTEGER, id_parent INTEGER, board_order INTEGER, name VARCHAR(255),
                description TEXT, member_groups VARCHAR(255), id_profile INTEGER, redirect VARCHAR(255), count_posts INTEGER DEFAULT 0' . ($v20 ? '' : ', deny_member_groups VARCHAR(255)') . ')',
            'CREATE TABLE smf_moderators (id_board INTEGER, id_member INTEGER)',
            'CREATE TABLE smf_topics (id_topic INTEGER PRIMARY KEY, is_sticky INTEGER, id_board INTEGER, id_first_msg INTEGER, id_last_msg INTEGER,
                id_member_started INTEGER, id_poll INTEGER, id_previous_board INTEGER, id_previous_topic INTEGER, num_views INTEGER, locked INTEGER,
                approved INTEGER' . ($v20 ? '' : ', redirect_expires INTEGER, id_redirect_topic INTEGER') . ')',
            'CREATE TABLE smf_messages (id_msg INTEGER PRIMARY KEY, id_topic INTEGER, id_board INTEGER, poster_time INTEGER, id_member INTEGER, subject VARCHAR(255),
                poster_name VARCHAR(255), poster_ip ' . ($v20 ? 'VARCHAR(255)' : 'BLOB') . ', smileys_enabled INTEGER, modified_time INTEGER, modified_name VARCHAR(255),
                body TEXT, approved INTEGER)',
            'CREATE TABLE smf_attachments (id_attach INTEGER PRIMARY KEY, id_msg INTEGER, id_member INTEGER, id_folder INTEGER, attachment_type INTEGER,
                filename VARCHAR(255), file_hash VARCHAR(40), downloads INTEGER, approved INTEGER)',
            'CREATE TABLE smf_polls (id_poll INTEGER PRIMARY KEY, question VARCHAR(255), voting_locked INTEGER, max_votes INTEGER, expire_time INTEGER,
                hide_results INTEGER, change_vote INTEGER, guest_vote INTEGER, num_guest_voters INTEGER, id_member INTEGER, poster_name VARCHAR(255))',
            'CREATE TABLE smf_poll_choices (id_poll INTEGER, id_choice INTEGER, label VARCHAR(255), votes INTEGER)',
            'CREATE TABLE smf_log_polls (id_poll INTEGER, id_member INTEGER, id_choice INTEGER)',
            'CREATE TABLE smf_personal_messages (id_pm INTEGER PRIMARY KEY, id_pm_head INTEGER, id_member_from INTEGER, deleted_by_sender INTEGER,
                from_name VARCHAR(255), msgtime INTEGER, subject VARCHAR(255), body TEXT)',
            'CREATE TABLE smf_pm_recipients (id_pm INTEGER, id_member INTEGER, bcc INTEGER, is_read INTEGER, deleted INTEGER' . ($v20 ? ', labels TEXT' : '') . ')',
            ...($v20 ? [] : [
                'CREATE TABLE smf_pm_labels (id_label INTEGER PRIMARY KEY, id_member INTEGER, name VARCHAR(30))',
                'CREATE TABLE smf_pm_labeled_messages (id_label INTEGER, id_pm INTEGER)',
            ]),
            'CREATE TABLE smf_ban_groups (id_ban_group INTEGER PRIMARY KEY, name VARCHAR(20), ban_time INTEGER, expire_time INTEGER, cannot_access INTEGER,
                cannot_register INTEGER DEFAULT 0, cannot_login INTEGER, cannot_post INTEGER, reason VARCHAR(255))',
            'CREATE TABLE smf_ban_items (id_ban INTEGER PRIMARY KEY, id_ban_group INTEGER, id_member INTEGER, email_address VARCHAR(255) DEFAULT \'\')',
            'CREATE TABLE smf_log_notify (id_member INTEGER, id_topic INTEGER, id_board INTEGER)',
            ...($v20 ? [] : [
                'CREATE TABLE smf_user_alerts_prefs (id_member INTEGER, alert_pref VARCHAR(32), alert_value INTEGER)',
                'CREATE TABLE smf_user_likes (id_member INTEGER, content_type CHAR(6), content_id INTEGER, like_time INTEGER)',
            ]),
        ];
    }
}
