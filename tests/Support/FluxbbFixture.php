<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * A small FluxBB 1.5 forum in SQLite, or a PunBB 1.4 one with the
 * extensions PunBB's makers offered, written for the importer's tests: only
 * the tables and columns the importer reads, and content that exercises each
 * of its rules.
 */
final class FluxbbFixture
{
    public const int NOW = 1_700_000_000;

    private function __construct(public readonly string $directory, public readonly bool $punbb)
    {
    }

    public static function create(bool $punbb = false): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-fluxbb-' . bin2hex(random_bytes(6)), $punbb);
        mkdir($fixture->directory . '/board/img/avatars', 0o777, true);
        mkdir($fixture->directory . '/board/extensions/pun_attachment/attachments/2023', 0o777, true);
        mkdir($fixture->directory . '/target');
        $image = imagecreatetruecolor(64, 64);
        imagepng($image, $fixture->directory . '/board/img/avatars/3.png');
        imagepng($image, $fixture->directory . '/board/extensions/pun_attachment/attachments/2023/f00.attach');
        $db = $fixture->connection();
        $fixture->tables($db);
        $fixture->rows($db);
        return $fixture;
    }

    public function databasePath(): string
    {
        return $this->directory . '/fluxbb.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-fluxbb-') || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** Private messages and blocked members as Visman's FluxBB keeps them, and a poll of its. */
    public function addVismansMessages(): void
    {
        $db = $this->connection();
        foreach ([
            'CREATE TABLE pms_new_topics (id INTEGER PRIMARY KEY, topic VARCHAR(255), starter VARCHAR(200), starter_id INTEGER, to_user VARCHAR(200), to_id INTEGER, replies INTEGER, last_posted INTEGER, last_poster INTEGER, see_st INTEGER, see_to INTEGER, topic_st INTEGER, topic_to INTEGER)',
            'CREATE TABLE pms_new_posts (id INTEGER PRIMARY KEY, poster VARCHAR(200), poster_id INTEGER, poster_ip VARCHAR(39), message TEXT, hide_smilies INTEGER, posted INTEGER, edited INTEGER, edited_by VARCHAR(200), post_new INTEGER, topic_id INTEGER)',
            'CREATE TABLE pms_new_block (bl_id INTEGER, bl_user_id INTEGER)',
            'CREATE TABLE poll (tid INTEGER, question INTEGER, field INTEGER, choice VARCHAR(255), votes INTEGER)',
            'ALTER TABLE topics ADD COLUMN poll_type INTEGER DEFAULT 0',
            'ALTER TABLE users ADD COLUMN messages_enable INTEGER DEFAULT 1',
        ] as $statement) {
            $db->execute($statement);
        }
        $topic = static fn (int $id, string $title, int $from, int $to, int $stateFrom, int $stateTo): array => [
            'id' => $id, 'topic' => $title, 'starter' => 'Mira', 'starter_id' => $from, 'to_user' => 'Jonas', 'to_id' => $to, 'replies' => 0, 'last_posted' => self::NOW, 'last_poster' => 0, 'see_st' => 0, 'see_to' => 0, 'topic_st' => $stateFrom, 'topic_to' => $stateTo,
        ];
        $post = static fn (int $id, int $topicId, int $by, string $name, string $text): array => [
            'id' => $id, 'poster' => $name, 'poster_id' => $by, 'poster_ip' => '192.0.2.7', 'message' => $text, 'hide_smilies' => 0, 'posted' => self::NOW - 1000 + $id, 'edited' => null, 'edited_by' => null, 'post_new' => 0, 'topic_id' => $topicId,
        ];
        self::insert($db, 'pms_new_topics', [$topic(1, 'Tents', 3, 4, 0, 1), $topic(2, 'Left alone', 3, 4, 2, 0), $topic(3, 'Gone for both', 3, 4, 2, 2)]);
        self::insert($db, 'pms_new_posts', [
            $post(1, 1, 3, 'Mira', 'Do you have [b]one[/b]? :)'), $post(2, 1, 4, 'Jonas', 'Two'), $post(3, 2, 3, 'Mira', 'Hello?'), $post(4, 3, 3, 'Mira', 'Nothing'),
        ]);
        self::insert($db, 'pms_new_block', [['bl_id' => 3, 'bl_user_id' => 5], ['bl_id' => 3, 'bl_user_id' => 2]]);
        $db->update('topics', ['poll_type' => 1], ['id' => 1]);
        $db->update('users', ['messages_enable' => 0], ['id' => 7]);
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     */
    private static function insert(Connection $db, string $table, array $rows): void
    {
        foreach ($rows as $row) {
            $db->insert($table, $row, idColumn: null);
        }
    }

    private function tables(Connection $db): void
    {
        foreach ([
            'CREATE TABLE config (conf_name VARCHAR(255) PRIMARY KEY, conf_value TEXT)',
            'CREATE TABLE "groups" (g_id INTEGER PRIMARY KEY, g_title VARCHAR(50), g_user_title VARCHAR(50), g_moderator INTEGER DEFAULT 0, g_read_board INTEGER DEFAULT 1, g_post_replies INTEGER DEFAULT 1, g_post_topics INTEGER DEFAULT 1'
                . ($this->punbb ? '' : ', g_promote_min_posts INTEGER DEFAULT 0, g_promote_next_group INTEGER DEFAULT 0') . ')',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, group_id INTEGER, username VARCHAR(200), password VARCHAR(255), email VARCHAR(80), title VARCHAR(50), realname VARCHAR(40), url VARCHAR(100), jabber VARCHAR(80), icq VARCHAR(12), location VARCHAR(30), signature TEXT,
                timezone FLOAT, dst INTEGER, language VARCHAR(25), num_posts INTEGER, registered INTEGER, registration_ip VARCHAR(39), last_visit INTEGER, admin_note VARCHAR(30)'
                . ($this->punbb ? ', salt VARCHAR(12), facebook VARCHAR(100), twitter VARCHAR(100), linkedin VARCHAR(100)' : '') . ')',
            'CREATE TABLE categories (id INTEGER PRIMARY KEY, cat_name VARCHAR(80), disp_position INTEGER)',
            'CREATE TABLE forums (id INTEGER PRIMARY KEY, forum_name VARCHAR(80), forum_desc TEXT, redirect_url VARCHAR(100), moderators TEXT, sort_by INTEGER, disp_position INTEGER, cat_id INTEGER)',
            'CREATE TABLE forum_perms (group_id INTEGER, forum_id INTEGER, read_forum INTEGER DEFAULT 1, post_replies INTEGER DEFAULT 1, post_topics INTEGER DEFAULT 1)',
            'CREATE TABLE topics (id INTEGER PRIMARY KEY, poster VARCHAR(200), subject VARCHAR(255), posted INTEGER, first_post_id INTEGER, num_views INTEGER, num_replies INTEGER, closed INTEGER, sticky INTEGER, moved_to INTEGER, forum_id INTEGER)',
            'CREATE TABLE posts (id INTEGER PRIMARY KEY, poster VARCHAR(200), poster_id INTEGER, poster_ip VARCHAR(39), poster_email VARCHAR(80), message TEXT, hide_smilies INTEGER, posted INTEGER, edited INTEGER, edited_by VARCHAR(200), topic_id INTEGER)',
            'CREATE TABLE bans (id INTEGER PRIMARY KEY, username VARCHAR(200), ip VARCHAR(255), email VARCHAR(80), message VARCHAR(255), expire INTEGER, ban_creator INTEGER)',
            'CREATE TABLE reports (id INTEGER PRIMARY KEY, post_id INTEGER, topic_id INTEGER, forum_id INTEGER, reported_by INTEGER, created INTEGER, message TEXT, zapped INTEGER, zapped_by INTEGER)',
            'CREATE TABLE ' . ($this->punbb ? 'subscriptions' : 'topic_subscriptions') . ' (user_id INTEGER, topic_id INTEGER, PRIMARY KEY (user_id, topic_id))',
            'CREATE TABLE forum_subscriptions (user_id INTEGER, forum_id INTEGER, PRIMARY KEY (user_id, forum_id))',
            'CREATE TABLE ranks (id INTEGER PRIMARY KEY, "rank" VARCHAR(50), min_posts INTEGER)',
            ...(!$this->punbb ? [] : [
                'CREATE TABLE extensions (id VARCHAR(150) PRIMARY KEY, title VARCHAR(255), version VARCHAR(25))',
                'CREATE TABLE pun_pm_messages (id INTEGER PRIMARY KEY, sender_id INTEGER, receiver_id INTEGER, status VARCHAR(9), lastedited_at INTEGER, read_at INTEGER, subject VARCHAR(255), body TEXT, deleted_by_sender INTEGER, deleted_by_receiver INTEGER)',
                'CREATE TABLE questions (topic_id INTEGER PRIMARY KEY, question VARCHAR(200), read_unvote_users INTEGER, revote INTEGER, created INTEGER, days_count INTEGER, votes_count INTEGER)',
                'CREATE TABLE answers (id INTEGER PRIMARY KEY, topic_id INTEGER, answer VARCHAR(255))',
                'CREATE TABLE voting (topic_id INTEGER, user_id INTEGER, answer_id INTEGER)',
                'CREATE TABLE attach_files (id INTEGER PRIMARY KEY, owner_id INTEGER, post_id INTEGER, topic_id INTEGER, filename VARCHAR(255), file_ext VARCHAR(64), file_mime_type VARCHAR(64), file_path VARCHAR(255), size INTEGER, download_counter INTEGER, uploaded_at INTEGER, secure_str VARCHAR(32))',
                'CREATE TABLE tags (id INTEGER PRIMARY KEY, tag VARCHAR(50))',
                'CREATE TABLE topic_tags (topic_id INTEGER, tag_id INTEGER)',
            ]),
        ] as $statement) {
            $db->execute($statement);
        }
    }

    private function rows(Connection $db): void
    {
        $settings = [
            'o_cur_version' => $this->punbb ? '1.4.6' : '1.5.11', 'o_board_title' => 'Old board', 'o_base_url' => 'https://old.example/forum', 'o_avatars_dir' => 'img/avatars', 'o_default_user_group' => $this->punbb ? '3' : '4',
            'o_rules' => '1', 'o_rules_message' => '<p>Be <strong>kind</strong>.</p><ul><li>No spam</li></ul>',
        ];
        self::insert($db, 'config', array_map(static fn (string $name, string $value): array => ['conf_name' => $name, 'conf_value' => $value], array_keys($settings), $settings));

        // PunBB numbers its groups in another order.
        [$guests, $members, $moderators] = $this->punbb ? [2, 3, 4] : [3, 4, 2];
        self::insert($db, 'groups', [
            ['g_id' => 1, 'g_title' => 'Administrators', 'g_user_title' => 'Administrator'], ['g_id' => $moderators, 'g_title' => 'Moderators', 'g_user_title' => 'Moderator', 'g_moderator' => 1],
            ['g_id' => $guests, 'g_title' => 'Guests', 'g_post_replies' => 0, 'g_post_topics' => 0], ['g_id' => $members, 'g_title' => 'Members'],
            ['g_id' => 5, 'g_title' => 'Friends of the team', 'g_post_topics' => 0],
            ['g_id' => 6, 'g_title' => 'New members', ...($this->punbb ? [] : ['g_promote_min_posts' => 10, 'g_promote_next_group' => $members])],
        ]);
        $user = fn (int $id, int $group, string $name, string $password, array $extra = []): array => [
            'id' => $id, 'group_id' => $group, 'username' => $name, 'password' => $password, 'email' => strtolower($name) . '@old.example', 'title' => null, 'realname' => null, 'url' => null, 'jabber' => null, 'icq' => null, 'location' => null, 'signature' => null,
            'timezone' => 0, 'dst' => 0, 'language' => 'English', 'num_posts' => 0, 'registered' => self::NOW - 100_000 + $id, 'registration_ip' => '192.0.2.1', 'last_visit' => self::NOW - 1000, 'admin_note' => null, ...$extra,
        ];
        $salted = fn (string $password): array => $this->punbb ? ['password' => sha1('s4lt:"\'' . sha1($password)), 'salt' => 's4lt:"\''] : ['password' => sha1($password)];
        self::insert($db, 'users', [
            $user(1, $guests, 'Guest', 'Guest'),
            $user(2, 1, 'Admin', '', ['email' => 'founder@old.example', ...$salted('Founder-pass-123')]),
            $user(3, $members, 'Mira', '', [
                ...$salted('Mira-pass-1234'), 'title' => 'Night owl', 'realname' => 'Mira <M.>', 'url' => 'http://mira.example/', 'icq' => '12345', 'location' => 'Hamburg', 'signature' => '[b]Early[/b] to bed :)', 'timezone' => 1, 'language' => 'German',
                'admin_note' => 'Knows Jonas', ...($this->punbb ? ['twitter' => '@mira_x', 'facebook' => 'https://www.facebook.com/mira'] : []),
            ]),
            $user(4, $moderators, 'Jonas', password_hash('Jonas-pass-123', PASSWORD_BCRYPT, ['cost' => 4])),
            $user(5, 5, 'Lena', md5('Lena-pass-1234')),
            $user(6, 0, 'Sleepy', '', $salted('Sleepy-pass-12')),
            $user(7, 6, 'Twin', 'unknown', ['email' => 'MIRA@old.example']),
        ]);

        self::insert($db, 'categories', [['id' => 1, 'cat_name' => 'Main', 'disp_position' => 2], ['id' => 2, 'cat_name' => 'More', 'disp_position' => 1]]);
        $forum = static fn (int $id, int $category, string $name, int $order, array $extra = []): array => ['id' => $id, 'forum_name' => $name, 'forum_desc' => null, 'redirect_url' => null, 'moderators' => null, 'sort_by' => 0, 'disp_position' => $order, 'cat_id' => $category, ...$extra];
        self::insert($db, 'forums', [
            $forum(1, 1, 'General', 1, ['forum_desc' => '<b>Talk</b> about &lt;anything&gt;', 'moderators' => serialize(['Jonas' => 4, 'Mira' => 3])]), $forum(2, 1, 'Staff room', 2),
            $forum(3, 2, 'News', 1, ['sort_by' => 1]), $forum(4, 2, 'Shop', 2, ['redirect_url' => 'https://shop.example/']),
        ]);
        $may = static fn (int $group, int $forumId, int $read, int $reply, int $start): array => ['group_id' => $group, 'forum_id' => $forumId, 'read_forum' => $read, 'post_replies' => $reply, 'post_topics' => $start];
        self::insert($db, 'forum_perms', [
            $may($guests, 2, 0, 0, 0), $may($members, 2, 0, 0, 0), $may(5, 2, 1, 0, 1), $may(6, 2, 0, 0, 0),
            // News: the team writes, members answer, friends of the team may not.
            $may($members, 3, 1, 1, 0), $may(5, 3, 1, 0, 0), $may(6, 3, 1, 1, 0),
        ]);

        $topic = static fn (int $id, int $forumId, string $poster, string $subject, int $first, array $extra = []): array => ['id' => $id, 'poster' => $poster, 'subject' => $subject, 'posted' => self::NOW - 5000 + $id, 'first_post_id' => $first, 'num_views' => 0, 'num_replies' => 0, 'closed' => 0, 'sticky' => 0, 'moved_to' => null, 'forum_id' => $forumId, ...$extra];
        self::insert($db, 'topics', [
            $topic(1, 1, 'Mira', 'Welcome & <hello>!', 1, ['num_views' => 42, 'sticky' => 1]), $topic(2, 1, 'A visitor', 'A question', 3, ['closed' => 1]),
            // Moved to where topic 1 is now; the staff's; and one whose forum is gone.
            $topic(3, 2, 'Mira', 'Welcome & <hello>!', 0, ['moved_to' => 1]), $topic(4, 2, 'Admin', 'Plans', 4), $topic(5, 99, 'Mira', 'Lost', 5),
        ]);
        $post = static fn (int $id, int $topicId, int $by, string $name, string $text, array $extra = []): array => ['id' => $id, 'poster' => $name, 'poster_id' => $by, 'poster_ip' => '192.0.2.' . $id, 'poster_email' => null, 'message' => $text, 'hide_smilies' => 0, 'posted' => self::NOW - 5000 + $id * 10, 'edited' => null, 'edited_by' => null, 'topic_id' => $topicId, ...$extra];
        self::insert($db, 'posts', [
            $post(1, 1, 3, 'Mira', "[h]News[/h]\nWelcome to the [b]new[/b] board =) :mad:\n[list]\n[*]one[/*]\n[*]two[/*]\n[/list]\nSee [url=https://example.com/a]this[/url], [topic=2]that question[/topic] and [post]2[/post]. <b>not bold</b>"),
            $post(2, 1, 4, 'Jonas', "[quote=Mira]Welcome to the [b]new[/b] board[/quote]\nThanks! [code]echo 1; :)[/code]", ['edited' => self::NOW - 4000, 'edited_by' => 'Admin']),
            $post(3, 2, 1, 'A visitor', 'How do I :) sign up?', ['hide_smilies' => 1, 'poster_email' => 'visitor@old.example']),
            $post(4, 4, 2, 'Admin', 'Secret plans'), $post(5, 5, 3, 'Mira', 'Lost'), $post(6, 1, 99, 'Whoever left', 'Bye'),
        ]);

        self::insert($db, 'bans', [
            ['id' => 1, 'username' => 'Lena', 'ip' => '192.0.2.50 192.0.2.51', 'email' => null, 'message' => 'Spam & ads', 'expire' => 4_000_000_000, 'ban_creator' => 2],
            ['id' => 2, 'username' => 'Twin', 'ip' => null, 'email' => null, 'message' => 'Over', 'expire' => self::NOW, 'ban_creator' => 2],
            ['id' => 3, 'username' => null, 'ip' => null, 'email' => 'spam.example', 'message' => null, 'expire' => null, 'ban_creator' => 2], ['id' => 4, 'username' => null, 'ip' => null, 'email' => 'one@good.example', 'message' => null, 'expire' => null, 'ban_creator' => 2],
        ]);
        $report = static fn (int $id, int $postId, int $by, string $text, ?int $zapped = null): array => ['id' => $id, 'post_id' => $postId, 'topic_id' => 1, 'forum_id' => 1, 'reported_by' => $by, 'created' => self::NOW - 100 + $id, 'message' => $text, 'zapped' => $zapped, 'zapped_by' => $zapped === null ? null : 2];
        self::insert($db, 'reports', [$report(1, 2, 3, 'Not <nice>'), $report(2, 2, 99, 'Agreed'), $report(3, 1, 4, 'Done', self::NOW)]);
        self::insert($db, $this->punbb ? 'subscriptions' : 'topic_subscriptions', [['user_id' => 3, 'topic_id' => 1], ['user_id' => 4, 'topic_id' => 2], ['user_id' => 4, 'topic_id' => 99]]);
        self::insert($db, 'forum_subscriptions', [['user_id' => 4, 'forum_id' => 3]]);
        self::insert($db, 'ranks', [['id' => 1, 'rank' => 'New member', 'min_posts' => 0], ['id' => 2, 'rank' => 'Member', 'min_posts' => 10]]);

        if ($this->punbb) {
            $message = static fn (int $id, int $from, int $to, string $status, string $subject, string $text, array $extra = []): array => ['id' => $id, 'sender_id' => $from, 'receiver_id' => $to, 'status' => $status, 'lastedited_at' => self::NOW - 900 + $id, 'read_at' => 0, 'subject' => $subject, 'body' => $text, 'deleted_by_sender' => 0, 'deleted_by_receiver' => 0, ...$extra];
            self::insert($db, 'pun_pm_messages', [
                $message(1, 3, 4, 'read', 'Tents', 'Do you have [b]one[/b]? :)', ['read_at' => self::NOW]), $message(2, 4, 3, 'delivered', 'Re: Tents', 'Two'), $message(3, 3, 4, 'draft', 'Re: Tents', 'Not sent'),
                $message(4, 3, 5, 'read', 'Tents', 'And you?', ['deleted_by_sender' => 1]), $message(5, 3, 4, 'read', 'Gone', 'Nothing', ['deleted_by_sender' => 1, 'deleted_by_receiver' => 1]),
            ]);
            self::insert($db, 'questions', [['topic_id' => 1, 'question' => 'Which tent?', 'read_unvote_users' => 0, 'revote' => 1, 'created' => self::NOW - 4900, 'days_count' => 5000, 'votes_count' => 0]]);
            self::insert($db, 'answers', [['id' => 11, 'topic_id' => 1, 'answer' => 'Dome'], ['id' => 12, 'topic_id' => 1, 'answer' => 'Tunnel & tarp']]);
            self::insert($db, 'voting', [['topic_id' => 1, 'user_id' => 3, 'answer_id' => 12], ['topic_id' => 1, 'user_id' => 4, 'answer_id' => 11], ['topic_id' => 1, 'user_id' => 99, 'answer_id' => 11]]);
            $file = static fn (int $id, int $postId, string $name, string $path): array => ['id' => $id, 'owner_id' => 3, 'post_id' => $postId, 'topic_id' => 1, 'filename' => $name, 'file_ext' => 'png', 'file_mime_type' => 'image/png', 'file_path' => $path, 'size' => 100, 'download_counter' => 7, 'uploaded_at' => self::NOW - 4950, 'secure_str' => 'x'];
            self::insert($db, 'attach_files', [$file(1, 1, 'tent.png', '2023/f00.attach'), $file(2, 1, 'gone.png', '2023/gone.attach'), $file(3, 0, 'nowhere.png', '2023/f00.attach')]);
            self::insert($db, 'tags', [['id' => 1, 'tag' => 'camping'], ['id' => 2, 'tag' => 'gear']]);
            self::insert($db, 'topic_tags', [['topic_id' => 1, 'tag_id' => 2], ['topic_id' => 1, 'tag_id' => 1], ['topic_id' => 99, 'tag_id' => 1]]);
        }
    }
}
