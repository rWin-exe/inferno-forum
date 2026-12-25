<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Generator;
use Inferno\Import\MessageSubject;
use Inferno\Support\Value;
use Override;

/**
 * A forum of version 2 of Burning Board, which has all its tables to itself.
 * What its character set had no letter for stands in it as "&#1071;".
 */
final class BurningBoard2Tables extends WoltlabTables
{
    private const array KINDS = [1 => WoltlabGroup::GUESTS, 4 => WoltlabGroup::REGISTERED, 5 => WoltlabGroup::OPEN, 6 => WoltlabGroup::ON_REQUEST];

    /** What it calls the rights of groups, everywhere and in single forums. */
    private const array RIGHTS = [
        'can_view_board' => [WoltlabRight::View], 'can_enter_board' => [WoltlabRight::Enter], 'can_read_thread' => [WoltlabRight::Read], 'can_start_topic' => [WoltlabRight::Start],
        'can_reply_topic' => [WoltlabRight::Reply], 'can_reply_own_topic' => [WoltlabRight::ReplyOwn], 'can_post_without_moderation' => [WoltlabRight::StartFreely, WoltlabRight::ReplyFreely],
    ];

    /** Three fields it comes with, and one that is kept with the member, by a number no other has. */
    private const array FIELDS = [1 => 'location', 2 => 'hobbies', 3 => 'occupation'];
    private const int HOMEPAGE = 1_000_000;

    /** @var array<int, WoltlabGroup>|null */
    private ?array $groups = null;
    /** @var array<int, array<string, string>>|null */
    private ?array $given = null;
    private ?string $active = null;

    #[Override]
    public function software(): string
    {
        return 'Burning Board 2';
    }

    private function setting(string $name): string
    {
        return $this->core->has('options') ? (string) $this->core->scalar("SELECT value FROM {$this->core->name('options')} WHERE varname = ?", [$name]) : '';
    }

    #[Override]
    public function address(): string
    {
        return rtrim(trim($this->setting('url2board')), '/');
    }

