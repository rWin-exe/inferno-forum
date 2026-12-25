<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Closure;
use Inferno\Database\Connection;
use Inferno\Import\Vbulletin\VbulletinBits as Bits;

/**
 * A small forum of vBulletin 3, 4 or 5 in SQLite, written for the importer's
 * tests from what is publicly known about their tables: only those and the
 * columns the importer reads, and content that exercises each of its rules.
 * All hold the same but for what only one of them has.
 *
 * Version 5 has one count for all it holds, so the numbers of forums,
 * threads, posts, files and messages differ: forum(), thread() and the like
 * say what the ones used here are.
 */
final class VbulletinFixture
{
    public const int NOW = 1_700_000_000;
    public const string PASSWORD = 'Sparrow & "Kettle" 7!';

    private const int GUEST = Bits::VIEW | Bits::OTHERS | Bits::READ | Bits::FORUM_DECIDES;
    private const int MEMBER = self::GUEST | Bits::START | Bits::REPLY_OWN | Bits::REPLY;
    private const int USUAL = Bits::ACTIVE | Bits::OPEN | Bits::HOLDS_THREADS | Bits::COUNTS_POSTS;

    /** Thread => its first post. */
    private const array FIRST = [1 => 1, 2 => 3, 3 => 4, 4 => 6, 6 => 8, 7 => 11, 8 => 12, 9 => 13, 10 => 14];

    /** @var array<string, string> table => its columns, as SQLite and MariaDB both take them */
    private const array TABLES = [
        'setting' => 'varname VARCHAR(100) PRIMARY KEY, value TEXT',
        'datastore' => 'title VARCHAR(50) PRIMARY KEY, data TEXT',
        'language' => 'languageid INTEGER PRIMARY KEY, title TEXT, languagecode VARCHAR(12), charset VARCHAR(15)',
        'phrase' => 'phraseid INTEGER PRIMARY KEY, languageid INTEGER DEFAULT 0, varname VARCHAR(250), fieldname VARCHAR(20), text TEXT',
        'usergroup' => "usergroupid INTEGER PRIMARY KEY, title TEXT, description TEXT, opentag TEXT, closetag TEXT, ispublicgroup INTEGER DEFAULT 0, forumpermissions INTEGER, genericpermissions INTEGER, genericoptions INTEGER, adminpermissions INTEGER DEFAULT 0",
        'usergroupleader' => 'usergroupleaderid INTEGER PRIMARY KEY, userid INTEGER, usergroupid INTEGER',
        'usergrouprequest' => 'usergrouprequestid INTEGER PRIMARY KEY, userid INTEGER, usergroupid INTEGER, reason TEXT, dateline INTEGER',
        'administrator' => 'userid INTEGER PRIMARY KEY, adminpermissions INTEGER',
        'user' => "userid INTEGER PRIMARY KEY, usergroupid INTEGER, membergroupids VARCHAR(250) DEFAULT '', username VARCHAR(100), email VARCHAR(100), homepage VARCHAR(100) DEFAULT '', showbirthday INTEGER DEFAULT 0, usertitle TEXT, customtitle INTEGER DEFAULT 0, joindate INTEGER, lastvisit INTEGER DEFAULT 0, lastactivity INTEGER DEFAULT 0, timezoneoffset VARCHAR(4) DEFAULT '', avatarid INTEGER DEFAULT 0, avatarrevision INTEGER DEFAULT 0, options INTEGER DEFAULT 0, birthday VARCHAR(10) DEFAULT '', languageid INTEGER DEFAULT 0, referrerid INTEGER DEFAULT 0, fbuserid VARCHAR(255) DEFAULT ''",
        'usertextfield' => 'userid INTEGER PRIMARY KEY, signature TEXT, pmfolders TEXT, buddylist TEXT, ignorelist TEXT',
        'userfield' => 'userid INTEGER PRIMARY KEY, field1 TEXT, field2 TEXT, field5 TEXT, field6 TEXT, field7 TEXT, field8 TEXT',
        'profilefield' => 'profilefieldid INTEGER PRIMARY KEY, required INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0, maxlength INTEGER DEFAULT 100, displayorder INTEGER, type VARCHAR(20), data TEXT, optional INTEGER DEFAULT 0',
        'userlist' => "userid INTEGER, relationid INTEGER, type VARCHAR(10), friend VARCHAR(10) DEFAULT 'no', PRIMARY KEY (userid, relationid, type)",
        'userban' => 'userid INTEGER PRIMARY KEY, usergroupid INTEGER, adminid INTEGER, bandate INTEGER, liftdate INTEGER, reason TEXT',
        'profileblockprivacy' => 'userid INTEGER, blockid VARCHAR(150), requirement INTEGER, PRIMARY KEY (userid, blockid)',
        'avatar' => 'avatarid INTEGER PRIMARY KEY, avatarpath VARCHAR(100)',
        'customavatar' => 'userid INTEGER PRIMARY KEY, filedata MEDIUMBLOB, dateline INTEGER, filename VARCHAR(100), visible INTEGER DEFAULT 1',
        'smilie' => 'smilieid INTEGER PRIMARY KEY, title TEXT, smilietext VARCHAR(100), smiliepath VARCHAR(100), displayorder INTEGER DEFAULT 1',
        'bbcode' => 'bbcodeid INTEGER PRIMARY KEY, bbcodetag VARCHAR(200)',
        'usertitle' => 'usertitleid INTEGER PRIMARY KEY, minposts INTEGER, title TEXT',
        'usernote' => 'usernoteid INTEGER PRIMARY KEY, userid INTEGER, posterid INTEGER, username VARCHAR(100), dateline INTEGER, message TEXT, title TEXT',
        'prefix' => 'prefixid VARCHAR(25) PRIMARY KEY, prefixsetid VARCHAR(25), displayorder INTEGER',
        'reputation' => 'reputationid INTEGER PRIMARY KEY',
    ];

