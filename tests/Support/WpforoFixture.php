<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;
use Override;

/**
 * A small website with WordPress, wpForo 3 and BuddyPress, and content for
 * each of the importer's rules; also with a second board, or as wpForo 1
 * kept it.
 */
final class WpforoFixture extends WordPressFixture
{
    /** What all boards share. */
    #[Override]
    protected const array OWN = [
        'wpforo_boards' => "boardid INTEGER PRIMARY KEY, title VARCHAR(100), slug VARCHAR(255), pageid INTEGER DEFAULT 0, modules TEXT, locale VARCHAR(10) DEFAULT '', is_standalone INTEGER DEFAULT 0, excld_urls TEXT, status INTEGER DEFAULT 1, settings TEXT",
        'wpforo_usergroups' => "groupid INTEGER PRIMARY KEY, name VARCHAR(255), cans TEXT, description TEXT, utitle VARCHAR(100) DEFAULT '', role VARCHAR(50) DEFAULT '', access VARCHAR(50) DEFAULT '', color VARCHAR(7) DEFAULT '', visible INTEGER DEFAULT 1, secondary INTEGER DEFAULT 1, is_default INTEGER DEFAULT 0",
        'wpforo_profiles' => "userid INTEGER PRIMARY KEY, title VARCHAR(255) DEFAULT 'member', groupid INTEGER, secondary_groupids VARCHAR(255) DEFAULT '', avatar VARCHAR(991) DEFAULT '', cover VARCHAR(255) DEFAULT '', posts INTEGER DEFAULT 0, topics INTEGER DEFAULT 0, online_time INTEGER DEFAULT 0, timezone VARCHAR(255) DEFAULT '', location VARCHAR(255) DEFAULT '', signature TEXT, about TEXT, occupation TEXT, status VARCHAR(8) DEFAULT 'active', is_email_confirmed INTEGER DEFAULT 1, fields TEXT",
        'wpforo_follows' => "followid INTEGER PRIMARY KEY, itemid INTEGER, itemtype VARCHAR(5) DEFAULT 'user', confirmkey VARCHAR(32), userid INTEGER, active INTEGER DEFAULT 0, name VARCHAR(60) DEFAULT '', email VARCHAR(60) DEFAULT ''",
        'wpforo_bookmarks' => 'bookmarkid INTEGER PRIMARY KEY, userid INTEGER, boardid INTEGER, postid INTEGER, created INTEGER, status INTEGER DEFAULT 1',
    ] + self::BOARD_0;
    private const array BOARD = [
        'forums' => "forumid INTEGER PRIMARY KEY, title VARCHAR(255), slug VARCHAR(255), description TEXT, parentid INTEGER DEFAULT 0, permissions TEXT, status INTEGER DEFAULT 1, is_cat INTEGER DEFAULT 0, layout INTEGER DEFAULT 1, `order` INTEGER DEFAULT 0, color VARCHAR(7) DEFAULT '', type VARCHAR(20) DEFAULT 'forum'",
        'topics' => "topicid INTEGER PRIMARY KEY, forumid INTEGER, first_postid INTEGER DEFAULT 0, userid INTEGER, title VARCHAR(255), slug VARCHAR(255), created DATETIME, modified DATETIME, last_post INTEGER DEFAULT 0, posts INTEGER DEFAULT 0, views INTEGER DEFAULT 0, type INTEGER DEFAULT 0, solved INTEGER DEFAULT 0, closed INTEGER DEFAULT 0, private INTEGER DEFAULT 0, status INTEGER DEFAULT 0, name VARCHAR(50) DEFAULT '', email VARCHAR(50) DEFAULT '', prefix VARCHAR(100) DEFAULT '', tags TEXT",
        'posts' => "postid INTEGER PRIMARY KEY, parentid INTEGER DEFAULT 0, forumid INTEGER, topicid INTEGER, userid INTEGER, title VARCHAR(255), body TEXT, created DATETIME, modified DATETIME, votes INTEGER DEFAULT 0, is_answer INTEGER DEFAULT 0, is_first_post INTEGER DEFAULT 0, status INTEGER DEFAULT 0, name VARCHAR(50) DEFAULT '', email VARCHAR(50) DEFAULT '', private INTEGER DEFAULT 0",
        'postmeta' => 'metaid INTEGER PRIMARY KEY, postid INTEGER, metakey VARCHAR(255), metavalue TEXT',
        'accesses' => 'accessid INTEGER PRIMARY KEY, access VARCHAR(191), title VARCHAR(255), cans TEXT',
        'subscribes' => "subid INTEGER PRIMARY KEY, itemid INTEGER, type VARCHAR(50), confirmkey VARCHAR(32), userid INTEGER, active INTEGER DEFAULT 0, user_name VARCHAR(60) DEFAULT '', user_email VARCHAR(60) DEFAULT ''",
        'activity' => "id INTEGER PRIMARY KEY, type VARCHAR(60), itemid INTEGER, itemtype VARCHAR(60), userid INTEGER DEFAULT 0, name VARCHAR(60) DEFAULT '', email VARCHAR(70) DEFAULT '', date INTEGER DEFAULT 0, content TEXT",
        'tags' => 'tagid INTEGER PRIMARY KEY, tag VARCHAR(191), prefix INTEGER DEFAULT 0, count INTEGER DEFAULT 0',
        'reactions' => "reactionid INTEGER PRIMARY KEY, userid INTEGER, postid INTEGER, post_userid INTEGER DEFAULT 0, reaction INTEGER DEFAULT 1, type VARCHAR(50) DEFAULT 'up', name VARCHAR(50), email VARCHAR(100)",
        'attachments' => 'attachid INTEGER PRIMARY KEY, userid INTEGER, filename VARCHAR(255), fileurl TEXT, size INTEGER, mime VARCHAR(255)',
        'post_revisions' => 'revisionid INTEGER PRIMARY KEY, userid INTEGER, textareaid VARCHAR(50), postid INTEGER, body TEXT, created INTEGER',
        'pms' => 'pmid INTEGER PRIMARY KEY, message TEXT',
    ];
    private const array BOARD_0 = [
        'wpforo_forums' => self::BOARD['forums'], 'wpforo_topics' => self::BOARD['topics'], 'wpforo_posts' => self::BOARD['posts'], 'wpforo_postmeta' => self::BOARD['postmeta'], 'wpforo_accesses' => self::BOARD['accesses'],
        'wpforo_subscribes' => self::BOARD['subscribes'], 'wpforo_activity' => self::BOARD['activity'], 'wpforo_tags' => self::BOARD['tags'], 'wpforo_reactions' => self::BOARD['reactions'], 'wpforo_attachments' => self::BOARD['attachments'],
        'wpforo_post_revisions' => self::BOARD['post_revisions'], 'wpforo_pms' => self::BOARD['pms'],
    ];
    private const array RIGHTS = [
        'vf', 'enf', 'ct', 'vt', 'ent', 'et', 'dt', 'cr', 'ocr', 'vr', 'er', 'dr', 'tag', 'eot', 'eor', 'dot', 'dor', 'sb', 'l', 'r', 's', 'au', 'p', 'op', 'vp', 'sv', 'osv', 'v', 'a', 'va', 'at', 'oat', 'aot', 'cot', 'mt',
    ];
    private const array READS = ['vf', 'enf', 'vt', 'ent', 'vr', 'sb', 'va'];
    private const array WRITES = [...self::READS, 'ct', 'cr', 'ocr', 'tag', 'eot', 'eor', 'l', 'r', 'op', 'osv', 'v', 'a', 'oat', 'aot'];
    /** What groups may that is no forum's: guests see all of profiles but the website. */
    private const array SEES = ['aup', 'vmem', 'vprf', 'vmt', 'vmsn', 'vml', 'vmo', 'vms', 'vmam', 'va', 'caa'];