    private static function text(int|float|string|bool|null $text): string
    {
        return preg_replace_callback('~&#(?:\d{1,7}|x[0-9a-f]{1,6});~i', static fn (array $m): string => html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), (string) $text) ?? (string) $text;
    }

    /** @return array<int, array<string, string>> group => what it may, by the names of the rights */
    private function given(): array
    {
        if ($this->given === null) {
            $this->given = [];
            foreach ($this->saysWhatGroupsMay() ? $this->core->select("SELECT v.groupid, n.variablename, v.value FROM {$this->core->name('groupvalues')} v INNER JOIN {$this->core->name('groupvariables')} n ON n.variableid = v.variableid") : [] as $row) {
                $this->given[(int) $row['groupid']][(string) $row['variablename']] = (string) $row['value'];
            }
        }
        return $this->given;
    }

    #[Override]
    public function groups(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }
        $values = $this->given();
        $groups = [];
        foreach ($this->core->select("SELECT * FROM {$this->core->name('groups')} ORDER BY groupid") as $row) {
            $id = (int) $row['groupid'];
            $rights = [];
            foreach (self::RIGHTS as $name => $stands) {
                foreach (isset($values[$id][$name]) ? $stands : [] as $right) {
                    $rights[$right->value] = (int) $values[$id][$name] === 1 ? 1 : 0;
                }
            }
            $groups[$id] = new WoltlabGroup(
                id: $id,
                kind: self::KINDS[(int) $row['grouptype']] ?? WoltlabGroup::OTHER,
                title: self::line(self::text($row['title'])),
                description: self::text($row['description'] ?? ''),
                color: (string) ($row['useronlinemarking'] ?? ''),
                rights: $rights,
                // Nobody outside knows for sure which of its rights make an administrator, so nobody is one here.
                hasPowers: array_any($values[$id] ?? [], static fn (string $value, string $name): bool => $value === '1' && preg_match('/^(?:a_can_|m_is_|m_can_)/', $name) === 1),
            );
        }
        return $this->groups = $groups;
    }

    #[Override]
    public function saysWhatGroupsMay(): bool
    {
        return array_all(['variableid', 'variablename'], fn (string $column): bool => $this->core->hasColumn('groupvariables', $column)) && array_all(['groupid', 'variableid', 'value'], fn (string $column): bool => $this->core->hasColumn('groupvalues', $column));
    }

    #[Override]
    public function profilesAreSeen(): array
    {
        $sees = fn (int $kind): bool => array_any($this->groups(), fn (WoltlabGroup $group): bool => $group->kind === $kind && ($this->given()[$group->id]['can_view_profile'] ?? '') === '1');
        // Guests are taken to have seen none where it is called otherwise.
        return [$sees(WoltlabGroup::GUESTS), !array_any($this->given(), static fn (array $values): bool => isset($values['can_view_profile'])) || $sees(WoltlabGroup::REGISTERED)];
    }

    #[Override]
    public function codes(): array
    {
        return $this->core->hasColumn('bbcodes', 'bbcodetag') ? array_map(static fn (array $row): string => strtolower((string) $row['bbcodetag']), $this->core->select("SELECT bbcodetag FROM {$this->core->name('bbcodes')}")) : [];
    }

    #[Override]
    public function smilies(): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['smilieid'], 'codes' => self::filled([self::text($row['smiliecode'])]), 'picture' => str_replace('{imagefolder}', 'images', (string) $row['smiliepath']), 'name' => self::line(self::text($row['smilietitle'])),
        ], $this->core->has('smilies') ? $this->core->select("SELECT * FROM {$this->core->name('smilies')} ORDER BY smilieorder, smilieid") : []);
    }

    #[Override]
    public function members(int $after): Generator
    {
        $hasActivation = $this->core->hasColumn('users', 'activation');
        // Members who may sign in all have the same there, and they are the most.
        $this->active ??= $hasActivation ? (string) ($this->core->first("SELECT activation, COUNT(*) AS members FROM {$this->core->name('users')} GROUP BY activation ORDER BY COUNT(*) DESC, activation LIMIT 1")['activation'] ?? '') : '';
        foreach ($this->core->batches('users', 'userid', $after, "username <> ''", [], 200) as $rows) {
            $ids = array_map(static fn (array $row): int => (int) $row['userid'], $rows);
            $groups = array_fill_keys($ids, []);
            foreach ($this->core->select("SELECT userid, groupid FROM {$this->core->name('user2groups')} WHERE userid IN (?) ORDER BY groupid", [$ids]) as $row) {
                $groups[(int) $row['userid']][] = (int) $row['groupid'];
            }
            $locations = self::byNumber($this->core->select("SELECT userid, field1 FROM {$this->core->name('userfields')} WHERE userid IN (?)", [$ids]), 'userid', 'field1');
            $avatars = array_values(array_filter(array_map(static fn (array $row): int => (int) ($row['avatarid'] ?? 0), $rows)));
            $kinds = $avatars !== [] && $this->core->has('avatars') ? self::byNumber($this->core->select("SELECT avatarid, avatarextension FROM {$this->core->name('avatars')} WHERE avatarid IN (?)", [$avatars]), 'avatarid', 'avatarextension') : [];
            yield array_map(function (array $row) use ($hasActivation, $groups, $locations, $kinds): WoltlabMember {
                $id = (int) $row['userid'];
                $password = (string) ($row['sha1_password'] ?? '') ?: (string) $row['password'];
                $avatar = (int) ($row['avatarid'] ?? 0);
                return new WoltlabMember(
                    id: $id,
                    name: trim(self::text($row['username'])),
                    email: (string) $row['email'],
                    password: $password === '' ? '' : "wbb2:{$password}",
                    groups: $groups[$id],
                    registeredAt: (int) $row['regdate'],
                    lastSeenAt: max((int) $row['lastactivity'], (int) ($row['lastvisit'] ?? 0)),
                    state: $hasActivation && (string) $row['activation'] !== $this->active ? 'email_pending' : 'valid',
                    title: self::line(self::text($row['title'])),
                    pictures: isset($kinds[$avatar]) ? ["images/avatars/avatar-{$avatar}.{$kinds[$avatar]}"] : [],
                    signature: (int) ($row['disablesignature'] ?? 0) === 1 ? null : new WoltlabText(self::text($row['signature']), (int) ($row['allowsightml'] ?? 0) === 1, (int) ($row['allowsigbbcode'] ?? 1) === 1, (int) ($row['allowsigsmilies'] ?? 1) === 1),
                    location: self::line(self::text($locations[$id] ?? '')),
                    website: (string) $row['homepage'],
                    timezone: (string) ($row['timezoneoffset'] ?? ''),
                    birthday: preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', (string) $row['birthday'], $m) === 1 && (int) $m[2] > 0 && (int) $m[3] > 0 ? [(int) $m[3], (int) $m[2], (int) $m[1]] : null,
                    showsOnline: (int) ($row['invisible'] ?? 0) === 0,
                );
            }, $rows);
        }
    }

    #[Override]
    public function memberships(): Generator
    {
        [$member, $groups] = [0, []];
        foreach ($this->core->pairs('user2groups', 'userid', 'groupid', 'userid, groupid', 5000) as $rows) {
            foreach ($rows as $row) {
                if ((int) $row['userid'] !== $member) {
                    if ($groups !== []) {
                        yield [$member, $groups];
                    }
                    [$member, $groups] = [(int) $row['userid'], []];
                }
                $groups[] = (int) $row['groupid'];
            }
        }
        if ($groups !== []) {
            yield [$member, $groups];
        }
    }

    #[Override]
    public function fields(): array
    {
        $homepage = new WoltlabField(self::HOMEPAGE, 'homepage', 'Homepage', '', 'URL', [], 'everyone', false);
        return [...array_map(static function (array $row): WoltlabField {
            $choices = array_map(static fn (string $line): string => self::line(self::text($line)), self::lines($row['fieldoptions'] ?? ''));
            return new WoltlabField(
                id: (int) $row['profilefieldid'],
                name: self::FIELDS[(int) $row['profilefieldid']] ?? '',
                title: self::line(self::text($row['title'])),
                description: self::line(self::text($row['description'] ?? '')),
                type: match ((string) ($row['fieldtype'] ?? 'text')) {
                    'select' => 'select',
                    'multiselect' => 'multiSelect',
                    'checkbox' => 'boolean',
                    'date' => 'date',
                    default => 'text',
                },
                // An answer is kept as it reads.
                choices: array_combine($choices, $choices),
                audience: (int) $row['hidden'] === 0 ? 'everyone' : 'staff',
                isRequired: (int) $row['required'] === 1,
            );
        }, $this->core->has('profilefields') ? $this->core->select("SELECT * FROM {$this->core->name('profilefields')} ORDER BY fieldorder, profilefieldid") : []), $homepage];
    }

    #[Override]
    public function answers(array $fields): Generator
    {
        foreach (in_array(self::HOMEPAGE, $fields, true) ? $this->core->batches('users', 'userid', 0, "homepage <> ''", columns: 'userid, homepage') : [] as $rows) {
            yield array_map(static fn (array $row): array => ['member' => (int) $row['userid'], 'field' => self::HOMEPAGE, 'value' => (string) $row['homepage']], $rows);
        }
        $fields = array_values(array_diff($fields, [self::HOMEPAGE]));
        $columns = implode(', ', array_map(static fn (int $field): string => "field{$field}", $fields));
        foreach ($fields === [] ? [] : $this->core->batches('userfields', 'userid', 0, columns: "userid, {$columns}") as $rows) {
            $batch = [];
            foreach ($rows as $row) {
                foreach ($fields as $field) {
                    $value = trim(self::text($row["field{$field}"]));
                    if ($value !== '') {
                        $batch[] = ['member' => (int) $row['userid'], 'field' => $field, 'value' => $value];
                    }
                }
            }
            yield $batch;
        }
    }

    #[Override]
    public function leaders(): array
    {
        return $this->core->hasColumn('groupleaders', 'groupid') && $this->core->hasColumn('groupleaders', 'userid')
            ? array_map(static fn (array $row): array => [(int) $row['groupid'], (int) $row['userid']], $this->core->select("SELECT groupid, userid FROM {$this->core->name('groupleaders')} ORDER BY groupid, userid"))
            : [];
    }

    #[Override]
    public function forums(): array
    {
        $forums = [];
        foreach ($this->forum->select("SELECT * FROM {$this->forum->name('boards')} ORDER BY boardorder, boardid") as $row) {
            $link = trim((string) ($row['externalurl'] ?? ''));
            $forums[(int) $row['boardid']] = new WoltlabForum(
                id: (int) $row['boardid'],
                parent: (int) $row['parentid'],
                title: self::line(self::text($row['title'])),
                description: self::line(self::text($row['description'])),
                order: (int) $row['boardorder'],
                kind: (int) $row['isboard'] === 0 ? 'category' : ($link !== '' ? 'link' : 'forum'),
                link: $link,
                isClosed: (int) $row['closed'] === 1,
                isHidden: (int) $row['invisible'] === 2,
                isLocked: trim((string) ($row['password'] ?? '')) !== '',
                countsPosts: (int) $row['countuserposts'] === 1,
            );
        }
        return $forums;
    }

    #[Override]
    public function entries(): array
    {
        $entries = [];
        foreach ($this->forum->select("SELECT * FROM {$this->forum->name('permissions')}") as $row) {
            foreach (self::RIGHTS as $name => $rights) {
                // -1: as the group may everywhere.
                foreach (isset($row[$name]) && (int) $row[$name] >= 0 ? $rights : [] as $right) {
                    $entries[(int) $row['boardid']][(int) $row['groupid']][$right->value] = (int) $row[$name] === 1;
                }
            }
        }
        return $entries;
    }

    /**
     * Members a table names beside a forum.
     *
     * @return array<int, list<string>>
     */
    private function named(string $table): array
    {
        $names = [];
        foreach ($this->forum->hasColumn($table, 'boardid') && $this->forum->hasColumn($table, 'userid') ? $this->forum->select("SELECT t.boardid, u.username FROM {$this->forum->name($table)} t INNER JOIN {$this->core->name('users')} u ON u.userid = t.userid ORDER BY t.boardid, u.username") : [] as $row) {
            $names[(int) $row['boardid']][] = self::text($row['username']);
        }
        return $names;
    }

    #[Override]
    public function moderators(): array
    {
        return $this->named('moderators');
    }

    #[Override]
    public function exceptions(): array
    {
        return $this->named('access');
    }

    #[Override]
    public function prefixes(): array
    {
        $everywhere = $this->setting('default_prefix');
        $offered = [];
        foreach ($this->forum->select("SELECT * FROM {$this->forum->name('boards')} ORDER BY boardid") as $row) {
            $own = (string) ($row['prefix'] ?? '');
            $offered[(int) $row['boardid']] = self::text(match ((int) ($row['prefixuse'] ?? 0)) {
                1 => $everywhere,
                2 => "{$everywhere}\n{$own}",
                3 => $own,
                default => '',
            });
        }
        return self::words($offered, array_map(static fn (array $row): array => [...$row, 'prefix' => self::text($row['prefix'])], $this->forum->select("SELECT DISTINCT prefix, boardid AS forum FROM {$this->forum->name('threads')} WHERE prefix <> '' ORDER BY boardid, prefix")));
    }

    #[Override]
    public function threads(int $after): Generator
    {
        // 3: it only leads to where the thread was moved.
        foreach ($this->forum->batches('threads', 'threadid', $after, 'closed <> 3') as $rows) {
            $announced = [];
            foreach ($this->forum->has('announcements') ? $this->forum->select("SELECT threadid, boardid FROM {$this->forum->name('announcements')} WHERE threadid IN (?) ORDER BY boardid", [array_map(static fn (array $row): int => (int) $row['threadid'], $rows)]) : [] as $row) {
                $announced[(int) $row['threadid']][] = (int) $row['boardid'];
            }
            yield array_map(static fn (array $row): WoltlabThread => new WoltlabThread(
                id: (int) $row['threadid'],
                forum: (int) $row['boardid'],
                title: self::text($row['topic']),
                user: (int) $row['starterid'],
                username: self::text($row['starter']),
                createdAt: (int) $row['starttime'],
                views: (int) $row['views'],
                isSticky: (int) $row['important'] === 1,
                isClosed: (int) $row['closed'] === 1,
                state: (int) $row['visible'] === 1 ? 'visible' : 'moderated',
                prefixes: self::filled([self::text($row['prefix'])]),
                announcedIn: (int) $row['important'] === 2 ? $announced[(int) $row['threadid']] ?? [(int) $row['boardid']] : [],
            ), $rows);
        }
    }

    #[Override]
    public function redirects(): Generator
    {
        foreach ($this->forum->batches('threads', 'threadid', 0, 'closed = 3 AND pollid > 0', columns: 'threadid, pollid') as $rows) {
            foreach ($rows as $row) {
                yield [(int) $row['threadid'], (int) $row['pollid']];
            }
        }
    }

    #[Override]
    public function files(int $after): Generator
    {
        foreach ($this->forum->has('attachments') ? $this->forum->batches('attachments', 'attachmentid', $after, 'postid > 0 OR privatemessageid > 0', size: 200) : [] as $rows) {
            yield array_map(static function (array $row): WoltlabFile {
                $id = (int) $row['attachmentid'];
                $file = "attachment-{$id}.{$row['attachmentextension']}";
                return new WoltlabFile(
                    id: $id,
                    ofPost: (int) $row['postid'] > 0,
                    owner: (int) $row['postid'] ?: (int) $row['privatemessageid'],
                    user: (int) ($row['userid'] ?? 0),
                    name: self::text($row['attachmentname']) . ".{$row['attachmentextension']}",
                    createdAt: (int) ($row['uploadtime'] ?? 0),
                    downloads: (int) $row['counter'],
                    // Since version 2.3 a thousand to a directory.
                    places: ['attachments/' . intdiv($id, 1000) . "/{$file}", "attachments/{$file}"],
                );
            }, $rows);
        }
    }

    #[Override]
    public function filesOf(bool $ofPosts, array $ids): array
    {
        $owner = $ofPosts ? 'postid' : 'privatemessageid';
        return $ids === [] || !$this->forum->has('attachments') ? [] : self::byOwner($this->forum->select("SELECT {$owner} AS owner, attachmentid AS file FROM {$this->forum->name('attachments')} WHERE {$owner} IN (?)", [$ids]));
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private static function written(array $row): WoltlabText
    {
        return new WoltlabText(self::text($row['message']), (int) ($row['allowhtml'] ?? 0) === 1, (int) ($row['allowbbcode'] ?? 1) === 1, (int) ($row['allowsmilies'] ?? 1) === 1);
    }

    #[Override]
    public function posts(int $after): Generator
    {
        foreach ($this->forum->batches('posts', 'postid', $after) as $rows) {
            $topics = self::byNumber($this->forum->select("SELECT threadid, topic FROM {$this->forum->name('threads')} WHERE threadid IN (?)", [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['threadid'], $rows)))]), 'threadid', 'topic');
            yield array_map(static fn (array $row): WoltlabPost => new WoltlabPost(
                id: (int) $row['postid'],
                thread: (int) $row['threadid'],
                user: (int) $row['userid'],
                username: self::text($row['username']),
                createdAt: (int) $row['posttime'],
                text: self::written($row),
                title: self::title(self::text($row['posttopic']), self::text($topics[(int) $row['threadid']] ?? '')),
                state: (int) $row['visible'] === 1 ? 'visible' : 'moderated',
                edit: (int) $row['edittime'] > 0 ? [max(1, (int) $row['editcount']), (int) $row['editorid'], (int) $row['edittime']] : null,
                ip: (string) $row['ipaddress'],
            ), $rows);
        }
    }

    /** It kept how many had voted for what, but not who. */
    #[Override]
    public function polls(bool $first): Generator
    {
        foreach ($first && $this->forum->has('polls') ? $this->forum->batches('polls', 'pollid', 0, size: 200) : [] as $rows) {
            $options = [];
            foreach ($this->forum->select("SELECT * FROM {$this->forum->name('polloptions')} WHERE pollid IN (?) ORDER BY polloptionid", [array_map(static fn (array $row): int => (int) $row['pollid'], $rows)]) as $row) {
                $options[(int) $row['pollid']][(int) $row['polloptionid']] = self::line(self::text($row['polloption'])) . " ({$row['votes']})";
            }
            yield array_map(function (array $row) use ($options): WoltlabPoll {
                $ends = (int) $row['timeout'] > 0 ? (int) $row['starttime'] + (int) $row['timeout'] * 86400 : $this->now;
                // So it goes on no longer.
                return new WoltlabPoll((int) $row['threadid'], self::text($row['question']), $options[(int) $row['pollid']] ?? [], [], max(1, (int) $row['choicecount']), (int) $row['starttime'], min($ends, $this->now));
            }, $rows);
        }
    }

    /** Messages between the same people about the same thing are one conversation. */
    #[Override]
    public function conversations(Closure $done): Generator
    {
        // Only numbers are kept, so that large forums fit in memory.
        $messages = [];
        foreach ($this->core->has('privatemessage') ? $this->core->batches('privatemessage', 'privatemessageid', 0, size: 1000, columns: 'privatemessageid, senderid, subject') : [] as $rows) {
            $copies = $this->receipts(array_map(static fn (array $row): int => (int) $row['privatemessageid'], $rows));
            foreach ($rows as $row) {
                $id = (int) $row['privatemessageid'];
                [$people, $unseen] = [[(int) $row['senderid']], []];
                foreach ($copies[$id] ?? [] as $copy) {
                    (int) $copy['blindcopy'] === 1 ? $unseen[] = (int) $copy['recipientid'] : $people[] = (int) $copy['recipientid'];
                }
                $people = array_unique($people);
                sort($people);
                $key = md5(implode(',', $people) . ':' . implode(',', $unseen) . ':' . MessageSubject::bare(self::text($row['subject'])), true);
                $messages[$key] = ($messages[$key] ?? '') . pack('N', $id);
            }
        }
        foreach (array_chunk($messages, 50) as $some) {
            $of = array_map(static fn (string $ids): array => Value::ints(unpack('N*', $ids)), $some);
            $here = $done(array_map(static fn (array $ids): int => $ids[0] ?? 0, $of));
            $of = array_values(array_filter($of, static fn (array $ids): bool => $ids !== [] && !isset($here[$ids[0]])));
            yield $of === [] ? [] : $this->exchanges($of);
        }
    }

    /**
     * Who got some messages, and what became of their copies.
     *
     * @param list<int> $messages
     * @return array<int, list<array<string, scalar|null>>>
     */
    private function receipts(array $messages): array
    {
        $receipts = [];
        foreach ($this->core->select("SELECT * FROM {$this->core->name('privatemessagereceipts')} WHERE privatemessageid IN (?) AND recipientid > 0 ORDER BY recipientid", [$messages]) as $row) {
            $receipts[(int) $row['privatemessageid']][] = $row;
        }
        return $receipts;
    }

    /**
     * @param non-empty-list<list<int>> $conversations the messages of each
     * @return list<WoltlabConversation>
     */
    private function exchanges(array $conversations): array
    {
        $rows = [];
        $copies = [];
        foreach (array_chunk(array_merge(...$conversations), 500) as $ids) {
            foreach ($this->core->select("SELECT * FROM {$this->core->name('privatemessage')} WHERE privatemessageid IN (?)", [$ids]) as $row) {
                $rows[(int) $row['privatemessageid']] = $row;
            }
            $copies += $this->receipts($ids);
        }
        ksort($rows);
        $folders = array_values(array_unique(array_filter(array_map(static fn (array $copy): int => (int) $copy['folderid'], array_merge(...array_values($copies))))));
        $titles = $folders !== [] ? self::byNumber($this->core->select("SELECT folderid, title FROM {$this->core->name('folders')} WHERE folderid IN (?)", [$folders]), 'folderid', 'title') : [];
        $names = self::byNumber($this->core->select("SELECT userid, username FROM {$this->core->name('users')} WHERE userid IN (?)", [array_values(array_unique(array_map(static fn (array $row): int => (int) $row['senderid'], $rows)))]), 'userid', 'username');
        $exchanges = [];
        foreach ($conversations as $ids) {
            $messages = array_map(static fn (array $row): WoltlabPost => new WoltlabPost(
                id: (int) $row['privatemessageid'],
                thread: 0,
                user: (int) $row['senderid'],
                username: self::text($names[(int) $row['senderid']] ?? ''),
                createdAt: (int) $row['sendtime'],
                text: self::written($row),
            ), array_values(array_intersect_key($rows, array_flip($ids))));
            if ($messages !== []) {
                $exchanges[] = self::exchange(self::line(self::text($rows[$messages[0]->id]['subject'])), $messages, array_map(static fn (array $of): array => array_map(static fn (array $copy): array => [
                    'member' => (int) $copy['recipientid'], 'isBlind' => (int) $copy['blindcopy'] === 1, 'isRead' => (int) $copy['view'] > 0, 'isGone' => (int) $copy['deletepm'] > 0, 'folder' => self::line(self::text($titles[(int) $copy['folderid']] ?? '')),
                ], $of), array_intersect_key($copies, array_flip($ids))), []);
            }
        }
        return $exchanges;
    }

    #[Override]
    public function bans(): Generator
    {
        foreach ($this->core->batches('users', 'userid', 0, 'blocked = 1') as $rows) {
            yield array_map(static fn (array $row): array => ['member' => (int) $row['userid'], 'reason' => '', 'at' => (int) $row['lastactivity'] ?: (int) $row['regdate'], 'ends' => 0], $rows);
        }
    }

    #[Override]
    public function titles(): array
    {
        $members = array_keys(array_filter($this->groups(), static fn (WoltlabGroup $group): bool => $group->kind === WoltlabGroup::REGISTERED));
        $titles = [];
        foreach ($members !== [] && $this->core->has('ranks') ? $this->core->select("SELECT needposts, ranktitle FROM {$this->core->name('ranks')} WHERE groupid IN (?) AND gender = 0 ORDER BY needposts", [$members]) : [] as $row) {
            $titles[(int) $row['needposts']] = self::line(self::text($row['ranktitle']));
        }
        return $titles;
    }

    #[Override]
    public function refused(): array
    {
        return [self::lines(self::text($this->setting('ban_name'))), self::filled(preg_split('/\s+/', $this->setting('ban_email')) ?: [])];
    }

    #[Override]
    public function watches(): Generator
    {
        foreach (['thread' => 'subscribethreads', 'board' => 'subscribeboards'] as $what => $table) {
            foreach ($this->forum->hasColumn($table, "{$what}id") && $this->forum->hasColumn($table, 'userid') ? $this->forum->pairs($table, 'userid', "{$what}id", '*') : [] as $rows) {
                yield array_map(static fn (array $row): array => [
                    'member' => (int) $row['userid'], 'thread' => (int) ($row['threadid'] ?? 0), 'forum' => (int) ($row['boardid'] ?? 0), 'email' => (int) ($row['emailnotify'] ?? 0) === 1, 'ignores' => false,
                ], $rows);
            }
        }
    }

    #[Override]
    public function leftBehind(): array
    {
        return [
            'polls with the number of votes behind each answer, as it kept nobody\'s vote' => $this->many($this->forum, 'polls'),
            'requests to join groups, left behind' => $this->many($this->core, 'applications'),
            'events of the calendar, left behind' => $this->many($this->core, 'events'),
            'pictures of the gallery, left behind' => $this->many($this->core, 'gal_main'),
            'links of the list of links, left behind' => $this->many($this->core, 'links_entries'),
        ];
    }
}
