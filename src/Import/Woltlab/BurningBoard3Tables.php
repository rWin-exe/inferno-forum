<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Generator;
use Override;

/** A forum of version 3 of Burning Board: its messages are BBCode, and what forums let groups do is a column for each right. */
final class BurningBoard3Tables extends FrameworkTables
{
    /** Ways of making passwords the administrators could choose, by the names WoltLab gives them since. */
    private const array DIGESTS = ['crc32' => 'c', 'md5' => 'm', 'sha1' => 's'];

    private ?string $passwords = null;

    #[Override]
    public function software(): string
    {
        return rtrim("Burning Board {$this->version('com.woltlab.wbb')}");
    }

    #[Override]
    public function address(): string
    {
        return rtrim(trim($this->setting('page_url')), '/');
    }

    #[Override]
    protected function groupTable(): string
    {
        return 'group';
    }

    #[Override]
    protected function membershipTable(): string
    {
        return 'user_to_groups';
    }

    #[Override]
    protected function profileOption(): string
    {
        return 'user.profile.canView';
    }

    #[Override]
    protected function password(array $row): string
    {
        $method = self::DIGESTS[$this->setting('encryption_method')] ?? null;
        $is = fn (string $name): string => $this->setting($name) === '1' ? '1' : '0';
        $this->passwords ??= $method === null ? 'wcf1' : "wcf1e{$method}{$is('encryption_enable_salting')}" . ($this->setting('encryption_salt_position') === 'after' ? 'a' : 'b') . $is('encryption_encrypt_before_salting');
        return (string) $row['password'] === '' ? '' : "{$this->passwords}:{$row['password']}:{$row['salt']}";
    }

    #[Override]
    protected function pictures(array $rows): array
    {
        $members = [];
        foreach ($rows as $row) {
            if ((int) ($row['avatarID'] ?? 0) > 0) {
                $members[(int) $row['avatarID']][] = (int) $row['userID'];
            }
        }
        $places = [];
        // Some took one of those the forum offered.
        foreach ($members !== [] && $this->core->has('avatar') ? $this->core->select("SELECT avatarID, avatarExtension FROM {$this->core->name('avatar')} WHERE avatarID IN (?)", [array_keys($members)]) : [] as $row) {
            foreach ($members[(int) $row['avatarID']] ?? [] as $member) {
                $places[$member] = ["images/avatars/avatar-{$row['avatarID']}.{$row['avatarExtension']}"];
            }
        }
        return $places;
    }

    #[Override]
    protected function signature(array $row): WoltlabText
    {
        $is = static fn (string $what, int $usual): bool => (int) ($row["enableSignature{$what}"] ?? $usual) === 1;
        return new WoltlabText((string) $row['signature'], $is('Html', 0), $is('BBCodes', 1), $is('Smilies', 1));
    }

    #[Override]
    protected function privacy(Closure $chose): array
    {
        return [
            $chose('protectedProfile') === '1' ? WoltlabMember::FOLLOWED : WoltlabMember::EVERYONE,
            WoltlabMember::MEMBERS,
            $chose('invisible') !== '1',
            $chose('acceptPm') !== '0' && $chose('onlyBuddyCanPm') !== '1',
        ];
    }

    #[Override]
    protected function audience(int $visible): string
    {
        // 0: everybody, 1: the member and administrators, 2: the member, 3: administrators.
        return $visible === 0 ? 'everyone' : 'staff';
    }

    #[Override]
    public function hiding(array $members): array
    {
        return array_map(static fn (): int => WoltlabMember::FOLLOWED, $this->chosen('protectedProfile', $members));
    }

    #[Override]
    public function leaders(): array
    {
        // Known from memory alone, so it is read only if it is called so.
        return $this->core->hasColumn('group_leader', 'groupID') && $this->core->hasColumn('group_leader', 'leaderUserID')
            ? array_map(static fn (array $row): array => [(int) $row['groupID'], (int) $row['leaderUserID']], $this->core->select("SELECT groupID, leaderUserID FROM {$this->core->name('group_leader')} WHERE leaderUserID > 0 ORDER BY groupID, leaderUserID"))
            : [];
    }