    /** @param string $prefix of the website with the forum: "wp_" is the first of the network, "wp_2_" its second */
    public static function create(string $prefix = 'wp_'): self
    {
        $fixture = new self(self::newDirectory('wpforo'), $prefix);
        foreach (['/wpforo/default_attachments', '/wpforo/avatars', '/wpforo_2/default_attachments', '/2023/11'] as $folder) {
            mkdir($fixture->uploads() . $folder, 0o777, true);
        }
        mkdir($fixture->directory . '/target', 0o777, true);
        $image = imagecreatetruecolor(64, 64);
        foreach (['wpforo/default_attachments/1699999000-our-tent.jpg', 'wpforo/avatars/mira_2.jpg', '2023/11/lake.jpg'] as $name) {
            imagejpeg($image, "{$fixture->uploads()}/{$name}");
        }
        file_put_contents("{$fixture->uploads()}/wpforo/default_attachments/1699999001-packing-list.txt", "tent\nstove\n");
        file_put_contents("{$fixture->uploads()}/wpforo_2/default_attachments/1699999002-plan.txt", "Plan\n");
        $fixture->write($fixture->connection());
        return $fixture;
    }

    /**
     * @param list<string> $has
     * @return array<string, int>
     */
    public static function rights(array $has): array
    {
        return array_fill_keys($has, 1) + array_fill_keys([...self::RIGHTS, ...self::SEES, 'aum', 'mf', 'ms', 'vm', 'vmg', 'vmw'], 0);
    }