    /** Tables whose columns are not the same in all versions. */
    private const array TABLES_3 = [
        'forum' => "forumid INTEGER PRIMARY KEY, title TEXT, title_clean TEXT, description TEXT, description_clean TEXT, options INTEGER, displayorder INTEGER, parentid INTEGER, link TEXT, password VARCHAR(50) DEFAULT '', defaultsortfield VARCHAR(50) DEFAULT 'lastpost'",
        'forumpermission' => 'forumpermissionid INTEGER PRIMARY KEY, forumid INTEGER, usergroupid INTEGER, forumpermissions INTEGER',
        'access' => 'userid INTEGER, forumid INTEGER, accessmask INTEGER, PRIMARY KEY (userid, forumid)',
        'moderator' => 'moderatorid INTEGER PRIMARY KEY, userid INTEGER, forumid INTEGER, permissions INTEGER',
        'forumprefixset' => 'forumid INTEGER, prefixsetid VARCHAR(25), PRIMARY KEY (forumid, prefixsetid)',
        'thread' => "threadid INTEGER PRIMARY KEY, title TEXT, prefixid VARCHAR(25) DEFAULT '', firstpostid INTEGER DEFAULT 0, forumid INTEGER, pollid INTEGER DEFAULT 0, open INTEGER DEFAULT 1, postusername VARCHAR(100), postuserid INTEGER, dateline INTEGER, views INTEGER DEFAULT 0, visible INTEGER DEFAULT 1, sticky INTEGER DEFAULT 0",
        'post' => "postid INTEGER PRIMARY KEY, threadid INTEGER, username VARCHAR(100), userid INTEGER, dateline INTEGER, pagetext TEXT, allowsmilie INTEGER DEFAULT 1, ipaddress VARCHAR(45) DEFAULT '', visible INTEGER DEFAULT 1",
        'deletionlog' => 'primaryid INTEGER, type VARCHAR(20), userid INTEGER, username VARCHAR(100), reason TEXT, dateline INTEGER, PRIMARY KEY (primaryid, type)',
        'editlog' => 'postid INTEGER PRIMARY KEY, userid INTEGER, username VARCHAR(100), dateline INTEGER, reason TEXT',
        'postedithistory' => 'postedithistoryid INTEGER PRIMARY KEY, postid INTEGER, userid INTEGER, username VARCHAR(100), dateline INTEGER, original INTEGER DEFAULT 0, pagetext TEXT',
        'tag' => 'tagid INTEGER PRIMARY KEY, tagtext VARCHAR(100)',
        'poll' => 'pollid INTEGER PRIMARY KEY, question TEXT, dateline INTEGER, options TEXT, active INTEGER DEFAULT 1, timeout INTEGER DEFAULT 0, multiple INTEGER DEFAULT 0, lastvote INTEGER DEFAULT 0',
        'pollvote' => 'pollvoteid INTEGER PRIMARY KEY, pollid INTEGER, userid INTEGER, votedate INTEGER, voteoption INTEGER',
        'pm' => 'pmid INTEGER PRIMARY KEY, pmtextid INTEGER, userid INTEGER, folderid INTEGER DEFAULT 0, messageread INTEGER DEFAULT 0',
        'pmtext' => 'pmtextid INTEGER PRIMARY KEY, fromuserid INTEGER, fromusername VARCHAR(100), title TEXT, message TEXT, touserarray TEXT, allowsmilie INTEGER DEFAULT 1, dateline INTEGER',
        'visitormessage' => "vmid INTEGER PRIMARY KEY, userid INTEGER, postuserid INTEGER, postusername VARCHAR(100), dateline INTEGER, state VARCHAR(20) DEFAULT 'visible', title TEXT, pagetext TEXT, ipaddress VARCHAR(45) DEFAULT '', allowsmilie INTEGER DEFAULT 1",
        'announcement' => 'announcementid INTEGER PRIMARY KEY, title TEXT, userid INTEGER, startdate INTEGER, enddate INTEGER, pagetext TEXT, forumid INTEGER',
        'infraction' => "infractionid INTEGER PRIMARY KEY, infractionlevelid INTEGER, postid INTEGER, userid INTEGER, whoadded INTEGER, points INTEGER, dateline INTEGER, note TEXT, action INTEGER DEFAULT 0, actiondateline INTEGER DEFAULT 0, actionuserid INTEGER DEFAULT 0, expires INTEGER DEFAULT 0, customreason TEXT",
        'subscribethread' => 'subscribethreadid INTEGER PRIMARY KEY, userid INTEGER, threadid INTEGER, emailupdate INTEGER DEFAULT 0',
        'subscribeforum' => 'subscribeforumid INTEGER PRIMARY KEY, userid INTEGER, forumid INTEGER, emailupdate INTEGER DEFAULT 0',
        'post_thanks' => 'id INTEGER PRIMARY KEY, userid INTEGER, username VARCHAR(100), date INTEGER, postid INTEGER',
        'socialgroup' => 'groupid INTEGER PRIMARY KEY',
    ];
    private const array ONLY_3 = [
        'attachment' => 'attachmentid INTEGER PRIMARY KEY, userid INTEGER, dateline INTEGER, filename VARCHAR(100), filedata MEDIUMBLOB, visible INTEGER DEFAULT 1, counter INTEGER DEFAULT 0, postid INTEGER',
        'tagthread' => 'tagid INTEGER, threadid INTEGER, userid INTEGER, dateline INTEGER, PRIMARY KEY (tagid, threadid)',
    ];
    private const array ONLY_4 = [
        'contenttype' => 'contenttypeid INTEGER PRIMARY KEY, class VARCHAR(50)',
        'attachment' => "attachmentid INTEGER PRIMARY KEY, contenttypeid INTEGER, contentid INTEGER, userid INTEGER, dateline INTEGER, filedataid INTEGER, state VARCHAR(20) DEFAULT 'visible', counter INTEGER DEFAULT 0, filename VARCHAR(100)",
        'filedata' => 'filedataid INTEGER PRIMARY KEY, userid INTEGER, dateline INTEGER, filedata MEDIUMBLOB, extension VARCHAR(20)',
        'tagcontent' => 'tagid INTEGER, contenttypeid INTEGER, contentid INTEGER, userid INTEGER, dateline INTEGER, PRIMARY KEY (tagid, contenttypeid, contentid)',
    ];
    private const array ONLY_5 = [
        'contenttype' => 'contenttypeid INTEGER PRIMARY KEY, class VARCHAR(50)',
        'node' => "nodeid INTEGER PRIMARY KEY, contenttypeid INTEGER, parentid INTEGER, starter INTEGER DEFAULT 0, title TEXT, description TEXT, userid INTEGER DEFAULT 0, authorname VARCHAR(100), created INTEGER DEFAULT 0, publishdate INTEGER DEFAULT 0, unpublishdate INTEGER DEFAULT 0, showpublished INTEGER DEFAULT 1, approved INTEGER DEFAULT 1, open INTEGER DEFAULT 1, sticky INTEGER DEFAULT 0, displayorder INTEGER DEFAULT 0, deleteuserid INTEGER DEFAULT 0, deletereason VARCHAR(125) DEFAULT '', prefixid VARCHAR(25) DEFAULT '', taglist TEXT, ipaddress VARCHAR(45) DEFAULT '', oldid INTEGER DEFAULT 0",
        'channel' => "nodeid INTEGER PRIMARY KEY, options INTEGER, category INTEGER DEFAULT 0, guid VARCHAR(150) DEFAULT ''",
        'text' => "nodeid INTEGER PRIMARY KEY, rawtext TEXT, htmlstate VARCHAR(20) DEFAULT 'off'",
        'permission' => 'permissionid INTEGER PRIMARY KEY, nodeid INTEGER, groupid INTEGER, forumpermissions INTEGER, require_moderate INTEGER DEFAULT 0',
        'moderator' => 'moderatorid INTEGER PRIMARY KEY, userid INTEGER, nodeid INTEGER, permissions INTEGER',
        'nodeview' => 'nodeid INTEGER PRIMARY KEY, count INTEGER',
        'attach' => 'nodeid INTEGER PRIMARY KEY, filedataid INTEGER, visible INTEGER DEFAULT 1, counter INTEGER DEFAULT 0, filename VARCHAR(255)',
        'photo' => 'nodeid INTEGER PRIMARY KEY, filedataid INTEGER, caption TEXT',
        'filedata' => 'filedataid INTEGER PRIMARY KEY, userid INTEGER, dateline INTEGER, filedata MEDIUMBLOB, extension VARCHAR(20)',
        'editlog' => 'nodeid INTEGER PRIMARY KEY, userid INTEGER, username VARCHAR(100), dateline INTEGER, reason TEXT',
        'postedithistory' => 'postedithistoryid INTEGER PRIMARY KEY, nodeid INTEGER, userid INTEGER, username VARCHAR(100), dateline INTEGER, original INTEGER DEFAULT 0, pagetext TEXT',
        'poll' => 'nodeid INTEGER PRIMARY KEY, active INTEGER DEFAULT 1, timeout INTEGER DEFAULT 0, multiple INTEGER DEFAULT 0, lastvote INTEGER DEFAULT 0',
        'polloption' => 'polloptionid INTEGER PRIMARY KEY, nodeid INTEGER, title TEXT',
        'pollvote' => 'pollvoteid INTEGER PRIMARY KEY, nodeid INTEGER, polloptionid INTEGER, userid INTEGER, votedate INTEGER',
        'privatemessage' => "nodeid INTEGER PRIMARY KEY, msgtype VARCHAR(20) DEFAULT 'message'",
        'sentto' => 'nodeid INTEGER, userid INTEGER, folderid INTEGER DEFAULT 0, msgread INTEGER DEFAULT 0, deleted INTEGER DEFAULT 0, PRIMARY KEY (nodeid, userid, folderid)',
        'subscribediscussion' => 'subscribediscussionid INTEGER PRIMARY KEY, userid INTEGER, discussionid INTEGER, emailupdate INTEGER DEFAULT 0',
        'link' => 'nodeid INTEGER PRIMARY KEY, url TEXT',
        'routenew' => 'routeid INTEGER PRIMARY KEY, prefix VARCHAR(255), class VARCHAR(50), contentid INTEGER',
        'infraction' => 'nodeid INTEGER PRIMARY KEY, infractednodeid INTEGER, infracteduserid INTEGER, infractionlevelid INTEGER, whoadded INTEGER, points INTEGER, dateline INTEGER, note TEXT, action INTEGER DEFAULT 0, actiondateline INTEGER DEFAULT 0, actionuserid INTEGER DEFAULT 0, expires INTEGER DEFAULT 0, customreason TEXT',
    ];

