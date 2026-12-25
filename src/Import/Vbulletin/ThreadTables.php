<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Closure;
use Generator;
use Inferno\Import\MessageSubject;
use Inferno\Import\SerializedArray;
use Inferno\Import\SourceTables;
use Inferno\Support\Value;
use Override;

/** vBulletin 3 and 4: tables for forums, threads, posts and private messages. */
final class ThreadTables extends VbulletinTables
{
    /** A message to several, whose recipients did not see each other, is one in as many conversations. */
    private const int EACH = 10_000;

    /** Whether files are in a table of their own, as since version 4. */
    private readonly bool $hasFileData;
    /** @var array<int, true>|null forums whose posts may be HTML */
    private ?array $htmlForums = null;

    public function __construct(SourceTables $tables, int $now)
    {
        parent::__construct($tables, $now);
        $this->hasFileData = $tables->has('filedata') && $tables->has('attachment') && $tables->hasColumn('attachment', 'filedataid');
    }

    #[Override]
    protected function postColumn(): string
    {
        return 'postid';
    }

    #[Override]
    public function forums(): array
    {
        $forums = [];
        foreach ($this->tables->select("SELECT * FROM {$this->tables->name('forum')} ORDER BY displayorder, forumid") as $row) {
            $id = (int) $row['forumid'];
            $forums[$id] = new VbulletinForum(
                id: $id,
                parent: max(0, (int) $row['parentid']),
                title: self::line($row['title_clean'] ?? $row['title']) ?: "Forum {$id}",
                description: self::line($row['description_clean'] ?? $row['description']),
                order: (int) $row['displayorder'],
                options: (int) $row['options'],
                isCategory: ((int) $row['options'] & VbulletinBits::HOLDS_THREADS) === 0,
                link: trim((string) $row['link']),
                password: (string) $row['password'],
                sort: (string) ($row['defaultsortfield'] ?? ''),
                isListed: (int) $row['displayorder'] > 0,
            );
        }
        return $forums;
    }

    #[Override]
    public function permissions(): array
    {
        $given = [];
        foreach ($this->tables->select("SELECT forumid, usergroupid, forumpermissions FROM {$this->tables->name('forumpermission')}") as $row) {
            $given[(int) $row['forumid']][(int) $row['usergroupid']] = [(int) $row['forumpermissions'], false];
        }
        return $given;
    }

    #[Override]
    public function prefixForums(): array
    {
        if (!$this->tables->has('prefix')) {
            return [];
        }
        $rows = $this->tables->select("SELECT DISTINCT prefixid, forumid FROM {$this->tables->name('thread')} WHERE prefixid IS NOT NULL AND prefixid <> ''");
        if ($this->tables->has('forumprefixset')) {
            $rows = [...$rows, ...$this->tables->select("SELECT p.prefixid, f.forumid FROM {$this->tables->name('forumprefixset')} f INNER JOIN {$this->tables->name('prefix')} p ON p.prefixsetid = f.prefixsetid")];
        }
        $forums = [];
        foreach ($rows as $row) {
            $forums[(string) $row['prefixid']][(int) $row['forumid']] = (int) $row['forumid'];
        }
        return array_map(array_values(...), $forums);
    }

    #[Override]
    public function threads(int $after): Generator
    {
        foreach ($this->tables->batches('thread', 'threadid', $after, 'open <> 10') as $rows) {
            $deletions = $this->deletions('thread', $rows, 'threadid');
            yield array_map(static fn (array $row): VbulletinThread => new VbulletinThread(
                id: (int) $row['threadid'],
                forum: (int) $row['forumid'],
                title: self::line($row['title']),
                user: (int) $row['postuserid'],
                username: self::line($row['postusername']),
                createdAt: (int) $row['dateline'],
                views: (int) $row['views'],
                isSticky: (int) $row['sticky'] === 1,
                isClosed: (int) $row['open'] === 0,
                state: self::state($row['visible']),
                prefix: (string) ($row['prefixid'] ?? ''),
                deletion: $deletions[(int) $row['threadid']] ?? null,
            ), $rows);
        }
    }