    #[Override]
    protected function fill(Connection $db): void
    {
        $this->people($db);
        $this->settings($db);
        $this->forums($db);
        $this->topics($db);
        $this->replies($db);
        $this->habits($db);
        $this->community($db);
    }

    /** @param array<string, scalar|null> $profile */
    private function profile(Connection $db, int $user, int $group, array $profile = []): void
    {
        $this->add($db, 'wpforo_profiles', $profile + ['userid' => $user, 'groupid' => $group, 'online_time' => self::NOW - 1000 + $user, 'title' => 'member', 'timezone' => 'UTC+0', 'posts' => 1]);
    }

    private function people(Connection $db): void
    {
        $bcrypt = '$wp' . password_hash(base64_encode(hash_hmac('sha384', 'Mira-pass-1234', 'wp-sha384', true)), PASSWORD_BCRYPT, ['cost' => 4]);
        $uploads = '//camp.example' . substr($this->uploads(), strlen($this->directory . '/board'));
        $this->person($db, 1, 'root', 'Admin', '*', ['administrator']);
        $this->profile($db, 1, 1);
        $this->person($db, 2, 'mira_login', 'Mira B.', $bcrypt, ['subscriber'], ['user_url' => 'https://mira.example/', 'user_email' => 'Mira@old.example']);
        $this->profile($db, 2, 3, [
            'title' => 'Camp &amp; fire', 'secondary_groupids' => '6', 'avatar' => "{$uploads}/wpforo/avatars/mira_2.jpg", 'online_time' => self::NOW + 9000, 'timezone' => 'UTC+5:30', 'location' => 'Germany', 'occupation' => 'Baker &amp; cook',
            'signature' => '<strong>Cheers</strong>, Mira', 'about' => "I like tents &amp; stars.\nAnd <em>rain</em>.", 'fields' => json_encode(['facebook' => 'https://facebook.com/mira', 'youtube' => '', 'field_tent' => ['Dome', 'Tunnel']]),
        ]);
        $this->person($db, 3, 'jonas', 'Jonas', '*', ['editor']);
        $this->profile($db, 3, 2, ['timezone' => 'Europe/Berlin']);
        $this->person($db, 4, 'lena', 'Lena', '*', ['customer']);
        $this->profile($db, 4, 5);
        $this->person($db, 5, 'ben', 'Ben', '*', ['subscriber']);
        $this->profile($db, 5, 3, ['status' => 'banned']);
        // A customer of the website's shop who never looked at the forum, and a spammer: neither wrote.
        $this->person($db, 6, 'shopper', 'Shopper', '*', ['customer']);
        $this->profile($db, 6, 5, ['online_time' => 0, 'posts' => 0]);
        $this->person($db, 7, 'pills', 'Cheap pills', '*', ['subscriber'], ['spam' => 1]);
        $this->profile($db, 7, 3);
        // One waits for the team, one never answered the mail, and one wrote before that.
        $this->person($db, 8, 'olga', 'Olga', '*', ['subscriber']);
        $this->profile($db, 8, 3, ['status' => 'inactive', 'online_time' => 0, 'posts' => 0]);
        $this->person($db, 9, 'paul', 'Paul', '*', ['subscriber']);
        $this->profile($db, 9, 3, ['status' => 'inactive', 'online_time' => 0, 'is_email_confirmed' => 0, 'posts' => 0]);
        $this->person($db, 11, 'uli', 'Uli', '*', ['subscriber']);
        $this->profile($db, 11, 3, ['status' => 'inactive', 'online_time' => 0, 'is_email_confirmed' => 0]);
        $this->person($db, 10, 'tara', 'Tara', '*', ['subscriber']);
        $this->profile($db, 10, 7);
        $this->person($db, 12, 'nina', 'Nina', '*', ['subscriber']);
        $this->profile($db, 12, 3);
        // Administers the website, but is an ordinary member of the forum.
        $this->person($db, 13, 'otto', 'Otto', '*', ['administrator']);
        $this->profile($db, 13, 3);
        $this->add($db, 'sitemeta', ['site_id' => 1, 'meta_key' => 'active_sitewide_plugins', 'meta_value' => serialize(['buddypress/bp-loader.php' => self::NOW])]);
        $this->add($db, 'sitemeta', ['site_id' => 1, 'meta_key' => 'illegal_names', 'meta_value' => serialize(['campmaster'])]);
    }