    #[Override]
    public function ignored(): iterable
    {
        foreach ($this->core->has('user_blacklist') && $this->core->hasColumn('user_blacklist', 'blackUserID') ? $this->core->pairs('user_blacklist', 'userID', 'blackUserID', '*') : [] as $rows) {
            yield array_map(static fn (array $row): array => ['member' => (int) $row['userID'], 'ignored' => (int) $row['blackUserID'], 'at' => (int) ($row['time'] ?? 0)], $rows);
        }
    }

    #[Override]
    public function forums(): array
    {
        $rows = $this->forum->select("SELECT b.*, s.position FROM {$this->forum->name('board')} b LEFT JOIN {$this->forum->name('board_structure')} s ON s.boardID = b.boardID ORDER BY s.position, b.boardID");
        $phrases = $this->phrases([...array_column($rows, 'title'), ...array_column($rows, 'description')]);
        $forums = [];
        foreach ($rows as $row) {
            $about = $phrases[(string) $row['description']] ?? (string) $row['description'];
            $forums[(int) $row['boardID']] = new WoltlabForum(
                id: (int) $row['boardID'],
                parent: (int) $row['parentID'],
                title: self::line($phrases[(string) $row['title']] ?? $row['title']),
                description: (int) $row['allowDescriptionHtml'] === 1 ? self::line($about) : trim($about),
                order: (int) $row['position'],
                kind: match ((int) $row['boardType']) {
                    1 => 'category',
                    2 => 'link',
                    default => 'forum',
                },
                link: trim((string) $row['externalURL']),
                isClosed: (int) $row['isClosed'] === 1,
                isHidden: (int) $row['isInvisible'] === 1,
                countsPosts: (int) $row['countUserPosts'] === 1,
                sort: (string) $row['sortField'],
            );
        }
        return $forums;
    }

    #[Override]
    public function entries(): array
    {
        $entries = [];
        foreach ($this->forum->select("SELECT * FROM {$this->forum->name('board_to_group')}") as $row) {
            foreach (WoltlabRight::cases() as $right) {
                // -1: the forum says nothing of it.
                if (isset($row[$right->value]) && (int) $row[$right->value] >= 0) {
                    $entries[(int) $row['boardID']][(int) $row['groupID']][$right->value] = (int) $row[$right->value] === 1;
                }
            }
        }
        return $entries;
    }

    #[Override]
    public function moderators(): array
    {
        $moderators = [];
        foreach ($this->forum->has('board_moderator') ? $this->forum->select("SELECT m.*, u.username FROM {$this->forum->name('board_moderator')} m LEFT JOIN {$this->core->name('user')} u ON u.userID = m.userID ORDER BY m.boardID, m.groupID, u.username") : [] as $row) {
            $moderators[(int) $row['boardID']][] = (int) $row['groupID'] > 0 ? $this->groups()[(int) $row['groupID']]->title ?? '' : (string) $row['username'];
        }
        return array_map(self::filled(...), $moderators);
    }

    #[Override]
    public function exceptions(): array
    {
        $members = [];
        foreach ($this->forum->has('board_to_user') ? $this->forum->select("SELECT e.boardID, u.username FROM {$this->forum->name('board_to_user')} e INNER JOIN {$this->core->name('user')} u ON u.userID = e.userID ORDER BY e.boardID, u.username") : [] as $row) {
            $members[(int) $row['boardID']][] = (string) $row['username'];
        }
        return $members;
    }

    #[Override]
    public function prefixes(): array
    {
        $everywhere = $this->setting('thread_default_prefixes');
        $offered = [];
        foreach ($this->forum->select("SELECT * FROM {$this->forum->name('board')} ORDER BY boardID") as $row) {
            $own = (string) ($row['prefixes'] ?? '');
            // Before version 3.1 a forum had only its own.
            $offered[(int) $row['boardID']] = match ((int) ($row['prefixMode'] ?? 2)) {
                1 => $everywhere,
                2 => $own,
                3 => "{$everywhere}\n{$own}",
                default => '',
            };
        }
        $used = $this->forum->select("SELECT DISTINCT prefix, boardID AS forum FROM {$this->forum->name('thread')} WHERE prefix <> '' ORDER BY boardID, prefix");
        return self::words($offered, $used, $this->phrases([...array_merge(...array_map(self::lines(...), array_values($offered))), ...array_column($used, 'prefix')]));
    }

