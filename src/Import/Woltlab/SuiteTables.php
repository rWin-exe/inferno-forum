<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Generator;
use Inferno\Import\SerializedArray;
use Inferno\Support\Value;
use Override;

/**
 * A forum since version 4 of Burning Board, which goes on as WoltLab Suite
 * Forum. Files, polls, labels and much else are kept for all applications
 * together there, told apart by a type that has a number of its own in every
 * installation.
 */
final class SuiteTables extends FrameworkTables
{
    private const string BOARD = 'com.woltlab.wbb.board';
    private const string THREAD = 'com.woltlab.wbb.thread';
    private const string POST = 'com.woltlab.wbb.post';
    private const string MESSAGE = 'com.woltlab.wcf.conversation.message';

    /** Pages every installation has, whose texts are the administrators' own. */
    private const array PAGES = ['com.woltlab.wcf.LegalNotice', 'com.woltlab.wcf.PrivacyPolicy'];

    /** @var array<string, int> */
    private array $types = [];
    private ?bool $isSuite = null;

    #[Override]
    public function software(): string
    {
        $version = $this->version('com.woltlab.wbb');
        return ($this->isSuite() ? 'WoltLab Suite Forum' : 'Burning Board') . ($version !== '' ? " {$version}" : '');
    }

    /** Whether it writes HTML; version 4 of Burning Board still wrote BBCode. */
    private function isSuite(): bool
    {
        return $this->isSuite ??= version_compare($this->version('com.woltlab.wcf'), '3', '>=');
    }

    /** The number of a type of things here; 0 when there is none. */
    private function type(string $definition, string $name): int
    {
        return $this->types["{$definition}/{$name}"] ??= (int) $this->core->scalar(
            "SELECT t.objectTypeID FROM {$this->core->name('object_type')} t INNER JOIN {$this->core->name('object_type_definition')} d ON d.definitionID = t.definitionID WHERE d.definitionName = ? AND t.objectType = ?",
            ["com.woltlab.wcf.{$definition}", $name],
        );
    }

    #[Override]
    public function address(): string
    {
        $row = $this->core->has('application') ? $this->core->first("SELECT a.domainName, a.domainPath FROM {$this->core->name('application')} a INNER JOIN {$this->core->name('package')} p ON p.packageID = a.packageID WHERE p.package = 'com.woltlab.wbb'") : null;
        return $row === null || (string) $row['domainName'] === '' ? '' : rtrim("https://{$row['domainName']}{$row['domainPath']}", '/');
    }

    #[Override]
    protected function groupTable(): string
    {
        return 'user_group';
    }

    #[Override]
    protected function membershipTable(): string
    {
        return 'user_to_group';
    }

    #[Override]
    protected function profileOption(): string
    {
        return 'user.profile.canViewUserProfile';
    }

    #[Override]
    protected function password(array $row): string
    {
        return (string) $row['password'];
    }