    private function settings(Connection $db): void
    {
        foreach ([
            'siteurl' => self::SITE, 'home' => 'https://www.camp.example', 'use_smilies' => 1, 'timezone_string' => self::ZONE, 'WPLANG' => 'de_DE', 'secret_key' => 'top-secret-value',
            'active_plugins' => ['wpforo/wpforo.php'], 'wpforo_version' => '3.2.7',
            'wpforo_profiles' => ['url_structure' => 'nicename', 'custom_title_is_on' => true, 'default_title' => 'Member', 'signature' => true, 'custom_avatars' => true],
            'wpforo_slugs' => ['member' => 'participant', 'postid' => 'postid', 'topicid' => 'topicid', 'paged' => 'paged'],
            'bp-active-components' => ['messages' => '1', 'activity' => '1'], 'bp-pages' => [],
        ] as $name => $value) {
            $this->option($db, $name, $value);
        }
        // MariaDB takes a 0 for "the next number", so wpForo changes it afterwards, too.
        $this->add($db, 'wpforo_boards', ['boardid' => 1, 'title' => 'Camp', 'slug' => 'community', 'locale' => 'en_US', 'settings' => json_encode(['title' => 'Camp forum', 'desc' => 'Talk &amp; tents'])]);
        $db->execute("UPDATE {$this->prefix}wpforo_boards SET boardid = 0");
        $everything = [...self::SEES, 'vmw'];
        foreach ([
            [1, 'Admin', [...$everything, 'aum', 'mf', 'ms', 'vm', 'vmg'], '#FF3333', ''], [2, 'Moderator', [...$everything, 'aum'], '#0066FF', ''], [3, 'Registered', $everything, '', ''],
            [4, 'Guest', array_diff(self::SEES, ['aup']), '#222222', ''], [5, 'Customer', $everything, '#993366', ''], [6, 'Helpers &amp; friends', $everything, '#00aa00', 'Know <em>everything</em>.'],
            [7, 'Newcomers', array_diff($everything, ['aup']), '', ''],
        ] as [$id, $name, $may, $color, $text]) {
            $this->add($db, 'wpforo_usergroups', ['groupid' => $id, 'name' => $name, 'cans' => serialize(self::rights(array_values($may))), 'color' => $color, 'description' => $text]);
        }
    }

    private function accesses(Connection $db, string $board): void
    {
        foreach ([
            [1, 'no_access', 'No access', []], [2, 'read_only', 'Read only', self::READS], [3, 'standard', 'Standard', self::WRITES], [4, 'moderator', 'Moderator', self::RIGHTS], [5, 'full', 'Full', self::RIGHTS],
            [6, 'tidies', 'Tidies up', [...self::WRITES, 'mt', 'cot']], [7, 'own', 'Answers own topics', ['vf', 'vt', 'vr', 'ct', 'ocr']],
        ] as [$id, $access, $title, $has]) {
            $this->add($db, "{$board}accesses", ['accessid' => $id, 'access' => $access, 'title' => $title, 'cans' => serialize(self::rights($has))]);
        }
    }

    /** @param array<int, string> $may group => name of what it may, where that is not the usual */
    private function forum(Connection $db, string $board, int $id, string $title, int $parent, array $may, array $more = []): void
    {
        $this->add($db, "{$board}forums", $more + [
            'forumid' => $id, 'title' => $title, 'slug' => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'), 'description' => '', 'parentid' => $parent, 'is_cat' => $parent === 0 ? 1 : 0, 'order' => $id,
            'permissions' => serialize($may + [1 => 'full', 2 => 'moderator', 3 => 'standard', 4 => 'read_only', 5 => 'standard', 6 => 'standard', 7 => 'read_only']),
        ]);
    }