    #[Override]
    public function threads(int $after): Generator
    {
        foreach ($this->forum->batches('thread', 'threadID', $after, 'COALESCE(movedThreadID, 0) = 0') as $rows) {
            $announced = [];
            foreach ($this->forum->select("SELECT threadID, boardID FROM {$this->forum->name('thread_announcement')} WHERE threadID IN (?) ORDER BY boardID", [array_map(static fn (array $row): int => (int) $row['threadID'], $rows)]) as $row) {
                $announced[(int) $row['threadID']][] = (int) $row['boardID'];
            }
            yield array_map(static fn (array $row): WoltlabThread => new WoltlabThread(
                id: (int) $row['threadID'],
                forum: (int) $row['boardID'],
                title: (string) $row['topic'],
                user: (int) $row['userID'],
                username: (string) $row['username'],
                createdAt: (int) $row['time'],
                views: (int) $row['views'],
                isSticky: (int) $row['isSticky'] === 1,
                isClosed: (int) $row['isClosed'] === 1,
                state: self::state($row),
                deletion: self::deletion($row),
                prefixes: self::filled([(string) $row['prefix']]),
                announcedIn: (int) $row['isAnnouncement'] === 1 ? $announced[(int) $row['threadID']] ?? [(int) $row['boardID']] : [],
                isDone: (int) ($row['isDone'] ?? 0) === 1,
            ), $rows);
        }
    }

    /**
     * @param array<string, scalar|null> $row of a thread or post
     * @return array{int, int, string}|null
     */
    private static function deletion(array $row): ?array
    {
        return (int) $row['isDeleted'] === 1 ? [(int) ($row['deletedByID'] ?? 0), (int) $row['deleteTime'], self::line($row['deleteReason'] ?? '')] : null;
    }

    #[Override]
    public function tags(): Generator
    {
        // Since version 3.1.
        $type = $this->core->has('tag_taggable') ? (int) $this->core->scalar("SELECT taggableID FROM {$this->core->name('tag_taggable')} WHERE name = 'com.woltlab.wbb.thread' ORDER BY packageID") : 0;
        yield from $type === 0 || $this->tagNames() === [] ? [] : $this->tagsIn("taggableID = {$type}");
    }

    /** What a file is of was called otherwise before version 3.1. */
    private function owner(): string
    {
        return $this->core->hasColumn('attachment', 'containerType') ? 'container' : 'message';
    }

    #[Override]
    public function files(int $after): Generator
    {
        $of = $this->owner();
        foreach ($this->core->has('attachment') ? $this->core->batches('attachment', 'attachmentID', $after, "{$of}Type IN ('post', 'pm') AND {$of}ID > 0", size: 200) : [] as $rows) {
            yield array_map(static fn (array $row): WoltlabFile => new WoltlabFile(
                id: (int) $row['attachmentID'],
                ofPost: (string) $row["{$of}Type"] === 'post',
                owner: (int) $row["{$of}ID"],
                user: (int) $row['userID'],
                name: (string) $row['attachmentName'],
                createdAt: (int) $row['uploadTime'],
                downloads: (int) $row['downloads'],
                places: ["attachments/attachment-{$row['attachmentID']}"],
            ), $rows);
        }
    }