    /** @return 'visible'|'moderated'|'deleted' */
    private static function state(int|float|string|bool|null $visible): string
    {
        return match ((int) $visible) {
            1 => 'visible',
            0 => 'moderated',
            default => 'deleted',
        };
    }

    /**
     * Who deleted those of some threads or posts that are, when and why.
     *
     * @param 'thread'|'post' $type
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, array{int, int, string}>
     */
    private function deletions(string $type, array $rows, string $id): array
    {
        $ids = array_values(array_map(static fn (array $row): int => (int) $row[$id], array_filter($rows, static fn (array $row): bool => (int) $row['visible'] === 2)));
        $deletions = [];
        foreach ($ids !== [] && $this->tables->has('deletionlog') ? $this->tables->select("SELECT * FROM {$this->tables->name('deletionlog')} WHERE type = ? AND primaryid IN (?)", [$type, $ids]) : [] as $row) {
            $deletions[(int) $row['primaryid']] = [(int) $row['userid'], (int) ($row['dateline'] ?? 0), self::line($row['reason'])];
        }
        return $deletions;
    }

    #[Override]
    public function redirects(): iterable
    {
        foreach ($this->tables->batches('thread', 'threadid', 0, 'open = 10 AND pollid > 0', columns: 'threadid, pollid') as $rows) {
            foreach ($rows as $row) {
                yield [(int) $row['threadid'], (int) $row['pollid']];
            }
        }
    }