    private function forums(Connection $db): void
    {
        $this->accesses($db, 'wpforo_');
        $this->forum($db, 'wpforo_', 10, 'Main', 0, [], ['order' => 2]);
        $this->forum($db, 'wpforo_', 11, 'General &amp; more', 10, [6 => 'tidies', 7 => 'standard'], ['description' => 'Everything <strong>else</strong>', 'slug' => 'general']);
        $this->forum($db, 'wpforo_', 12, 'Questions', 10, [], ['layout' => 3]);
        $this->forum($db, 'wpforo_', 13, 'Team', 10, [3 => 'no_access', 4 => 'no_access', 5 => 'no_access', 6 => 'read_only', 7 => 'no_access']);
        $this->forum($db, 'wpforo_', 14, 'Help desk', 10, [4 => 'no_access', 6 => 'moderator'], ['type' => 'ticket_forum']);
        $this->forum($db, 'wpforo_', 15, 'Small talk', 11, [5 => 'own']);
        $this->forum($db, 'wpforo_', 16, 'News', 0, [3 => 'read_only', 5 => 'read_only', 6 => 'read_only'], ['order' => 1]);
        $this->forum($db, 'wpforo_', 17, 'Latest news', 16, [3 => 'read_only', 5 => 'read_only', 6 => 'read_only']);
        $this->add($db, 'wpforo_tags', ['tagid' => 1, 'tag' => 'lakes'], ['tagid' => 2, 'tag' => 'rain &amp; wind'], ['tagid' => 9, 'tag' => 'Trip', 'prefix' => 1], ['tagid' => 10, 'tag' => 'Unused', 'prefix' => 1]);
    }

    /** @param array<string, scalar|null> $more */
    private function topic(Connection $db, string $board, int $id, int $forum, int $user, int $at, string $title, string $body, array $more = [], array $post = []): void
    {
        $this->add($db, "{$board}topics", $more + [
            'topicid' => $id, 'forumid' => $forum, 'first_postid' => $id + 100, 'userid' => $user, 'title' => $title, 'slug' => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'),
            'created' => self::date($at), 'modified' => self::date($at), 'views' => 0,
        ]);
        $this->reply($db, $board, $id + 100, $id, $forum, $user, $at, $body, $post + ['is_first_post' => 1] + array_intersect_key($more, ['name' => 1, 'private' => 1, 'status' => 1]));
    }

    /** @param array<string, scalar|null> $more */
    private function reply(Connection $db, string $board, int $id, int $topic, int $forum, int $user, int $at, string $body, array $more = []): void
    {
        $this->add($db, "{$board}posts", $more + ['postid' => $id, 'topicid' => $topic, 'forumid' => $forum, 'userid' => $user, 'title' => 'RE: it', 'body' => $body, 'created' => self::date($at), 'modified' => self::date($at)]);
    }

    /** What wpForo adds to a post with a file. */
    private function file(string $path, string $name): string
    {
        return "\r\n" . '<div id="wpfa-7" class="wpforo-attached-file"><a class="wpforo-default-attachment" href="//camp.example' . substr($this->uploads(), strlen($this->directory . '/board')) . "/{$path}\" target=\"_blank\" title=\"{$name}\"><i class=\"fas fa-paperclip\"></i>&nbsp;{$name}</a></div>";
    }

    private function topics(Connection $db): void
    {
        $lake = self::SITE . substr($this->uploads(), strlen($this->directory . '/board')) . '/2023/11/lake.jpg';
        $this->topic($db, 'wpforo_', 40, 11, 2, self::NOW, 'Where do you camp? &amp; why', "We were at the lake :)\r\n\r\n<img src=\"{$lake}\" alt=\"The lake\">\n@jonas knows <pre contenteditable=\"false\">if (\$a &lt; 1) [quote]</pre>" . $this->file('wpforo/default_attachments/1699999000-our-tent.jpg', 'our tent.jpg'), [
            'slug' => 'where-do-you-camp', 'views' => 77, 'tags' => 'lakes,rain &amp; wind', 'prefix' => '9',
        ]);
        $this->topic($db, 'wpforo_', 41, 11, 1, self::NOW - 700 * 86400, 'Welcome', 'Read this first.', ['type' => 1]);
        $this->topic($db, 'wpforo_', 42, 11, 3, self::NOW - 100, 'Closed for now', 'Enough said.', ['closed' => 1, 'solved' => 1, 'prefix' => '77']);
        $this->topic($db, 'wpforo_', 43, 11, 0, self::NOW + 200, 'From a guest', 'May I?', ['status' => 1, 'name' => 'Anna &amp; Tom', 'email' => 'anna@secret.example']);
        $this->topic($db, 'wpforo_', 45, 11, 2, self::NOW + 400, 'Between us', 'A private matter.', ['private' => 1]);
        $this->topic($db, 'wpforo_', 46, 14, 12, self::NOW + 500, 'My account', 'Help, please.', ['private' => 1]);
        $this->topic($db, 'wpforo_', 47, 99, 2, self::NOW, 'Lost', 'Its forum is gone.');
        $this->topic($db, 'wpforo_', 48, 17, 1, self::NOW - 500 * 86400, 'We moved', 'Here we are.');
        $this->topic($db, 'wpforo_', 50, 12, 12, self::NOW + 600, 'Which stove?', 'Gas or wood?');
        $this->topic($db, 'wpforo_', 51, 12, 2, self::NOW + 650, 'Which boots?', 'For snow.');
    }