    private int $phrases = 0;

    /**
     * @param 3|4|5 $version
     */
    private function __construct(public readonly string $directory, public readonly int $version)
    {
    }

    /**
     * @param 3|4|5 $version
     */
    public static function create(int $version = 4): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-vbulletin-' . bin2hex(random_bytes(6)), $version);
        $root = $version === 5 ? 'board/core' : 'board';
        foreach (["{$root}/images/smilies", "{$root}/images/avatars", "{$root}/customavatars", "{$root}/includes", 'board/forum_files/3', 'board/forum_files/1/2', 'target'] as $directory) {
            mkdir("{$fixture->directory}/{$directory}", 0o777, true);
        }
        file_put_contents("{$fixture->directory}/{$root}/images/smilies/camp.png", self::picture('png'));
        file_put_contents("{$fixture->directory}/{$root}/images/avatars/boat.gif", self::picture('gif'));
        file_put_contents("{$fixture->directory}/{$root}/customavatars/avatar1_3.gif", self::picture('gif'));
        file_put_contents("{$fixture->directory}/{$root}/includes/config.php", "<?php\n// \$config['SpecialUsers']['superadministrators'] = '7';\n\$config['SpecialUsers']['superadministrators'] = '1';\n");
        // For each digit of the member's number a directory, named after what holds the file.
        file_put_contents("{$fixture->directory}/board/forum_files/3/" . ($version === 3 ? 22 : 52) . '.attach', 'Pack the kettle');
        $fixture->write($fixture->connection());
        return $fixture;
    }

    private static function picture(string $type): string
    {
        $image = imagecreatetruecolor(64, 64);
        ob_start();
        $type === 'png' ? imagepng($image) : imagegif($image);
        return (string) ob_get_clean();
    }

    public function forum(int $number): int
    {
        return $this->version === 5 ? 100 + $number : $number;
    }

    public function thread(int $number): int
    {
        return $this->version === 5 ? 200 + self::FIRST[$number] : $number;
    }

    public function post(int $number): int
    {
        return $this->version === 5 ? 200 + $number : $number;
    }

    public function file(int $number): int
    {
        return $this->version === 5 ? 300 + $number : $number;
    }

    /** The one that begins with this message. */
    public function conversation(int $message, int $circle = 0): int
    {
        return $this->version === 5 ? 400 + $message : $message * 10_000 + $circle;
    }

    /** @return array<string, string> table => its columns */
    private function tables(): array
    {
        $tables = [...self::TABLES, ...match ($this->version) {
            3 => [...self::TABLES_3, ...self::ONLY_3],
            4 => [...self::TABLES_3, ...self::ONLY_4],
            5 => self::ONLY_5,
        }];
        $tables['user'] .= $this->version === 5 ? ", scheme VARCHAR(100) DEFAULT '', token VARCHAR(255) DEFAULT ''" : ", password VARCHAR(32) DEFAULT '', salt VARCHAR(30) DEFAULT ''";
        $tables['usergroup'] .= $this->version === 5 ? ', systemgroupid INTEGER DEFAULT 0' : '';
        $tables['post'] = ($tables['post'] ?? null) !== null ? $tables['post'] . ($this->version === 4 ? ", htmlstate VARCHAR(20) DEFAULT 'on_nl2br'" : '') : null;
        return array_filter($tables, static fn (?string $columns): bool => $columns !== null);
    }

    /** The tables, in SQLite or MariaDB. */
    public function write(Connection $db): void
    {
        foreach ($this->tables() as $table => $columns) {
            $db->execute("CREATE TABLE vb_{$table} ({$columns})");
        }
        $add = static function (string $table, array ...$rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert("vb_{$table}", $row, idColumn: null);
            }
        };
        $this->phrases = 0;
        $this->settings($add);
        $this->people($add);
        $this->profiles($add);
        $this->team($add);
        $this->version === 5 ? $this->nodes($add) : $this->forums($add);
        $this->version === 5 ? $this->contentOfFive($add) : $this->content($add);
        // Files, in the database and in a directory for each member.
        $files = fn (string $table, string $column, int $id): mixed => $db->execute("UPDATE vb_{$table} SET filedata = X'" . bin2hex(self::picture('png')) . "' WHERE {$column} = {$id}");
        $files('customavatar', 'userid', 2);
        $this->version === 3 ? $files('attachment', 'attachmentid', 21) : $files('filedata', 'filedataid', 51);
    }

    /** Removes the forum's tables from a database it shares. */
    public function drop(Connection $db): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $db->execute("DROP TABLE IF EXISTS vb_{$table}");
        }
    }

    public function databasePath(): string
    {
        return $this->directory . '/vbulletin.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-vbulletin-') || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * @param Closure(string, array<string, mixed>...): void $add
     */
    private function phrase(Closure $add, string $name, string $text, int $language = 0): void
    {
        $add('phrase', ['phraseid' => ++$this->phrases, 'languageid' => $language, 'varname' => $name, 'text' => $text]);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function settings(Closure $add): void
    {
        foreach ([
            'templateversion' => match ($this->version) {
                3 => '3.8.11',
                4 => '4.2.5',
                5 => '5.7.5',
            },
            'languageid' => '1', 'bburl' => 'https://old.example/forum/', 'attachfile' => '1', 'attachpath' => '/home/old/www/forum_files/', 'usefileavatar' => '0', 'avatarpath' => './customavatars', 'illegalusernames' => 'boss chief',
        ] as $name => $value) {
            $add('setting', ['varname' => $name, 'value' => $value]);
        }
        $add('datastore', ['title' => 'banemail', 'data' => "@spam.example\ntroll@bad.example"]);
        $add('language', ['languageid' => 1, 'title' => 'English', 'languagecode' => 'en', 'charset' => 'ISO-8859-1'], ['languageid' => 2, 'title' => 'Deutsch', 'languagecode' => 'de', 'charset' => 'ISO-8859-1']);
        $add('smilie', ['smilieid' => 1, 'title' => 'Smile', 'smilietext' => ':)', 'smiliepath' => 'images/smilies/smile.png'], ['smilieid' => 2, 'title' => 'Camp', 'smilietext' => ':camp:', 'smiliepath' => 'images/smilies/camp.png'], ['smilieid' => 3, 'title' => 'Mad', 'smilietext' => ':mad:', 'smiliepath' => 'images/smilies/mad.png']);
        $add('bbcode', ['bbcodeid' => 1, 'bbcodetag' => 'glow']);
        $add('avatar', ['avatarid' => 1, 'avatarpath' => 'images/avatars/boat.gif']);
        $add('reputation', ['reputationid' => 1], ['reputationid' => 2]);
        foreach ([[1, 0, 'Newbie'], [2, 30, 'Regular']] as [$id, $posts, $title]) {
            $add('usertitle', ['usertitleid' => $id, 'minposts' => $posts, 'title' => $title]);
        }
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function people(Closure $add): void
    {
        $sees = Bits::SEES_PROFILES;
        $usual = Bits::HAS_OTHERS | Bits::NOT_BANNED;
        foreach ([
            1 => ['Unregistered / Not Logged In', self::GUEST, 0], 2 => ['Registered Users', self::MEMBER, 0], 3 => ['Users Awaiting Email Confirmation', self::GUEST, 0], 4 => ['(COPPA) Users Awaiting Moderation', self::GUEST, 0],
            5 => ['Super Moderators', self::MEMBER, Bits::MODERATES], 6 => ['Administrators', self::MEMBER, Bits::MODERATES | Bits::CONTROL_PANEL], 7 => ['Moderators', self::MEMBER, 0], 8 => ['Banned Users', 0, 0],
            14 => ['Friends & family', self::MEMBER, 0], 15 => ['Editors', self::MEMBER, Bits::CONTROL_PANEL], 16 => ['Readers', self::GUEST, 0], 17 => ['Quiet', self::MEMBER, 0],
        ] as $id => [$title, $forums, $powers]) {
            $add('usergroup', [
                'usergroupid' => $id, 'title' => $title, 'description' => $id === 14 ? 'For friends' : '', 'opentag' => $id === 14 ? '<span style="font-weight: bold; color: #cc0000;">' : '', 'closetag' => $id === 14 ? '</span>' : '', 'ispublicgroup' => $id === 14 ? 1 : 0,
                'forumpermissions' => $forums, 'genericpermissions' => $id === 8 ? 0 : $sees, 'genericoptions' => match ($id) {
                    8 => 0,
                    // Whose members have no rights from other groups.
                    17 => Bits::NOT_BANNED,
                    default => $usual,
                }, 'adminpermissions' => $powers,
            ] + ($this->version === 5 ? ['systemgroupid' => $id < 9 ? $id : 0] : []));
        }
        if ($this->version === 5) {
            $add('usergroup', ['usergroupid' => 9, 'title' => 'Channel Owner', 'forumpermissions' => self::MEMBER, 'genericpermissions' => $sees, 'genericoptions' => $usual, 'systemgroupid' => 9]);
        }
        $salt = 'aB3';
        $old = md5(md5(self::PASSWORD) . $salt);
        $later = self::NOW + 86_400 * 1200;
        $everything = Bits::TAKES_MESSAGES | Bits::VISITOR_MESSAGES;
        // Group, other groups and what they had chosen.
        foreach ([
            1 => ['Ada', 6, '', $everything | Bits::MESSAGES_FROM_CONTACTS | Bits::VISITOR_MESSAGES_FROM_CONTACTS],
            2 => ['Mira', 2, '14', $everything],
            3 => ['Björn', 2, '', Bits::INVISIBLE],
            4 => ['Troll &amp; Co', 8, '', $everything],
            5 => ['Rita', 16, '', $everything],
            6 => ['Moe', 5, '', $everything],
            7 => ['Eddie', 15, '', $everything],
            8 => ['New one', 3, '', $everything],
            9 => ['Waiting', 4, '', $everything],
            10 => ['Late', 8, '14', $everything],
            11 => ['Barred', 8, '', $everything],
            12 => ['Half', 5, '', $everything],
            13 => ['Shy', 17, '5,6,14', $everything],
        ] as $id => [$name, $group, $others, $options]) {
            $add('user', [
                'userid' => $id, 'usergroupid' => $group, 'membergroupids' => $others, 'username' => $name, 'email' => "member{$id}@old.example", 'joindate' => self::NOW - 100_000 + $id, 'lastvisit' => self::NOW - 600, 'lastactivity' => self::NOW - 500, 'options' => $options,
                'homepage' => $id === 2 ? 'http://mira.example/' : '', 'usertitle' => $id === 2 ? 'Camper &amp; cook' : 'Newbie', 'customtitle' => $id === 2 ? 1 : 0, 'timezoneoffset' => $id === 2 ? '1' : '0', 'languageid' => $id === 3 ? 2 : 0,
                'birthday' => match ($id) {
                    2 => '07-14-1990',
                    3 => '02-03-1980',
                    5, 6 => '05-06-1970',
                    default => '',
                },
                'showbirthday' => match ($id) {
                    2, 5 => 2,
                    3 => 3,
                    default => 1,
                },
                'avatarid' => $id === 3 ? 1 : 0, 'avatarrevision' => $id === 1 ? 3 : 0, 'referrerid' => $id === 3 ? 2 : 0, 'fbuserid' => $id === 3 ? '555' : '',
            ] + match (true) {
                $this->version !== 5 => $id === 2 || $id === 3 ? ['password' => $old, 'salt' => $salt] : ['password' => 'unreadable', 'salt' => ''],
                $id === 2 => ['scheme' => 'legacy', 'token' => "{$old} {$salt}"],
                $id === 3 => ['scheme' => 'blowfish:10', 'token' => password_hash(md5(self::PASSWORD), PASSWORD_BCRYPT, ['cost' => 4])],
                default => ['scheme' => 'other', 'token' => '?'],
            });
        }
        $add('userban',
            ['userid' => 4, 'usergroupid' => 2, 'adminid' => 1, 'bandate' => self::NOW - 300, 'liftdate' => 0, 'reason' => 'Trolling &amp; worse'],
            ['userid' => 10, 'usergroupid' => 2, 'adminid' => 1, 'bandate' => self::NOW - 200, 'liftdate' => $later, 'reason' => ''],
            ['userid' => 11, 'usergroupid' => 2, 'adminid' => 1, 'bandate' => self::NOW - 900, 'liftdate' => self::NOW - 100, 'reason' => 'Once'],
        );
        $add('usergroupleader', ['usergroupleaderid' => 1, 'userid' => 1, 'usergroupid' => 14]);
        $add('usergrouprequest', ['usergrouprequestid' => 1, 'userid' => 3, 'usergroupid' => 14, 'reason' => 'I know Mira', 'dateline' => self::NOW - 60]);
        $add('administrator', ['userid' => 1, 'adminpermissions' => 4 | 8 | 32 | 64 | 256 | 512 | 1024], ['userid' => 7, 'adminpermissions' => 32]);
        $forum = $this->version === 5 ? 'nodeid' : 'forumid';
        $everywhere = $this->version === 5 ? 0 : -1;
        $add('moderator',
            ['moderatorid' => 1, 'userid' => 6, $forum => $everywhere, 'permissions' => 0xFFFFF], ['moderatorid' => 2, 'userid' => 12, $forum => $this->version === 5 ? 1 : $everywhere, 'permissions' => 1 | 4],
            ['moderatorid' => 3, 'userid' => 3, $forum => $this->forum(2), 'permissions' => 1 | 2 | 4],
        );
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function profiles(Closure $add): void
    {
        $add('customavatar', ['userid' => 1, 'dateline' => self::NOW, 'filename' => 'a.gif', 'visible' => 1], ['userid' => 2, 'dateline' => self::NOW, 'filename' => 'b.png', 'visible' => 1]);
        $folders = ['1' => 'Trips'];
        for ($id = 1; $id <= 13; $id++) {
            $add('usertextfield', ['userid' => $id, 'signature' => $id === 2 ? 'See [B]you[/B] [SIGPIC][/SIGPIC]' : '', 'pmfolders' => $id === 2 ? serialize($folders) : null, 'ignorelist' => $id === 2 ? '4' : '']);
            $add('userfield', ['userid' => $id] + match ($id) {
                2 => ['field1' => 'I camp &amp; cook.', 'field2' => 'Lake &amp; hills', 'field5' => 'Tunnel &amp; more', 'field6' => "Two\nlines", 'field7' => '5', 'field8' => 'Pays late'],
                5 => ['field1' => 'For friends', 'field2' => 'Home', 'field5' => 'Dome'],
                default => [],
            });
        }
        // Rita shows the block about herself only to those she knows.
        $add('profileblockprivacy', ['userid' => 5, 'blockid' => 'aboutme', 'requirement' => 2]);
        foreach ([
            1 => ['Biography', 'input', '', 0], 2 => ['Location', 'input', '', 0], 5 => ['Tent', 'select', serialize([1 => 'Dome', 2 => 'Tunnel &amp; more']), 0], 6 => ['Notes', 'textarea', '', 0],
            7 => ['Gear', 'checkbox', serialize(['Stove', 'Lamp', 'Kettle']), 0], 8 => ['Team only', 'input', '', 1],
        ] as $id => [$name, $type, $data, $hidden]) {
            $add('profilefield', ['profilefieldid' => $id, 'required' => $id === 5 ? 1 : 0, 'hidden' => $hidden, 'displayorder' => $id, 'type' => $type, 'data' => $data]);
            $this->phrase($add, "field{$id}_title", $name);
        }
        $this->phrase($add, 'field5_desc', 'What do you sleep in?');
        $this->phrase($add, 'field5_title', 'Tent?', -1);
        $add('userlist', ['userid' => 2, 'relationid' => 4, 'type' => 'ignore'], ['userid' => 2, 'relationid' => 3, 'type' => 'buddy', 'friend' => 'yes'], ...$this->version === 5 ? [['userid' => 3, 'relationid' => 2, 'type' => 'follow', 'friend' => 'yes'], ['userid' => 5, 'relationid' => 2, 'type' => 'follow', 'friend' => 'pending']] : []);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function team(Closure $add): void
    {
        $now = self::NOW;
        $this->phrase($add, 'infractionlevel1_title', 'Spamming', -1);
        $rows = [
            ['infractionlevelid' => 1, 'whoadded' => 1, 'points' => 3, 'dateline' => $now - 400, 'note' => 'Second time', 'expires' => 0, 'customreason' => ''],
            ['infractionlevelid' => 0, 'whoadded' => 99, 'points' => 0, 'dateline' => $now - 390, 'note' => '', 'expires' => $now - 10, 'customreason' => 'Bad &amp; rude', 'action' => 1],
            ['infractionlevelid' => 1, 'whoadded' => 1, 'points' => 1, 'dateline' => $now - 380, 'note' => '', 'expires' => 0, 'customreason' => '', 'action' => 2, 'actiondateline' => $now - 370, 'actionuserid' => 6],
        ];
        foreach ($rows as $index => $row) {
            $member = $index === 1 ? 4 : 3;
            $post = $index === 0 ? $this->post(2) : 0;
            $add('infraction', $row + ($this->version === 5 ? ['nodeid' => 500 + $index, 'infractednodeid' => $post, 'infracteduserid' => $member] : ['infractionid' => $index + 1, 'postid' => $post, 'userid' => $member]));
        }
        $add('usernote', ['usernoteid' => 1, 'userid' => 3, 'posterid' => 1, 'username' => 'Ada', 'dateline' => $now - 350, 'title' => 'Careful', 'message' => 'Asked [B]twice[/B]']);
        $add('prefix', ['prefixid' => 'help', 'prefixsetid' => 'questions', 'displayorder' => 10], ['prefixid' => 'done', 'prefixsetid' => 'questions', 'displayorder' => 20]);
        $this->phrase($add, 'prefix_help_title_plain', 'Help &amp; advice');
        $this->phrase($add, 'prefix_help_title_rich', '<span style="color: red;">Help</span>');
        $this->phrase($add, 'prefix_done_title_plain', 'Done');
    }

    /**
     * Forum => the forum it is in, title, options, and what groups may there in place of what they may everywhere.
     *
     * @return array<int, array{int, string, int, array<int, int>}>
     */
    private function places(): array
    {
        $nothing = array_fill_keys([1, 2, 14, 15, 16], 0);
        $own = self::MEMBER & ~Bits::OTHERS;
        return [
            1 => [0, 'Main', Bits::ACTIVE | Bits::OPEN, []],
            2 => [1, 'General &amp; all', self::USUAL, []],
            3 => [1, 'News', self::USUAL & ~Bits::COUNTS_POSTS, [2 => self::MEMBER & ~Bits::START & ~Bits::FORUM_DECIDES]],
            4 => [1, 'Team', self::USUAL, $nothing],
            6 => [1, 'Applications', self::USUAL, [1 => 0, 2 => $own, 14 => $own, 16 => 0]],
            7 => [1, 'Behind a password', self::USUAL | Bits::PASSWORD, []],
            8 => [2, 'Questions', self::USUAL | Bits::HOLD_THREADS | Bits::NEEDS_PREFIX, []],
            // It is in the team's, and so only for them.
            9 => [4, 'Old plans', self::USUAL, []],
            10 => [1, 'Switched off', self::USUAL & ~Bits::ACTIVE, []],
            11 => [1, 'Titles', self::USUAL, [2 => Bits::VIEW | Bits::OTHERS | Bits::FORUM_DECIDES, 14 => Bits::VIEW | Bits::OTHERS | Bits::FORUM_DECIDES]],
            12 => [1, 'Closed', self::USUAL & ~Bits::OPEN, [2 => self::MEMBER & ~Bits::REPLY]],
            13 => [1, 'Pages', self::USUAL | Bits::HTML, []],
        ];
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function forums(Closure $add): void
    {
        $permission = 0;
        foreach ($this->places() as $id => [$parent, $title, $options, $given]) {
            $add('forum', [
                'forumid' => $id, 'title' => "<b>{$title}</b>", 'title_clean' => $title, 'description' => $id === 2 ? 'All &amp; nothing' : '', 'description_clean' => $id === 2 ? 'All &amp; nothing' : '', 'options' => $options, 'displayorder' => $id,
                'parentid' => $parent ?: -1, 'link' => '', 'password' => $id === 7 ? 'secret' : '', 'defaultsortfield' => $id === 2 ? 'dateline' : 'lastpost',
            ]);
            foreach ($given as $group => $bits) {
                $add('forumpermission', ['forumpermissionid' => ++$permission, 'forumid' => $id, 'usergroupid' => $group, 'forumpermissions' => $bits]);
            }
        }
        $add('forum', ['forumid' => 5, 'title' => 'Shop', 'title_clean' => 'Shop', 'description' => '', 'description_clean' => '', 'options' => self::USUAL, 'displayorder' => 5, 'parentid' => 1, 'link' => 'https://shop.example/']);
        $add('access', ['userid' => 5, 'forumid' => 4, 'accessmask' => 1]);
        $add('forumprefixset', ['forumid' => 8, 'prefixsetid' => 'questions']);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function content(Closure $add): void
    {
        $now = self::NOW;
        $thread = static fn (int $id, int $forum, string $title, int $user, string $name, int $at, array $more = []): array => ['threadid' => $id, 'forumid' => $forum, 'title' => $title, 'postuserid' => $user, 'postusername' => $name, 'dateline' => $at, 'firstpostid' => self::FIRST[$id] ?? 0] + $more;
        $add('thread',
            $thread(1, 2, 'Welcome &amp; hello', 2, 'Mira', $now - 1000, ['views' => 42, 'sticky' => 1, 'pollid' => 1]),
            $thread(2, 2, 'From outside', 0, 'A visitor', $now - 900, ['open' => 0]),
            $thread(3, 2, 'Taken away', 3, 'Björn', $now - 800, ['visible' => 2]),
            $thread(4, 2, 'Waits', 3, 'Björn', $now - 700, ['visible' => 0]),
            $thread(5, 3, 'Moved', 2, 'Mira', $now - 1000, ['open' => 10, 'pollid' => 1]),
            $thread(6, 8, 'How do I pitch it?', 3, 'Björn', $now - 600, ['prefixid' => 'help']),
            $thread(7, 6, 'Mira applies', 2, 'Mira', $now - 500),
            $thread(8, 6, 'Björn applies', 3, 'Björn', $now - 450),
            $thread(9, 13, 'A page', 1, 'Ada', $now - 440),
        );
        $htmlState = fn (string $state): array => $this->version === 4 ? ['htmlstate' => $state] : [];
        foreach ($this->texts() as $id => [$in, $user, $name, $at, $text, $more]) {
            $add('post', ['postid' => $id, 'threadid' => $in, 'userid' => $user, 'username' => $name, 'dateline' => $at, 'pagetext' => $text] + array_intersect_key($more, ['visible' => 0, 'ipaddress' => 0, 'allowsmilie' => 0]) + $htmlState($id === 13 ? 'on' : 'on_nl2br'));
        }
        $add('deletionlog', ['primaryid' => 3, 'type' => 'thread', 'userid' => 1, 'username' => 'Ada', 'reason' => 'Off &amp; gone', 'dateline' => $now - 790], ['primaryid' => 7, 'type' => 'post', 'userid' => 1, 'username' => 'Ada', 'reason' => '', 'dateline' => $now - 640]);
        $add('editlog', ['postid' => 1, 'userid' => 1, 'username' => 'Ada', 'dateline' => $now - 950, 'reason' => 'Typo']);
        foreach ([[1, $now - 1000, 2, 'Mira', 'Wellcome'], [2, $now - 980, 2, 'Mira', 'Welcome'], [3, $now - 950, 1, 'Ada', 'Welcome to the [B]new[/B] board']] as [$id, $at, $user, $name, $text]) {
            $add('postedithistory', ['postedithistoryid' => $id, 'postid' => 1, 'userid' => $user, 'username' => $name, 'dateline' => $at, 'original' => $id === 1 ? 1 : 0, 'pagetext' => $text]);
        }
        $add('tag', ['tagid' => 1, 'tagtext' => 'first steps'], ['tagid' => 2, 'tagtext' => 'unused']);
        if ($this->version === 4) {
            $add('contenttype', ['contenttypeid' => 1, 'class' => 'Post'], ['contenttypeid' => 2, 'class' => 'Thread'], ['contenttypeid' => 3, 'class' => 'BlogEntry']);
            $add('tagcontent', ['tagid' => 1, 'contenttypeid' => 2, 'contentid' => 1, 'userid' => 2, 'dateline' => $now - 990], ['tagid' => 2, 'contenttypeid' => 3, 'contentid' => 1, 'userid' => 2, 'dateline' => $now]);
            $add('filedata', ['filedataid' => 51, 'userid' => 2, 'extension' => 'png'], ['filedataid' => 52, 'userid' => 3, 'extension' => 'txt']);
            $add('attachment',
                ['attachmentid' => 21, 'contenttypeid' => 1, 'contentid' => 1, 'userid' => 2, 'dateline' => $now - 1000, 'filedataid' => 51, 'counter' => 7, 'filename' => 'tent.png'],
                ['attachmentid' => 22, 'contenttypeid' => 1, 'contentid' => 9, 'userid' => 3, 'dateline' => $now - 590, 'filedataid' => 52, 'filename' => 'plan.txt'],
                ['attachmentid' => 23, 'contenttypeid' => 3, 'contentid' => 1, 'userid' => 2, 'dateline' => $now, 'filedataid' => 51, 'filename' => 'blog.png'],
            );
        } else {
            $add('tagthread', ['tagid' => 1, 'threadid' => 1, 'userid' => 2, 'dateline' => $now - 990]);
            $add('attachment', ['attachmentid' => 21, 'postid' => 1, 'userid' => 2, 'dateline' => $now - 1000, 'counter' => 7, 'filename' => 'tent.png'], ['attachmentid' => 22, 'postid' => 9, 'userid' => 3, 'dateline' => $now - 590, 'filename' => 'plan.txt']);
        }
        $add('poll', ['pollid' => 1, 'question' => 'Best tent &amp; why', 'dateline' => $now - 1000, 'options' => 'Dome|||Tunnel|||None', 'timeout' => 2000, 'multiple' => 1]);
        foreach ([[2, 1], [3, 1], [3, 2], [0, 3]] as $index => [$user, $option]) {
            $add('pollvote', ['pollvoteid' => $index + 1, 'pollid' => 1, 'userid' => $user, 'votedate' => $now - 900, 'voteoption' => $option]);
        }

        // Mira and Björn about a trip; Ada to both, and to Rita without them knowing; one nobody kept.
        $to = static fn (array $open, array $blind = []): string => serialize(['cc' => $open, 'bcc' => $blind]);
        $add('pmtext',
            ['pmtextid' => 1, 'fromuserid' => 2, 'fromusername' => 'Mira', 'title' => 'Trip &amp; tent', 'message' => 'Coming?', 'touserarray' => $to([3 => 'Björn']), 'dateline' => $now - 300],
            ['pmtextid' => 2, 'fromuserid' => 3, 'fromusername' => 'Björn', 'title' => 'RE: Trip &amp; tent', 'message' => "[QUOTE=Mira;1]Coming?[/QUOTE]\nYes", 'touserarray' => $to([2 => 'Mira']), 'dateline' => $now - 290],
            ['pmtextid' => 3, 'fromuserid' => 1, 'fromusername' => 'Ada', 'title' => 'To all', 'message' => 'Hello', 'touserarray' => $to([2 => 'Mira', 3 => 'Björn'], [5 => 'Rita']), 'dateline' => $now - 280],
            ['pmtextid' => 4, 'fromuserid' => 2, 'fromusername' => 'Mira', 'title' => 'Gone', 'message' => 'Nobody has it', 'touserarray' => $to([3 => 'Björn']), 'dateline' => $now - 270],
        );
        foreach ([[1, 2, -1, 1], [1, 3, 0, 1], [2, 3, -1, 1], [2, 2, 1, 0], [3, 2, 0, 1], [3, 3, 0, 1], [3, 5, 0, 0]] as $index => [$text, $user, $folder, $read]) {
            $add('pm', ['pmid' => $index + 1, 'pmtextid' => $text, 'userid' => $user, 'folderid' => $folder, 'messageread' => $read]);
        }
        $add('visitormessage',
            ['vmid' => 1, 'userid' => 2, 'postuserid' => 3, 'postusername' => 'Björn', 'dateline' => $now - 200, 'title' => '', 'pagetext' => 'Nice [I]tent[/I]', 'ipaddress' => $this->version === 3 ? (string) ip2long('192.0.2.7') : '192.0.2.7'],
            ['vmid' => 2, 'userid' => 3, 'postuserid' => 2, 'postusername' => 'Mira', 'dateline' => $now - 190, 'title' => '', 'pagetext' => 'He had switched them off'],
            ['vmid' => 3, 'userid' => 2, 'postuserid' => 4, 'postusername' => 'Troll', 'dateline' => $now - 180, 'state' => 'deleted', 'title' => '', 'pagetext' => 'Rude'],
        );
        $add('announcement',
            ['announcementid' => 1, 'title' => 'Summer camp', 'userid' => 1, 'startdate' => $now - 100, 'enddate' => $now + 86_400 * 1300, 'pagetext' => 'In [B]July[/B]', 'forumid' => -1],
            ['announcementid' => 2, 'title' => 'New here?', 'userid' => 1, 'startdate' => $now - 100, 'enddate' => $now + 86_400 * 1300, 'pagetext' => 'Read this', 'forumid' => 2],
        );
        $add('subscribethread', ['subscribethreadid' => 1, 'userid' => 2, 'threadid' => 1, 'emailupdate' => 0], ['subscribethreadid' => 2, 'userid' => 3, 'threadid' => 1, 'emailupdate' => 1]);
        $add('subscribeforum', ['subscribeforumid' => 1, 'userid' => 2, 'forumid' => 2, 'emailupdate' => 2]);
        $add('post_thanks', ['id' => 1, 'userid' => 3, 'username' => 'Björn', 'date' => $now - 940, 'postid' => 1], ['id' => 2, 'userid' => 5, 'username' => 'Rita', 'date' => $now - 930, 'postid' => 1]);
        $add('socialgroup', ['groupid' => 1]);
    }

    /**
     * Post => its thread, who wrote it, when and what, and what is special about it.
     *
     * @return array<int, array{int, int, string, int, string, array<string, int|string>}>
     */
    private function texts(): array
    {
        $now = self::NOW;
        [$file, $said] = [$this->file(...), $this->version === 5 ? 'n' . $this->post(1) : '1'];
        $picture = $this->version === 5 ? '[ATTACH=JSON]{"data-align":"none","data-size":"full","data-attachmentid":' . $file(21) . '}[/ATTACH]' : '[ATTACH]21[/ATTACH]';
        return [
            1 => [1, 2, 'Mira', $now - 1000, "Welcome to the [B]new[/B] board :) :camp: :mad:\n\n[LIST]\n[*]one\n[*]two\n[/LIST]\n{$picture}\n\n[VIDEO=youtube;dQw4w9WgXcQ]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/VIDEO]", ['ipaddress' => '192.0.2.7']],
            2 => [1, 3, 'Björn', $now - 890, "[QUOTE=Mira;{$said}]Welcome[/QUOTE]\nThank you, [USER=\"2\"]Mira[/USER], see [THREAD={$this->thread(6)}]the question[/THREAD]", []],
            3 => [2, 0, 'A visitor', $now - 900, 'From [GLOW=red]outside[/GLOW]', []],
            4 => [3, 3, 'Björn', $now - 800, 'Not here', []],
            5 => [1, 0, 'Passer-by', $now - 880, 'No smilies: :camp:', ['allowsmilie' => 0]],
            6 => [4, 3, 'Björn', $now - 700, 'Please look', ['visible' => 0]],
            7 => [1, 4, 'Troll &amp; Co', $now - 650, 'Buy this', ['visible' => 2]],
            8 => [6, 3, 'Björn', $now - 600, 'It falls down', []],
            9 => [6, 2, 'Mira', $now - 590, "Use more pegs, see [ATTACH=CONFIG]{$file(22)}[/ATTACH]", []],
            10 => [6, 3, 'Björn', $now - 580, 'That helped', []],
            11 => [7, 2, 'Mira', $now - 500, 'Take me', []],
            12 => [8, 3, 'Björn', $now - 450, 'And me', []],
            13 => [9, 1, 'Ada', $now - 440, "<h2>Rules</h2>\n<p>Be <b>kind</b> and [I]calm[/I]</p>", []],
        ];
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function nodes(Closure $add): void
    {
        foreach (['Channel', 'Text', 'Poll', 'Gallery', 'Video', 'Link', 'PrivateMessage', 'Attach', 'Photo', 'Report', 'Infraction'] as $index => $class) {
            $add('contenttype', ['contenttypeid' => $index + 20, 'class' => $class]);
        }
        $channel = static function (int $id, int $parent, string $title, int $options, string $guid = '', array $more = []) use ($add): void {
            $add('node', ['nodeid' => $id, 'contenttypeid' => 20, 'parentid' => $parent, 'title' => $title, 'displayorder' => $id, ...$more]);
            $add('channel', ['nodeid' => $id, 'options' => $options, 'category' => ($options & Bits::HOLDS_THREADS) === 0 ? 1 : 0, 'guid' => $guid]);
        };
        $channel(1, 0, 'Special', self::USUAL, 'vbulletin-4ecbdacd6a4ad0.58738735');
        $channel(2, 1, 'Main Forum', Bits::ACTIVE, 'vbulletin-4ecbdf567f2c35.70389590');
        $channel(3, 1, 'Blogs', Bits::ACTIVE, 'vbulletin-4ecbdf567f3a38.99555305');
        $channel(150, 3, "Mira's blog", self::USUAL);
        $permission = 0;
        foreach ([1 => 0, 2 => self::MEMBER, 14 => self::MEMBER] as $group => $bits) {
            $add('permission', ['permissionid' => ++$permission, 'nodeid' => 1, 'groupid' => $group, 'forumpermissions' => $group === 1 ? self::GUEST : $bits]);
        }
        foreach ($this->places() as $id => [$parent, $title, $options, $given]) {
            if ($id === 7) {
                continue;
            }
            $channel($this->forum($id), $parent === 0 ? 2 : $this->forum($parent), html_entity_decode($title), $options, more: ['description' => $id === 2 ? 'All & nothing' : '']);
            foreach ($given as $group => $bits) {
                // It says by itself that all somebody writes waits.
                $add('permission', ['permissionid' => ++$permission, 'nodeid' => $this->forum($id), 'groupid' => $group, 'forumpermissions' => $bits | Bits::FORUM_DECIDES, 'require_moderate' => ($bits & Bits::FORUM_DECIDES) === 0 && $bits !== 0 ? 1 : 0]);
            }
        }
        $add('routenew',
            ['routeid' => 1, 'prefix' => 'forum/main', 'class' => 'vB5_Route_Channel', 'contentid' => $this->forum(1)], ['routeid' => 2, 'prefix' => 'forum/main/general', 'class' => 'vB5_Route_Channel', 'contentid' => $this->forum(2)],
            ['routeid' => 5, 'prefix' => 'forum/main/applications', 'class' => 'vB5_Route_Channel', 'contentid' => $this->forum(6)],
            ['routeid' => 3, 'prefix' => 'forum/main/general/questions', 'class' => 'vB5_Route_Channel', 'contentid' => $this->forum(8)], ['routeid' => 4, 'prefix' => 'forum/main/general', 'class' => 'vB5_Route_Conversation', 'contentid' => $this->forum(2)],
        );
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function contentOfFive(Closure $add): void
    {
        $now = self::NOW;
        $types = ['Text' => 21, 'Poll' => 22, 'Gallery' => 23, 'Link' => 25, 'PrivateMessage' => 26, 'Attach' => 27, 'Photo' => 28];
        $first = array_flip(self::FIRST);
        $threads = [
            1 => [2, 'Welcome & hello', ['sticky' => 1, 'taglist' => 'first steps', 'contenttypeid' => $types['Poll']]], 2 => [2, 'From outside', ['open' => 0]],
            3 => [2, 'Taken away', ['deleteuserid' => 1, 'deletereason' => 'Off & gone', 'unpublishdate' => $now - 790, 'showpublished' => 0]], 4 => [2, 'Waits', ['approved' => 0]],
            6 => [8, 'How do I pitch it?', ['prefixid' => 'help']], 7 => [6, 'Mira applies', []], 8 => [6, 'Björn applies', []], 9 => [13, 'A page', []],
        ];
        foreach ($this->texts() as $id => [$in, $user, $name, $at, $text, $more]) {
            $node = [
                'nodeid' => $this->post($id), 'contenttypeid' => $types['Text'], 'starter' => $this->thread($in), 'parentid' => $id === 10 ? $this->post(9) : $this->thread($in), 'userid' => $user, 'authorname' => html_entity_decode($name),
                'created' => $at, 'publishdate' => $at, 'ipaddress' => $more['ipaddress'] ?? '', 'title' => '',
            ];
            if ($id === 10) {
                $node['contenttypeid'] = $types['Link'];
                $add('link', ['nodeid' => $this->post($id), 'url' => 'https://pegs.example/']);
            }
            if ($id === 7) {
                $node = ['deleteuserid' => 1, 'unpublishdate' => $now - 640, 'showpublished' => 0] + $node;
            }
            if (isset($first[$id])) {
                [$forum, $title, $special] = $threads[$first[$id]];
                $node = [...$node, 'parentid' => $this->forum($forum), 'title' => $title, ...$special];
            }
            $add('node', $node);
            $add('text', ['nodeid' => $this->post($id), 'rawtext' => $text, 'htmlstate' => $id === 13 ? 'on' : 'off']);
        }
        $later = $now + 86_400 * 1200;
        foreach ([[214, $this->forum(2), 'To come', $later, 'Soon more', ['showpublished' => 0]], [250, 150, 'In a blog', $now, 'Not a thread', []]] as [$id, $parent, $title, $at, $text, $special]) {
            $add('node', ['nodeid' => $id, 'contenttypeid' => $types['Text'], 'starter' => $id, 'parentid' => $parent, 'title' => $title, 'userid' => 2, 'authorname' => 'Mira', 'created' => $now, 'publishdate' => $at] + $special);
            $add('text', ['nodeid' => $id, 'rawtext' => $text]);
        }
        $add('node', ['nodeid' => 260, 'contenttypeid' => 29, 'parentid' => 1, 'starter' => 260, 'title' => 'Reported', 'userid' => 2]);
        $add('nodeview', ['nodeid' => $this->thread(1), 'count' => 42]);
        $add('editlog', ['nodeid' => $this->post(1), 'userid' => 1, 'username' => 'Ada', 'dateline' => $now - 950, 'reason' => 'Typo']);
        foreach ([[1, $now - 1000, 2, 'Mira', 'Wellcome'], [2, $now - 980, 2, 'Mira', 'Welcome'], [3, $now - 950, 1, 'Ada', 'Welcome to the [B]new[/B] board']] as [$id, $at, $user, $name, $text]) {
            $add('postedithistory', ['postedithistoryid' => $id, 'nodeid' => $this->post(1), 'userid' => $user, 'username' => $name, 'dateline' => $at, 'original' => $id === 1 ? 1 : 0, 'pagetext' => $text]);
        }
        $add('filedata', ['filedataid' => 51, 'userid' => 2, 'extension' => 'png'], ['filedataid' => 52, 'userid' => 3, 'extension' => 'txt']);
        foreach ([[21, $this->post(1), 2, 51, 'tent.png', 7], [22, $this->post(9), 3, 52, 'plan.txt', 0], [24, 402, 3, 52, 'route.txt', 0], [25, 250, 2, 51, 'blog.png', 0]] as [$id, $parent, $user, $data, $name, $times]) {
            $add('node', ['nodeid' => $this->file($id), 'contenttypeid' => $types['Attach'], 'parentid' => $parent, 'starter' => 0, 'userid' => $user, 'created' => $now - 580, 'publishdate' => $now - 580]);
            $add('attach', ['nodeid' => $this->file($id), 'filedataid' => $data, 'counter' => $times, 'filename' => $name]);
        }
        $add('poll', ['nodeid' => $this->thread(1), 'timeout' => 2000, 'multiple' => 1]);
        foreach (['Dome', 'Tunnel', 'None'] as $index => $option) {
            $add('polloption', ['polloptionid' => $index + 1, 'nodeid' => $this->thread(1), 'title' => $option]);
        }
        foreach ([[2, 1], [3, 1], [3, 2], [0, 3]] as $index => [$user, $option]) {
            $add('pollvote', ['pollvoteid' => $index + 1, 'nodeid' => $this->thread(1), 'userid' => $user, 'votedate' => $now - 900, 'polloptionid' => $option]);
        }
        // Mira and Björn about a trip; Ada to both; one both deleted; and a notice, which is none.
        foreach ([
            [401, 401, 2, 'Mira', 'Trip & tent', 'Coming?', $now - 300, 'message', [[2, 1, 0], [3, 1, 0]]],
            [402, 401, 3, 'Björn', '', "[QUOTE=Mira;n401]Coming?[/QUOTE]\nYes [ATTACH]324[/ATTACH]", $now - 290, 'message', [[2, 0, 0], [3, 1, 0]]],
            [403, 403, 1, 'Ada', 'To all', 'Hello', $now - 280, 'message', [[1, 1, 1], [2, 1, 0], [3, 1, 0]]],
            [404, 404, 2, 'Mira', 'Gone', 'Nobody has it', $now - 270, 'message', [[2, 1, 1], [3, 1, 1]]],
            [405, 405, 3, 'Björn', '', '', $now - 260, 'notification', [[2, 0, 0]]],
        ] as [$id, $starter, $user, $name, $title, $text, $at, $kind, $marks]) {
            $add('node', ['nodeid' => $id, 'contenttypeid' => $types['PrivateMessage'], 'starter' => $starter, 'parentid' => $id === $starter ? 1 : $starter, 'title' => $title, 'userid' => $user, 'authorname' => $name, 'created' => $at, 'publishdate' => $at]);
            $add('text', ['nodeid' => $id, 'rawtext' => $text]);
            $add('privatemessage', ['nodeid' => $id, 'msgtype' => $kind]);
            foreach ($marks as [$member, $read, $deleted]) {
                $add('sentto', ['nodeid' => $id, 'userid' => $member, 'folderid' => $member, 'msgread' => $read, 'deleted' => $deleted]);
            }
        }
        $add('subscribediscussion',
            ['subscribediscussionid' => 1, 'userid' => 2, 'discussionid' => $this->thread(1), 'emailupdate' => 0], ['subscribediscussionid' => 2, 'userid' => 3, 'discussionid' => $this->thread(1), 'emailupdate' => 1],
            ['subscribediscussionid' => 3, 'userid' => 2, 'discussionid' => $this->forum(2), 'emailupdate' => 2],
        );
    }
}
