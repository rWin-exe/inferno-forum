<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;
use Inferno\Import\ImportSource;

/**
 * A small MyBB 1.8 board to import: the tables and columns MyBB has (only
 * those the importer reads), in SQLite, with posts in MyCode and files
 * where MyBB keeps them.
 */
final class MybbFixture
{
    public const int NOW = 1_700_000_000;

    private function __construct(public readonly string $directory)
    {
    }

    public static function create(): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-mybb-' . bin2hex(random_bytes(6)));
        mkdir($fixture->directory . '/board/uploads/avatars', 0o777, true);
        mkdir($fixture->directory . '/board/uploads/202311', 0o777, true);
        $fixture->files();
        $fixture->database();
        return $fixture;
    }

    public function source(): ImportSource
    {
        return new ImportSource(['driver' => 'sqlite', 'database' => $this->databasePath()], 'mybb_', $this->directory . '/board');
    }

    public function databasePath(): string
    {
        return $this->directory . '/mybb.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    /** Warnings, moderators' notes, reports, user titles, and what nobody could register with. */
    public function addModeration(): void
    {
        $db = $this->connection();
        foreach ([
            'CREATE TABLE mybb_warnings (wid INTEGER PRIMARY KEY, uid INTEGER, tid INTEGER, pid INTEGER, title VARCHAR(120), points INTEGER, dateline INTEGER, issuedby INTEGER, expires INTEGER, expired INTEGER, daterevoked INTEGER, revokedby INTEGER, revokereason TEXT, notes TEXT)',
            'CREATE TABLE mybb_helpdocs (hid INTEGER PRIMARY KEY, sid INTEGER, name VARCHAR(120), description TEXT, document TEXT, usetranslation INTEGER, enabled INTEGER, disporder INTEGER)',
            'CREATE TABLE mybb_warningtypes (tid INTEGER PRIMARY KEY, title VARCHAR(120), points INTEGER, expirationtime INTEGER)',
            'CREATE TABLE mybb_reportedcontent (rid INTEGER PRIMARY KEY, id INTEGER, id2 INTEGER, id3 INTEGER, uid INTEGER, reportstatus INTEGER, reasonid INTEGER, reason VARCHAR(250), type VARCHAR(50), reports INTEGER, reporters TEXT, dateline INTEGER, lastreport INTEGER)',
            'CREATE TABLE mybb_reportreasons (rid INTEGER PRIMARY KEY, title VARCHAR(250), appliesto VARCHAR(250), extra INTEGER, disporder INTEGER)',
            'CREATE TABLE mybb_usertitles (utid INTEGER PRIMARY KEY, posts INTEGER, title VARCHAR(250), stars INTEGER, starimage VARCHAR(120))',
            'CREATE TABLE mybb_banfilters (fid INTEGER PRIMARY KEY, filter VARCHAR(200), type INTEGER, lastuse INTEGER, dateline INTEGER)',
        ] as $statement) {
            $db->execute($statement);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('mybb_' . $table, $row, idColumn: null);
            }
        };
        $warning = static fn (int $id, array $extra): array => [
            'wid' => $id, 'uid' => 4, 'tid' => 1, 'pid' => 0, 'title' => '', 'points' => 1, 'dateline' => self::NOW - 1000 + $id, 'issuedby' => 3, 'expires' => 0, 'expired' => 0, 'daterevoked' => 0, 'revokedby' => 0, 'revokereason' => '', 'notes' => '', ...$extra,
        ];
        $insert('warningtypes', [['tid' => 1, 'title' => 'Spam & ads', 'points' => 1, 'expirationtime' => 0]]);
        $insert('warnings', [
            $warning(1, ['pid' => 1, 'notes' => 'Third time &#9829;']), $warning(2, ['tid' => 0, 'title' => 'Rude', 'points' => 20, 'issuedby' => 99, 'expires' => self::NOW, 'expired' => 1]),
            $warning(3, ['points' => 5, 'daterevoked' => self::NOW, 'revokedby' => 1, 'revokereason' => 'My mistake']), $warning(4, ['uid' => 99]),
        ]);
        $insert('helpdocs', [
            ['hid' => 1, 'sid' => 1, 'name' => 'User Registration', 'description' => '', 'document' => 'Perks', 'usetranslation' => 1, 'enabled' => 1, 'disporder' => 1],
            ['hid' => 8, 'sid' => 3, 'name' => 'Legal &#9829; notice', 'description' => 'Who we are', 'document' => '<strong>Mira</strong><br />Hamburg <a href="https://example.com">here</a>', 'usetranslation' => 0, 'enabled' => 1, 'disporder' => 1],
            ['hid' => 9, 'sid' => 3, 'name' => 'Draft', 'description' => '', 'document' => 'Not yet', 'usetranslation' => 0, 'enabled' => 0, 'disporder' => 2],
        ]);
        $db->update('mybb_users', ['moderateposts' => 1, 'moderationtime' => 4_000_000_000, 'suspendposting' => 1, 'suspensiontime' => self::NOW], ['uid' => 9]);
        $db->update('mybb_users', ['suspendposting' => 1, 'moderateposts' => 1, 'moderationtime' => 4_000_000_000], ['uid' => 7]);
        $db->update('mybb_users', ['moderateposts' => 1, 'moderationtime' => self::NOW], ['uid' => 3]);
        $db->update('mybb_users', ['usernotes' => "Knows Mira\nCalled on Monday"], ['uid' => 4]);
        $insert('reportreasons', [
            ['rid' => 1, 'title' => '<lang:report_reason_rules>', 'appliesto' => 'all', 'extra' => 0, 'disporder' => 1], ['rid' => 2, 'title' => '<lang:report_reason_other>', 'appliesto' => 'all', 'extra' => 1, 'disporder' => 2],
        ]);
        $report = static fn (int $id, int $content, string $type, array $extra = []): array => [
            'rid' => $id, 'id' => $content, 'id2' => 0, 'id3' => 0, 'uid' => 2, 'reportstatus' => 0, 'reasonid' => 1, 'reason' => '', 'type' => $type, 'reports' => 1, 'reporters' => serialize(['2']), 'dateline' => self::NOW - 1000 + $id, 'lastreport' => self::NOW - 1000 + $id, ...$extra,
        ];
        $insert('reportedcontent', [
            $report(1, 2, 'post', ['reports' => 3, 'reporters' => serialize(['2', 7, 99])]), $report(2, 4, 'profile', ['reasonid' => 2, 'reason' => 'The avatar &#9829;']),
            $report(3, 1, 'reputation'), $report(4, 1, 'post', ['reportstatus' => 1]), $report(5, 999, 'post'),
        ]);
        $insert('usertitles', [['utid' => 1, 'posts' => 0, 'title' => 'Newbie', 'stars' => 1, 'starimage' => ''], ['utid' => 2, 'posts' => 250, 'title' => 'Senior <i>Member</i>', 'stars' => 4, 'starimage' => '']]);
        $insert('banfilters', [
            ['fid' => 1, 'filter' => '192.0.2.*', 'type' => 1, 'lastuse' => 0, 'dateline' => 0], ['fid' => 2, 'filter' => 'Boss*', 'type' => 2, 'lastuse' => 0, 'dateline' => 0],
            ['fid' => 3, 'filter' => '*@spam.example', 'type' => 3, 'lastuse' => 0, 'dateline' => 0], ['fid' => 4, 'filter' => '*junk.example', 'type' => 3, 'lastuse' => 0, 'dateline' => 0],
        ]);
    }

    /** Announcements of a forum, a category and all forums, one that ended and one that is to start later. */
    public function addAnnouncements(): void
    {
        $db = $this->connection();
        $db->execute('CREATE TABLE mybb_announcements (aid INTEGER PRIMARY KEY, fid INTEGER, uid INTEGER, subject VARCHAR(120), message TEXT, startdate INTEGER, enddate INTEGER, allowhtml INTEGER, allowsmilies INTEGER)');
        foreach ([
            [1, -1, 1, 'Moving &#9829; soon', 'We [b]move[/b] :)', self::NOW, 0, 0], [2, 2, 3, 'Only in General', '<p>Read <a href="https://example.com/rules">the rules</a>.</p><p>&lt;Thanks&gt;</p>', self::NOW, 4_000_000_000, 1],
            [3, 1, 99, 'For the category', 'Hello', self::NOW, 0, 0], [4, -1, 1, 'Long over', 'Old', self::NOW - 1000, self::NOW, 0], [5, 7, 1, 'Not yet', 'Later', 4_000_000_000, 0, 0],
        ] as [$id, $forum, $author, $subject, $message, $start, $end, $html]) {
            $db->insert('mybb_announcements', ['aid' => $id, 'fid' => $forum, 'uid' => $author, 'subject' => $subject, 'message' => $message, 'startdate' => $start, 'enddate' => $end, 'allowhtml' => $html, 'allowsmilies' => 1], idColumn: null);
        }
    }

    /** Smilies: one of MyBB's with two codes, two of the board's own, and one whose picture is gone. */
    public function addSmilies(): void
    {
        $directory = $this->directory . '/board/images/smilies';
        mkdir($directory, 0o777, true);
        foreach (['campfire.png' => 200, 'yes-sir.png' => 90] as $file => $colour) {
            $image = imagecreatetruecolor(20, 20);
            imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, $colour, 80, 40));
            imagepng($image, $directory . '/' . $file);
        }
        $db = $this->connection();
        $db->execute('CREATE TABLE mybb_smilies (sid INTEGER PRIMARY KEY, name VARCHAR(120), find TEXT, image VARCHAR(220), disporder INTEGER, showclickable INTEGER)');
        foreach ([[1, 'Smile', ":)\n:happy_me:", 'images/smilies/smile.png'], [2, 'Camp fire', ":camp_fire:\r\n:Fire_Place:", 'images/smilies/campfire.png'], [3, 'Yes', "(y)\n", './images/smilies/yes-sir.png'], [4, 'Gone', ':gone:', 'images/smilies/gone.png']] as [$id, $name, $find, $image]) {
            $db->insert('mybb_smilies', ['sid' => $id, 'name' => $name, 'find' => $find, 'image' => $image, 'disporder' => $id, 'showclickable' => 1], idColumn: null);
        }
        $db->update('mybb_posts', ['message' => 'Glad to be here:camp_fire::Fire_Place: :happy_me: (y) (yes) :gone: :D [code]:camp_fire:[/code] http://example.com/:camp_fire:'], ['pid' => 9]);
        $db->update('mybb_users', ['signature' => 'By the :camp_fire:'], ['uid' => 3]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-mybb-')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** A password as MyBB 1.8 stores it: md5(md5(salt) . md5(password)). */
    public static function password(string $password, string $salt): string
    {
        return md5(md5($salt) . md5($password));
    }

    private function files(): void
    {
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 40, 120, 200));
        imagepng($image, $this->directory . '/board/uploads/202311/post_2_1700000000_abc.attach');
        imagepng($image, $this->directory . '/board/uploads/avatars/avatar_2.png');
        file_put_contents($this->directory . '/board/uploads/202311/post_3_1700000001_def.attach', "Rar!\x1a\x07\x00 not really");
    }

    private function database(): void
    {
        $db = $this->connection();
        foreach (self::SCHEMA as $sql) {
            $db->execute($sql);
        }
        $insert = static function (string $table, array $rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert('mybb_' . $table, $row, idColumn: null);
            }
        };

        $insert('settings', [
            ['name' => 'uploadspath', 'value' => './uploads'],
            ['name' => 'avataruploadpath', 'value' => './uploads/avatars'],
        ]);
        $insert('datacache', [['title' => 'version', 'cache' => 'a:2:{s:7:"version";s:6:"1.8.39";s:12:"version_code";i:1839;}']]);

        $group = static fn (int $id, string $title, int $view = 1, array $extra = []): array => [
            'gid' => $id, 'type' => $id <= 7 ? 1 : 2, 'title' => $title, 'canview' => $view, 'canviewthreads' => $view,
            'isbannedgroup' => 0, 'cancp' => 0, 'issupermod' => 0, 'canmodcp' => 0, ...$extra,
        ];
        $insert('usergroups', [
            $group(1, 'Guests'),
            $group(2, 'Registered'),
            $group(3, 'Super Moderators', 1, ['issupermod' => 1, 'canmodcp' => 1]),
            $group(4, 'Administrators', 1, ['cancp' => 1, 'issupermod' => 1, 'canmodcp' => 1, 'namestyle' => '<span style="color: green;"><strong>{username}</strong></span>']),
            $group(5, 'Awaiting Activation'),
            $group(6, 'Moderators', 1, ['canmodcp' => 1]),
            $group(7, 'Banned', 0, ['isbannedgroup' => 1]),
            $group(8, 'Team &amp; Friends', 1, ['namestyle' => '<span style="background-color: #ffff99; color: #8A2BE2;">{username}</span>']),
            // One group of each kind members could get into, and one whose members moderate.
            $group(9, 'Photo club', 1, ['type' => 3]),
            $group(10, 'Book club', 1, ['type' => 4, 'description' => 'Reading *aloud*,<br />every &quot;Friday&quot;']),
            $group(11, 'Jury', 1, ['type' => 5]),
            $group(12, 'Event helpers', 1, ['type' => 4, 'canmodcp' => 1]),
        ]);
        $insert('groupleaders', [
            ['lid' => 1, 'gid' => 10, 'uid' => 2], ['lid' => 2, 'gid' => 8, 'uid' => 2], ['lid' => 3, 'gid' => 99, 'uid' => 2],
        ]);
        $insert('joinrequests', [
            ['rid' => 1, 'uid' => 7, 'gid' => 10, 'reason' => 'I &#9829; books', 'dateline' => self::NOW - 900, 'invite' => 0],
            ['rid' => 2, 'uid' => 3, 'gid' => 11, 'reason' => '', 'dateline' => self::NOW - 800, 'invite' => 1],
            ['rid' => 3, 'uid' => 7, 'gid' => 12, 'reason' => 'Me too', 'dateline' => self::NOW - 700, 'invite' => 0],
        ]);

        $user = fn (int $id, int $group, string $name, string $email, string $password, array $extra = []): array => [
            'uid' => $id, 'username' => $name, 'password' => self::password($password, 'salt' . $id), 'salt' => 'salt' . $id, 'email' => $email,
            'usergroup' => $group, 'additionalgroups' => '', 'regdate' => self::NOW - 86400 * 400 + $id, 'lastactive' => self::NOW - 3600,
            'lastvisit' => self::NOW - 7200, 'website' => '', 'signature' => '', 'avatar' => '', 'avatartype' => '', 'usertitle' => '',
            'timezone' => '0', 'language' => '', 'invisible' => 0, 'receivepms' => 1, ...$extra,
        ];
        $insert('users', [
            $user(1, 4, 'Admin', 'founder@old.example', 'Founder-pass-123'),
            $user(2, 2, 'Mira', 'mira@old.example', 'Mira-pass-1234', [
                'additionalgroups' => '8', 'language' => 'deutsch_du', 'timezone' => '1', 'website' => 'https://mira.example',
                'signature' => '[i]Cheers, Mira[/i] :)', 'avatar' => './uploads/avatars/avatar_2.png?dateline=1700000000',
                'avatartype' => 'upload', 'usertitle' => 'Night owl', 'invisible' => 1, 'birthday' => '7-11-1990', 'ignorelist' => '9,3,99', 'buddylist' => '7',
            ]),
            $user(3, 3, 'Jonas', 'jonas@old.example', 'test12345', ['timezone' => '-3.5', 'pmfolders' => '0**$%%$1**$%%$2**$%%$3**$%%$4**$%%$5**Work$%%$6**Friends', 'referrer' => 2, 'birthday' => '29-2-']),
            $user(4, 7, 'Lena', 'lena@old.example', 'Lena-pass-1234'),
            $user(5, 5, 'Sleepy', 'sleepy@old.example', 'Sleepy-pass-123'),
            $user(6, 5, 'Waiting', 'waiting@old.example', 'Waiting-pass-123'),
            $user(7, 2, 'Twin', 'MIRA@old.example', 'Twin-pass-12345', ['referrer' => 99, 'birthday' => '3-4-1985', 'birthdayprivacy' => 'age']),
            // The administrator of the new board, who had an account on the old one too.
            $user(8, 2, 'Keeper', 'ADMIN@example.test', 'Keeper-pass-123'),
            // Without a salt, MyBB 1.8 itself can no longer check the password.
            $user(9, 2, 'Nosalt', 'nosalt@old.example', 'Nosalt-pass-123', ['salt' => '']),
            $user(10, 7, 'Pardoned', 'pardoned@old.example', 'Pardoned-pass-1'),
            $user(11, 6, 'Modder', 'modder@old.example', 'Modder-pass-123'),
        ]);
        $insert('profilefields', [
            ['fid' => 1, 'name' => 'Location'], ['fid' => 2, 'name' => 'Bio', 'type' => 'textarea'],
            ['fid' => 3, 'name' => 'Sex', 'type' => "select\nUndisclosed\nMale\nFemale\nOther", 'disporder' => 9, 'viewableby' => '2,3,4'],
            ['fid' => 4, 'name' => 'Seen at &amp; with', 'description' => 'Tick <b>all</b>', 'type' => "checkbox\nLake\nForest\nBeach", 'disporder' => 2, 'postbit' => 1],
            ['fid' => 5, 'name' => 'Motto', 'type' => 'textarea', 'maxlength' => 60, 'required' => 1, 'disporder' => 1, 'allowmycode' => 1],
            ['fid' => 6, 'name' => 'Notes', 'viewableby' => '4', 'disporder' => 3],
        ]);
        $insert('userfields', [
            ['ufid' => 2, 'fid1' => 'Hamburg', 'fid2' => 'Night owl from the north', 'fid3' => 'Female', 'fid4' => "Lake\nBeach", 'fid5' => "[b]Early[/b] to bed\nand so on", 'fid6' => 'Pays late'],
            ['ufid' => 3, 'fid3' => 'Unknown'],
        ]);
        $insert('awaitingactivation', [
            ['aid' => 1, 'uid' => 5, 'dateline' => self::NOW - 500, 'code' => 'abc', 'type' => 'r'],
            ['aid' => 2, 'uid' => 6, 'dateline' => self::NOW - 500, 'code' => 'def', 'type' => 'a'],
        ]);
        $insert('banned', [
            ['uid' => 4, 'gid' => 7, 'oldgroup' => 2, 'oldadditionalgroups' => '8', 'olddisplaygroup' => 0, 'admin' => 1, 'dateline' => self::NOW - 100, 'bantime' => '1-0-0', 'lifted' => 4_000_000_000, 'reason' => 'Spam & ads'],
            ['uid' => 10, 'gid' => 7, 'oldgroup' => 2, 'oldadditionalgroups' => '', 'olddisplaygroup' => 0, 'admin' => 1, 'dateline' => self::NOW - 100000, 'bantime' => '1-0-0', 'lifted' => self::NOW - 50000, 'reason' => 'Long over'],
        ]);

        $forum = static fn (int $id, int $parent, string $parents, string $type, string $name, int $order, array $extra = []): array => [
            'fid' => $id, 'pid' => $parent, 'parentlist' => $parents, 'type' => $type, 'name' => $name, 'description' => '',
            'linkto' => '', 'disporder' => $order, 'active' => 1, 'open' => 1, 'password' => '', 'requireprefix' => 0,
            'rules' => '', 'rulestype' => 0, 'rulestitle' => '', ...$extra,
        ];
        $insert('forums', [
            $forum(1, 0, '1', 'c', 'Main &amp; More', 1),
            $forum(2, 1, '1,2', 'f', 'General', 1, ['description' => '<b>Talk</b> about &lt;anything&gt;', 'requireprefix' => 1, 'rules' => '[b]No spam[/b], please.', 'rulestype' => 1, 'rulestitle' => 'House rules']),
            // Rules MyBB did not show (rulestype 0) stay behind.
            $forum(3, 1, '1,3', 'f', 'Staff room', 2, ['rules' => 'Rules nobody saw']),
            $forum(4, 3, '1,3,4', 'f', 'Staff archive', 1),
            $forum(5, 0, '5', 'f', 'Our shop', 2, ['linkto' => 'https://shop.example']),
            $forum(6, 1, '1,6', 'f', 'Secret', 3, ['password' => 'hunter2']),
            $forum(7, 1, '1,7', 'f', 'Support', 4),
            $forum(8, 1, '1,8', 'f', 'Hidden', 5, ['active' => 0, 'open' => 0]),
            $forum(9, 1, '1,9', 'f', 'News', 6, ['usepostcounts' => 0, 'defaultsortby' => 'started']),
            $forum(10, 1, '1,10', 'f', 'Applications', 7),
        ]);
        $permission = static fn (int $forum, int $group, int $view, int $own = 0, array $extra = []): array => [
            'fid' => $forum, 'gid' => $group, 'canview' => $view, 'canviewthreads' => $view, 'canonlyviewownthreads' => $own, ...$extra,
        ];
        // The staff room (and the archive below it, which has no settings of its own) is for the team.
        $insert('forumpermissions', [
            $permission(3, 1, 0), $permission(3, 2, 0), $permission(3, 5, 0), $permission(3, 6, 0), $permission(3, 8, 0),
            $permission(3, 3, 1), $permission(3, 4, 1),
            // In the support forum, members see their own threads only.
            $permission(7, 2, 1, 1),
            // News is for reading and answering. Applications wait for approval, and only their authors may add to them.
            $permission(9, 2, 1, 0, ['canpostthreads' => 0]),
            $permission(10, 2, 1, 0, ['modthreads' => 1, 'canonlyreplyownthreads' => 1]),
        ]);
        $insert('moderators', [['mid' => 1, 'fid' => 2, 'id' => 11, 'isgroup' => 0]]);
        $insert('threadprefixes', [
            ['pid' => 1, 'prefix' => 'Solved', 'displaystyle' => '<span style="color: green;">[Solved]</span>', 'forums' => '-1'],
            ['pid' => 2, 'prefix' => 'Question', 'displaystyle' => '', 'forums' => '2'],
        ]);

        $thread = static fn (int $id, int $forum, int $poster, string $name, string $subject, int $time, array $extra = []): array => [
            'tid' => $id, 'fid' => $forum, 'uid' => $poster, 'username' => $name, 'subject' => $subject, 'prefix' => 0, 'dateline' => $time,
            'views' => 0, 'closed' => '', 'sticky' => 0, 'visible' => 1, 'deletetime' => 0, 'poll' => 0, ...$extra,
        ];
        $insert('threads', [
            $thread(1, 2, 2, 'Mira', 'Welcome & hello!', self::NOW - 5000, ['views' => 42, 'poll' => 1, 'prefix' => 1]),
            $thread(2, 2, 1, 'Admin', 'Old announcement', self::NOW - 90000, ['sticky' => 1, 'closed' => '1']),
            // What MyBB leaves where a thread was moved from.
            $thread(3, 7, 2, 'Mira', 'Welcome & hello!', self::NOW - 5000, ['closed' => 'moved|1']),
            $thread(4, 2, 4, 'Lena', 'Buy now', self::NOW - 3000, ['visible' => -1, 'deletetime' => self::NOW - 2000]),
            $thread(5, 3, 3, 'Jonas', 'Staff only', self::NOW - 1000),
            $thread(6, 99, 2, 'Mira', 'In a forum that is gone', self::NOW - 900),
            $thread(7, 7, 2, 'Mira', 'My problem', self::NOW - 800),
            $thread(8, 2, 2, 'Mira', 'Waiting thread', self::NOW - 700, ['visible' => 0]),
        ]);
        $post = static fn (int $id, int $topic, int $poster, string $name, int $time, string $text, array $extra = []): array => [
            'pid' => $id, 'tid' => $topic, 'fid' => 2, 'uid' => $poster, 'username' => $name, 'dateline' => $time, 'message' => $text,
            'ipaddress' => (string) inet_pton('192.0.2.' . $id), 'smilieoff' => 0, 'edituid' => 0, 'edittime' => 0, 'visible' => 1, ...$extra,
        ];
        $insert('posts', [
            $post(1, 1, 2, 'Mira', self::NOW - 5000, "Welcome to the [b]new[/b] board :)\nSee [url=https://example.com/a_b]our site[/url]:\n[attachment=1]"),
            $post(2, 1, 3, 'Jonas', self::NOW - 4500, "[quote='Mira' pid='1' dateline='1699995000']Welcome to the new board[/quote]\nThanks! Code:\n"
                . "[code]echo \"[b]not bold[/b]\";[/code]\n[list]\n[*]one\n[*]two\n[/list]", ['edituid' => 3, 'edittime' => self::NOW - 4400]),
            $post(3, 1, 0, 'Visitor', self::NOW - 4000, 'Hello from a visitor with *stars* and <b>literal</b> &#9829;', ['ipaddress' => (string) inet_pton('2001:db8::3')]),
            $post(4, 2, 1, 'Admin', self::NOW - 90000, "/me waves\n[s]Old[/s] text :D and http://old.example.com/x & more"),
            $post(5, 1, 3, 'Jonas', self::NOW - 3500, 'Rude words', ['visible' => -1]),
            $post(6, 4, 4, 'Lena', self::NOW - 3000, 'Cheap pills', ['visible' => -1]),
            $post(7, 5, 3, 'Jonas', self::NOW - 1000, 'Secret team plans', ['fid' => 3]),
            $post(8, 6, 2, 'Mira', self::NOW - 900, 'Lost', ['fid' => 99]),
            $post(9, 1, 8, 'Keeper', self::NOW - 3200, 'Glad to be here'),
            $post(10, 7, 2, 'Mira', self::NOW - 800, 'My private problem', ['fid' => 7]),
            $post(11, 1, 2, 'Mira', self::NOW - 3100, 'Awaiting approval', ['visible' => 0]),
            $post(12, 8, 2, 'Mira', self::NOW - 700, 'Waiting thread post', ['visible' => 0]),
            $post(13, 1, 2, 'Mira', self::NOW - 3000, 'No smilie :)', ['smilieoff' => 1]),
        ]);
        $attachment = static fn (int $id, int $post, int $poster, string $name, string $stored, array $extra = []): array => [
            'aid' => $id, 'pid' => $post, 'posthash' => '', 'uid' => $poster, 'filename' => $name, 'filetype' => 'image/png', 'filesize' => 100,
            'attachname' => $stored, 'downloads' => 0, 'dateuploaded' => self::NOW - 5000, 'visible' => 1, ...$extra,
        ];
        $insert('attachments', [
            $attachment(1, 1, 2, 'photo.png', '202311/post_2_1700000000_abc.attach', ['downloads' => 7]),
            $attachment(2, 2, 3, 'archive.rar', '202311/post_3_1700000001_def.attach', ['filetype' => 'application/x-rar']),
            $attachment(3, 1, 2, 'gone.png', '202311/post_2_gone.attach'),
            $attachment(4, 2, 3, 'waiting.png', '202311/post_2_1700000000_abc.attach', ['visible' => 0]),
            // Uploaded with a post that was never sent.
            $attachment(5, 0, 2, 'draft.png', '202311/post_2_1700000000_abc.attach', ['posthash' => 'abc']),
            $attachment(6, 1, 2, 'escape.png', '../../board/uploads/avatars/avatar_2.png'),
        ]);
        $insert('polls', [[
            'pid' => 1, 'tid' => 1, 'question' => 'Favourite [b]colour[/b]?', 'dateline' => self::NOW - 5000,
            'options' => 'Red||~|~||Blue||~|~||Green', 'votes' => '2||~|~||1||~|~||0', 'numoptions' => 3, 'numvotes' => 3,
            'timeout' => 0, 'closed' => 0, 'multiple' => 1, 'public' => 0, 'maxoptions' => 2,
        ]]);
        $insert('pollvotes', [
            ['vid' => 1, 'pid' => 1, 'uid' => 2, 'voteoption' => 1, 'dateline' => self::NOW - 4800],
            ['vid' => 2, 'pid' => 1, 'uid' => 3, 'voteoption' => 1, 'dateline' => self::NOW - 4700],
            ['vid' => 3, 'pid' => 1, 'uid' => 3, 'voteoption' => 2, 'dateline' => self::NOW - 4700],
        ]);

        $pm = static fn (int $id, int $owner, int $to, int $from, int $folder, string $subject, string $text, int $time, int $status, string $recipients = ''): array => [
            'pmid' => $id, 'uid' => $owner, 'toid' => $to, 'fromid' => $from, 'recipients' => $recipients, 'folder' => $folder,
            'subject' => $subject, 'message' => $text, 'dateline' => $time, 'status' => $status, 'smilieoff' => 0,
            'ipaddress' => (string) inet_pton('192.0.2.' . (50 + $id)),
        ];
        $toMira = 'a:1:{s:2:"to";a:1:{i:0;s:1:"2";}}';
        $toJonas = 'a:1:{s:2:"to";a:1:{i:0;s:1:"3";}}';
        $insert('privatemessages', [
            // Mira writes to Jonas, who answers; each keeps a copy of what they sent.
            $pm(1, 3, 3, 2, 6, 'Hello Jonas', 'How are you?', self::NOW - 800, 3, $toJonas),
            $pm(2, 2, 3, 2, 2, 'Hello Jonas', 'How are you?', self::NOW - 800, 1, $toJonas),
            $pm(3, 2, 2, 3, 1, 'RE: Hello Jonas', '[b]Fine[/b], thanks', self::NOW - 700, 0, $toMira),
            $pm(4, 3, 2, 3, 2, 'RE: Hello Jonas', '[b]Fine[/b], thanks', self::NOW - 700, 1, $toMira),
            // The administrator writes to Mira, with a blind copy to Jonas.
            $pm(5, 2, 2, 1, 1, 'Team meeting', 'Tomorrow at ten.', self::NOW - 600, 1, 'a:2:{s:2:"to";a:1:{i:0;s:1:"2";}s:3:"bcc";a:1:{i:0;s:1:"3";}}'),
            $pm(6, 3, 3, 1, 1, 'Team meeting', 'Tomorrow at ten.', self::NOW - 600, 0, 'a:2:{s:2:"to";a:1:{i:0;s:1:"2";}s:3:"bcc";a:1:{i:0;s:1:"3";}}'),
            $pm(7, 1, 2, 1, 2, 'Team meeting', 'Tomorrow at ten.', self::NOW - 600, 1, 'a:2:{s:2:"to";a:1:{i:0;s:1:"2";}s:3:"bcc";a:1:{i:0;s:1:"3";}}'),
            // To two members at once: the sender's copy names neither.
            $pm(8, 1, 0, 1, 2, 'Two of you', 'Hello both.', self::NOW - 500, 1, 'a:1:{s:2:"to";a:2:{i:0;s:1:"2";i:1;s:1:"3";}}'),
            $pm(9, 2, 2, 1, 1, 'Two of you', 'Hello both.', self::NOW - 500, 1, 'a:1:{s:2:"to";a:2:{i:0;s:1:"2";i:1;s:1:"3";}}'),
            $pm(13, 3, 3, 1, 1, 'Two of you', 'Hello both.', self::NOW - 500, 0, 'a:1:{s:2:"to";a:2:{i:0;s:1:"2";i:1;s:1:"3";}}'),
            // Not messages anyone received: a draft, a note to oneself, and one from MyBB itself.
            $pm(10, 2, 0, 2, 3, 'Draft', 'Not sent', self::NOW - 400, 0, $toJonas),
            $pm(11, 2, 2, 2, 1, 'Note to self', 'Buy milk', self::NOW - 300, 1, $toMira),
            $pm(12, 2, 2, 0, 1, 'Welcome', 'Welcome to the board', self::NOW - 200, 1, $toMira),
        ]);
        $insert('threadsubscriptions', [
            ['sid' => 1, 'uid' => 3, 'tid' => 1, 'notification' => 1, 'dateline' => self::NOW - 4500],
            ['sid' => 2, 'uid' => 2, 'tid' => 2, 'notification' => 0, 'dateline' => self::NOW - 4500],
        ]);
        $insert('forumsubscriptions', [['fsid' => 1, 'fid' => 2, 'uid' => 2]]);
        $insert('reputation', [
            ['rid' => 1, 'uid' => 2, 'adduid' => 3, 'pid' => 1, 'reputation' => 1, 'dateline' => self::NOW - 4400, 'comments' => 'Nice'],
            ['rid' => 2, 'uid' => 2, 'adduid' => 8, 'pid' => 1, 'reputation' => -1, 'dateline' => self::NOW - 4300, 'comments' => 'Meh'],
            ['rid' => 3, 'uid' => 3, 'adduid' => 2, 'pid' => 0, 'reputation' => 1, 'dateline' => self::NOW - 4200, 'comments' => 'Helpful person'],
            ['rid' => 4, 'uid' => 3, 'adduid' => 2, 'pid' => 2, 'reputation' => 2, 'dateline' => self::NOW - 4100, 'comments' => 'Thanks'],
        ]);
        // Custom moderator tools, with their options serialized as MyBB 1.8 keeps them.
        $tool = static fn (int $id, string $name, string $type, string $forums, array $options): array => [
            'tid' => $id, 'name' => $name, 'description' => 'Tool ' . $id, 'forums' => $forums, 'groups' => '-1', 'type' => $type,
            'postoptions' => serialize([]), 'threadoptions' => serialize($options + [
                'confirmation' => 0, 'deletethread' => 0, 'mergethreads' => 0, 'deletepoll' => 0, 'removeredirects' => 0, 'removesubscriptions' => 0,
                'recountrebuild' => 0, 'approvethread' => '', 'softdeletethread' => '', 'openthread' => '', 'stickthread' => '', 'movethread' => 0,
                'movethreadredirect' => 0, 'movethreadredirectexpire' => 0, 'copythread' => 0, 'newsubject' => '{subject}', 'addreply' => '',
                'replysubject' => '{subject}', 'pm_subject' => '', 'pm_message' => '', 'threadprefix' => -1,
            ]),
        ];
        $insert('modtools', [
            $tool(1, 'Close &amp; archive', 't', '2,7', ['movethread' => 4, 'threadprefix' => 1, 'openthread' => 'close', 'stickthread' => 'unstick', 'addreply' => '[b]Closed[/b] by {username}: "{subject}" is solved.']),
            $tool(2, 'Remove spam', 't', '-1', ['deletethread' => 1]),
            $tool(3, 'Split posts', 'p', '-1', []),
            $tool(4, 'Open or close', 't', '-1', ['openthread' => 'toggle']),
        ]);
    }

    /** The columns the importer reads, named and typed as MyBB 1.8 names them. */
    private const array SCHEMA = [
        'CREATE TABLE mybb_settings (sid INTEGER PRIMARY KEY, name VARCHAR(120), value TEXT)',
        'CREATE TABLE mybb_datacache (title VARCHAR(50) PRIMARY KEY, cache TEXT)',
        'CREATE TABLE mybb_usergroups (gid INTEGER PRIMARY KEY, type INTEGER, title VARCHAR(120), canview INTEGER, canviewthreads INTEGER, isbannedgroup INTEGER, cancp INTEGER, issupermod INTEGER, canmodcp INTEGER, namestyle VARCHAR(200) DEFAULT \'{username}\', description TEXT DEFAULT \'\', canpostthreads INTEGER DEFAULT 1, canpostreplys INTEGER DEFAULT 1, canonlyreplyownthreads INTEGER DEFAULT 0, modthreads INTEGER DEFAULT 0, modposts INTEGER DEFAULT 0)',
        'CREATE TABLE mybb_groupleaders (lid INTEGER PRIMARY KEY, gid INTEGER, uid INTEGER)',
        'CREATE TABLE mybb_joinrequests (rid INTEGER PRIMARY KEY, uid INTEGER, gid INTEGER, reason VARCHAR(250), dateline INTEGER, invite INTEGER)',
        'CREATE TABLE mybb_users (uid INTEGER PRIMARY KEY, username VARCHAR(120), password VARCHAR(120), salt VARCHAR(10), email VARCHAR(220), usergroup INTEGER, additionalgroups VARCHAR(200), regdate INTEGER, lastactive INTEGER, lastvisit INTEGER, website VARCHAR(200), signature TEXT, avatar VARCHAR(200), avatartype VARCHAR(10), usertitle VARCHAR(250), timezone VARCHAR(5), language VARCHAR(50), invisible INTEGER, receivepms INTEGER, referrer INTEGER DEFAULT 0, pmfolders TEXT, birthday VARCHAR(15) DEFAULT \'\', birthdayprivacy VARCHAR(4) DEFAULT \'all\', ignorelist TEXT DEFAULT \'\', buddylist TEXT DEFAULT \'\', usernotes TEXT DEFAULT \'\', moderateposts INTEGER DEFAULT 0, moderationtime INTEGER DEFAULT 0, suspendposting INTEGER DEFAULT 0, suspensiontime INTEGER DEFAULT 0)',
        'CREATE TABLE mybb_profilefields (fid INTEGER PRIMARY KEY, name VARCHAR(100), description TEXT DEFAULT \'\', disporder INTEGER DEFAULT 0, type TEXT DEFAULT \'text\', maxlength INTEGER DEFAULT 0, required INTEGER DEFAULT 0, profile INTEGER DEFAULT 1, postbit INTEGER DEFAULT 0, viewableby TEXT DEFAULT \'-1\', allowmycode INTEGER DEFAULT 0)',
        'CREATE TABLE mybb_userfields (ufid INTEGER PRIMARY KEY, fid1 TEXT, fid2 TEXT, fid3 TEXT, fid4 TEXT, fid5 TEXT, fid6 TEXT)',
        'CREATE TABLE mybb_awaitingactivation (aid INTEGER PRIMARY KEY, uid INTEGER, dateline INTEGER, code VARCHAR(100), type CHAR(1))',
        'CREATE TABLE mybb_banned (uid INTEGER, gid INTEGER, oldgroup INTEGER, oldadditionalgroups TEXT, olddisplaygroup INTEGER, admin INTEGER, dateline INTEGER, bantime VARCHAR(50), lifted INTEGER, reason VARCHAR(255))',
        'CREATE TABLE mybb_forums (fid INTEGER PRIMARY KEY, usepostcounts INTEGER DEFAULT 1, defaultsortby VARCHAR(10) DEFAULT \'\', name VARCHAR(120), description TEXT, linkto VARCHAR(180), type CHAR(1), pid INTEGER, parentlist TEXT, disporder INTEGER, active INTEGER, open INTEGER, password VARCHAR(50), requireprefix INTEGER, rules TEXT, rulestype INTEGER, rulestitle VARCHAR(200))',
        'CREATE TABLE mybb_forumpermissions (pid INTEGER PRIMARY KEY, fid INTEGER, gid INTEGER, canview INTEGER, canviewthreads INTEGER, canonlyviewownthreads INTEGER, canpostthreads INTEGER DEFAULT 1, canpostreplys INTEGER DEFAULT 1, canonlyreplyownthreads INTEGER DEFAULT 0, modthreads INTEGER DEFAULT 0, modposts INTEGER DEFAULT 0)',
        'CREATE TABLE mybb_moderators (mid INTEGER PRIMARY KEY, fid INTEGER, id INTEGER, isgroup INTEGER)',
        'CREATE TABLE mybb_threadprefixes (pid INTEGER PRIMARY KEY, prefix VARCHAR(120), displaystyle VARCHAR(200), forums TEXT)',
        'CREATE TABLE mybb_threads (tid INTEGER PRIMARY KEY, fid INTEGER, subject VARCHAR(120), prefix INTEGER, poll INTEGER, uid INTEGER, username VARCHAR(120), dateline INTEGER, views INTEGER, closed VARCHAR(30), sticky INTEGER, visible INTEGER, deletetime INTEGER)',
        'CREATE TABLE mybb_posts (pid INTEGER PRIMARY KEY, tid INTEGER, fid INTEGER, uid INTEGER, username VARCHAR(120), dateline INTEGER, message TEXT, ipaddress BLOB, smilieoff INTEGER, edituid INTEGER, edittime INTEGER, visible INTEGER)',
        'CREATE TABLE mybb_attachments (aid INTEGER PRIMARY KEY, pid INTEGER, posthash VARCHAR(50), uid INTEGER, filename VARCHAR(255), filetype VARCHAR(120), filesize INTEGER, attachname VARCHAR(255), downloads INTEGER, dateuploaded INTEGER, visible INTEGER)',
        'CREATE TABLE mybb_polls (pid INTEGER PRIMARY KEY, tid INTEGER, question VARCHAR(200), dateline INTEGER, options TEXT, votes TEXT, numoptions INTEGER, numvotes INTEGER, timeout INTEGER, closed INTEGER, multiple INTEGER, public INTEGER, maxoptions INTEGER)',
        'CREATE TABLE mybb_pollvotes (vid INTEGER PRIMARY KEY, pid INTEGER, uid INTEGER, voteoption INTEGER, dateline INTEGER)',
        'CREATE TABLE mybb_privatemessages (pmid INTEGER PRIMARY KEY, uid INTEGER, toid INTEGER, fromid INTEGER, recipients TEXT, folder INTEGER, subject VARCHAR(120), message TEXT, dateline INTEGER, status INTEGER, smilieoff INTEGER, ipaddress BLOB)',
        'CREATE TABLE mybb_threadsubscriptions (sid INTEGER PRIMARY KEY, uid INTEGER, tid INTEGER, notification INTEGER, dateline INTEGER)',
        'CREATE TABLE mybb_forumsubscriptions (fsid INTEGER PRIMARY KEY, fid INTEGER, uid INTEGER)',
        'CREATE TABLE mybb_reputation (rid INTEGER PRIMARY KEY, uid INTEGER, adduid INTEGER, pid INTEGER, reputation INTEGER, dateline INTEGER, comments TEXT)',
        'CREATE TABLE mybb_modtools (tid INTEGER PRIMARY KEY, name VARCHAR(200), description TEXT, forums TEXT, groups TEXT, type VARCHAR(1), postoptions TEXT, threadoptions TEXT)',
    ];
}