    #[Override]
    public function filesOf(bool $ofPosts, array $ids): array
    {
        $of = $this->owner();
        return $ids === [] || !$this->core->has('attachment') ? [] : self::byOwner($this->core->select("SELECT {$of}ID AS owner, attachmentID AS file FROM {$this->core->name('attachment')} WHERE {$of}Type = ? AND {$of}ID IN (?)", [$ofPosts ? 'post' : 'pm', $ids]));
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function written(array $row): WoltlabText
    {
        return new WoltlabText((string) $row['message'], (int) ($row['enableHtml'] ?? 0) === 1, (int) ($row['enableBBCodes'] ?? 1) === 1, (int) ($row['enableSmilies'] ?? 1) === 1);
    }

    #[Override]
    public function posts(int $after): Generator
    {
        foreach ($this->forum->batches('post', 'postID', $after) as $rows) {
            $topics = $this->topics($rows);
            yield array_map(static fn (array $row): WoltlabPost => new WoltlabPost(
                id: (int) $row['postID'],
                thread: (int) $row['threadID'],
                user: (int) $row['userID'],
                username: (string) $row['username'],
                createdAt: (int) $row['time'],
                text: self::written($row),
                title: self::title((string) $row['subject'], $topics[(int) $row['threadID']] ?? ''),
                state: self::state($row),
                deletion: self::deletion($row),
                edit: (int) $row['lastEditTime'] > 0 ? [max(1, (int) $row['editCount']), (int) $row['editorID'], (int) $row['lastEditTime']] : null,
                ip: (string) $row['ipAddress'],
            ), $rows);
        }
    }

    #[Override]
    public function polls(bool $first): Generator
    {
        yield from $this->pollsIn($first, "messageType = 'post'", ['messageID', 'pollOptionID', 'pollOption'], static fn (array $row, int $thread, array $options, array $votes): WoltlabPoll => new WoltlabPoll(
            thread: $thread,
            question: (string) $row['question'],
            options: $options,
            votes: $votes,
            maxChoices: max(1, (int) $row['choiceCount']),
            createdAt: (int) $row['time'],
            closesAt: (int) $row['endTime'],
            canChange: (int) $row['votesNotChangeable'] === 0,
        ));
    }

    #[Override]
    public function conversations(Closure $done): Generator
    {
        if (!$this->core->has('pm') || !$this->core->has('pm_to_user')) {
            return;
        }
        foreach ($this->core->batches('pm', 'pmID', 0, 'isDraft = 0 AND parentPmID IN (0, pmID)', size: 500) as $rows) {
            $heads = array_map(static fn (array $row): int => (int) $row['pmID'], $rows);
            yield $this->exchanges([...$rows, ...$this->core->select("SELECT * FROM {$this->core->name('pm')} WHERE isDraft = 0 AND parentPmID <> pmID AND parentPmID IN (?)", [$heads])], $done);
        }
        // Answers to one that is gone.
        for ($last = 0; true; $last = max($gone)) {
            $gone = $this->core->ints("SELECT DISTINCT p.parentPmID FROM {$this->core->name('pm')} p WHERE p.isDraft = 0 AND p.parentPmID > ? AND NOT EXISTS (SELECT 1 FROM {$this->core->name('pm')} h WHERE h.pmID = p.parentPmID) ORDER BY p.parentPmID LIMIT 500", [$last]);
            if ($gone === []) {
                return;
            }
            yield $this->exchanges($this->core->select("SELECT * FROM {$this->core->name('pm')} WHERE isDraft = 0 AND parentPmID IN (?)", [$gone]), $done);
        }
    }

    /**
     * Messages and all answers to them, as conversations: one for each circle of people they went to.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param Closure(list<int>): array<int, int> $done
     * @return list<WoltlabConversation>
     */
    private function exchanges(array $rows, Closure $done): array
    {
        usort($rows, static fn (array $a, array $b): int => [(int) $a['time'], (int) $a['pmID']] <=> [(int) $b['time'], (int) $b['pmID']]);
        $copies = [];
        $folders = [];
        foreach (array_chunk(array_map(static fn (array $row): int => (int) $row['pmID'], $rows), 500) as $ids) {
            foreach ($this->core->select("SELECT * FROM {$this->core->name('pm_to_user')} WHERE pmID IN (?) AND recipientID > 0 ORDER BY recipientID", [$ids]) as $row) {
                $copies[(int) $row['pmID']][] = $row;
                $folders[(int) $row['folderID']] = true;
            }
        }
        unset($folders[0]);
        $names = $folders !== [] && $this->core->has('pm_folder') ? self::byNumber($this->core->select("SELECT folderID, folderName FROM {$this->core->name('pm_folder')} WHERE folderID IN (?)", [array_keys($folders)]), 'folderID', 'folderName') : [];
        $circles = [];
        foreach ($rows as $row) {
            $id = (int) $row['pmID'];
            $people = [(int) $row['userID']];
            $unseen = [];
            foreach ($copies[$id] ?? [] as $copy) {
                (int) $copy['isBlindCopy'] === 1 ? $unseen[] = (int) $copy['recipientID'] : $people[] = (int) $copy['recipientID'];
            }
            $people = array_unique($people);
            sort($people);
            $circles[((int) $row['parentPmID'] ?: $id) . ':' . implode(',', $people) . ':' . implode(',', $unseen)][] = $row;
        }
        $here = $done(array_map(static fn (array $of): int => (int) $of[0]['pmID'], array_values($circles)));
        $exchanges = [];
        foreach ($circles as $of) {
            if (isset($here[(int) $of[0]['pmID']])) {
                continue;
            }
            $messages = array_map(static fn (array $row): WoltlabPost => new WoltlabPost(id: (int) $row['pmID'], thread: 0, user: (int) $row['userID'], username: (string) $row['username'], createdAt: (int) $row['time'], text: self::written($row)), $of);
            $exchanges[] = self::exchange(
                self::line($of[0]['subject']),
                $messages,
                array_map(static fn (array $sent): array => array_map(static fn (array $copy): array => [
                    'member' => (int) $copy['recipientID'], 'isBlind' => (int) $copy['isBlindCopy'] === 1, 'isRead' => (int) $copy['isViewed'] > 0,
                    // 1: in the bin, 2: gone for good.
                    'isGone' => (int) $copy['isDeleted'] > 0, 'folder' => self::line($names[(int) $copy['folderID']] ?? ''),
                ], $sent), array_intersect_key($copies, array_flip(array_map(static fn (WoltlabPost $message): int => $message->id, $messages)))),
                array_column(array_map(static fn (array $row): array => [(int) $row['pmID'], (int) ($row['saveInOutbox'] ?? 1) === 1], $of), 1, 0),
            );
        }
        return $exchanges;
    }

    #[Override]
    public function comments(int $after): Generator
    {
        foreach ($this->core->has('user_guestbook') ? $this->core->batches('user_guestbook', 'entryID', $after) : [] as $rows) {
            yield array_map(static fn (array $row): array => ['id' => (int) $row['entryID'], 'profile' => (int) $row['ownerID'], 'user' => (int) $row['userID'], 'username' => (string) $row['username'], 'text' => self::written($row), 'at' => (int) $row['time']], $rows);
        }
    }

    #[Override]
    public function watches(): Generator
    {
        foreach (['thread', 'board'] as $what) {
            foreach ($this->forum->has("{$what}_subscription") ? $this->forum->pairs("{$what}_subscription", 'userID', "{$what}ID", '*') : [] as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['userID'], 'thread' => (int) ($row['threadID'] ?? 0), 'forum' => (int) ($row['boardID'] ?? 0), 'email' => (int) ($row['enableNotification'] ?? 0) === 1, 'ignores' => false,
                ], $rows);
            }
        }
    }

    #[Override]
    public function leftBehind(): array
    {
        return [
            'friends of members, left behind' => $this->many($this->core, 'user_whitelist'),
            'answers of members to what others wrote on their profile, left behind' => $this->many($this->core, 'user_guestbook', 'commentTime > 0'),
            'stars threads were given, left behind' => $this->many($this->forum, 'thread_rating', 'userID > 0'),
            'private messages never sent, left behind' => $this->many($this->core, 'pm', 'isDraft = 1'),
            'ranks members had by their points, left behind' => $this->many($this->core, 'user_rank'),
            'warnings, left behind' => $this->many($this->core, 'user_infraction_warning_to_user'),
            'blog articles, left behind' => $this->many($this->core, 'user_blog'),
        ];
    }
}