    private function replies(Connection $db): void
    {
        $this->reply($db, 'wpforo_', 200, 40, 11, 3, self::NOW + 1000, '<p>[quote data-userid="2" data-postid="140"]</p><p>at the lake</p><p>[/quote]</p><p>Which one, @mira-b? [spoiler title="Mine"]The <b>blue</b> one[/spoiler]</p>');
        $this->reply($db, 'wpforo_', 201, 40, 11, 0, self::NOW + 1100, '<blockquote data-userid="3" data-postid="200" data-mention="jonas"><div class="wpforo-post-quote-head"><div class="wpforo-post-quote-author"><strong> Posted by: @jonas </strong></div><div class="wpforo-post-quote-link"><a href="https://camp.example/community/postid/200/">&uarr;</a></div></div>The blue one</blockquote><p>Yes.</p>', ['name' => 'Anna']);
        $this->reply($db, 'wpforo_', 202, 40, 11, 12, self::NOW + 1200, 'For Mira alone.', ['private' => 1]);
        $this->reply($db, 'wpforo_', 203, 40, 11, 10, self::NOW + 1300, 'Waits.', ['status' => 1]);
        $this->reply($db, 'wpforo_', 204, 40, 11, 11, self::NOW + 1400, 'The list:' . $this->file('wpforo/default_attachments/1699999001-packing-list.txt', 'packing-list.txt') . ' and [attach]5,6[/attach]' . $this->file('wpforo/default_attachments/gone.pdf', 'gone.pdf') . '<div class="wpforo-attached-file wpfa-deleted">Attachment removed</div>');
        // An older topic merged into this one.
        $this->reply($db, 'wpforo_', 39, 40, 11, 12, self::NOW - 5000, 'Older than the topic.');
        $this->reply($db, 'wpforo_', 205, 47, 99, 2, self::NOW, 'Lost, too.');
        $this->reply($db, 'wpforo_', 206, 46, 14, 3, self::NOW + 700, 'What is wrong?', ['private' => 1]);
        $this->add($db, 'wpforo_attachments', ['attachid' => 5, 'userid' => 11, 'filename' => 'lake.jpg', 'fileurl' => '//camp.example' . substr($this->uploads(), strlen($this->directory . '/board')) . '/2023/11/lake.jpg', 'mime' => 'image/jpeg']);
        $this->reply($db, 'wpforo_', 210, 50, 12, 3, self::NOW + 1000, 'Gas.', ['is_answer' => 1, 'votes' => 1]);
        $this->reply($db, 'wpforo_', 211, 50, 12, 2, self::NOW + 1100, 'Wood.', ['is_answer' => 1, 'votes' => 2]);
        $this->reply($db, 'wpforo_', 212, 50, 12, 12, self::NOW + 1200, 'Really?', ['parentid' => 211]);
        foreach ([[1, 140, 3, 1, 'up'], [2, 140, 2, 1, 'up'], [3, 200, 12, -1, 'down'], [4, 200, 2, 1, 'heart'], [5, 211, 3, 1, 'up'], [6, 211, 12, 1, 'up'], [7, 210, 12, 1, 'up'], [8, 212, 2, 1, 'up'], [9, 150, 2, 1, 'up'], [10, 140, 0, 1, 'up'], [11, 999, 2, 1, 'up']] as [$id, $post, $user, $value, $type]) {
            $this->add($db, 'wpforo_reactions', ['reactionid' => $id, 'postid' => $post, 'userid' => $user, 'reaction' => $value, 'type' => $type]);
        }
        foreach ([[1, 'edit_topic', 40, 'topic', 2, 60], [2, 'edit_topic', 40, 'topic', 3, 120], [3, 'edit_post', 200, 'post', 3, 1050], [4, 'wpforo_reply', 200, 'alert', 2, 1000]] as [$id, $type, $item, $kind, $user, $after]) {
            $this->add($db, 'wpforo_activity', ['id' => $id, 'type' => $type, 'itemid' => $item, 'itemtype' => $kind, 'userid' => $user, 'date' => self::NOW + $after]);
        }
        // Texts nobody saved.
        $this->add($db, 'wpforo_post_revisions', ['revisionid' => 1, 'userid' => 2, 'textareaid' => 'post_body', 'postid' => 140, 'body' => 'An unsaved draft', 'created' => self::NOW]);
    }

