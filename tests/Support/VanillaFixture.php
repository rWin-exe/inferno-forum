<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;
use Inferno\Import\ImportSource;

/**
 * A small Vanilla forum to import: the tables and columns the importer
 * reads, with a post in each of Vanilla's formats and files where Vanilla
 * keeps them. It has what only the paid version had as well (ideas,
 * polls, reactions); plugins() adds the free plugins' tables.
 */
final class VanillaFixture
{
    public const int NOW = 1_700_000_000;

    private function __construct(public readonly string $directory)
    {
    }

    public static function create(): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-vanilla-' . bin2hex(random_bytes(6)));
        foreach (['conf', 'uploads/userpics/12', 'uploads/FileUpload/ab', 'uploads/editor/cd'] as $folder) {
            mkdir($fixture->directory . '/board/' . $folder, 0o777, true);
        }
        $fixture->files();
        $fixture->configure(private: false);
        $fixture->write($fixture->connection());
        return $fixture;
    }

    public function source(): ImportSource
    {
        return new ImportSource(['driver' => 'sqlite', 'database' => $this->databasePath()], 'GDN_', $this->directory . '/board');
    }

    public function databasePath(): string
    {
        return $this->directory . '/vanilla.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    /** Whether only members may read the forum. */
    public function configure(bool $private): void
    {
        file_put_contents($this->directory . '/board/conf/config.php', "<?php if (!defined('APPLICATION')) exit();\n\n// Database\n\$Configuration['Database']['Password'] = 'top-secret-value';\n\n"
            . "// Garden\n\$Configuration['Garden']['Title'] = 'Old forum';\n\$Configuration['Garden']['PrivateCommunity'] = " . ($private ? 'true' : 'false') . ";\n\n"
            // As Vanilla writes the plugin ProfileExtender's fields: a line for each setting.
            . implode("\n", array_map(static fn (string $line): string => '$Configuration[\'ProfileExtender\'][\'Fields\']' . $line . ';', [
                "['Tent']['FormType'] = 'Dropdown'", "['Tent']['Label'] = 'Tent & tarp'", "['Tent']['Options'] = 'Dome\nIt\\'s a tunnel'", "['Tent']['OnRegister'] = '1'", "['Tent']['Required'] = '1'", "['Tent']['OnProfile'] = '1'",
                "['Vegetarian']['FormType'] = 'CheckBox'", "['Vegetarian']['Label'] = 'Vegetarian'", "['Vegetarian']['OnProfile'] = '1'",
                "['Remarks']['FormType'] = 'TextBox'", "['Remarks']['Label'] = 'Remarks'", "['Remarks']['OnProfile'] = ''",
                "['Pitch']['FormType'] = 'Dropdown'", "['Pitch']['Options']['0'] = 'Sun'", "['Pitch']['Options']['1'] = 'Shade'",
                "['DateOfBirth']['FormType'] = 'DateOfBirth'",
            ])) . "\n");
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-vanilla-')) {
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
        $this->tables($db, self::SCHEMA);
        $this->content($db);
    }

    /** Removes the forum's tables from a database it shares. */
    public function drop(Connection $db): void
    {
        foreach (array_keys(self::SCHEMA + self::PLUGINS) as $table) {
            $db->execute("DROP TABLE IF EXISTS GDN_{$table}");
        }
    }

    /**
     * @param array<string, string> $tables
     */
    private function tables(Connection $db, array $tables): void
    {
        foreach ($tables as $table => $columns) {
            // The names of Vanilla's permissions have dots in them, so they are quoted.
            $db->execute("CREATE TABLE GDN_{$table} (" . ($db->driver() === 'mysql' ? str_replace('"', '`', $columns) : $columns) . ')');
        }
    }

    /** The free plugins Yaga, Kudos and Discussion Polls. */
    public function plugins(?Connection $db = null): void
    {
        $db ??= $this->connection();
        $this->tables($db, self::PLUGINS);
        foreach ([
            "INSERT INTO GDN_YagaAction VALUES (1, 'Insightful', 'ReactInsightful', 1), (2, 'Dislike', 'ReactDislike', -1), (3, 'LOL', 'ReactLol', 0), (4, 'Bravo', 'ReactBravo', 5)",
            "INSERT INTO GDN_YagaReaction VALUES (1, 3, 1, 1, 'discussion', 2, '2023-11-10 10:00:00'), (2, 2, 3, 1, 'comment', 3, '2023-11-10 11:00:00'), (3, 10, 2, 1, 'comment', 3, '2023-11-10 12:00:00'), (4, 10, 4, 2, 'comment', 2, '2023-11-10 13:00:00'), (5, 10, 1, 99, 'activity', 2, '2023-11-10 13:00:00')",
            "INSERT INTO GDN_Kudos VALUES (10, 1, NULL, 1, '2023-11-11 10:00:00'), (2, NULL, 4, 1, '2023-11-11 10:00:00'), (3, NULL, 4, 2, '2023-11-11 10:00:00')",
            "INSERT INTO GDN_DiscussionPolls VALUES (1, 9, 'Two questions', 1), (2, 77, 'Lost', 1), (3, 2, 'Without a question', 1)",
            "INSERT INTO GDN_DiscussionPollQuestions VALUES (1, 1, 'Tea &amp; cake?', 2), (2, 1, 'And later?', 0)",
            "INSERT INTO GDN_DiscussionPollQuestionOptions VALUES (1, 1, 1, 'Yes', 1), (2, 1, 1, 'No', 1), (3, 2, 1, 'Maybe', 0)",
            'INSERT INTO GDN_DiscussionPollAnswers VALUES (1, 1, 1, 2, 1), (2, 1, 1, 3, 2), (3, 1, 1, 7, 1)',
        ] as $statement) {
            $db->execute($statement);
        }
    }

    private function files(): void
    {
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 40, 120, 200));
        // The full-size avatar is "p" and its name, the small one "n" and its name.
        foreach (['userpics/12/pABC.png', 'FileUpload/ab/photo.png', 'editor/cd/shot.png'] as $file) {
            imagepng($image, $this->directory . '/board/uploads/' . $file);
        }
        imagepng(imagecreatetruecolor(8, 8), $this->directory . '/board/uploads/userpics/12/nABC.png');
        file_put_contents($this->directory . '/board/uploads/editor/cd/list.txt', "tent\nstove\n");
    }

    /** Table => its columns, as SQLite and MariaDB both take them. */
    private const array SCHEMA = [
        'User' => 'UserID INTEGER PRIMARY KEY, Name TEXT, Password TEXT, HashMethod TEXT, Photo TEXT, Title TEXT, Location TEXT, About TEXT, Email TEXT, InviteUserID INTEGER, Preferences TEXT, Attributes TEXT, DateFirstVisit DATETIME, DateLastActive DATETIME, DateInserted DATETIME, InsertIPAddress BLOB, HourOffset INTEGER DEFAULT 0, Admin INTEGER DEFAULT 0, Confirmed INTEGER DEFAULT 1, Banned INTEGER DEFAULT 0, Deleted INTEGER DEFAULT 0',
        'UserMeta' => 'UserID INTEGER, Name VARCHAR(100), Value TEXT, PRIMARY KEY (UserID, Name)',
        'UserAuthentication' => 'ForeignUserKey TEXT, ProviderKey TEXT, UserID INTEGER',
        'Role' => 'RoleID INTEGER PRIMARY KEY, Name TEXT, Description TEXT, Type TEXT, Sort INTEGER, Deletable INTEGER, CanSession INTEGER, PersonalInfo INTEGER',
        'UserRole' => 'UserID INTEGER, RoleID INTEGER, PRIMARY KEY (UserID, RoleID)',
        'Permission' => 'PermissionID INTEGER PRIMARY KEY, RoleID INTEGER, JunctionTable TEXT, JunctionColumn TEXT, JunctionID INTEGER, "Garden.Settings.Manage" INTEGER DEFAULT 0, "Garden.Moderation.Manage" INTEGER DEFAULT 0, "Vanilla.Discussions.View" INTEGER DEFAULT 0, "Vanilla.Discussions.Add" INTEGER DEFAULT 0, "Vanilla.Comments.Add" INTEGER DEFAULT 0, "Vanilla.Approval.Require" INTEGER DEFAULT 0',
        'Category' => 'CategoryID INTEGER PRIMARY KEY, ParentCategoryID INTEGER, Name TEXT, Description TEXT, UrlCode TEXT, Sort INTEGER, PermissionCategoryID INTEGER DEFAULT -1, AllowDiscussions INTEGER DEFAULT 1, Archived INTEGER DEFAULT 0, DisplayAs VARCHAR(100) DEFAULT \'Discussions\', AllowedDiscussionTypes TEXT, IdeationType TEXT',
        'Discussion' => 'DiscussionID INTEGER PRIMARY KEY, Type TEXT, ForeignID TEXT, CategoryID INTEGER, GroupID INTEGER, InsertUserID INTEGER, UpdateUserID INTEGER, Name TEXT, Body TEXT, Format TEXT, CountViews INTEGER DEFAULT 0, Closed INTEGER DEFAULT 0, Announce INTEGER DEFAULT 0, Sink INTEGER DEFAULT 0, DateInserted DATETIME, DateUpdated DATETIME, InsertIPAddress BLOB, Attributes TEXT, QnA TEXT',
        'Comment' => 'CommentID INTEGER PRIMARY KEY, DiscussionID INTEGER, InsertUserID INTEGER, UpdateUserID INTEGER, Body TEXT, Format TEXT, DateInserted DATETIME, DateUpdated DATETIME, InsertIPAddress BLOB, QnA TEXT',
        'Media' => 'MediaID INTEGER PRIMARY KEY, Name TEXT, Path TEXT, Type TEXT, InsertUserID INTEGER, DateInserted DATETIME, ForeignID INTEGER, ForeignTable TEXT',
        'Tag' => 'TagID INTEGER PRIMARY KEY, Name TEXT, FullName TEXT, Type TEXT',
        'TagDiscussion' => 'TagID INTEGER, DiscussionID INTEGER, DateInserted DATETIME, PRIMARY KEY (TagID, DiscussionID)',
        'Status' => 'StatusID INTEGER PRIMARY KEY, Name TEXT, State TEXT, TagID INTEGER, IsDefault INTEGER',
        'ReactionType' => 'UrlCode VARCHAR(100) PRIMARY KEY, Name TEXT, Class TEXT, TagID INTEGER, Active INTEGER',
        'UserTag' => 'RecordType VARCHAR(100), RecordID INTEGER, TagID INTEGER, UserID INTEGER, DateInserted DATETIME, Total INTEGER, PRIMARY KEY (RecordType, RecordID, TagID, UserID)',
        'Poll' => 'PollID INTEGER PRIMARY KEY, Name TEXT, DiscussionID INTEGER, InsertUserID INTEGER, DateInserted DATETIME',
        'PollOption' => 'PollOptionID INTEGER PRIMARY KEY, PollID INTEGER, Body TEXT, Format TEXT, Sort INTEGER',
        'PollVote' => 'UserID INTEGER, PollOptionID INTEGER, DateInserted DATETIME',
        'Group' => 'GroupID INTEGER PRIMARY KEY, Name TEXT, Privacy TEXT',
        'Conversation' => 'ConversationID INTEGER PRIMARY KEY, Subject TEXT, InsertUserID INTEGER, DateInserted DATETIME',
        'ConversationMessage' => 'MessageID INTEGER PRIMARY KEY, ConversationID INTEGER, Body TEXT, Format TEXT, InsertUserID INTEGER, DateInserted DATETIME, InsertIPAddress BLOB',
        'UserConversation' => 'UserID INTEGER, ConversationID INTEGER, CountReadMessages INTEGER, Deleted INTEGER DEFAULT 0, PRIMARY KEY (UserID, ConversationID)',
        'ActivityType' => 'ActivityTypeID INTEGER PRIMARY KEY, Name TEXT',
        'Activity' => 'ActivityID INTEGER PRIMARY KEY, ActivityTypeID INTEGER, NotifyUserID INTEGER, ActivityUserID INTEGER, RegardingUserID INTEGER, Story TEXT, Format TEXT, InsertUserID INTEGER, DateInserted DATETIME',
        'ActivityComment' => 'ActivityCommentID INTEGER PRIMARY KEY, ActivityID INTEGER, Body TEXT',
        'UserDiscussion' => 'UserID INTEGER, DiscussionID INTEGER, Bookmarked INTEGER, PRIMARY KEY (UserID, DiscussionID)',
        'UserCategory' => 'UserID INTEGER, CategoryID INTEGER, Followed INTEGER DEFAULT 0, Unfollow INTEGER DEFAULT 0, PRIMARY KEY (UserID, CategoryID)',
        'Draft' => 'DraftID INTEGER PRIMARY KEY, Body TEXT',
        'Ban' => 'BanID INTEGER PRIMARY KEY, BanType TEXT, BanValue TEXT',
        'UserNote' => 'UserNoteID INTEGER PRIMARY KEY, Type TEXT, UserID INTEGER, Body TEXT, Format TEXT, RecordType TEXT, RecordID INTEGER, InsertUserID INTEGER, DateInserted DATETIME, Attributes TEXT',
        'Rank' => 'RankID INTEGER PRIMARY KEY, Name TEXT, Level INTEGER, Label TEXT, Attributes TEXT',
    ];

    private const array PLUGINS = [
        'YagaAction' => 'ActionID INTEGER PRIMARY KEY, Name TEXT, CssClass TEXT, AwardValue INTEGER DEFAULT 1',
        'YagaReaction' => 'ReactionID INTEGER PRIMARY KEY, InsertUserID INTEGER, ActionID INTEGER, ParentID INTEGER, ParentType TEXT, ParentAuthorID INTEGER, DateInserted DATETIME',
        'Kudos' => 'UserID INTEGER, DiscussionID INTEGER, CommentID INTEGER, Action INTEGER, DateUpdated DATETIME',
        'DiscussionPolls' => 'PollID INTEGER PRIMARY KEY, DiscussionID INTEGER, Title TEXT, Open INTEGER',
        'DiscussionPollQuestions' => 'QuestionID INTEGER PRIMARY KEY, PollID INTEGER, Text TEXT, CountResponses INTEGER',
        'DiscussionPollQuestionOptions' => 'OptionID INTEGER PRIMARY KEY, QuestionID INTEGER, PollID INTEGER, Title TEXT, CountVotes INTEGER',
        'DiscussionPollAnswers' => 'AnswerID INTEGER PRIMARY KEY, PollID INTEGER, QuestionID INTEGER, UserID INTEGER, OptionID INTEGER',
    ];

    private function content(Connection $db): void
    {
        $add = static function (string $table, array $row) use ($db): void {
            $db->insert('GDN_' . $table, $row, idColumn: null);
        };
        foreach ([
            [2, 'Guest', 'guest'], [3, 'Unconfirmed', 'unconfirmed'], [4, 'Applicant', 'applicant'], [8, 'Member', 'member'],
            [16, 'Administrator', 'administrator'], [32, 'Moderator', 'moderator'], [33, 'Friends &amp; family', 'member'], [34, 'Editors', ''], [35, 'Restricted', 'member'],
        ] as [$id, $name, $type]) {
            $add('Role', ['RoleID' => $id, 'Name' => $name, 'Description' => $id === 33 ? 'People we <b>know</b>.' : '', 'Type' => $type]);
        }
        // Role, category (0 the whole forum, -1 categories without permissions of their own), dashboard, moderation, view, start threads, reply.
        foreach ([
            [0, 0, 2, 2, 2, 2, 2], [2, 0, 0, 0, 1, 0, 0], [2, -1, 0, 0, 1, 0, 0], [3, -1, 0, 0, 1, 0, 0], [8, 0, 0, 0, 1, 1, 1], [8, -1, 0, 0, 1, 1, 1],
            [16, 0, 1, 1, 1, 1, 1], [16, -1, 0, 0, 1, 1, 1], [16, 4, 0, 0, 1, 1, 1], [32, 0, 0, 1, 1, 1, 1], [32, -1, 0, 0, 1, 1, 1], [32, 4, 0, 0, 1, 1, 1],
            [33, -1, 0, 0, 1, 1, 1], [33, 4, 0, 0, 1, 0, 1], [8, 4, 0, 0, 0, 0, 0], [34, 0, 1, 0, 1, 1, 1], [35, -1, 0, 0, 0, 0, 0], [35, 4, 0, 0, 0, 0, 0],
        ] as $index => [$role, $category, $dashboard, $moderation, $view, $post, $reply]) {
            $db->execute('INSERT INTO GDN_Permission VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)', [
                $index + 1, $role, $category === 0 ? null : 'Category', $category === 0 ? null : 'PermissionCategoryID', $category === 0 ? null : $category, $dashboard, $moderation, $view, $post, $reply,
            ]);
        }

        $phpass = '$P$BGx5WrSBVkL3kcrFYyPTqhCy1NCr2w.';
        foreach ([
            ['UserID' => 1, 'Name' => 'Admin', 'Password' => $phpass, 'HashMethod' => 'Vanilla', 'Email' => 'founder@old.example', 'Admin' => 1],
            [
                'UserID' => 2, 'Name' => 'jane', 'Password' => password_hash('Jane-pass-1234', PASSWORD_BCRYPT, ['cost' => 4]), 'HashMethod' => 'Vanilla', 'Email' => 'Jane@old.example',
                'Photo' => 'userpics/12/ABC.png', 'Title' => 'Night owl', 'Location' => 'Hamburg', 'About' => "Hello.\nI like <b>tents</b> &amp; stars.", 'InviteUserID' => 1,
                'Attributes' => 'a:2:{s:12:"TransientKey";s:3:"abc";s:8:"TimeZone";s:13:"Europe/Berlin";}', 'HourOffset' => 1,
                'Preferences' => 'a:2:{s:21:"Email.WallComment";s:1:"0";s:21:"Email.BookmarkComment";s:1:"1";}', 'DateLastActive' => '2023-11-14 08:00:00',
            ],
            ['UserID' => 3, 'Name' => 'Max Mustermann', 'Password' => md5('Max-pass-1234'), 'HashMethod' => 'md5', 'Email' => 'max@old.example', 'HourOffset' => -5, 'Photo' => 'https://pictures.example/max.png'],
            ['UserID' => 4, 'Name' => 'newbie', 'Password' => $phpass, 'HashMethod' => 'Vanilla', 'Email' => 'newbie@old.example', 'Confirmed' => 0],
            ['UserID' => 5, 'Name' => 'applicant', 'Password' => $phpass, 'HashMethod' => 'Vanilla', 'Email' => 'applicant@old.example'],
            ['UserID' => 6, 'Name' => 'spammer', 'Password' => $phpass, 'HashMethod' => 'Vanilla', 'Email' => 'spammer@old.example', 'Banned' => 2],
            ['UserID' => 7, 'Name' => '[Deleted User]', 'Password' => 'x', 'HashMethod' => 'Random', 'Email' => 'user_7@deleted.email', 'Deleted' => 1],
            ['UserID' => 8, 'Name' => 'System', 'Password' => 'x', 'HashMethod' => 'Random', 'Email' => 'system@domain.com', 'Admin' => 2],
            ['UserID' => 9, 'Name' => 'restricted', 'Password' => 'plain-text', 'HashMethod' => 'Vanilla', 'Email' => 'restricted@old.example'],
            ['UserID' => 10, 'Name' => 'mod', 'Password' => $phpass, 'HashMethod' => 'Vanilla', 'Email' => 'ADMIN@example.test'],
        ] as $user) {
            $add('User', $user + ['DateInserted' => '2020-01-02 03:04:05', 'InsertIPAddress' => (string) inet_pton('203.0.113.7')]);
        }
        foreach ([[1, 16], [2, 8], [2, 33], [3, 8], [4, 3], [5, 4], [6, 8], [9, 35], [10, 32], [10, 34]] as [$user, $role]) {
            $add('UserRole', ['UserID' => $user, 'RoleID' => $role]);
        }
        foreach ([
            [2, 'Plugin.Signatures.Sig', '**Cheers**, jane'], [2, 'Plugin.Signatures.Format', 'Markdown'],
            [2, 'Preferences.Email.NewDiscussion.1', '1'], [3, 'Preferences.Popup.NewDiscussion.5', '1'], [3, 'Preferences.Email.NewDiscussion.5', '0'],
            // ProfileExtender, with a field its configuration no longer names; Ignore, with one who belongs to the team and one who is gone.
            [2, 'Profile.Tent', "It's a tunnel"], [2, 'Profile.Vegetarian', '1'], [2, 'Profile.Remarks', 'Pays &amp; leaves'], [2, 'Profile.Motto', 'Early to bed'], [2, 'Profile.DateOfBirth', '1990-11-07'],
            [3, 'Profile.Tent', 'Hammock'], [3, 'Profile.Vegetarian', '0'], [3, 'Profile.Pitch', 'Shade'],
            [2, 'Plugin.Ignore.Blocked.User.3', '2023-11-10 10:00:00'], [2, 'Plugin.Ignore.Blocked.User.10', '2023-11-10 10:00:00'], [2, 'Plugin.Ignore.Blocked.User.99', '2023-11-10 10:00:00'],
        ] as [$user, $name, $value]) {
            $add('UserMeta', ['UserID' => $user, 'Name' => $name, 'Value' => $value]);
        }
        $add('UserAuthentication', ['ForeignUserKey' => 'fb-1', 'ProviderKey' => 'Facebook', 'UserID' => 3]);

        foreach ([
            ['CategoryID' => -1, 'ParentCategoryID' => null, 'Name' => 'Root', 'UrlCode' => 'root', 'Sort' => 0],
            ['CategoryID' => 1, 'ParentCategoryID' => -1, 'Name' => 'General', 'Description' => 'Everything &amp; <i>more</i>', 'UrlCode' => 'general', 'Sort' => 8],
            ['CategoryID' => 2, 'ParentCategoryID' => 1, 'Name' => 'Support', 'UrlCode' => 'support-area', 'Sort' => 9, 'AllowedDiscussionTypes' => 'a:1:{i:0;s:8:"Question";}'],
            ['CategoryID' => 3, 'ParentCategoryID' => -1, 'Name' => 'Community', 'UrlCode' => 'community', 'Sort' => 2, 'DisplayAs' => 'Heading', 'AllowDiscussions' => 0],
            ['CategoryID' => 4, 'ParentCategoryID' => 3, 'Name' => 'Lounge', 'UrlCode' => 'lounge', 'Sort' => 3, 'PermissionCategoryID' => 4],
            ['CategoryID' => 5, 'ParentCategoryID' => 3, 'Name' => 'Ideas', 'UrlCode' => 'ideas', 'Sort' => 5, 'IdeationType' => 'up-down'],
            ['CategoryID' => 6, 'ParentCategoryID' => -1, 'Name' => 'Archive', 'UrlCode' => 'archive', 'Sort' => 12, 'Archived' => 1],
        ] as $category) {
            $add('Category', $category);
        }
        $add('Group', ['GroupID' => 1, 'Name' => 'Secret club', 'Privacy' => 'Private']);

        $shot = json_encode([
            ['insert' => "Look at this:\n"],
            ['insert' => ['embed-external' => ['data' => ['embedType' => 'image', 'url' => 'https://old.example/uploads/editor/cd/shot.png', 'name' => 'My tent.png', 'attributes' => ['mediaID' => 2]]]]],
            ['insert' => ['embed-external' => ['data' => ['embedType' => 'quote', 'recordType' => 'discussion', 'recordID' => 1, 'insertUser' => ['userID' => 2, 'name' => 'jane'], 'format' => 'Html', 'bodyRaw' => 'Hello <b>there</b>']]]],
            ['insert' => 'Nice, '], ['insert' => ['mention' => ['name' => 'Max Mustermann', 'userID' => 3]]], ['insert' => "!\n"],
        ]);
        foreach ([
            [
                'DiscussionID' => 1, 'CategoryID' => 1, 'InsertUserID' => 2, 'UpdateUserID' => 10, 'Name' => 'Camping &amp; stars', 'Format' => 'Html', 'CountViews' => 55, 'Announce' => 1,
                'Body' => "Hi <b>all</b>, hi @\"Max Mustermann\"\nsecond line <img src=\"/uploads/FileUpload/ab/photo.png\" alt=\"\">", 'DateUpdated' => '2023-11-02 10:00:00', 'InsertIPAddress' => (string) inet_pton('203.0.113.9'),
            ],
            ['DiscussionID' => 2, 'Type' => 'Question', 'QnA' => 'Accepted', 'CategoryID' => 2, 'InsertUserID' => 3, 'Name' => 'Which stove?', 'Format' => 'Text', 'Body' => 'Which *one* is best?'],
            ['DiscussionID' => 3, 'Type' => 'redirect', 'CategoryID' => 2, 'InsertUserID' => 2, 'Name' => 'Camping &amp; stars', 'Format' => 'Html', 'Closed' => 1, 'Body' => 'This discussion has been <a href="https://old.example/discussion/1/camping-stars">moved</a>.'],
            ['DiscussionID' => 4, 'Type' => 'Idea', 'CategoryID' => 5, 'InsertUserID' => 2, 'Name' => 'A shelter', 'Format' => 'Wysiwyg', 'Body' => '<p>One for<br>rain.</p>'],
            ['DiscussionID' => 5, 'CategoryID' => 4, 'InsertUserID' => 2, 'Name' => 'In the lounge', 'Format' => 'Rich', 'Body' => $shot, 'Sink' => 1],
            ['DiscussionID' => 6, 'Type' => 'poll', 'CategoryID' => 1, 'InsertUserID' => 2, 'Name' => 'When?', 'Format' => 'Html', 'Body' => 'Tell us.'],
            [
                'DiscussionID' => 7, 'Type' => 'page', 'ForeignID' => 'post-17', 'CategoryID' => 1, 'InsertUserID' => 8, 'Name' => 'Packing list | Blog', 'Format' => 'Html', 'Body' => '<a href="https://blog.example/2023/packing">Packing list</a>',
                'Attributes' => 'a:1:{s:10:"ForeignUrl";s:33:"https://blog.example/2023/packing";}',
            ],
            ['DiscussionID' => 8, 'CategoryID' => 99, 'InsertUserID' => 2, 'Name' => 'Lost', 'Format' => 'Html', 'Body' => 'x'],
            ['DiscussionID' => 9, 'CategoryID' => 6, 'InsertUserID' => 7, 'Name' => 'Old times', 'Format' => 'Markdown', 'Body' => "# Then\n\n- one\n- two", 'Closed' => 1],
            ['DiscussionID' => 10, 'CategoryID' => 1, 'GroupID' => 1, 'InsertUserID' => 2, 'Name' => 'For members of the club', 'Format' => 'Html', 'Body' => 'secret'],
        ] as $discussion) {
            $add('Discussion', $discussion + ['DateInserted' => '2023-11-01 10:0' . ($discussion['DiscussionID'] % 10) . ':00']);
        }
        foreach ([
            [1, 1, 3, '[quote="jane;d-1"]Hi all[/quote][b]Great[/b] :)', 'BBCode', null],
            [2, 1, 2, "> @Max Mustermann said: [»](/discussion/comment/1#Comment_1)\n> Great\n\nThe list: [list.txt](https://old.example/uploads/editor/cd/list.txt)", 'Markdown', null],
            [3, 2, 2, '<p>The <em>small</em> one.</p>', 'Wysiwyg', 'Accepted'],
            [4, 2, 7, 'Any.', 'Html', 'Rejected'],
            [5, 77, 2, 'lost', 'Html', null],
            [6, 5, 10, '[{"type":"p","children":[{"text":"Warm "},{"text":"in","bold":true},{"text":" here"}]}]', 'Rich2', null],
            [7, 7, 3, 'I would add socks.', 'Text', null],
        ] as [$id, $discussion, $user, $body, $format, $answer]) {
            $add('Comment', ['CommentID' => $id, 'DiscussionID' => $discussion, 'InsertUserID' => $user, 'Body' => $body, 'Format' => $format, 'DateInserted' => "2023-11-0{$id} 12:00:00", 'QnA' => $answer]);
        }
        foreach ([
            [1, 'Holiday.png', '/FileUpload/ab/photo.png', 2, 1, 'discussion'], [2, 'My tent.png', 'editor/cd/shot.png', 2, 2, 'embed'],
            [3, 'gone.zip', '/FileUpload/ab/gone.zip', 7, 4, 'Comment'], [4, 'Packing.txt', 'editor/cd/list.txt', 3, 2, 'message'], [5, 'cloud.png', 's3://bucket/cloud.png', 3, 1, 'comment'],
            [6, 'Stoves.txt', '/editor/cd/list.txt', 2, 3, 'comment'],
        ] as [$id, $name, $path, $user, $foreign, $table]) {
            $add('Media', ['MediaID' => $id, 'Name' => $name, 'Path' => $path, 'InsertUserID' => $user, 'ForeignID' => $foreign, 'ForeignTable' => $table, 'DateInserted' => '2023-11-01 10:00:00']);
        }

        foreach ([[1, 'release', 'Release', ''], [2, 'how-to', 'How to', 'User'], [101, 'Like', 'Like', 'Reaction'], [102, 'LOL', 'LOL', 'Reaction'], [103, 'Disagree', 'Disagree', 'Reaction'], [104, 'Up', 'Up', 'Reaction'], [105, 'Down', 'Down', 'Reaction'], [201, 'planned', 'Planned', 'Status']] as [$id, $name, $full, $type]) {
            $add('Tag', ['TagID' => $id, 'Name' => $name, 'FullName' => $full, 'Type' => $type]);
        }
        foreach ([[1, 1], [2, 1], [201, 4], [2, 2]] as [$tag, $discussion]) {
            $add('TagDiscussion', ['TagID' => $tag, 'DiscussionID' => $discussion]);
        }
        $add('Status', ['StatusID' => 3, 'Name' => 'Planned', 'State' => 'Open', 'TagID' => 201]);
        foreach ([['like', 'Positive', 101], ['lol', 'Positive', 102], ['disagree', 'Negative', 103], ['up', 'Positive', 104], ['down', 'Negative', 105]] as [$code, $class, $tag]) {
            $add('ReactionType', ['UrlCode' => $code, 'Name' => ucfirst($code), 'Class' => $class, 'TagID' => $tag, 'Active' => 1]);
        }
        foreach ([
            ['Discussion', 1, 101, 3], ['Comment', 1, 102, 2], ['Comment', 1, 103, 10], ['Comment', 2, 101, 2], ['Comment', 1, 101, 7],
            ['Discussion', 4, 104, 3], ['Discussion', 4, 104, 10], ['Discussion', 4, 104, 2], ['Discussion', 4, 105, 1], ['Discussion-Total', 4, 104, 0],
        ] as [$type, $record, $tag, $user]) {
            $add('UserTag', ['RecordType' => $type, 'RecordID' => $record, 'TagID' => $tag, 'UserID' => $user, 'DateInserted' => '2023-11-08 10:00:00', 'Total' => 1]);
        }
        $add('Poll', ['PollID' => 1, 'Name' => 'Which weekend?', 'DiscussionID' => 6, 'InsertUserID' => 2, 'DateInserted' => '2023-11-01 10:06:00']);
        $add('Poll', ['PollID' => 2, 'Name' => 'Without a choice?', 'DiscussionID' => 5, 'InsertUserID' => 2, 'DateInserted' => '2023-11-01 10:05:00']);
        foreach ([[1, 'The second', 2], [2, '<b>The</b> first', 1]] as [$id, $body, $sort]) {
            $add('PollOption', ['PollOptionID' => $id, 'PollID' => 1, 'Body' => $body, 'Format' => 'Html', 'Sort' => $sort]);
        }
        foreach ([[2, 2], [3, 1], [7, 1]] as [$user, $option]) {
            $add('PollVote', ['UserID' => $user, 'PollOptionID' => $option, 'DateInserted' => '2023-11-05 10:00:00']);
        }

        foreach ([[1, 'Plans', 2], [2, '', 3], [3, 'With a former member', 2]] as [$id, $subject, $user]) {
            $add('Conversation', ['ConversationID' => $id, 'Subject' => $subject, 'InsertUserID' => $user, 'DateInserted' => '2023-11-03 10:00:00']);
        }
        foreach ([[1, 1, 2, 'Are you <i>coming</i>?'], [2, 1, 3, 'Yes! See <a href="/uploads/editor/cd/list.txt">the list</a>.'], [3, 2, 3, 'One more thing about the stove: bring matches.'], [4, 3, 7, 'Bye']] as [$id, $conversation, $user, $body]) {
            $add('ConversationMessage', ['MessageID' => $id, 'ConversationID' => $conversation, 'InsertUserID' => $user, 'Body' => $body, 'Format' => 'Html', 'DateInserted' => "2023-11-03 11:0{$id}:00"]);
        }
        foreach ([[2, 1, 1, 0], [3, 1, 2, 0], [2, 2, 1, 1], [3, 2, 1, 0], [2, 3, 1, 0], [7, 3, 1, 0]] as [$user, $conversation, $read, $deleted]) {
            $add('UserConversation', ['UserID' => $user, 'ConversationID' => $conversation, 'CountReadMessages' => $read, 'Deleted' => $deleted]);
        }

        foreach ([[1, 'WallPost'], [2, 'Status'], [3, 'NewDiscussion']] as [$id, $name]) {
            $add('ActivityType', ['ActivityTypeID' => $id, 'Name' => $name]);
        }
        foreach ([
            [1, 1, -1, 2, 3, 'Happy <b>birthday</b>, @jane!', 'Html'], [2, 1, 2, 2, 3, 'Happy <b>birthday</b>, @jane!', 'Html'], [3, 2, -1, 2, null, 'Off to the lake', 'Text'],
            [4, 3, -1, 2, null, 'New discussion', 'Html'], [5, 1, -1, 3, 7, 'Farewell', 'Html'], [6, 1, -1, 7, 3, 'To nobody', 'Html'],
        ] as [$id, $type, $notify, $about, $by, $story, $format]) {
            $add('Activity', ['ActivityID' => $id, 'ActivityTypeID' => $type, 'NotifyUserID' => $notify, 'ActivityUserID' => $about, 'RegardingUserID' => $by, 'Story' => $story, 'Format' => $format, 'InsertUserID' => $by ?? $about, 'DateInserted' => "2023-11-04 10:0{$id}:00"]);
        }
        $add('ActivityComment', ['ActivityCommentID' => 1, 'ActivityID' => 1, 'Body' => 'Thanks']);

        foreach ([[2, 2, 1], [3, 1, 1], [3, 2, 0]] as [$user, $discussion, $marked]) {
            $add('UserDiscussion', ['UserID' => $user, 'DiscussionID' => $discussion, 'Bookmarked' => $marked]);
        }
        foreach ([[3, 1, 1, 0], [2, 2, 0, 1], [2, 1, 1, 0]] as [$user, $category, $followed, $unfollow]) {
            $add('UserCategory', ['UserID' => $user, 'CategoryID' => $category, 'Followed' => $followed, 'Unfollow' => $unfollow]);
        }
        $add('Draft', ['DraftID' => 1, 'Body' => 'half a post']);
        foreach ([['IPAddress', '198.51.100.*'], ['Name', 'Boss*'], ['Email', '*@spam.example'], ['Email', 'one@good.example']] as $id => [$type, $value]) {
            $add('Ban', ['BanID' => $id + 1, 'BanType' => $type, 'BanValue' => $value]);
        }
        foreach ([
            ['note', 3, 'Knows <b>Mira</b>', 'Html', null, null, 1, ''], ['warning', 3, 'Please stay **calm**.', 'Markdown', 'Discussion', 1, 1, '{"WarningTypeID":2,"Points":3}'],
            ['warning', 3, 'Again', 'Text', 'Comment', 1, 99, serialize(['Points' => 1])],
        ] as $id => [$type, $member, $body, $format, $record, $about, $by, $attributes]) {
            $add('UserNote', ['UserNoteID' => $id + 1, 'Type' => $type, 'UserID' => $member, 'Body' => $body, 'Format' => $format, 'RecordType' => $record, 'RecordID' => $about, 'InsertUserID' => $by, 'DateInserted' => '2023-11-0' . ($id + 1) . ' 10:00:00', 'Attributes' => $attributes]);
        }
        foreach ([['Newcomer', '{"Criteria":{"CountPosts":"0"}}'], ['Senior &amp; wise', serialize(['Criteria' => ['CountPosts' => '50']])], ['Trusted', '{"Criteria":{"CountPosts":"10","Points":"5"}}'], ['By hand', '{"Criteria":{"Manual":true}}']] as $id => [$name, $attributes]) {
            $add('Rank', ['RankID' => $id + 1, 'Name' => $name, 'Level' => $id + 1, 'Label' => $name, 'Attributes' => $attributes]);
        }
    }
}
