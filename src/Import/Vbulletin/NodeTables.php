<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Closure;
use Generator;
use Inferno\Import\SourceTables;
use Override;

/**
 * vBulletin 5 and later: forums ("channels"), threads, posts, comments,
 * files and private messages are nodes of one tree. A thread is its first
 * post, and every post in it names it, also a comment on another post.
 */
final class NodeTables extends VbulletinTables
{
    /** The channel all forums are in; blogs, articles and social groups are in others. */
    public const string FORUMS = 'vbulletin-4ecbdf567f2c35.70389590';

    /** What a thread or post can be. */
    private const array POSTS = ['Text', 'Poll', 'Gallery', 'Video', 'Link', 'Event'];

    /** @var array<array-key, int> class => number */
    private readonly array $types;
    /** @var array<int, VbulletinForum>|null */
    private ?array $forums = null;
    /** @var array<int, int> channel => the one it is in, for all of them */
    private array $parents = [];

    public function __construct(SourceTables $tables, int $now)
    {
        parent::__construct($tables, $now);
        $this->types = array_map(intval(...), array_column($tables->select("SELECT class, contenttypeid FROM {$tables->name('contenttype')} ORDER BY contenttypeid DESC"), 'contenttypeid', 'class'));
    }

    #[Override]
    protected function postColumn(): string
    {
        return 'nodeid';
    }

    /**
     * @param list<string> $classes
     * @return list<int>
     */
    private function numbers(array $classes): array
    {
        return array_values(array_intersect_key($this->types, array_flip($classes))) ?: [0];
    }

    #[Override]
    public function forums(): array
    {
        if ($this->forums !== null) {
            return $this->forums;
        }
        [$node, $channel] = [$this->tables->name('node'), $this->tables->name('channel')];
        $channels = [];
        foreach ($this->tables->select("SELECT n.*, c.options AS channeloptions, c.category, c.guid FROM {$node} n INNER JOIN {$channel} c ON c.nodeid = n.nodeid ORDER BY n.displayorder, n.nodeid") as $row) {
            $channels[(int) $row['nodeid']] = $row;
        }
        $this->parents = array_map(static fn (array $row): int => (int) $row['parentid'], $channels);
        $root = array_find_key($channels, static fn (array $row): bool => $row['guid'] === self::FORUMS) ?? 0;
        // Some versions do not say of any that it is switched on.
        $says = array_any($channels, static fn (array $row): bool => ((int) $row['channeloptions'] & VbulletinBits::ACTIVE) !== 0);
        $forums = [];
        foreach ($channels as $id => $row) {
            if ($root === 0 || !in_array($root, $this->above($id), true)) {
                continue;
            }
            $options = (int) $row['channeloptions'] | ($says ? 0 : VbulletinBits::ACTIVE);
            $forums[$id] = new VbulletinForum(
                id: $id,
                parent: (int) $row['parentid'] === $root ? 0 : (int) $row['parentid'],
                title: self::line($row['title']) ?: "Forum {$id}",
                description: self::line($row['description']),
                order: (int) $row['displayorder'],
                options: $options,
                isCategory: (int) $row['category'] === 1 && ($options & VbulletinBits::HOLDS_THREADS) === 0,
                isListed: (int) ($row['showpublished'] ?? 1) === 1,
            );
        }
        return $this->forums = $forums;
    }

    /**
     * @return list<int> the channels one is in, from the nearest up
     */
    private function above(int $channel): array
    {
        $above = [];
        for ($at = $this->parents[$channel] ?? 0; $at > 0 && !isset($above[$at]); $at = $this->parents[$at] ?? 0) {
            $above[$at] = $at;
        }
        return array_values($above);
    }