    private function habits(Connection $db): void
    {
        foreach ([
            [1, 40, 'topic', 3, 1, ''], [2, 40, 'topic', 12, 0, ''], [3, 11, 'forum', 2, 1, ''], [4, 12, 'forum-topic', 12, 1, ''], [5, 0, 'forums-topics', 3, 1, ''], [6, 40, 'topic', 0, 1, 'anna@secret.example'], [7, 47, 'topic', 2, 1, ''],
        ] as [$id, $item, $type, $user, $active, $email]) {
            $this->add($db, 'wpforo_subscribes', ['subid' => $id, 'itemid' => $item, 'type' => $type, 'userid' => $user, 'active' => $active, 'user_email' => $email]);
        }
        $this->add($db, 'wpforo_follows', ['followid' => 1, 'itemid' => 2, 'userid' => 12, 'active' => 1], ['followid' => 2, 'itemid' => 3, 'userid' => 12, 'active' => 0]);
        $this->add($db, 'wpforo_bookmarks', ['bookmarkid' => 1, 'userid' => 12, 'boardid' => 0, 'postid' => 200, 'created' => self::NOW + 3000], ['bookmarkid' => 2, 'userid' => 12, 'boardid' => 0, 'postid' => 140, 'created' => self::NOW, 'status' => 0]);
        // Of add-ons whose tables nobody describes.
        $this->add($db, 'wpforo_postmeta', ['metaid' => 1, 'postid' => 140, 'metakey' => 'tent_size', 'metavalue' => '3']);
        $this->add($db, 'wpforo_pms', ['pmid' => 1, 'message' => 'Psst']);
    }

    private function community(Connection $db): void
    {
        $date = self::date(self::NOW);
        $this->add($db, 'bp_messages_messages', ['id' => 1, 'thread_id' => 7, 'sender_id' => 2, 'subject' => 'Lake &amp; tent', 'message' => 'It\\\'s <strong>on</strong>?', 'date_sent' => $date]);
        $this->add($db, 'bp_messages_recipients', ['thread_id' => 7, 'user_id' => 2], ['thread_id' => 7, 'user_id' => 3, 'unread_count' => 1]);
        $this->add($db, 'bp_activity', ['id' => 1, 'user_id' => 2, 'component' => 'activity', 'type' => 'activity_update', 'content' => 'Off to the lake', 'date_recorded' => $date]);
        $this->add($db, 'bp_invitations', ['id' => 3, 'user_id' => 0, 'inviter_id' => 2, 'class' => 'BP_Members_Invitation_Manager', 'item_id' => 0, 'content' => '', 'date_modified' => $date, 'accepted' => 1]);
        $this->userMeta($db, 12, 'accepted_members_invitation', 3);
    }