    #[Override]
    public function tags(): Generator
    {
        if (!$this->tables->has('tag')) {
            return;
        }
        // Version 4 tags other things as well.
        $type = $this->tables->has('tagcontent') ? $this->contentType('Thread') : 0;
        [$table, $thread, $condition] = $type > 0 ? ['tagcontent', 'contentid', "contenttypeid = {$type}"] : ['tagthread', 'threadid', '1 = 1'];
        if (!$this->tables->has($table)) {
            return;
        }
        foreach ($this->tables->pairs($table, $thread, 'tagid', '*', 1000, $condition) as $rows) {
            $names = array_column($this->tables->select("SELECT tagid, tagtext FROM {$this->tables->name('tag')} WHERE tagid IN (?)", [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['tagid'], $rows)))]), 'tagtext', 'tagid');
            yield array_map(static fn (array $row): array => [
                'thread' => (int) $row[$thread], 'user' => (int) $row['userid'], 'name' => self::line($names[(int) $row['tagid']] ?? ''), 'at' => (int) $row['dateline'],
            ], $rows);
        }
    }

    private function contentType(string $class): int
    {
        return $this->tables->has('contenttype') ? (int) $this->tables->scalar("SELECT contenttypeid FROM {$this->tables->name('contenttype')} WHERE class = ? ORDER BY contenttypeid LIMIT 1", [$class]) : 0;
    }

    #[Override]
    public function files(int $after): Generator
    {
        if (!$this->tables->has('attachment')) {
            return;
        }
        if (!$this->hasFileData) {
            foreach ($this->tables->batches('attachment', 'attachmentid', $after, 'visible = 1 AND postid > 0', size: 100, columns: 'attachmentid, postid, userid, filename, dateline, counter') as $rows) {
                yield array_map(static fn (array $row): VbulletinFile => new VbulletinFile(
                    (int) $row['attachmentid'], true, (int) $row['postid'], (int) $row['userid'], self::line($row['filename']), (int) $row['dateline'], (int) $row['counter'], (int) $row['attachmentid'], (int) $row['userid'],
                ), $rows);
            }
            return;
        }
        foreach ($this->tables->batches('attachment', 'attachmentid', $after, "contenttypeid = ? AND contentid > 0 AND state = 'visible'", [$this->contentType('Post')], 100) as $rows) {
            // Whoever first uploaded a file has it in their directory.
            $by = array_column($this->tables->select("SELECT filedataid, userid FROM {$this->tables->name('filedata')} WHERE filedataid IN (?)", [array_map(static fn (array $row): int => (int) $row['filedataid'], $rows)]), 'userid', 'filedataid');
            yield array_map(static fn (array $row): VbulletinFile => new VbulletinFile(
                (int) $row['attachmentid'], true, (int) $row['contentid'], (int) $row['userid'], self::line($row['filename']), (int) $row['dateline'], (int) $row['counter'], (int) $row['filedataid'], (int) ($by[(int) $row['filedataid']] ?? $row['userid']),
            ), $rows);
        }
    }

    #[Override]
    public function filesOf(bool $posts, array $ids): array
    {
        if (!$posts || $ids === [] || !$this->tables->has('attachment')) {
            return [];
        }
        $files = [];
        foreach ($this->hasFileData
            ? $this->tables->select("SELECT attachmentid, contentid AS post FROM {$this->tables->name('attachment')} WHERE contenttypeid = ? AND contentid IN (?)", [$this->contentType('Post'), $ids])
            : $this->tables->select("SELECT attachmentid, postid AS post FROM {$this->tables->name('attachment')} WHERE postid IN (?)", [$ids]) as $row) {
            $files[(int) $row['post']][(int) $row['attachmentid']] = (int) $row['attachmentid'];
        }
        return $files;
    }

    #[Override]
    public function fileTable(): array
    {
        return $this->hasFileData ? ['filedata', 'filedataid'] : ['attachment', 'attachmentid'];
    }

    #[Override]
    public function posts(int $after): Generator
    {
        foreach ($this->tables->batches('post', 'postid', $after) as $rows) {
            $deletions = $this->deletions('post', $rows, 'postid');
            $edits = $this->edits(array_map(static fn (array $row): int => (int) $row['postid'], $rows));
            $html = $this->threadsWithHtml($rows);
            yield array_map(static fn (array $row): VbulletinPost => new VbulletinPost(
                id: (int) $row['postid'],
                thread: (int) $row['threadid'],
                user: (int) $row['userid'],
                username: self::line($row['username']),
                createdAt: (int) $row['dateline'],
                text: (string) $row['pagetext'],
                state: self::state($row['visible']),
                ip: (string) $row['ipaddress'],
                hasSmilies: (int) $row['allowsmilie'] === 1,
                html: isset($html[(int) $row['threadid']]) ? match ((string) ($row['htmlState'] ?? $row['htmlstate'] ?? 'on_nl2br')) {
                    'off' => 'off',
                    'on' => 'on',
                    default => 'on_nl2br',
                } : 'off',
                deletion: $deletions[(int) $row['postid']] ?? null,
                edit: $edits[(int) $row['postid']] ?? null,
            ), $rows);
        }
    }

    /**
     * Those of some posts' threads that are in a forum where posts may be HTML.
     *
     * @param list<array<string, scalar|null>> $posts
     * @return array<int, true>
     */
    private function threadsWithHtml(array $posts): array
    {
        $this->htmlForums ??= array_map(static fn (): bool => true, array_filter($this->forums(), static fn (VbulletinForum $forum): bool => $forum->is(VbulletinBits::HTML)));
        return $this->htmlForums === [] ? [] : array_fill_keys($this->tables->ints(
            "SELECT threadid FROM {$this->tables->name('thread')} WHERE threadid IN (?) AND forumid IN (?)",
            [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['threadid'], $posts))), array_keys($this->htmlForums)],
        ), true);
    }

    /** There were none. */
    #[Override]
    public function scheduled(): Generator
    {
        yield from [];
    }

    #[Override]
    public function polls(): Generator
    {
        foreach ($this->tables->has('poll') ? $this->tables->batches('poll', 'pollid', 0) : [] as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['pollid'], $rows);
            // Where a thread was moved from, the number is not a poll's.
            $threads = array_column($this->tables->select("SELECT threadid, pollid FROM {$this->tables->name('thread')} WHERE pollid IN (?) AND open <> 10 ORDER BY threadid DESC", [$ids]), 'threadid', 'pollid');
            $votes = [];
            foreach ($this->tables->select("SELECT pollid, userid, voteoption, votedate FROM {$this->tables->name('pollvote')} WHERE pollid IN (?) ORDER BY pollvoteid", [$ids]) as $row) {
                $votes[(int) $row['pollid']][] = ['user' => (int) $row['userid'], 'option' => (int) $row['voteoption'] - 1, 'at' => (int) $row['votedate']];
            }
            $polls = [];
            foreach ($rows as $row) {
                $id = (int) $row['pollid'];
                $ends = self::ends((int) $row['timeout'], (int) $row['dateline']);
                if (isset($threads[$id])) {
                    $polls[] = new VbulletinPoll(
                        thread: (int) $threads[$id],
                        question: self::line($row['question']),
                        options: array_map(self::line(...), explode('|||', (string) $row['options'])),
                        votes: $votes[$id] ?? [],
                        takesSeveral: (int) $row['multiple'] === 1,
                        createdAt: (int) $row['dateline'],
                        closesAt: (int) $row['active'] === 0 && ($ends === 0 || $ends > $this->now) ? max((int) $row['lastvote'], (int) $row['dateline'], 1) : $ends,
                    );
                }
            }
            yield $polls;
        }
    }

    /**
     * Each member had a copy of a message, and may have deleted it. Messages
     * between the same people about the same thing are one conversation. Who
     * got a blind copy is in one with whoever wrote it, which the others do
     * not see here either.
     */
    #[Override]
    public function conversations(Closure $done): Generator
    {
        if (!$this->tables->has('pmtext') || !$this->tables->has('pm')) {
            return;
        }
        // Only numbers are kept, so that large forums fit in memory.
        $texts = [];
        $numbers = [];
        foreach ($this->tables->batches('pmtext', 'pmtextid', 0, 'fromuserid > 0', size: 1000, columns: 'pmtextid, fromuserid, title, touserarray') as $rows) {
            $owners = [];
            foreach ($this->tables->select("SELECT pmtextid, userid FROM {$this->tables->name('pm')} WHERE pmtextid IN (?)", [array_map(static fn (array $row): int => (int) $row['pmtextid'], $rows)]) as $row) {
                $owners[(int) $row['pmtextid']][] = (int) $row['userid'];
            }
            foreach ($rows as $row) {
                [$id, $from] = [(int) $row['pmtextid'], (int) $row['fromuserid']];
                if (!isset($owners[$id])) {
                    continue;
                }
                $topic = substr(md5(MessageSubject::bare((string) $row['title'])), 0, 12);
                foreach (self::circles($from, (string) $row['touserarray'], $owners[$id]) as $number => $people) {
                    $key = implode('-', $people) . ':' . $topic;
                    $texts[$key] = ($texts[$key] ?? '') . pack('N', $id);
                    $numbers[$key] ??= $id * self::EACH + $number;
                }
            }
        }
        $known = $done(array_values($numbers));
        foreach (array_chunk(array_keys(array_filter($numbers, static fn (int $number): bool => !isset($known[$number]))), 50) as $keys) {
            $ids = array_values(array_unique(array_merge(...array_map(static fn (string $key): array => self::unpacked($texts[$key] ?? ''), $keys))));
            $messages = [];
            $copies = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                foreach ($this->tables->select("SELECT * FROM {$this->tables->name('pmtext')} WHERE pmtextid IN (?)", [$chunk]) as $row) {
                    $messages[(int) $row['pmtextid']] = $row;
                }
                $copies += self::byMember($this->tables->select("SELECT pmtextid, userid, folderid, messageread FROM {$this->tables->name('pm')} WHERE pmtextid IN (?) ORDER BY pmid", [$chunk]), 'pmtextid');
            }
            yield array_values(array_filter(array_map(static fn (string $key): ?VbulletinConversation => self::conversation(
                $numbers[$key],
                array_map(intval(...), explode('-', explode(':', $key)[0])),
                array_values(array_intersect_key($messages, array_flip(self::unpacked($texts[$key] ?? '')))),
                $copies,
            ), $keys)));
        }
    }

    /** @return list<int> */
    private static function unpacked(string $numbers): array
    {
        return Value::ints(unpack('N*', $numbers));
    }

    /**
     * Who saw each other in a message: whoever wrote it with those it went
     * to openly, and with each it went to as a blind copy.
     *
     * @param list<int> $owners who has a copy
     * @return list<non-empty-list<int>> in order
     */
    private static function circles(int $from, string $to, array $owners): array
    {
        $said = SerializedArray::recoded($to);
        $open = is_array($said['cc'] ?? null) ? array_keys($said['cc']) : [];
        $blind = is_array($said['bcc'] ?? null) ? array_keys($said['bcc']) : [];
        // Before both had names, there was one list, of people who did not see each other.
        $blind = $open === [] && $blind === [] ? array_filter(array_keys($said), is_int(...)) : $blind;
        $blind = $open === [] && $blind === [] ? $owners : $blind;
        $circles = $open !== [] ? [[$from, ...array_map(intval(...), $open)]] : [];
        foreach ($blind as $member) {
            $circles[] = [$from, (int) $member];
        }
        $people = [];
        foreach ($circles as $circle) {
            $circle = array_values(array_unique(array_filter($circle, static fn (int $member): bool => $member > 0)));
            sort($circle);
            if (count($circle) > 1) {
                $people[] = $circle;
            }
        }
        return $people;
    }

    /**
     * @param list<int> $people
     * @param list<array<string, scalar|null>> $messages
     * @param array<int, array<int, list<array<string, scalar|null>>>> $copies message => member => their copies
     */
    private static function conversation(int $number, array $people, array $messages, array $copies): ?VbulletinConversation
    {
        $of = [];
        foreach ($people as $member) {
            $own = array_merge(...array_map(static fn (array $message): array => $copies[(int) $message['pmtextid']][$member] ?? [], $messages));
            $folders = array_filter(array_map(static fn (array $copy): int => (int) $copy['folderid'], $own), static fn (int $folder): bool => $folder > 0);
            $of[$member] = [
                'read' => !array_any($own, static fn (array $copy): bool => (int) $copy['folderid'] !== -1 && (int) $copy['messageread'] === 0),
                'left' => $own === [],
                'folder' => $folders === [] ? 0 : $folders[array_key_last($folders)],
            ];
        }
        usort($messages, static fn (array $a, array $b): int => [(int) $a['dateline'], (int) $a['pmtextid']] <=> [(int) $b['dateline'], (int) $b['pmtextid']]);
        $posts = array_map(static fn (array $row): VbulletinPost => new VbulletinPost(
            id: (int) $row['pmtextid'],
            thread: 0,
            user: (int) $row['fromuserid'],
            username: self::line($row['fromusername']),
            createdAt: (int) $row['dateline'],
            text: (string) $row['message'],
            state: 'visible',
            hasSmilies: (int) $row['allowsmilie'] === 1,
        ), $messages);
        return $posts === [] || !in_array(false, array_column($of, 'left'), true) ? null : new VbulletinConversation($number, self::line($messages[0]['title']), $of, $posts);
    }

    #[Override]
    public function watches(): Generator
    {
        foreach (['subscribethread' => 'threadid', 'subscribeforum' => 'forumid'] as $table => $column) {
            foreach ($this->tables->has($table) ? $this->tables->batches($table, "{$table}id", 0) : [] as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['userid'], 'thread' => $column === 'threadid' ? (int) $row[$column] : 0, 'forum' => $column === 'forumid' ? (int) $row[$column] : 0, 'email' => (int) $row['emailupdate'] > 0,
                ], $rows);
            }
        }
    }

    #[Override]
    public function leftBehind(): array
    {
        return $this->counted([
            'reputation' => 'reputation for posts, whose givers not everybody saw, left behind', 'socialgroup' => 'social groups, left behind', 'album' => 'albums, left behind', 'blog' => 'blog entries, left behind',
            'cms_article' => 'articles, left behind', 'event' => 'events of the calendar, left behind', 'notice' => 'notices, left behind',
        ]);
    }
}