    #[Override]
    public function permissions(): array
    {
        $given = [];
        foreach ($this->tables->select("SELECT * FROM {$this->tables->name('permission')}") as $row) {
            $bits = (int) $row['forumpermissions'];
            // It knows one permission to reply.
            $replies = VbulletinBits::REPLY | VbulletinBits::REPLY_OWN;
            $given[(int) $row['nodeid']][(int) $row['groupid']] = [($bits & $replies) !== 0 ? $bits | $replies : $bits, (int) ($row['require_moderate'] ?? 0) === 1];
        }
        $forums = $this->forums();
        // What is above the forums counts for those at the top.
        foreach (array_filter($forums, static fn (VbulletinForum $forum): bool => $forum->parent === 0) as $id => $forum) {
            foreach ($this->above($id) as $above) {
                $given[$id] = ($given[$id] ?? []) + ($given[$above] ?? []);
            }
        }
        return array_intersect_key($given, $forums);
    }

    #[Override]
    public function prefixForums(): array
    {
        if (!$this->tables->has('prefix') || !$this->tables->hasColumn('node', 'prefixid')) {
            return [];
        }
        $forums = [];
        foreach ($this->tables->select("SELECT DISTINCT prefixid, parentid FROM {$this->tables->name('node')} WHERE prefixid IS NOT NULL AND prefixid <> '' AND parentid IN (?)", [$this->inForums()]) as $row) {
            $forums[(string) $row['prefixid']][] = (int) $row['parentid'];
        }
        return $forums;
    }

    /** @return non-empty-list<int> */
    private function inForums(): array
    {
        return array_keys($this->forums()) ?: [0];
    }

    #[Override]
    public function threads(int $after): Generator
    {
        foreach ($this->starters($after, "NOT ({$this->toCome()})") as $rows) {
            yield $this->asThreads($rows);
        }
    }

    /** What the board published itself once its time had come. */
    private function toCome(): string
    {
        return "COALESCE(publishdate, 0) > {$this->now} AND COALESCE(showpublished, 0) = 0 AND COALESCE(deleteuserid, 0) = 0";
    }

    /**
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    private function starters(int $after, string $condition): Generator
    {
        return $this->tables->batches('node', 'nodeid', $after, "contenttypeid IN (?) AND parentid IN (?) AND {$condition}", [$this->numbers(self::POSTS), $this->inForums()]);
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @return list<VbulletinThread>
     */
    private function asThreads(array $rows): array
    {
        $views = $this->tables->has('nodeview') ? array_column($this->tables->select("SELECT nodeid, count FROM {$this->tables->name('nodeview')} WHERE nodeid IN (?)", [array_map(static fn (array $row): int => (int) $row['nodeid'], $rows)]), 'count', 'nodeid') : [];
        return array_map(static fn (array $row): VbulletinThread => new VbulletinThread(
            id: (int) $row['nodeid'],
            forum: (int) $row['parentid'],
            title: self::line($row['title']),
            user: (int) $row['userid'],
            username: self::line($row['authorname']),
            createdAt: self::since($row),
            views: (int) ($views[(int) $row['nodeid']] ?? 0),
            isSticky: (int) $row['sticky'] === 1,
            isClosed: (int) $row['open'] === 0,
            state: self::state($row),
            prefix: (string) ($row['prefixid'] ?? ''),
            deletion: self::deletion($row),
        ), $rows);
    }

    /** @param array<string, scalar|null> $row */
    private static function since(array $row): int
    {
        return (int) $row['publishdate'] ?: (int) $row['created'];
    }

    /**
     * @param array<string, scalar|null> $row
     * @return 'visible'|'moderated'|'deleted'
     */
    private static function state(array $row): string
    {
        return match (true) {
            (int) $row['deleteuserid'] > 0 => 'deleted',
            (int) $row['approved'] === 0 => 'moderated',
            // Taken back, or never published.
            (int) $row['showpublished'] === 0 => 'deleted',
            default => 'visible',
        };
    }

    /**
     * @param array<string, scalar|null> $row
     * @return array{int, int, string}|null
     */
    private static function deletion(array $row): ?array
    {
        return self::state($row) === 'deleted' ? [(int) $row['deleteuserid'], (int) ($row['unpublishdate'] ?? 0), self::line($row['deletereason'] ?? '')] : null;
    }