    /** A second board, for those who write German, whose forums and topics count from one again; and a third, which is switched off. */
    public function moreBoards(?Connection $db = null): void
    {
        $db ??= $this->connection();
        $this->add($db, 'wpforo_boards', ['boardid' => 2, 'title' => 'Lager', 'slug' => 'forum-de', 'locale' => 'de_DE', 'settings' => ''], ['boardid' => 3, 'title' => 'Old camp', 'slug' => 'old', 'locale' => 'en_US', 'status' => 0, 'settings' => '']);
        foreach ([2, 3] as $board) {
            foreach (self::BOARD as $table => $columns) {
                $name = "{$this->prefix}wpforo_{$board}_{$table}";
                $db->execute("CREATE TABLE {$name} (" . ($db->driver() === 'mysql' ? preg_replace('/^(\w+) INTEGER PRIMARY KEY/', '$1 BIGINT PRIMARY KEY AUTO_INCREMENT', $columns) : $columns) . ')');
            }
            $this->accesses($db, "wpforo_{$board}_");
        }
        $this->forum($db, 'wpforo_2_', 10, 'Haupt', 0, []);
        $this->forum($db, 'wpforo_2_', 11, 'Allgemeines', 10, [4 => 'no_access']);
        $this->topic($db, 'wpforo_2_', 40, 11, 12, self::NOW + 5000, 'Hallo', 'Guten Tag.' . $this->file('wpforo_2/default_attachments/1699999002-plan.txt', 'plan.txt'));
        $this->reply($db, 'wpforo_2_', 200, 40, 11, 2, self::NOW + 5100, '[quote data-userid="12" data-postid="140"]Guten Tag.[/quote] Hallo Nina!');
        $this->add($db, 'wpforo_2_reactions', ['reactionid' => 1, 'postid' => 200, 'userid' => 12]);
        $this->add($db, 'wpforo_2_subscribes', ['subid' => 1, 'itemid' => 0, 'type' => 'forums', 'userid' => 12, 'active' => 1]);
        $this->add($db, 'wpforo_bookmarks', ['bookmarkid' => 3, 'userid' => 2, 'boardid' => 2, 'postid' => 140, 'created' => self::NOW + 6000]);
        $this->forum($db, 'wpforo_3_', 10, 'Then', 0, []);
        $this->forum($db, 'wpforo_3_', 11, 'Long ago', 10, []);
        $this->topic($db, 'wpforo_3_', 40, 11, 12, self::NOW - 900 * 86400, 'Once', 'Upon a time.');
    }

    /** The same forum as wpForo 1 kept it: no list of boards, likes and votes apart, and other names for some things. */
    public function versionOne(): void
    {
        $db = $this->connection();
        foreach (['boards', 'follows', 'bookmarks', 'reactions'] as $table) {
            $db->execute("DROP TABLE {$this->prefix}wpforo_{$table}");
        }
        foreach (['likes' => 'likeid INTEGER PRIMARY KEY, userid INTEGER, postid INTEGER, post_userid INTEGER', 'votes' => 'voteid INTEGER PRIMARY KEY, userid INTEGER, postid INTEGER, reaction INTEGER DEFAULT 1, post_userid INTEGER'] as $table => $columns) {
            $db->execute("CREATE TABLE {$this->prefix}wpforo_{$table} ({$columns})");
        }
        $db->execute("ALTER TABLE {$this->prefix}wpforo_forums RENAME COLUMN layout TO cat_layout");
        $db->execute("ALTER TABLE {$this->prefix}wpforo_forums DROP COLUMN type");
        $db->execute("ALTER TABLE {$this->prefix}wpforo_usergroups DROP COLUMN is_default");
        $db->execute("ALTER TABLE {$this->prefix}wpforo_profiles RENAME COLUMN secondary_groupids TO secondary_groups");
        $db->execute("ALTER TABLE {$this->prefix}wpforo_profiles DROP COLUMN fields");
        foreach (['site', 'icq'] as $column) {
            $db->execute("ALTER TABLE {$this->prefix}wpforo_profiles ADD COLUMN {$column} VARCHAR(255)");
        }
        $db->execute("UPDATE {$this->prefix}wpforo_profiles SET site = 'https://tents.example/', icq = '12345' WHERE userid = 2");
        $this->add($db, 'wpforo_likes', ['likeid' => 1, 'userid' => 3, 'postid' => 140], ['likeid' => 2, 'userid' => 2, 'postid' => 212]);
        $this->add($db, 'wpforo_votes', ['voteid' => 1, 'userid' => 3, 'postid' => 211], ['voteid' => 2, 'userid' => 12, 'postid' => 210, 'reaction' => -1]);
        $db->execute("DELETE FROM {$this->prefix}options WHERE option_name IN ('wpforo_profiles', 'wpforo_slugs')");
        foreach (['wpforo_version' => '1.8.4', 'wpforo_permastruct' => '/index.php/foren', 'wpforo_use_home_url' => '0', 'wpforo_general_options' => ['title' => 'Camp forum'], 'wpforo_member_options' => ['url_structure' => 'id', 'default_title' => 'Member'], 'wpforo_tpl_slugs' => ['profile' => 'profil']] as $name => $value) {
            $this->option($db, $name, $value);
        }
    }

    #[Override]
    public function drop(Connection $db): void
    {
        parent::drop($db);
        foreach ([2, 3] as $board) {
            foreach (array_keys(self::BOARD) as $table) {
                $db->execute("DROP TABLE IF EXISTS {$this->prefix}wpforo_{$board}_{$table}");
            }
        }
    }
}
