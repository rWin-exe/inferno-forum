<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;
use Inferno\Redis\RedisClient;

/**
 * A small NodeBB forum to import, as NodeBB keeps it: objects, sorted
 * sets, sets and plain values under keys such as "user:2". It can be
 * written as `mongoexport` writes NodeBB's MongoDB collection, into Redis,
 * or into NodeBB's PostgreSQL tables; uploaded files lie where NodeBB keeps
 * them (public/uploads below its directory).
 */
final class NodebbFixture
{
    public const int NOW = 1_700_000_000;
    /** A Redis database the tests fill and empty again; it must be empty to begin with. */
    public const int REDIS_DATABASE = 9;

    /** @var array<string, array<string, int|string>> */
    public array $hashes = [];
    /** @var array<string, list<array{string, float}>> */
    public array $sorted = [];
    /** @var array<string, list<string>> */
    public array $sets = [];
    /** @var array<string, string> */
    public array $strings = [];

    private function __construct(public readonly string $directory)
    {
    }

    public static function create(): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-nodebb-' . bin2hex(random_bytes(6)));
        mkdir($fixture->directory . '/board/public/uploads/files', 0o777, true);
        mkdir($fixture->directory . '/board/public/uploads/profile/uid-2', 0o777, true);
        $fixture->files();
        $fixture->data();
        $fixture->writeMongoExport($fixture->exportPath());
        return $fixture;
    }

    public function exportPath(): string
    {
        return $this->directory . '/objects.json';
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-nodebb-')) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** A password as NodeBB stores it: bcrypt (bcryptjs writes "$2b$") of the hexadecimal SHA-512. */
    public static function password(string $password): string
    {
        return str_replace('$2y$', '$2b$', password_hash(substr(hash('sha512', $password), 0, 72), PASSWORD_BCRYPT, ['cost' => 4]));
    }

    public static function ms(int $secondsAgo): int
    {
        return (self::NOW - $secondsAgo) * 1000;
    }

    /**
     * The export as `mongoexport --collection=objects` writes it: one document per line, in extended
     * JSON, with "." in field names as NodeBB stores it in MongoDB (U+FF0E).
     */
    public function writeMongoExport(string $file): void
    {
        $lines = [];
        $id = 0;
        $oid = static function () use (&$id): array {
            return ['$oid' => sprintf('%024x', ++$id)];
        };
        $value = static fn (int|string $value): mixed => is_int($value) && $value > 2_000_000_000 ? ['$numberLong' => (string) $value] : $value;
        foreach ($this->hashes as $key => $fields) {
            $document = ['_id' => $oid(), '_key' => $key];
            foreach ($fields as $field => $field_value) {
                $document[str_replace('.', "\u{FF0E}", $field)] = $value($field_value);
            }
            $lines[] = $document;
        }
        foreach ($this->sorted as $key => $members) {
            foreach ($members as [$member, $score]) {
                $lines[] = ['_id' => $oid(), '_key' => $key, 'value' => $member, 'score' => $score > 2_000_000_000 ? ['$numberDouble' => (string) $score] : $score];
            }
        }
        foreach ($this->sets as $key => $members) {
            $lines[] = ['_id' => $oid(), '_key' => $key, 'members' => $members];
        }
        foreach ($this->strings as $key => $data) {
            $lines[] = ['_id' => $oid(), '_key' => $key, 'data' => $data];
        }
        // What the import has no use for: a list, and an object that expires.
        $lines[] = ['_id' => $oid(), '_key' => 'events:list', 'array' => ['a', 'b']];
        $lines[] = ['_id' => $oid(), '_key' => 'sess:abc', 'cookie' => 'x', 'expireAt' => ['$date' => '2030-01-01T00:00:00Z']];
        file_put_contents($file, implode("\n", array_map(static fn (array $line): string => (string) json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $lines)) . "\n");
    }

    /**
     * Writes the forum into Redis, as NodeBB keeps it there (everything as text).
     *
     * @return list<string> the keys written, to remove them afterwards
     */
    public function writeRedis(RedisClient $redis): array
    {
        $commands = [];
        foreach ($this->hashes as $key => $fields) {
            $arguments = ['HSET', $key];
            foreach ($fields as $field => $value) {
                array_push($arguments, $field, (string) $value);
            }
            $commands[] = $arguments;
        }
        foreach ($this->sorted as $key => $members) {
            $arguments = ['ZADD', $key];
            foreach ($members as [$member, $score]) {
                array_push($arguments, sprintf('%.0F', $score), $member);
            }
            $commands[] = $arguments;
        }
        foreach ($this->sets as $key => $members) {
            $commands[] = ['SADD', $key, ...$members];
        }
        foreach ($this->strings as $key => $data) {
            $commands[] = ['SET', $key, $data];
        }
        foreach ($redis->pipeline($commands) as $reply) {
            if ($reply instanceof \Throwable) {
                throw $reply;
            }
        }
        return [...array_keys($this->hashes), ...array_keys($this->sorted), ...array_keys($this->sets), ...array_keys($this->strings)];
    }

    /** Writes the forum into NodeBB's PostgreSQL tables (created here as NodeBB creates them). */
    public function writePostgres(Connection $db): void
    {
        self::dropPostgres($db);
        $db->execute("CREATE TYPE legacy_object_type AS ENUM ('hash', 'zset', 'set', 'list', 'string')");
        $db->execute('CREATE TABLE legacy_object (_key TEXT NOT NULL PRIMARY KEY, type legacy_object_type NOT NULL, "expireAt" TIMESTAMPTZ DEFAULT NULL, UNIQUE (_key, type))');
        foreach (['hash' => '_key TEXT NOT NULL PRIMARY KEY, data JSONB NOT NULL', 'zset' => '_key TEXT NOT NULL, value TEXT NOT NULL, score NUMERIC NOT NULL, PRIMARY KEY (_key, value)',
            'set' => '_key TEXT NOT NULL, member TEXT NOT NULL, PRIMARY KEY (_key, member)', 'string' => '_key TEXT NOT NULL PRIMARY KEY, data TEXT NOT NULL'] as $type => $columns) {
            $db->execute("CREATE TABLE legacy_{$type} ({$columns}, type legacy_object_type NOT NULL DEFAULT '{$type}'::legacy_object_type CHECK (type = '{$type}'),
                FOREIGN KEY (_key, type) REFERENCES legacy_object (_key, type) ON UPDATE CASCADE ON DELETE CASCADE)");
        }
        $object = static fn (string $key, string $type) => $db->execute('INSERT INTO legacy_object (_key, type) VALUES (?, ?::legacy_object_type) ON CONFLICT DO NOTHING', [$key, $type]);
        foreach ($this->hashes as $key => $fields) {
            $object($key, 'hash');
            $db->execute('INSERT INTO legacy_hash (_key, data) VALUES (?, ?::jsonb)', [$key, json_encode($fields, JSON_UNESCAPED_UNICODE)]);
        }
        foreach ($this->sorted as $key => $members) {
            $object($key, 'zset');
            foreach ($members as [$member, $score]) {
                $db->execute('INSERT INTO legacy_zset (_key, value, score) VALUES (?, ?, ?)', [$key, $member, sprintf('%.0F', $score)]);
            }
        }
        foreach ($this->sets as $key => $members) {
            $object($key, 'set');
            foreach ($members as $member) {
                $db->execute('INSERT INTO legacy_set (_key, member) VALUES (?, ?)', [$key, $member]);
            }
        }
        foreach ($this->strings as $key => $data) {
            $object($key, 'string');
            $db->execute('INSERT INTO legacy_string (_key, data) VALUES (?, ?)', [$key, $data]);
        }
    }

    public static function dropPostgres(Connection $db): void
    {
        $db->execute('DROP TABLE IF EXISTS legacy_hash, legacy_zset, legacy_set, legacy_string, legacy_object');
        $db->execute('DROP TYPE IF EXISTS legacy_object_type');
    }

    private function files(): void
    {
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 200, 80, 40));
        imagepng($image, $this->directory . '/board/public/uploads/files/1700000000000-cat.png');
        imagepng($image, $this->directory . '/board/public/uploads/profile/uid-2/2-profileavatar-1700000000000.png');
        mkdir($this->directory . '/board/public/uploads/emoji', 0o777, true);
        imagepng($image, $this->directory . '/board/public/uploads/emoji/camp.png');
        file_put_contents($this->directory . '/board/public/uploads/files/1700000000001-notes.txt', "Meeting notes\n");
    }

    private function data(): void
    {
        $this->hashes['global'] = [
            'nextUid' => 7, 'nextCid' => 5, 'nextTid' => 7, 'nextPid' => 12, 'nextChatRoomId' => 3, 'nextMid' => 6, 'nextPollId' => 2,
            'userCount' => 6, 'plugin.version' => '1.2.3',
        ];
        $this->sorted['plugins:active'] = [['nodebb-plugin-reactions', 0], ['nodebb-plugin-poll', 1]];

        // Groups, among them one NodeBB makes for a category's privileges.
        $groups = ['administrators', 'Global Moderators', 'registered-users', 'verified-users', 'unverified-users', 'guests', 'banned-users', 'spiders', 'Team & Friends', 'cid:2:privileges:groups:read',
            'Photo club', 'Jury', 'Secret circle'];
        foreach ($groups as $index => $name) {
            $this->sorted['groups:createtime'][] = [$name, (float) self::ms(900_000 - $index)];
            $this->hashes["group:{$name}"] = ['name' => $name, 'slug' => strtolower(str_replace([' & ', ' '], '-', $name)), 'createtime' => self::ms(900_000), 'system' => $index < 8 ? 1 : 0];
        }
        // Let in on request unless a group says otherwise.
        $this->hashes['group:Team & Friends']['description'] = 'For *friends* of @max';
        $this->hashes['group:Photo club']['private'] = 0;
        $this->hashes['group:Jury'] += ['private' => 1, 'disableJoinRequests' => 1];
        $this->hashes['group:Secret circle'] += ['private' => 0, 'hidden' => 1];
        $this->sets['group:Team & Friends:owners'] = ['2'];
        $this->sets['group:administrators:owners'] = ['1'];
        $this->sets['group:Team & Friends:pending'] = ['7'];
        $this->sets['group:Jury:invited'] = ['4'];
        $this->sorted['group:administrators:members'] = [['1', 1]];
        $this->sorted['group:Global Moderators:members'] = [['3', 1]];
        $this->sorted['group:Team & Friends:members'] = [['2', 1], ['3', 2]];
        $this->sorted['group:registered-users:members'] = [['1', 1], ['2', 2], ['3', 3], ['4', 4], ['7', 7]];
        $this->sorted['group:banned-users:members'] = [['5', 5]];

        // Members.
        $user = function (int $uid, string $name, string $slug, array $fields): void {
            $this->hashes["user:{$uid}"] = ['uid' => $uid, 'username' => $name, 'userslug' => $slug, 'joindate' => self::ms(800_000 - $uid), 'lastonline' => self::ms(1000 * $uid), 'status' => 'online', ...$fields];
        };
        $user(1, 'Admin', 'admin', ['email' => 'admin@example.test', 'email:confirmed' => 1, 'password' => self::password('Old-admin-pass'), 'password:shaWrapped' => 1, 'githubid' => '666']);
        $user(2, 'Jane Doe', 'jane-doe', [
            'email' => 'jane@old.example', 'email:confirmed' => 1, 'password' => self::password('Jane-pass-1234'), 'password:shaWrapped' => 1,
            'status' => 'offline', 'signature' => 'Cheers, *Jane* @max', 'website' => 'https://jane.example', 'location' => 'Berlin', 'aboutme' => "Hi, I'm Jane.",
            'uploadedpicture' => '/forum/assets/uploads/profile/uid-2/2-profileavatar-1700000000000.png?v=1700000000000', 'picture' => '/forum/assets/uploads/profile/uid-2/2-profileavatar-1700000000000.png',
            'githubid' => '5839201', 'discordId' => '80351110224678912',
        ]);
        $this->hashes['user:2:settings'] = ['userLang' => 'de', 'notificationType_new-reply' => 'email', 'notificationType_new-topic' => 'notification'];
        $user(3, 'Max', 'max', ['email' => 'max@old.example', 'email:confirmed' => 1, 'password' => str_replace('$2y$', '$2a$', password_hash('Max-pass-1234', PASSWORD_BCRYPT, ['cost' => 4]))]);
        $this->hashes['user:3:settings'] = ['userLang' => 'en-GB', 'disableIncomingChats' => '1'];
        // Waiting to confirm the address given at registration (NodeBB 3 keeps it aside until then).
        $user(4, 'Pending Paul', 'pending-paul', ['password' => self::password('Paul-pass-1234'), 'password:shaWrapped' => 1]);
        $this->strings['confirm:byUid:4'] = 'c0ffee';
        $this->hashes['confirm:c0ffee'] = ['email' => 'paul@old.example', 'uid' => 4, 'expires' => (time() + 86_400) * 1000];
        $user(5, 'Spammer', 'spammer', [
            'email' => 'spam@old.example', 'email:confirmed' => 1, 'password' => self::password('Spam-pass-1234'), 'password:shaWrapped' => 1,
            'banned' => 1, 'banned:expire' => 0, 'groupMembershipOnBan' => '["Team & Friends"]',
        ]);
        $this->sorted['uid:5:bans:timestamp'] = [['uid:5:ban:' . self::ms(5000), (float) self::ms(5000)]];
        $this->hashes['uid:5:ban:' . self::ms(5000)] = ['type' => 'ban', 'uid' => 5, 'timestamp' => self::ms(5000), 'expire' => 0, 'reason' => 'Spam &amp; links'];
        // Signed in only through another site: no password.
        $user(7, 'Sso Sam', 'sso-sam', ['email' => 'sam@old.example', 'email:confirmed' => 1, 'gplusid' => '110248495921238986420']);

        // Profile fields: since NodeBB 3.11 website and location are some, too.
        $this->sorted['user-custom-fields'] = [['website', 0], ['location', 1], ['tent', 2], ['shop', 3], ['seen', 4], ['remarks', 5]];
        foreach ([
            ['website', '[[user:website]]', 'input-link', '', 'all'], ['location', '[[user:location]]', 'input-text', '', 'all'],
            ['tent', 'Tent &amp; tarp', 'select', "Dome\nTunnel &amp; Co", 'all'], ['shop', 'Shop', 'input-link', '', 'loggedin'],
            ['seen', 'Seen at', 'select-multi', "Lake\nForest", 'all'], ['remarks', 'Remarks', 'input-text', '', 'privileged'],
        ] as [$key, $name, $type, $options, $visibility]) {
            $this->hashes["user-custom-field:{$key}"] = ['key' => $key, 'name' => $name, 'type' => $type, 'select-options' => $options, 'visibility' => $visibility, 'min:rep' => 0];
        }
        $this->hashes['user:2'] += ['tent' => 'Tunnel &amp; Co', 'shop' => 'https://shop.example/jane', 'seen' => '["Lake","Forest"]', 'remarks' => 'Pays late'];
        $this->hashes['user:3'] += ['tent' => 'Hammock', 'shop' => ''];
        $this->hashes['user:3'] += ['invitedBy' => 2];
        $this->hashes['user:4'] += ['muted' => 1, 'mutedUntil' => 4_000_000_000_000, 'mutedReason' => 'Too loud'];
        $this->hashes['user:7'] += ['mutedUntil' => self::ms(100), 'mutedReason' => 'Over'];
        // Emoji of the community, with the names it can go by.
        $this->sorted['emoji:customizations:emojis'] = [[json_encode(['name' => 'Camp_Fire', 'image' => 'camp.png', 'aliases' => ['fire-place'], 'ascii' => []], JSON_THROW_ON_ERROR), 1.0]];
        // Two notes about Max, one of them by somebody who is gone.
        $this->sorted['uid:3:moderation:notes'] = [[(string) self::ms(5_000), (float) self::ms(5_000)], [(string) self::ms(4_000), (float) self::ms(4_000)]];
        $this->hashes['uid:3:moderation:note:' . self::ms(5_000)] = ['uid' => 1, 'note' => "Knows Jane\nand <her> friends", 'timestamp' => self::ms(5_000)];
        $this->hashes['uid:3:moderation:note:' . self::ms(4_000)] = ['uid' => 99, 'note' => 'Called on Monday', 'timestamp' => self::ms(4_000)];
        // Flags: a post two members reported, a member, one that is dealt with, a post that is gone.
        foreach ([[1, 'post', '2', 'open', [['2;Spam; and more', 900], ['99;Offensive', 800]]], [2, 'user', '3', 'wip', [['2;His name', 700]]], [3, 'post', '1', 'resolved', [['3;Old', 600]]], [4, 'post', '999', 'open', [['3;Gone', 500]]]] as [$id, $type, $target, $state, $reports]) {
            $this->sorted['flags:datetime'][] = [(string) $id, (float) self::ms(1_000 - $id)];
            $this->hashes["flag:{$id}"] = ['flagId' => $id, 'type' => $type, 'targetId' => $target, 'targetUid' => 3, 'datetime' => self::ms(1_000 - $id), 'state' => $state];
            $this->sorted["flag:{$id}:reports"] = array_map(static fn (array $report): array => [$report[0], (float) self::ms($report[1])], $reports);
        }
        // Whom Jane and Max follow; one is gone, one is on another site.
        $this->sorted['following:2'] = [['3', (float) self::ms(600)], ['99', (float) self::ms(500)], ['https://social.example/users/kim', (float) self::ms(400)]];
        $this->sorted['following:3'] = [['2', (float) self::ms(300)]];

        // Categories: a section with two categories, a link, and a disabled one.
        $category = function (int $cid, string $name, int $parent, int $order, array $fields = []): void {
            $this->hashes["category:{$cid}"] = ['cid' => $cid, 'name' => $name, 'description' => '', 'parentCid' => $parent, 'order' => $order, 'disabled' => 0, 'link' => '', 'isSection' => 0, ...$fields];
        };
        $category(1, 'Community', 0, 1, ['isSection' => 1]);
        $category(2, 'Announcements &amp; News', 1, 1, ['description' => 'What is *new*']);
        $category(3, 'Team Room', 1, 2);
        $category(4, 'Docs', 0, 3, ['link' => 'https://docs.example']);
        $category(5, 'Old stuff', 0, 4, ['disabled' => 1]);
        foreach (['read', 'topics:read'] as $privilege) {
            foreach ([1, 2, 4] as $cid) {
                $this->sorted["group:cid:{$cid}:privileges:groups:{$privilege}:members"] = [['registered-users', 1], ['guests', 2]];
            }
            $this->sorted["group:cid:3:privileges:groups:{$privilege}:members"] = [['Team & Friends', 1]];
            $this->sorted["group:cid:5:privileges:groups:{$privilege}:members"] = [['registered-users', 1]];
        }
        // Members answer the news that the team and its friends write.
        foreach ([[1, 'topics:create', 'registered-users'], [1, 'topics:reply', 'registered-users'], [2, 'topics:create', 'Team & Friends'], [2, 'topics:reply', 'registered-users'],
            [3, 'topics:create', 'Team & Friends'], [3, 'topics:reply', 'Team & Friends'], [5, 'topics:create', 'registered-users'], [5, 'topics:reply', 'registered-users']] as [$cid, $privilege, $group]) {
            $this->sorted["group:cid:{$cid}:privileges:groups:{$privilege}:members"] = [[$group, 1]];
        }
        $this->sorted['group:cid:3:privileges:moderate:members'] = [['3', 1]];

        // Topics.
        $topic = function (int $tid, int $cid, string $uid, string $title, int $mainPid, int $at, array $fields = []): void {
            $this->hashes["topic:{$tid}"] = ['tid' => $tid, 'cid' => $cid, 'uid' => $uid, 'title' => $title, 'slug' => "{$tid}/x", 'mainPid' => $mainPid,
                'timestamp' => $at, 'lastposttime' => $at, 'postcount' => 1, 'viewcount' => 0, 'locked' => 0, 'pinned' => 0, 'deleted' => 0, 'tags' => '', ...$fields];
        };
        $topic(1, 2, '2', 'Q&amp;A: welcome', 1, self::ms(90_000), ['viewcount' => 42, 'pinned' => 1, 'pinExpiry' => 4_000_000_000_000, 'tags' => 'welcome,intro,a-tag-that-is-far-too-long-for-this-board',
            // nodebb-plugin-question-and-answer
            'isQuestion' => 1, 'isSolved' => 1, 'solvedPid' => 2]);
        $topic(2, 3, '3', 'Team plans', 4, self::ms(80_000), ['locked' => 1]);
        $topic(3, 2, '0', 'A guest asks', 5, self::ms(70_000));
        $topic(4, 2, '2', 'Removed topic', 6, self::ms(60_000), ['deleted' => 1, 'deleterUid' => 1, 'deletedTimestamp' => self::ms(50_000)]);
        $topic(5, -1, 'https://social.example/users/alice', 'From elsewhere', 8, self::ms(40_000));
        $topic(6, 2, '2', 'Coming &amp; soon', 10, 4_000_000_000_000, ['tags' => 'intro']);
        $topic(7, 2, 'https://social.example/users/alice', 'Later from elsewhere', 12, 4_000_000_000_000);
        $this->sorted['uid:3:followed_tags'] = [['welcome', (float) self::ms(500)], ['brand-new', (float) self::ms(400)]];
        // Before NodeBB kept a topic's tags in the topic, it kept them in a set.
        unset($this->hashes['topic:2']['tags']);
        $this->sets['topic:2:tags'] = ['planning'];

        // Posts.
        $post = function (int $pid, int $tid, string $uid, int $at, string $content, array $fields = []): void {
            $this->hashes["post:{$pid}"] = ['pid' => $pid, 'tid' => $tid, 'uid' => $uid, 'timestamp' => $at, 'content' => $content, 'deleted' => 0, 'ip' => '203.0.113.' . $pid, ...$fields];
        };
        $post(1, 1, '2', self::ms(90_000), "Hello @max, see ![cat](/forum/assets/uploads/files/1700000000000-cat.png) and [the notes](/forum/assets/uploads/files/1700000000001-notes.txt).\n\n"
            . "```\n@max ![not this](/assets/uploads/files/1700000000000-cat.png)\n```\n\nMissing: ![gone](/assets/uploads/files/1600000000000-gone.png) `@max` :smile:");
        $post(2, 1, '3', self::ms(89_000), "> @jane-doe [said](/forum/post/1):\n>\n> Hello there\n\nThanks!");
        $post(3, 1, '2', self::ms(88_000), "@max sagte in [Q&#91;A&#93;: welcome](/post/2):\n> Thanks!\n\nGern.");
        $post(4, 2, '3', self::ms(80_000), 'Team only :fire-place: `:fire-place:`', ['edited' => self::ms(79_000), 'editor' => '1']);
        $post(5, 3, '0', self::ms(70_000), 'How do I sign up?', ['handle' => 'Visitor']);
        $post(6, 4, '2', self::ms(60_000), 'Gone');
        $post(7, 1, '3', self::ms(87_000), 'Oops', ['deleted' => 1, 'deleterUid' => '1']);
        $post(8, 5, 'https://social.example/users/alice', self::ms(40_000), 'Hi from elsewhere');
        $post(9, 1, 'https://social.example/users/alice', self::ms(86_000), 'Federated reply');
        $this->hashes['userRemote:https://social.example/users/alice'] = ['username' => 'alice@social.example'];
        $post(10, 6, '2', 4_000_000_000_000, 'Soon: ![cat](/assets/uploads/files/1700000000000-cat.png)');
        $post(12, 7, 'https://social.example/users/alice', 4_000_000_000_000, 'Not a member');
        $post(11, 2, '1', self::ms(78_000), 'Lunch poll below');

        // Polls: one as nodebb-plugin-poll 4 keeps it, one as earlier versions did.
        $this->hashes['poll:1'] = ['pollId' => 1, 'title' => 'Lunch?', 'uid' => 3, 'pid' => 4, 'deleted' => 0, 'end' => 0, 'maximumVotesPerUser' => 1, 'timestamp' => self::ms(80_000),
            'options' => '[{"id":"1772931625035","title":"Pizza"},{"id":"1772931626635","title":"Salad"}]'];
        $this->sorted['poll:1:options:1772931625035:votes'] = [['2', (float) self::ms(30_000)], ['3', (float) self::ms(20_000)]];
        $this->sorted['poll:1:options:1772931626635:votes'] = [['1', (float) self::ms(10_000)]];
        $this->hashes['poll:2'] = ['pollid' => 2, 'pid' => 1, 'uid' => 2, 'deleted' => 0, 'timestamp' => self::ms(90_000)];
        $this->hashes['poll:2:settings'] = ['title' => 'Favourite colour', 'maxvotes' => 2, 'end' => self::ms(-3600), 'disallowVoteUpdate' => 1];
        $this->sets['poll:2:options'] = ['0', '1'];
        $this->hashes['poll:2:options:0'] = ['id' => 0, 'title' => 'Red'];
        $this->hashes['poll:2:options:1'] = ['id' => 1, 'title' => 'Blue'];
        $this->sets['poll:2:options:0:votes'] = ['3'];
        $this->sets['poll:2:options:1:votes'] = ['3', '2'];

        // Upvotes (one for the member's own post), reactions and bookmarks.
        $this->sorted['uid:3:upvote'] = [['1', (float) self::ms(30_000)]];
        $this->sorted['uid:2:upvote'] = [['1', (float) self::ms(30_000)], ['2', (float) self::ms(29_000)]];
        $this->sets['pid:2:reactions'] = ['joy', 'unicorn', 'heart'];
        $this->sets['pid:2:reaction:joy'] = ['1'];
        $this->sets['pid:2:reaction:unicorn'] = ['5'];
        $this->sets['pid:2:reaction:heart'] = ['2'];
        $this->sorted['uid:3:bookmarks'] = [['1', (float) self::ms(25_000)]];

        // Chats: a room of two, a public room, and a room as NodeBB kept them before 3.3.
        $this->hashes['chat:room:1'] = ['roomId' => 1, 'owner' => 2, 'roomName' => '', 'timestamp' => self::ms(30_000)];
        $this->sorted['chat:room:1:uids'] = [['2', 1], ['3', 2]];
        $this->sorted['chat:room:1:mids'] = [['1', (float) self::ms(30_000)], ['2', (float) self::ms(29_000)], ['3', (float) self::ms(28_000)]];
        $this->hashes['message:1'] = ['mid' => 1, 'roomId' => 1, 'fromuid' => 2, 'content' => 'Hi @max! Lunch tomorrow?', 'timestamp' => self::ms(30_000), 'ip' => '203.0.113.20'];
        $this->hashes['message:2'] = ['mid' => 2, 'roomId' => 1, 'fromuid' => 3, 'content' => 'Sure, see [menu](/assets/uploads/files/1700000000001-notes.txt)', 'timestamp' => self::ms(29_000)];
        $this->hashes['message:3'] = ['mid' => 3, 'roomId' => 1, 'fromuid' => 3, 'content' => 'user-join', 'system' => 1, 'timestamp' => self::ms(28_000)];
        $this->sorted['uid:3:chat:rooms:unread'] = [['1', (float) self::ms(30_000)]];
        $this->hashes['chat:room:2'] = ['roomId' => 2, 'owner' => 1, 'roomName' => 'Lobby', 'public' => 1];
        $this->hashes['chat:room:3'] = ['roomId' => 3, 'owner' => 1, 'roomName' => 'Old &amp; dusty'];
        $this->sorted['chat:room:3:uids'] = [['1', 1], ['2', 2]];
        $this->sorted['uid:1:chat:room:3:mids'] = [['4', (float) self::ms(600_000)], ['5', (float) self::ms(500_000)]];
        $this->sorted['uid:2:chat:room:3:mids'] = [['4', (float) self::ms(600_000)], ['5', (float) self::ms(500_000)]];
        $this->hashes['message:4'] = ['fromuid' => 1, 'content' => 'Old hello', 'timestamp' => self::ms(600_000)];
        $this->hashes['message:5'] = ['fromuid' => 2, 'content' => 'Old reply', 'deleted' => 0];

        // Followed topics, a watched and an ignored category, a blocked member.
        $this->sorted['uid:2:followed_tids'] = [['1', (float) self::ms(90_000)], ['2', (float) self::ms(80_000)]];
        $this->sorted['uid:3:followed_tids'] = [['1', (float) self::ms(89_000)]];
        $this->sorted['cid:2:uid:watch:state'] = [['3', 1.0], ['2', 4.0]];
        $this->sorted['uid:2:blocked_uids'] = [['5', (float) self::ms(5000)]];
    }
}