    /** A thread that was moved leaves nothing behind. */
    #[Override]
    public function redirects(): iterable
    {
        return [];
    }

    #[Override]
    public function tags(): Generator
    {
        if (!$this->tables->hasColumn('node', 'taglist')) {
            return;
        }
        foreach ($this->starters(0, "taglist IS NOT NULL AND taglist <> ''") as $rows) {
            $batch = [];
            foreach ($rows as $row) {
                foreach (explode(',', (string) $row['taglist']) as $name) {
                    $batch[] = ['thread' => (int) $row['nodeid'], 'user' => (int) $row['userid'], 'name' => self::line($name), 'at' => self::since($row)];
                }
            }
            yield $batch;
        }
    }

    #[Override]
    public function files(int $after): Generator
    {
        $photos = $this->tables->has('photo');
        foreach ($this->tables->has('attach') ? $this->tables->batches('node', 'nodeid', $after, 'contenttypeid IN (?)', [$this->numbers(['Attach', 'Photo'])], 100) : [] as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['nodeid'], $rows);
            $owners = $this->owners(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['parentid'], $rows))));
            $files = array_column($this->tables->select("SELECT * FROM {$this->tables->name('attach')} WHERE nodeid IN (?) AND visible = 1", [$ids]), null, 'nodeid');
            $files += $photos ? array_column($this->tables->select("SELECT nodeid, filedataid, caption FROM {$this->tables->name('photo')} WHERE nodeid IN (?)", [$ids]), null, 'nodeid') : [];
            $stored = array_column($this->tables->select("SELECT filedataid, userid, extension FROM {$this->tables->name('filedata')} WHERE filedataid IN (?)", [array_values(array_unique(array_map(static fn (array $file): int => (int) $file['filedataid'], $files))) ?: [0]]), null, 'filedataid');
            $batch = [];
            foreach ($rows as $row) {
                $file = $files[(int) $row['nodeid']] ?? null;
                $data = $stored[(int) ($file['filedataid'] ?? 0)] ?? null;
                $ofPost = $owners[(int) $row['parentid']] ?? null;
                if ($file === null || $data === null || $ofPost === null) {
                    continue;
                }
                $name = self::line($file['filename'] ?? $file['caption'] ?? '');
                $extension = strtolower(self::line($data['extension']));
                $batch[] = new VbulletinFile(
                    id: (int) $row['nodeid'],
                    ofPost: $ofPost,
                    owner: (int) $row['parentid'],
                    user: (int) $row['userid'],
                    name: str_ends_with(strtolower($name), ".{$extension}") ? $name : ($name ?: 'picture') . ".{$extension}",
                    createdAt: self::since($row),
                    downloads: (int) ($file['counter'] ?? 0),
                    stored: (int) $file['filedataid'],
                    storedBy: (int) $data['userid'],
                );
            }
            yield $batch;
        }
    }

    /**
     * Which of some nodes are posts in forums (true) or private messages (false).
     *
     * @param list<int> $ids
     * @return array<int, bool>
     */
    private function owners(array $ids): array
    {
        $node = $this->tables->name('node');
        $owners = $this->tables->has('privatemessage') ? array_fill_keys($this->tables->ints("SELECT nodeid FROM {$this->tables->name('privatemessage')} WHERE nodeid IN (?)", [$ids]), false) : [];
        return $owners + array_fill_keys($this->tables->ints("SELECT n.nodeid FROM {$node} n INNER JOIN {$node} s ON s.nodeid = n.starter WHERE n.nodeid IN (?) AND s.parentid IN (?)", [$ids, $this->inForums()]), true);
    }

    /** By their numbers, or those they had in version 4, or in the table with what is in them, as older texts still do. */
    #[Override]
    public function filesOf(bool $posts, array $ids): array
    {
        if ($ids === [] || !$this->tables->has('attach')) {
            return [];
        }
        $files = [];
        $older = $this->tables->hasColumn('node', 'oldid') ? 'n.oldid' : '0';
        foreach ($this->tables->select(
            "SELECT n.nodeid, n.parentid, {$older} AS oldid, a.filedataid FROM {$this->tables->name('node')} n LEFT JOIN {$this->tables->name('attach')} a ON a.nodeid = n.nodeid WHERE n.parentid IN (?) AND n.contenttypeid IN (?) ORDER BY n.nodeid",
            [$ids, $this->numbers(['Attach', 'Photo'])],
        ) as $row) {
            $names = array_filter([(int) $row['nodeid'], (int) $row['oldid'], (int) $row['filedataid']], static fn (int $name): bool => $name > 0);
            // Where two are called the same, the newer way counts.
            $files[(int) $row['parentid']] = [(int) $row['nodeid'] => (int) $row['nodeid']] + ($files[(int) $row['parentid']] ?? []) + array_fill_keys($names, (int) $row['nodeid']);
        }
        return $files;
    }

    #[Override]
    public function fileTable(): array
    {
        return ['filedata', 'filedataid'];
    }

    #[Override]
    public function posts(int $after): Generator
    {
        // Those on profiles, in blogs and articles are among them; their threads are not here.
        foreach ($this->tables->batches('node', 'nodeid', $after, "contenttypeid IN (?) AND starter > 0 AND NOT ({$this->toCome()})", [$this->numbers(self::POSTS)]) as $rows) {
            yield $this->asPosts($rows);
        }
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     * @return list<VbulletinPost>
     */
    private function asPosts(array $rows): array
    {
        $ids = array_map(static fn (array $row): int => (int) $row['nodeid'], $rows);
        $texts = array_column($this->tables->select("SELECT * FROM {$this->tables->name('text')} WHERE nodeid IN (?)", [$ids]), null, 'nodeid');
        $edits = $this->edits($ids);
        $shared = $this->shared($ids);
        return array_map(static function (array $row) use ($texts, $edits, $shared): VbulletinPost {
            $id = (int) $row['nodeid'];
            $text = $texts[$id] ?? [];
            $written = (string) ($text['rawtext'] ?? '');
            foreach ($shared[$id] ?? [] as $address) {
                $written .= str_contains($written, $address) ? '' : "\n\n{$address}";
            }
            return new VbulletinPost(
                id: $id,
                thread: (int) $row['starter'],
                user: (int) $row['userid'],
                username: self::line($row['authorname']),
                createdAt: self::since($row),
                // One with nothing but pictures has its title.
                text: trim($written) !== '' ? $written : (string) $row['title'],
                state: self::state($row),
                ip: (string) $row['ipaddress'],
                html: (string) ($text['htmlstate'] ?? $text['htmlState'] ?? 'off') === 'on' ? 'on' : 'off',
                deletion: self::deletion($row),
                edit: $edits[$id] ?? null,
            );
        }, $rows);
    }

    /**
     * Addresses that posts share beside their text.
     *
     * @param list<int> $ids
     * @return array<int, list<string>>
     */
    private function shared(array $ids): array
    {
        $shared = [];
        foreach (['link', 'video'] as $table) {
            foreach ($ids !== [] && $this->tables->has($table) && $this->tables->hasColumn($table, 'url') ? $this->tables->select("SELECT nodeid, url FROM {$this->tables->name($table)} WHERE nodeid IN (?)", [$ids]) : [] as $row) {
                if (preg_match('~^https?://\S+$~i', trim((string) $row['url'])) === 1) {
                    $shared[(int) $row['nodeid']][] = trim((string) $row['url']);
                }
            }
        }
        return $shared;
    }

    #[Override]
    public function scheduled(): Generator
    {
        foreach ($this->starters(0, $this->toCome()) as $rows) {
            [$threads, $posts] = [$this->asThreads($rows), $this->asPosts($rows)];
            yield array_map(static fn (VbulletinThread $thread, VbulletinPost $post): array => ['thread' => $thread, 'post' => $post], $threads, $posts);
        }
    }

    #[Override]
    public function polls(): Generator
    {
        foreach ($this->tables->has('poll') ? $this->tables->batches('poll', 'nodeid', 0) : [] as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['nodeid'], $rows);
            $threads = array_column($this->tables->select("SELECT * FROM {$this->tables->name('node')} WHERE nodeid IN (?) AND parentid IN (?)", [$ids, $this->inForums()]), null, 'nodeid');
            $options = [];
            foreach ($this->tables->select("SELECT polloptionid, nodeid, title FROM {$this->tables->name('polloption')} WHERE nodeid IN (?) ORDER BY polloptionid", [$ids]) as $row) {
                $options[(int) $row['nodeid']][(int) $row['polloptionid']] = self::line($row['title']);
            }
            $votes = [];
            foreach ($this->tables->select("SELECT nodeid, polloptionid, userid, votedate FROM {$this->tables->name('pollvote')} WHERE nodeid IN (?) ORDER BY pollvoteid", [$ids]) as $row) {
                $place = array_search((int) $row['polloptionid'], array_keys($options[(int) $row['nodeid']] ?? []), true);
                if ($place !== false) {
                    $votes[(int) $row['nodeid']][] = ['user' => (int) $row['userid'], 'option' => $place, 'at' => (int) $row['votedate']];
                }
            }
            $polls = [];
            foreach ($rows as $row) {
                $id = (int) $row['nodeid'];
                $thread = $threads[$id] ?? null;
                if ($thread !== null && isset($options[$id])) {
                    $ends = self::ends((int) $row['timeout'], self::since($thread));
                    $polls[] = new VbulletinPoll(
                        thread: $id,
                        question: self::line($thread['title']),
                        options: array_values($options[$id]),
                        votes: $votes[$id] ?? [],
                        takesSeveral: (int) $row['multiple'] === 1,
                        createdAt: self::since($thread),
                        closesAt: (int) $row['active'] === 0 && ($ends === 0 || $ends > $this->now) ? max((int) $row['lastvote'], self::since($thread), 1) : $ends,
                    );
                }
            }
            yield $polls;
        }
    }

    /** A message that begins a conversation, and the replies that name it; each member has a mark of their own for each message. */
    #[Override]
    public function conversations(Closure $done): Generator
    {
        if (!$this->tables->has('privatemessage') || !$this->tables->has('sentto')) {
            return;
        }
        [$node, $message] = [$this->tables->name('node'), $this->tables->name('privatemessage')];
        $last = 0;
        while (true) {
            $firsts = $this->tables->select("SELECT n.* FROM {$node} n INNER JOIN {$message} m ON m.nodeid = n.nodeid WHERE m.msgtype = 'message' AND (n.starter = n.nodeid OR COALESCE(n.starter, 0) = 0) AND n.nodeid > ? ORDER BY n.nodeid LIMIT 100", [$last]);
            if ($firsts === []) {
                return;
            }
            $last = (int) $firsts[count($firsts) - 1]['nodeid'];
            $known = $done(array_map(static fn (array $row): int => (int) $row['nodeid'], $firsts));
            $firsts = array_values(array_filter($firsts, static fn (array $row): bool => !isset($known[(int) $row['nodeid']])));
            if ($firsts === []) {
                continue;
            }
            $ids = array_map(static fn (array $row): int => (int) $row['nodeid'], $firsts);
            $rows = [...$firsts, ...$this->tables->select("SELECT n.* FROM {$node} n INNER JOIN {$message} m ON m.nodeid = n.nodeid WHERE m.msgtype = 'message' AND n.starter IN (?) AND n.nodeid <> n.starter ORDER BY n.nodeid", [$ids])];
            $of = [];
            foreach ($this->asPosts($rows) as $index => $post) {
                // The first may not name itself.
                $of[$post->thread ?: $post->id][] = [$post, self::line($rows[$index]['title'])];
            }
            $marks = self::byMember($this->tables->select("SELECT nodeid, userid, msgread, deleted FROM {$this->tables->name('sentto')} WHERE nodeid IN (?)", [array_map(static fn (array $row): int => (int) $row['nodeid'], $rows)]), 'nodeid');
            yield array_values(array_filter(array_map(static fn (int $id): ?VbulletinConversation => self::conversation($id, $of[$id] ?? [], $marks), $ids)));
        }
    }

    /**
     * @param list<array{VbulletinPost, string}> $messages with their titles
     * @param array<int, array<int, list<array<string, scalar|null>>>> $marks message => member
     */
    private static function conversation(int $id, array $messages, array $marks): ?VbulletinConversation
    {
        if ($messages === []) {
            return null;
        }
        $title = $messages[0][1];
        $posts = array_column($messages, 0);
        usort($posts, static fn (VbulletinPost $a, VbulletinPost $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);
        $people = [];
        foreach ($posts as $post) {
            foreach ([$post->user, ...array_keys($marks[$post->id] ?? [])] as $member) {
                $people[$member] ??= [];
                array_push($people[$member], ...$marks[$post->id][$member] ?? []);
            }
        }
        unset($people[0]);
        $of = array_map(static fn (array $own): array => [
            'read' => !array_any($own, static fn (array $mark): bool => (int) $mark['msgread'] === 0),
            'left' => $own !== [] && !array_any($own, static fn (array $mark): bool => (int) $mark['deleted'] === 0),
            'folder' => 0,
        ], $people);
        return in_array(false, array_column($of, 'left'), true) ? new VbulletinConversation($id, $title, $of, $posts) : null;
    }

    #[Override]
    public function watches(): Generator
    {
        $forums = $this->forums();
        foreach ($this->tables->has('subscribediscussion') ? $this->tables->batches('subscribediscussion', 'subscribediscussionid', 0) : [] as $rows) {
            yield array_map(static function (array $row) use ($forums): array {
                $id = (int) $row['discussionid'];
                return ['member' => (int) $row['userid'], 'thread' => isset($forums[$id]) ? 0 : $id, 'forum' => isset($forums[$id]) ? $id : 0, 'email' => (int) $row['emailupdate'] > 0];
            }, $rows);
        }
    }

    #[Override]
    public function leftBehind(): array
    {
        $node = $this->tables->name('node');
        return [
            'threads in blogs, articles and groups, and messages on profiles, left behind' => (int) $this->tables->scalar(
                "SELECT COUNT(*) FROM {$node} WHERE contenttypeid IN (?) AND starter = nodeid AND parentid NOT IN (?)" . ($this->tables->has('privatemessage') ? " AND nodeid NOT IN (SELECT nodeid FROM {$this->tables->name('privatemessage')})" : ''),
                [$this->numbers(self::POSTS), $this->inForums()],
            ),
            'reports to the team, left behind' => (int) $this->tables->scalar("SELECT COUNT(*) FROM {$node} WHERE contenttypeid IN (?)", [$this->numbers(['Report'])]),
            ...$this->counted(['reputation' => 'likes, whose givers not everybody saw, left behind']),
        ];
    }

    /** @return array<string, int> the forums' old addresses ("forum/main-forum/general") => forum */
    public function addresses(): array
    {
        $addresses = [];
        foreach ($this->tables->has('routenew') ? $this->tables->select("SELECT prefix, contentid FROM {$this->tables->name('routenew')} WHERE class = 'vB5_Route_Channel' AND contentid IN (?)", [$this->inForums()]) : [] as $row) {
            $addresses[strtolower(trim((string) $row['prefix'], '/'))] = (int) $row['contentid'];
        }
        return $addresses;
    }
}