    #[Override]
    protected function pictures(array $rows): array
    {
        $files = $this->stored(array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['avatarFileID'] ?? 0), $rows))));
        $numbers = array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['avatarID'] ?? 0), $rows)));
        $places = [];
        foreach ($numbers !== [] && $this->core->has('user_avatar') ? $this->core->select("SELECT avatarID, userID, fileHash, avatarExtension FROM {$this->core->name('user_avatar')} WHERE avatarID IN (?)", [$numbers]) : [] as $row) {
            $places[(int) $row['userID']] = ['images/avatars/' . substr((string) $row['fileHash'], 0, 2) . "/{$row['avatarID']}-{$row['fileHash']}.{$row['avatarExtension']}"];
        }
        foreach ($rows as $row) {
            $file = $files[(int) ($row['avatarFileID'] ?? 0)] ?? null;
            if ($file !== null) {
                $places[(int) $row['userID']] = [$file[1]];
            }
        }
        return $places;
    }

    /**
     * Files of any kind, which since version 6.1 have a table of their own.
     *
     * @param list<int> $numbers
     * @return array<int, array{string, string}> their names, and where they lie
     */
    private function stored(array $numbers): array
    {
        $files = [];
        foreach ($numbers !== [] && $this->core->has('file') ? $this->core->select("SELECT fileID, filename, fileHash, fileExtension FROM {$this->core->name('file')} WHERE fileID IN (?)", [$numbers]) : [] as $row) {
            [$hash, $kind] = [(string) $row['fileHash'], (string) $row['fileExtension']];
            // What browsers do not show by themselves lies where they cannot reach it.
            $files[(int) $row['fileID']] = [(string) $row['filename'], '_data/' . ($kind === 'bin' ? 'private' : 'public') . '/files/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . "/{$row['fileID']}-{$hash}.{$kind}"];
        }
        return $files;
    }

    /**
     * A text that says whether it is HTML.
     *
     * @param array<string, scalar|null> $row
     * @param string $prefix before the names of the columns
     */
    private function written(array $row, string $prefix = 'enable'): WoltlabText
    {
        $text = (string) $row[$prefix === 'enable' ? 'message' : 'signature'];
        $isHtml = (int) ($row["{$prefix}Html"] ?? $row["{$prefix}EnableHtml"] ?? 0) === 1;
        $is = static fn (string $what): bool => (int) ($row["{$prefix}{$what}"] ?? $row["{$prefix}Enable{$what}"] ?? 1) === 1;
        // One WoltLab Suite never came to rewrite is still BBCode.
        return $isHtml && $this->isSuite() ? WoltlabText::edited($text) : new WoltlabText($text, $isHtml, $is('BBCodes'), $is('Smilies'));
    }

    #[Override]
    public function guessed(string $text): WoltlabText
    {
        return $this->isSuite() && preg_match('~</?[a-z][^<>]*>~i', $text) === 1 ? WoltlabText::edited($text) : new WoltlabText($text);
    }

    #[Override]
    protected function signature(array $row): WoltlabText
    {
        return $this->written($row, 'signature');
    }

    #[Override]
    protected function privacy(Closure $chose): array
    {
        return [
            (int) $chose('canViewProfile'),
            (int) ($chose('canWriteProfileComments') ?? WoltlabMember::MEMBERS),
            (int) $chose('canViewOnlineStatus') <= WoltlabMember::MEMBERS,
            // 0: members, 1: those they follow, 2: nobody.
            (int) $chose('canSendConversation') === 0,
        ];
    }

    #[Override]
    protected function audience(int $visible): string
    {
        // 1: the member, 2: administrators, 4: members, 8: guests.
        return ($visible & 8) !== 0 ? 'everyone' : (($visible & 4) !== 0 ? 'members' : 'staff');
    }

    #[Override]
    public function hiding(array $members): array
    {
        return $this->chosen('canViewProfile', $members);
    }

    #[Override]
    public function leaders(): array
    {
        return $this->core->has('user_group_leader') && $this->core->hasColumn('user_group_leader', 'leaderID')
            ? array_map(static fn (array $row): array => [(int) $row['groupID'], (int) $row['leaderID']], $this->core->select("SELECT groupID, leaderID FROM {$this->core->name('user_group_leader')} ORDER BY groupID, leaderID"))
            : [];
    }

    #[Override]
    public function ignored(): iterable
    {
        foreach ($this->core->has('user_ignore') ? $this->core->pairs('user_ignore', 'userID', 'ignoreUserID', 'userID, ignoreUserID, time') : [] as $rows) {
            yield array_map(static fn (array $row): array => ['member' => (int) $row['userID'], 'ignored' => (int) $row['ignoreUserID'], 'at' => (int) $row['time']], $rows);
        }
    }

    #[Override]
    public function followed(): iterable
    {
        foreach ($this->core->has('user_follow') ? $this->core->pairs('user_follow', 'userID', 'followUserID', 'userID, followUserID, time') : [] as $rows) {
            yield array_map(static fn (array $row): array => ['member' => (int) $row['userID'], 'followed' => (int) $row['followUserID'], 'at' => (int) $row['time']], $rows);
        }
    }

    #[Override]
    public function accounts(): iterable
    {
        foreach ($this->core->batches('user', 'userID', 0, "authData <> ''") as $rows) {
            yield array_map(static function (array $row): array {
                [$service, $subject] = [...explode(':', (string) $row['authData'], 2), ''];
                return ['member' => (int) $row['userID'], 'service' => ucfirst($service), 'subject' => $subject, 'at' => (int) $row['registrationDate']];
            }, $rows);
        }
    }

    #[Override]
    public function forums(): array
    {
        $rows = $this->forum->select("SELECT * FROM {$this->forum->name('board')} ORDER BY position, boardID");
        $phrases = $this->phrases([...array_column($rows, 'title'), ...array_column($rows, 'description')]);
        $forums = [];
        foreach ($rows as $row) {
            [$title, $about] = [$phrases[(string) $row['title']] ?? (string) $row['title'], $phrases[(string) $row['description']] ?? (string) $row['description']];
            $forums[(int) $row['boardID']] = new WoltlabForum(
                id: (int) $row['boardID'],
                parent: (int) $row['parentID'],
                title: self::line($title),
                description: (int) $row['descriptionUseHtml'] === 1 ? self::line($about) : trim($about),
                order: (int) $row['position'],
                kind: match ((int) $row['boardType']) {
                    1 => 'category',
                    2 => 'link',
                    default => 'forum',
                },
                link: trim((string) $row['externalURL']),
                isClosed: (int) $row['isClosed'] === 1,
                isHidden: (int) $row['isInvisible'] === 1,
                isPrivate: (int) ($row['isPrivate'] ?? 0) === 1,
                takesAnswers: (int) ($row['enableBestAnswer'] ?? 0) > 0,
                countsPosts: (int) $row['countUserPosts'] === 1,
                sort: (string) $row['sortField'],
            );
        }
        return $forums;
    }

    /**
     * What forums say of groups, or of single members.
     *
     * @param 'group'|'user' $whom
     * @return list<array<string, scalar|null>>
     */
    private function said(string $whom): array
    {
        return $this->core->select(
            "SELECT e.objectID, e.{$whom}ID AS whom, o.optionName, e.optionValue FROM {$this->core->name("acl_option_to_{$whom}")} e INNER JOIN {$this->core->name('acl_option')} o ON o.optionID = e.optionID WHERE o.objectTypeID = ? ORDER BY e.objectID, e.{$whom}ID, o.optionName",
            [$this->type('acl', self::BOARD)],
        );
    }

    #[Override]
    public function entries(): array
    {
        $entries = [];
        foreach ($this->said('group') as $row) {
            if (WoltlabRight::tryFrom((string) $row['optionName']) !== null) {
                $entries[(int) $row['objectID']][(int) $row['whom']][(string) $row['optionName']] = (int) $row['optionValue'] === 1;
            }
        }
        return $entries;
    }

    #[Override]
    public function moderators(): array
    {
        $members = array_filter($this->said('user'), self::moderates(...));
        $names = $this->namesOf(array_map(static fn (array $row): int => (int) $row['whom'], $members));
        $moderators = [];
        foreach (array_filter($this->said('group'), self::moderates(...)) as $row) {
            $moderators[(int) $row['objectID']][] = $this->groups()[(int) $row['whom']]->title ?? '';
        }
        foreach ($members as $row) {
            $moderators[(int) $row['objectID']][] = $names[(int) $row['whom']] ?? '';
        }
        return array_map(static fn (array $who): array => self::filled(array_values(array_unique($who))), $moderators);
    }

    /**
     * @param array<string, scalar|null> $row of what a forum says
     */
    private static function moderates(array $row): bool
    {
        return (int) $row['optionValue'] === 1 && in_array((string) $row['optionName'], self::MODERATES, true);
    }

    #[Override]
    public function exceptions(): array
    {
        $rows = array_filter($this->said('user'), static fn (array $row): bool => !in_array((string) $row['optionName'], self::MODERATES, true));
        $names = $this->namesOf(array_map(static fn (array $row): int => (int) $row['whom'], $rows));
        $members = [];
        foreach ($rows as $row) {
            $members[(int) $row['objectID']][] = $names[(int) $row['whom']] ?? '';
        }
        return array_map(static fn (array $who): array => self::filled(array_values(array_unique($who))), $members);
    }

    /**
     * @param array<int> $members
     * @return array<int, string>
     */
    private function namesOf(array $members): array
    {
        return $members === [] ? [] : self::byNumber($this->core->select("SELECT userID, username FROM {$this->core->name('user')} WHERE userID IN (?)", [array_values(array_unique($members))]), 'userID', 'username');
    }

    /** @return array<int, list<int>> group of labels => forums it is offered in */
    private function offered(string $condition = '1 = 1'): array
    {
        $forums = [];
        foreach ($this->core->has('label_group_to_object') ? $this->core->select(
            "SELECT o.groupID, o.objectID FROM {$this->core->name('label_group_to_object')} o INNER JOIN {$this->core->name('label_group')} g ON g.groupID = o.groupID WHERE o.objectTypeID = ? AND {$condition} ORDER BY o.groupID, o.objectID",
            [$this->type('label.objectType', self::BOARD)],
        ) : [] as $row) {
            $forums[(int) $row['groupID']][] = (int) $row['objectID'];
        }
        return $forums;
    }

    #[Override]
    public function prefixes(): array
    {
        $rows = $this->core->has('label') ? $this->core->select("SELECT * FROM {$this->core->name('label')} ORDER BY groupID, labelID") : [];
        usort($rows, static fn (array $a, array $b): int => [(int) $a['groupID'], (int) ($a['showOrder'] ?? 0), (int) $a['labelID']] <=> [(int) $b['groupID'], (int) ($b['showOrder'] ?? 0), (int) $b['labelID']]);
        $phrases = $this->phrases(array_column($rows, 'label'));
        $offered = $this->offered();
        $used = [];
        foreach ($rows === [] ? [] : $this->core->select(
            "SELECT DISTINCT l.labelID, t.boardID FROM {$this->core->name('label_object')} l INNER JOIN {$this->forum->name('thread')} t ON t.threadID = l.objectID WHERE l.objectTypeID = ? ORDER BY l.labelID, t.boardID",
            [$this->type('label.object', self::THREAD)],
        ) as $row) {
            $used[(int) $row['labelID']][] = (int) $row['boardID'];
        }
        return array_map(static fn (array $row): WoltlabPrefix => new WoltlabPrefix(
            "label-{$row['labelID']}",
            self::line($phrases[(string) $row['label']] ?? $row['label']),
            (string) $row['cssClassName'],
            array_values(array_unique([...$offered[(int) $row['groupID']] ?? [], ...$used[(int) $row['labelID']] ?? []])),
        ), $rows);
    }

    #[Override]
    public function needingPrefix(): array
    {
        return array_values(array_unique(array_merge(...array_values($this->offered('g.forceSelection = 1')))));
    }

    /** Whether there are forms whoever starts a thread fills in, as far as anybody outside knows how they are kept. */
    private function hasForms(): bool
    {
        return array_all(['optionTitle', 'showOrder'], fn (string $column): bool => $this->forum->hasColumn('thread_form_option', $column))
            && array_all(['optionID', 'postID', 'optionValue'], fn (string $column): bool => $this->forum->hasColumn('thread_form_option_value', $column));
    }

    #[Override]
    public function questions(): array
    {
        if (!$this->hasForms()) {
            return [];
        }
        $forums = [];
        foreach ($this->forum->select("SELECT DISTINCT v.optionID, t.boardID FROM {$this->forum->name('thread_form_option_value')} v INNER JOIN {$this->forum->name('post')} p ON p.postID = v.postID INNER JOIN {$this->forum->name('thread')} t ON t.threadID = p.threadID ORDER BY v.optionID, t.boardID") as $row) {
            $forums[(int) $row['optionID']][] = (int) $row['boardID'];
        }
        $rows = array_values(array_filter($this->forum->select("SELECT optionID, optionTitle FROM {$this->forum->name('thread_form_option')} ORDER BY showOrder, optionID"), static fn (array $row): bool => isset($forums[(int) $row['optionID']])));
        $phrases = $this->phrases(array_column($rows, 'optionTitle'));
        return array_map(static fn (array $row): array => ['id' => (int) $row['optionID'], 'title' => self::line($phrases[(string) $row['optionTitle']] ?? $row['optionTitle']), 'forums' => $forums[(int) $row['optionID']] ?? []], $rows);
    }

    #[Override]
    public function answered(array $threads): array
    {
        $answers = [];
        foreach ($threads !== [] && $this->hasForms() ? $this->forum->select(
            "SELECT p.threadID, v.optionID, v.optionValue FROM {$this->forum->name('thread_form_option_value')} v INNER JOIN {$this->forum->name('post')} p ON p.postID = v.postID WHERE p.threadID IN (?)",
            [$threads],
        ) : [] as $row) {
            $answers[(int) $row['threadID']][(int) $row['optionID']] = self::line($row['optionValue']);
        }
        return array_map(static fn (array $of): array => array_filter($of, static fn (string $answer): bool => $answer !== ''), $answers);
    }

    #[Override]
    public function threads(int $after): Generator
    {
        foreach ($this->forum->batches('thread', 'threadID', $after, 'COALESCE(movedThreadID, 0) = 0' . ($this->waits() !== '' ? " AND NOT ({$this->waits()})" : '')) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['threadID'], $rows);
            $announced = [];
            foreach ($this->forum->select("SELECT threadID, boardID FROM {$this->forum->name('thread_announcement')} WHERE threadID IN (?) ORDER BY boardID", [$ids]) as $row) {
                $announced[(int) $row['threadID']][] = (int) $row['boardID'];
            }
            $labels = [];
            foreach ($this->core->has('label_object') ? $this->core->select("SELECT objectID, labelID FROM {$this->core->name('label_object')} WHERE objectTypeID = ? AND objectID IN (?) ORDER BY labelID", [$this->type('label.object', self::THREAD), $ids]) : [] as $row) {
                $labels[(int) $row['objectID']][] = "label-{$row['labelID']}";
            }
            $deletions = $this->deletions(self::THREAD, 'threadID', $rows);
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
                deletion: $deletions[(int) $row['threadID']] ?? null,
                prefixes: $labels[(int) $row['threadID']] ?? [],
                announcedIn: (int) $row['isAnnouncement'] === 1 ? $announced[(int) $row['threadID']] ?? [(int) $row['boardID']] : [],
                isDone: (int) $row['isDone'] === 1,
            ), $rows);
        }
    }

    /** What is true of threads that are to appear by themselves later, which was not possible before version 4.1. */
    private function waits(): string
    {
        return $this->forum->hasColumn('thread', 'enableTime') ? "isDisabled = 1 AND isDeleted = 0 AND enableTime > {$this->now}" : '';
    }

    #[Override]
    public function scheduled(): Generator
    {
        foreach ($this->waits() !== '' ? $this->forum->batches('thread', 'threadID', 0, $this->waits(), size: 100) : [] as $rows) {
            $first = [];
            foreach ($this->forum->select("SELECT * FROM {$this->forum->name('post')} WHERE threadID IN (?) ORDER BY postID", [array_map(static fn (array $row): int => (int) $row['threadID'], $rows)]) as $row) {
                $first[(int) $row['threadID']] ??= $row;
            }
            $batch = [];
            foreach ($rows as $row) {
                $post = $first[(int) $row['threadID']] ?? null;
                if ($post !== null) {
                    $batch[] = ['forum' => (int) $row['boardID'], 'title' => (string) $row['topic'], 'post' => $this->post($post), 'at' => (int) $row['enableTime']];
                }
            }
            yield $batch;
        }
    }

    /**
     * Who deleted something, when and why.
     *
     * @param list<array<string, scalar|null>> $rows of threads or posts
     * @return array<int, array{int, int, string}>
     */
    private function deletions(string $type, string $number, array $rows): array
    {
        $deletions = [];
        foreach ($rows as $row) {
            if ((int) $row['isDeleted'] === 1) {
                $deletions[(int) $row[$number]] = [0, (int) $row['deleteTime'], ''];
            }
        }
        foreach ($deletions !== [] && $this->core->has('modification_log') ? $this->core->select(
            "SELECT objectID, userID, time, additionalData FROM {$this->core->name('modification_log')} WHERE objectTypeID = ? AND action = 'trash' AND objectID IN (?) ORDER BY logID",
            [$this->type('modifiableContent', $type), array_keys($deletions)],
        ) : [] as $row) {
            $deletions[(int) $row['objectID']] = [(int) $row['userID'], (int) $row['time'], self::line(Value::string(SerializedArray::recoded((string) $row['additionalData'])['reason'] ?? ''))];
        }
        return $deletions;
    }

    #[Override]
    public function solutions(): Generator
    {
        foreach ($this->forum->hasColumn('thread', 'bestAnswerPostID') ? $this->forum->batches('thread', 'threadID', 0, 'bestAnswerPostID > 0', columns: 'threadID, bestAnswerPostID') : [] as $rows) {
            yield array_map(static fn (array $row): array => [(int) $row['threadID'], (int) $row['bestAnswerPostID']], $rows);
        }
    }

    #[Override]
    public function tags(): Generator
    {
        yield from $this->tagNames() === [] ? [] : $this->tagsIn("objectTypeID = {$this->type('tagging.taggableObject', self::THREAD)}");
    }

    #[Override]
    public function files(int $after): Generator
    {
        $posts = $this->type('attachment.objectType', self::POST);
        foreach ($this->core->batches('attachment', 'attachmentID', $after, "objectTypeID IN ({$posts}, {$this->type('attachment.objectType', self::MESSAGE)}) AND objectID > 0", size: 200) as $rows) {
            $files = $this->stored(array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['fileID'] ?? 0), $rows))));
            yield array_map(static function (array $row) use ($posts, $files): WoltlabFile {
                $file = $files[(int) ($row['fileID'] ?? 0)] ?? null;
                $place = 'attachments/' . substr((string) $row['fileHash'], 0, 2) . "/{$row['attachmentID']}-{$row['fileHash']}";
                return new WoltlabFile(
                    id: (int) $row['attachmentID'],
                    ofPost: (int) $row['objectTypeID'] === $posts,
                    owner: (int) $row['objectID'],
                    user: (int) $row['userID'],
                    name: $file[0] ?? (string) $row['filename'],
                    createdAt: (int) $row['uploadTime'],
                    downloads: (int) $row['downloads'],
                    places: $file !== null ? [$file[1]] : ["{$place}.bin", $place],
                );
            }, $rows);
        }
    }

    #[Override]
    public function filesOf(bool $ofPosts, array $ids): array
    {
        return $ids === [] ? [] : self::byOwner($this->core->select("SELECT objectID AS owner, attachmentID AS file FROM {$this->core->name('attachment')} WHERE objectTypeID = ? AND objectID IN (?)", [$this->type('attachment.objectType', $ofPosts ? self::POST : self::MESSAGE), $ids]));
    }

    #[Override]
    public function posts(int $after): Generator
    {
        foreach ($this->forum->batches('post', 'postID', $after) as $rows) {
            $deletions = $this->deletions(self::POST, 'postID', $rows);
            $topics = $this->topics($rows);
            yield array_map(fn (array $row): WoltlabPost => $this->post($row, $topics[(int) $row['threadID']] ?? '', $deletions[(int) $row['postID']] ?? null), $rows);
        }
    }

    /**
     * @param array<string, scalar|null> $row
     * @param array{int, int, string}|null $deletion
     */
    private function post(array $row, string $topic = '', ?array $deletion = null): WoltlabPost
    {
        return new WoltlabPost(
            id: (int) $row['postID'],
            thread: (int) $row['threadID'],
            user: (int) $row['userID'],
            username: (string) $row['username'],
            createdAt: (int) $row['time'],
            text: $this->written($row),
            title: $topic !== '' ? self::title((string) $row['subject'], $topic) : '',
            state: self::state($row),
            deletion: $deletion,
            edit: (int) $row['lastEditTime'] > 0 ? [max(1, (int) $row['editCount']), (int) $row['editorID'], (int) $row['lastEditTime']] : null,
            ip: (string) $row['ipAddress'],
        );
    }

    #[Override]
    public function versions(): Generator
    {
        foreach ($this->core->has('edit_history_entry') ? $this->core->batches('edit_history_entry', 'entryID', 0, "objectTypeID = {$this->type('edit.historySavingObject', self::POST)}", size: 250) : [] as $rows) {
            yield array_map(fn (array $row): array => [
                'id' => (int) $row['entryID'], 'post' => (int) $row['objectID'], 'text' => $this->guessed((string) $row['message']), 'user' => (int) $row['userID'], 'username' => (string) $row['username'],
                'since' => (int) $row['time'], 'until' => (int) $row['obsoletedAt'],
            ], $rows);
        }
    }

    #[Override]
    public function polls(bool $first): Generator
    {
        yield from $this->pollsIn($first, "objectTypeID = {$this->type('poll', self::POST)}", ['objectID', 'optionID', 'optionValue'], static fn (array $row, int $thread, array $options, array $votes): WoltlabPoll => new WoltlabPoll(
            thread: $thread,
            question: (string) $row['question'],
            options: $options,
            votes: $votes,
            maxChoices: max(1, (int) $row['maxVotes']),
            createdAt: (int) $row['time'],
            closesAt: (int) $row['endTime'],
            canChange: (int) $row['isChangeable'] === 1,
            showsAfterVote: (int) $row['resultsRequireVote'] === 1,
        ));
    }

    #[Override]
    public function kinds(): array
    {
        $rows = $this->core->has('reaction_type') ? $this->core->select("SELECT reactionTypeID, title, iconFile FROM {$this->core->name('reaction_type')} ORDER BY showOrder, reactionTypeID") : [];
        $phrases = $this->phrases(array_column($rows, 'title'));
        $kinds = [];
        foreach ($rows as $row) {
            $kinds[(int) $row['reactionTypeID']] = ['title' => self::line($phrases[(string) $row['title']] ?? $row['title']), 'picture' => strtolower(pathinfo((string) $row['iconFile'], PATHINFO_FILENAME))];
        }
        return $kinds;
    }

    #[Override]
    public function reactions(): Generator
    {
        $isLike = !$this->core->hasColumn('like', 'reactionTypeID');
        foreach ($this->core->has('like') ? $this->core->batches('like', 'likeID', 0, "objectTypeID = {$this->type('like.likeableObject', 'com.woltlab.wbb.likeablePost')}", size: 1000) : [] as $rows) {
            yield array_map(static fn (array $row): array => ['post' => (int) $row['objectID'], 'user' => (int) $row['userID'], 'kind' => $isLike ? (int) $row['likeValue'] : (int) $row['reactionTypeID'], 'at' => (int) $row['time']], $rows);
        }
    }

    #[Override]
    public function conversations(Closure $done): Generator
    {
        foreach ($this->core->has('conversation') ? $this->core->batches('conversation', 'conversationID', 0, 'isDraft = 0', size: 100) : [] as $rows) {
            $here = $done(array_map(static fn (array $row): int => (int) $row['conversationID'], $rows));
            $rows = array_values(array_filter($rows, static fn (array $row): bool => !isset($here[(int) $row['conversationID']])));
            if ($rows === []) {
                continue;
            }
            $ids = array_map(static fn (array $row): int => (int) $row['conversationID'], $rows);
            [$messages, $people, $folders] = [[], [], []];
            foreach ($this->core->select("SELECT * FROM {$this->core->name('conversation_message')} WHERE conversationID IN (?) ORDER BY time, messageID", [$ids]) as $row) {
                $messages[(int) $row['conversationID']][] = new WoltlabPost(
                    id: (int) $row['messageID'],
                    thread: 0,
                    user: (int) $row['userID'],
                    username: (string) $row['username'],
                    createdAt: (int) $row['time'],
                    text: $this->written($row),
                    ip: (string) ($row['ipAddress'] ?? ''),
                );
            }
            foreach ($this->core->select("SELECT * FROM {$this->core->name('conversation_to_user')} WHERE conversationID IN (?) AND participantID > 0", [$ids]) as $row) {
                $people[(int) $row['conversationID']][] = $row;
            }
            foreach ($this->core->has('conversation_label_to_object') ? $this->core->select("SELECT o.conversationID, l.userID, l.label FROM {$this->core->name('conversation_label_to_object')} o INNER JOIN {$this->core->name('conversation_label')} l ON l.labelID = o.labelID WHERE o.conversationID IN (?) ORDER BY l.labelID DESC", [$ids]) : [] as $row) {
                $folders[(int) $row['conversationID']][(int) $row['userID']] = self::line($row['label']);
            }
            yield array_values(array_filter(array_map(static function (array $row) use ($messages, $people, $folders): ?WoltlabConversation {
                $id = (int) $row['conversationID'];
                $said = $messages[$id] ?? [];
                [$in, $aside] = self::taking($people[$id] ?? [], $said);
                return $said === [] || ($in === [] && $aside === []) ? null : new WoltlabConversation($id, self::line($row['subject']), $in, $said, $aside, $folders[$id] ?? [], (int) $row['isClosed'] === 0);
            }, $rows)));
        }
    }

    /**
     * Who takes part in a conversation, and who has to have a copy of their
     * own: whoever came later read nothing from before, whoever left nothing
     * after, and of some the others did not know until they wrote something.
     *
     * @param list<array<string, scalar|null>> $rows
     * @param list<WoltlabPost> $messages
     * @return array{array<int, array{read: bool, left: bool}>, array<int, array{int, int}>}
     */
    private static function taking(array $rows, array $messages): array
    {
        [$in, $aside] = [[], []];
        [$first, $last] = [$messages[0]->createdAt ?? 0, $messages[count($messages) - 1]->createdAt ?? 0];
        $wrote = array_map(static fn (WoltlabPost $message): int => $message->user, $messages);
        foreach ($rows as $row) {
            $member = (int) $row['participantID'];
            [$since, $until] = [(int) ($row['joinedAt'] ?? 0), (int) ($row['leftAt'] ?? 0)];
            if ((int) $row['hideConversation'] === 2) {
                // Gone for good, for them.
                continue;
            }
            if ($since > $first || ($until > 0 && $until < $last) || ((int) $row['isInvisible'] === 1 && !in_array($member, $wrote, true))) {
                $aside[$member] = [$since, $until];
            } else {
                $in[$member] = ['read' => (int) $row['lastVisitTime'] >= $last, 'left' => (int) $row['hideConversation'] === 1 || $until > 0];
            }
        }
        // They could look for it again there, but not here once all have left.
        return [array_all($in, static fn (array $has): bool => $has['left']) ? array_map(static fn (array $has): array => [...$has, 'left' => false], $in) : $in, $aside];
    }

    #[Override]
    public function comments(int $after): Generator
    {
        $type = $this->type('comment.commentableContent', 'com.woltlab.wcf.user.profileComment');
        foreach ($this->core->has('comment') ? $this->core->batches('comment', 'commentID', $after, "objectTypeID = {$type}") : [] as $rows) {
            yield array_values(array_map(fn (array $row): array => [
                'id' => (int) $row['commentID'], 'profile' => (int) $row['objectID'], 'user' => (int) $row['userID'], 'username' => (string) $row['username'],
                // At first they were words with smilies, nothing else.
                'text' => (int) ($row['enableHtml'] ?? 0) === 1 ? WoltlabText::edited((string) $row['message']) : new WoltlabText((string) $row['message'], hasCodes: false),
                'at' => (int) $row['time'],
            ], array_filter($rows, static fn (array $row): bool => (int) ($row['isDisabled'] ?? 0) === 0)));
        }
    }

    #[Override]
    public function warnings(): iterable
    {
        // The tables of the package that has them are not public; these columns are known from others that read them.
        if (!array_all(['userWarningID', 'userID', 'judgeID', 'time', 'expires', 'title', 'reason', 'points', 'revoked'], fn (string $column): bool => $this->core->hasColumn('user_infraction_warning', $column))) {
            return;
        }
        foreach ($this->core->batches('user_infraction_warning', 'userWarningID', 0) as $rows) {
            $phrases = $this->phrases(array_column($rows, 'title'));
            yield array_map(static fn (array $row): array => [
                'member' => (int) $row['userID'], 'by' => (int) $row['judgeID'], 'title' => self::line($phrases[(string) $row['title']] ?? $row['title']), 'reason' => trim((string) $row['reason']),
                'points' => (int) $row['points'], 'at' => (int) $row['time'], 'ends' => (int) $row['expires'], 'isWithdrawn' => (int) $row['revoked'] === 1,
            ], $rows);
        }
    }

    #[Override]
    public function reports(): array
    {
        $posts = $this->type('moderation.report', self::POST);
        // 0: nobody has looked at it, 1: somebody does.
        return !$this->core->has('moderation_queue') ? [] : array_map(static fn (array $row): array => [
            (int) $row['objectTypeID'] === $posts ? 'post' : 'member' => (int) $row['objectID'], 'by' => (int) $row['userID'],
            'reason' => trim(Value::string(SerializedArray::recoded((string) $row['additionalData'])['message'] ?? '')), 'at' => (int) $row['time'],
        ], $this->core->select("SELECT * FROM {$this->core->name('moderation_queue')} WHERE objectTypeID IN (?) AND status IN (0, 1) ORDER BY queueID", [[$posts, $this->type('moderation.report', 'com.woltlab.wcf.user')]]));
    }

    #[Override]
    public function pages(): array
    {
        if (!$this->core->has('page')) {
            return [];
        }
        $language = (int) $this->core->scalar("SELECT languageID FROM {$this->core->name('language')} WHERE isDefault = 1");
        $only = $this->core->has('acl_simple_to_group') ? array_fill_keys($this->core->ints("SELECT objectID FROM {$this->core->name('acl_simple_to_group')} WHERE objectTypeID = ?", [$this->type('acl.simple', 'com.woltlab.wcf.page')]), true) : [];
        $pages = [];
        foreach ($this->core->select(
            "SELECT p.*, c.title, c.content, c.customURL FROM {$this->core->name('page')} p INNER JOIN {$this->core->name('page_content')} c ON c.pageID = p.pageID WHERE p.pageType IN ('text', 'html') AND (p.originIsSystem = 0 OR p.identifier IN (?)) ORDER BY p.pageID, CASE WHEN c.languageID = ? THEN 1 ELSE 0 END, c.languageID DESC",
            [self::PAGES, $language],
        ) as $row) {
            if (trim((string) $row['content']) !== '') {
                // The last is in the forum's own language, if there is one.
                $pages[(int) $row['pageID']] = [
                    'id' => (int) $row['pageID'], 'slug' => (string) $row['customURL'], 'title' => self::line($row['title']) ?: self::line($row['name']), 'text' => WoltlabText::edited((string) $row['content']),
                    'isPublic' => (int) $row['isDisabled'] === 0 && trim((string) $row['permissions']) === '' && !isset($only[(int) $row['pageID']]),
                ];
            }
        }
        return array_values($pages);
    }

    #[Override]
    public function watches(): Generator
    {
        $watch = static fn (int $member, int $thread, int $forum, string $status = ''): array => [
            'member' => $member, 'thread' => $thread, 'forum' => $forum, 'email' => false, 'ignores' => stripos($status, 'ignor') !== false, 'everyPost' => stripos($status, 'posts') !== false,
        ];
        $isNewer = false;
        // Since version 5.5 the forum keeps it itself, with threads and forums members ignore, and whether they want to hear of every post in a forum.
        foreach (['thread', 'board'] as $what) {
            if (!$this->forum->has("{$what}_user_status") || !$this->forum->hasColumn("{$what}_user_status", 'status')) {
                continue;
            }
            $isNewer = true;
            foreach ($this->forum->pairs("{$what}_user_status", 'userID', "{$what}ID", "userID, {$what}ID AS number, status, {$what}ID") as $rows) {
                yield array_map(
                    static fn (array $row): array => $watch((int) $row['userID'], $what === 'thread' ? (int) $row['number'] : 0, $what === 'board' ? (int) $row['number'] : 0, (string) $row['status']),
                    array_values(array_filter($rows, static fn (array $row): bool => !in_array((string) $row['status'], ['', 'normal'], true))),
                );
            }
        }
        $threads = $this->type('user.objectWatch', self::THREAD);
        foreach (!$isNewer && $this->core->has('user_object_watch') ? $this->core->batches('user_object_watch', 'watchID', 0, "objectTypeID IN ({$threads}, {$this->type('user.objectWatch', self::BOARD)})", size: 1000) : [] as $rows) {
            yield array_map(static fn (array $row): array => (int) $row['objectTypeID'] === $threads ? $watch((int) $row['userID'], (int) $row['objectID'], 0) : $watch((int) $row['userID'], 0, (int) $row['objectID']), $rows);
        }
    }

    #[Override]
    public function leftBehind(): array
    {
        return [
            'replies to what members wrote on profiles, left behind' => $this->core->has('comment_response') ? (int) $this->core->scalar(
                "SELECT COUNT(*) FROM {$this->core->name('comment_response')} r INNER JOIN {$this->core->name('comment')} c ON c.commentID = r.commentID WHERE c.objectTypeID = ?",
                [$this->type('comment.commentableContent', 'com.woltlab.wcf.user.profileComment')],
            ) : 0,
            'conversations never sent, left behind' => $this->many($this->core, 'conversation', 'isDraft = 1'),
            'ranks members had by their points, left behind' => $this->many($this->core, 'user_rank', 'requiredPoints > 0'),
            'articles, left behind' => $this->many($this->core, 'article'),
            'pages made of templates, left behind' => $this->many($this->core, 'page', "pageType = 'tpl' AND originIsSystem = 0"),
            'notices, left behind' => $this->many($this->core, 'notice'),
            'trophies given to members, left behind' => $this->many($this->core, 'user_trophy'),
            'times members were suspended from something, left behind' => $this->many($this->core, 'user_infraction_suspension'),
            'requests to join groups, left behind' => $this->many($this->core, 'user_group_application'),
            'blog articles, left behind' => $this->many(($this->beside)('blog'), 'entry'),
            'pictures of the gallery, left behind' => $this->many(($this->beside)('gallery'), 'image'),
            'files of the filebase, left behind' => $this->many(($this->beside)('filebase'), 'file'),
            'events of the calendar, left behind' => $this->many(($this->beside)('calendar'), 'event'),
        ];
    }
}
