<?php

declare(strict_types=1);

namespace Inferno\Import;

use Closure;
use ErrorException;
use Generator;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Database\DatabaseException;
use Inferno\Emoji\EmojiLibrary;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Page\PageAudience;

/**
 * Reads one kind of forum and hands what it finds to the ImportWriter.
 * Each step goes through its source table in id order, in batches that are
 * written in one transaction each, and starts after the last id it
 * imported before: an import that stopped half-way continues where it was.
 */
abstract class Importer
{
    protected Connection $source;
    protected ImportSource $from;
    protected ImportWriter $writer;
    protected ModerationWriter $moderation;
    protected IdMap $map;
    protected ImportReport $report;
    /** @var array<string, string> the old forum's smilies: a code members typed => what stands for it in a message here */
    protected array $smilies = [];
    /** @var array<string, int> service => members who can go on signing in with it */
    private array $connected = [];
    /** @var array<string, int> service whose accounts could not come over, by the old forum's name for it => members */
    private array $leftServices = [];
    private ?SourceTables $sourceTables = null;

    /** The name used on the command line ("phpbb"). */
    abstract public static function key(): string;

    /** The software and versions it reads, for people. */
    abstract public static function title(): string;

    /**
     * What keeps the import from starting (a missing table: wrong prefix?).
     *
     * @return list<string>
     */
    abstract protected function check(): array;

    /**
     * @return array<string, Closure(): int> step => work, in order; each returns how many items it imported
     */
    abstract protected function steps(): array;

    /** The default table prefix of this software. */
    abstract public static function defaultPrefix(): string;

    /**
     * Where this software keeps its data, as `--db` names it; the first is the usual one.
     *
     * @return non-empty-list<string>
     */
    public static function databases(): array
    {
        return ['mysql', 'pgsql', 'sqlite'];
    }

    public function run(ImportSource $from, ImportWriter $writer, ModerationWriter $moderation, Connection $target, Output $output): ImportReport
    {
        $this->from = $from;
        $this->open($from);
        $this->sourceTables = null;
        $this->writer = $writer;
        $this->moderation = $moderation;
        $this->map = new IdMap($target, static::key());
        $this->report = new ImportReport();

        $problems = $this->check();
        if ($problems !== []) {
            throw new ImportException(implode("\n", $problems));
        }
        $writer->begin($this->map, $this->report);
        $writer->assertReady();

        foreach ($this->steps() as $label => $step) {
            $started = hrtime(true);
            $count = $this->step($label, $step);
            $output->line(sprintf('  %-30s %d (%.1f s)', $label, $count, (hrtime(true) - $started) / 1e9));
        }
        $this->reportSignIns();
        $output->line('');
        $output->info('Rebuilding counters, permissions and the search index');
        $writer->finish($output);
        return $this->report;
    }

    /**
     * Steps the rest of the import does without. They can be made up for by
     * a later run, so what the posts need as they are written is none of
     * them, nor what would let somebody in who was kept out.
     *
     * @return list<string> their names, as in steps()
     */
    protected function dispensable(): array
    {
        return [];
    }

    /**
     * One step. A column the old forum does not have must not count as an
     * empty one: an extension may have changed its tables, or the import
     * know them from other tools alone. So it ends the step, and the import
     * too, unless the rest does without it; then the report says so.
     *
     * @param Closure(): int $step
     */
    private function step(string $label, Closure $step): int
    {
        $outer = set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$outer): bool {
            if (str_starts_with($message, 'Undefined array key')) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }
            return is_callable($outer) && $outer($level, $message, $file, $line) !== false;
        }, E_WARNING);
        try {
            return $step();
        } catch (DatabaseException|ErrorException $e) {
            $missing = match (true) {
                $e instanceof ErrorException => preg_match('/^Undefined array key "?([^"]*)"?$/', $e->getMessage(), $m) === 1 ? "There is no \"{$m[1]}\"." : null,
                default => $e->isUnknownName() ? $e->getMessage() : null,
            };
            if ($missing === null) {
                throw $e;
            }
            if (!in_array($label, $this->dispensable(), true)) {
                throw new ImportException("{$label}: the old forum keeps this in another way than the import knows. {$missing}", previous: $e);
            }
            $this->report->warn("{$label}: this stayed behind, since the old forum keeps it in another way than the import knows. {$missing} The rest came along. Please report it: once a later version knows this forum's tables, run the import again, and it brings along what is missing.");
            return 0;
        } finally {
            restore_error_handler();
        }
    }

    /** Connects to the old forum's database (an importer that reads something else opens that instead). */
    protected function open(ImportSource $from): void
    {
        $this->source = $from->connect();
    }

    protected function table(string $name): string
    {
        return $this->from->prefix . $name;
    }

    /** The old forum's tables, for what reads them beside the importer. */
    protected function tables(): SourceTables
    {
        return $this->sourceTables ??= new SourceTables($this->source, $this->table(...));
    }

    /**
     * The same quoted, for software with a table whose name databases
     * reserve when there is no prefix ("groups", "Group").
     */
    protected function quotedTable(string $name): string
    {
        return $this->source->dialect->quote($this->from->prefix . $name);
    }

    /**
     * Rows of a source table in id order, a batch at a time, after $after.
     *
     * @param list<mixed> $parameters for the condition
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    protected function batches(string $table, string $id, int $after, string $condition = '1 = 1', array $parameters = [], int $size = 500): Generator
    {
        return $this->tables()->batches($table, $id, $after, $condition, $parameters, $size);
    }

    /**
     * The rows of a table that has no id of its own (who watches which topic),
     * a page at a time in the order of two columns, so large tables need not
     * fit in memory. The two columns must tell the rows apart (among those
     * the condition selects).
     *
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    protected function pairs(string $table, string $first, string $second, string $columns, int $size = 1000, string $condition = '1 = 1'): Generator
    {
        return $this->tables()->pairs($table, $first, $second, $columns, $size, $condition);
    }

    /**
     * The old forum's profile fields, in their order, and what members had
     * entered in them, a batch at a time, by the old forum's ids.
     *
     * @param list<ImportedField> $fields
     * @param iterable<list<array{member: int, field: int, value: string}>> $answers
     * @param (Closure(list<int>): array<int, true>)|null $hiding which of some members had not let everybody see
     *        their profile: what they entered for everyone stays behind, as everyone would see it here
     * @return int how many answers came along
     */
    protected function profileFields(array $fields, iterable $answers, ?Closure $hiding = null): int
    {
        $known = [];
        $made = [];
        foreach ($fields as $index => $field) {
            $known[$field->oldId] = [$field, ($index + 1) * 10];
            if (!$field->onlyIfUsed) {
                $made[$field->oldId] = $this->writer->profileField($field, ($index + 1) * 10);
            }
        }
        $count = 0;
        foreach ($known === [] ? [] : $answers as $batch) {
            $hidden = $hiding !== null && $batch !== [] ? $hiding(array_values(array_unique(array_column($batch, 'member')))) : [];
            $count += $this->atomically(function () use ($batch, $known, $hidden, &$made): int {
                $done = 0;
                foreach ($batch as ['member' => $member, 'field' => $number, 'value' => $value]) {
                    $user = $this->map->get('user', $member);
                    if ($user === null || !isset($known[$number]) || trim($value) === '') {
                        continue;
                    }
                    [$field, $order] = $known[$number];
                    if (isset($hidden[$member]) && $field->audience === 'everyone' && !$field->showInPosts) {
                        continue;
                    }
                    $answer = $field->answer($value);
                    if ($answer === null) {
                        $this->report->count('profile answers their field cannot hold');
                        continue;
                    }
                    $id = $made[$number] ??= $this->writer->profileField($field, $order);
                    if ($id !== null) {
                        $this->writer->profileAnswer($user, $id, $answer);
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Whom members ignored, a batch at a time, by the old forum's ids. Here
     * nobody ignores the team, whatever they had chosen there.
     *
     * @param iterable<list<array{member: int, ignored: int, at: int}>> $batches
     */
    protected function ignoredMembers(iterable $batches): int
    {
        $count = 0;
        foreach ($batches as $batch) {
            $count += $this->atomically(function () use ($batch): int {
                $done = 0;
                foreach ($batch as ['member' => $member, 'ignored' => $ignored, 'at' => $at]) {
                    $user = $this->map->get('user', $member);
                    $other = $this->map->get('user', $ignored);
                    if ($user !== null && $other !== null && $this->writer->ignore($user, $other, $at > 0 ? $at : $this->writer->now())) {
                        $done++;
                    }
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Warnings members had got, a batch at a time, by the old forum's ids.
     *
     * @param iterable<list<array{member: int, by: int, name?: string, reason: string, at: int, ends?: int, post?: int, postType?: string, message?: string, note?: string, withdrawn?: int, withdrawnBy?: int}>> $batches
     *        name: of whoever gave it, for one who is gone; postType: what the map calls the post it was about, unless "post";
     *        note: for the team; withdrawn: when it was taken back
     */
    protected function warnings(iterable $batches): int
    {
        $count = 0;
        foreach ($batches as $batch) {
            $count += $this->atomically(function () use ($batch): int {
                $done = 0;
                foreach ($batch as $warning) {
                    $member = $this->map->get('user', $warning['member']);
                    if ($member === null) {
                        continue;
                    }
                    [$by, $name] = $this->who($warning['by'], $warning['name'] ?? '');
                    $done += $this->moderation->warning(
                        $member,
                        $warning['reason'],
                        $warning['at'],
                        $by,
                        $name,
                        $warning['ends'] ?? 0,
                        $this->map->get($warning['postType'] ?? 'post', $warning['post'] ?? 0) ?? 0,
                        $warning['message'] ?? '',
                        $warning['note'] ?? '',
                        $warning['withdrawn'] ?? 0,
                        $this->who($warning['withdrawnBy'] ?? 0)[1],
                    ) ? 1 : 0;
                }
                return $done;
            });
        }
        if ($count > 0) {
            $this->report->note(($count === 1 ? '1 warning' : "{$count} warnings") . " came along as part of the members' history, without points and without effects: every forum counts them on a scale of its own.");
        }
        return $count;
    }

    /**
     * Members who could not write, or only with approval, by the old forum's
     * ids; until when (0: until somebody lifts it).
     *
     * @param iterable<array{member: int, ends: int, reason: string}> $members
     */
    protected function heldMembers(iterable $members): int
    {
        $count = 0;
        foreach ($members as $held) {
            $member = $this->map->get('user', $held['member']);
            $count += $member !== null && $this->moderation->hold($member, $held['ends'], $held['reason']) ? 1 : 0;
        }
        if ($count > 0) {
            $this->report->note(($count === 1 ? '1 member' : "{$count} members") . ' could not write in the old forum, or only with approval: their posts wait for approval here until the same time, or until the team lifts it on their page.');
        }
        return $count;
    }

    /**
     * Pages the administrators had written, by the old forum's ids.
     *
     * @param iterable<array{id: int, slug: string, title: string, body: string, published: bool, audience?: PageAudience}> $pages
     */
    protected function ownPages(iterable $pages): int
    {
        $count = 0;
        foreach ($pages as $page) {
            if ($this->map->get('page', $page['id']) === null) {
                $this->writer->page($page['id'], $page['slug'], $page['title'], $page['body'], $page['published'], $page['audience'] ?? PageAudience::Everyone);
                $count++;
            }
        }
        if ($count > 0) {
            $this->report->note(($count === 1 ? '1 page' : "{$count} pages") . ' of the old forum came along, linked in the footer. Look through them under Administration, Pages: what one says about privacy or cookies may not be true for this board.');
        }
        return $count;
    }

    /**
     * Announcements, which stood above the threads of a forum and of those
     * below it, or of all forums: closed threads here, announced in the same
     * forums for as long. One for all of them needs a forum to be in, as
     * every thread does: the first that everybody may read.
     *
     * @param iterable<list<array{id: int, forum: int, by: int, title: string, message: string, starts: int, ends: int}>> $batches
     *        by the old forum's ids; forum: 0 for all of them; ends: 0 for never
     * @param array<int, list<int>> $forums those that hold threads => themselves and those they are in
     * @param list<int> $open those everybody may read, in their order
     */
    protected function announced(iterable $batches, array $forums, array $open): int
    {
        $now = $this->writer->now();
        $count = 0;
        $homeless = false;
        foreach ($batches as $batch) {
            $count += $this->atomically(function () use ($batch, $forums, $open, $now, &$homeless): int {
                $done = 0;
                foreach ($batch as ['id' => $oldId, 'forum' => $forum, 'by' => $by, 'title' => $title, 'message' => $message, 'starts' => $starts, 'ends' => $ends]) {
                    if ($ends > 0 && $ends <= $now) {
                        $this->report->count('announcements that had ended, left out');
                        continue;
                    }
                    $below = array_keys(array_filter($forums, static fn (array $chain): bool => in_array($forum, $chain, true)));
                    // In a forum itself; for a category or all forums, in the first open one.
                    $home = isset($forums[$forum]) ? $forum : ($forum > 0 ? array_values(array_intersect($open, $below))[0] ?? null : $open[0] ?? null);
                    $node = $home !== null ? $this->map->get('forum', $home) : null;
                    if ($node === null) {
                        $homeless = true;
                        continue;
                    }
                    $user = $this->map->get('user', $by) ?? 0;
                    $name = $user > 0 ? $this->writer->usernameOf($user) : ModerationWriter::FORMER;
                    // One that is to start later waits for the team, who can publish it then.
                    $state = $starts > $now ? 'moderated' : 'visible';
                    $id = $this->writer->thread(
                        oldId: $oldId,
                        nodeId: $node,
                        userId: $user,
                        username: $name,
                        title: $title,
                        createdAt: min($starts, $now),
                        sticky: true,
                        locked: true,
                        state: $state,
                        stickyUntil: $ends,
                        mapAs: 'announcement',
                    );
                    $this->writer->post(
                        oldId: $oldId,
                        threadId: $id,
                        userId: $user,
                        username: $name,
                        createdAt: min($starts, $now),
                        message: $message,
                        mapAs: 'announcement-post',
                    );
                    foreach ($forum > 0 ? array_diff($below, [$home]) : [0] as $other) {
                        $target = $other === 0 ? 0 : $this->map->get('forum', $other);
                        if ($target !== null) {
                            $this->writer->announce($id, $target, $starts, $ends);
                        }
                    }
                    if ($state === 'moderated') {
                        $this->report->count('announcements that were to start later, awaiting approval');
                    }
                    $done++;
                }
                return $done;
            });
        }
        if ($homeless) {
            $this->report->note('Some announcements had no forum here that every member may read and were left out.');
        }
        return $count;
    }

    /**
     * What the team had noted about members, a batch at a time, by the old forum's ids.
     *
     * @param iterable<list<array{member: int, by: int, name?: string, body: string, at: int}>> $batches
     */
    protected function memberNotes(iterable $batches): int
    {
        $count = 0;
        foreach ($batches as $batch) {
            $count += $this->atomically(function () use ($batch): int {
                $done = 0;
                foreach ($batch as $note) {
                    $member = $this->map->get('user', $note['member']);
                    $done += $member !== null && $this->moderation->note($member, $note['body'], $note['at'], ...$this->who($note['by'], $note['name'] ?? '')) ? 1 : 0;
                }
                return $done;
            });
        }
        return $count;
    }

    /**
     * Reports nobody had dealt with yet, by the old forum's ids: each about
     * a post or a member, with everybody who had reported it.
     *
     * @param iterable<array{post?: int, member?: int, was?: string, reports: list<array{by: int, name?: string, reason: string, at: int}>}> $cases
     *        was: the post as it was when it was reported
     */
    protected function openReports(iterable $cases): int
    {
        $count = 0;
        foreach ($cases as $case) {
            $reports = array_map(function (array $report): array {
                [$user, $name] = $this->who($report['by'], $report['name'] ?? '');
                return ['user' => $user, 'name' => $name, 'reason' => $report['reason'], 'at' => $report['at']];
            }, $case['reports']);
            $post = $this->map->get('post', $case['post'] ?? 0);
            $member = isset($case['post']) ? null : $this->map->get('user', $case['member'] ?? 0);
            $count += $this->atomically(fn (): bool => match (true) {
                $post !== null => $this->moderation->reportedPost($post, $reports, $case['was'] ?? ''),
                $member !== null => $this->moderation->reportedMember($member, $reports),
                default => false,
            }) ? 1 : 0;
        }
        if ($count > 0) {
            $this->report->note(($count === 1 ? '1 report' : "{$count} reports") . ' nobody had dealt with yet: the team finds them under "Reports" (/mod/reports).');
        }
        return $count;
    }

    /**
     * Somebody of the old forum, for what keeps a name next to the id.
     *
     * @return array{int, string} 0 and the name the old forum had kept for one who is gone
     */
    private function who(int $oldId, string $name = ''): array
    {
        $id = $this->map->get('user', $oldId) ?? 0;
        return [$id, $id > 0 ? $this->writer->usernameOf($id) : $name];
    }

    /**
     * Names and mail addresses nobody could register with; "*" stands for
     * anything. Here a name is reserved as it is written, and domains are
     * blocked but not single addresses.
     *
     * @param list<string> $names
     * @param list<string> $addresses
     */
    protected function registrationRules(array $names, array $addresses): int
    {
        $reserved = [];
        $wide = [];
        foreach ($names as $name) {
            $bare = trim($name, "* \t");
            if ($bare !== '' && !str_contains($bare, '*')) {
                $reserved[] = $bare;
            }
            if (str_contains($name, '*')) {
                $wide[] = trim($name);
            }
        }
        $domains = [];
        $left = 0;
        foreach ($addresses as $address) {
            $domain = self::mailDomain($address);
            if ($domain !== null) {
                $domains[] = $domain;
            } else {
                $left++;
            }
        }
        if ($wide !== []) {
            $this->report->note('Names nobody could register with had a wildcard, but here only the name itself is reserved: ' . implode(', ', array_slice($wide, 0, 20)) . (count($wide) > 20 ? ' …' : '') . '. Look through "Reserved names" in the settings.');
        }
        if ($left > 0) {
            $this->report->note(($left === 1 ? '1 banned e-mail address was' : "{$left} banned e-mail addresses were") . ' left out: only whole domains can be blocked here.');
        }
        return $this->atomically(fn (): int => $this->moderation->reserveNames($reserved) + $this->moderation->blockDomains($domains));
    }

    /** The domain a banned address stands for, as the board writes it ("*@spam.example", "*@*.spam.example"); null for one person's address. */
    private static function mailDomain(string $address): ?string
    {
        $address = mb_strtolower(trim($address));
        $at = strrpos($address, '@');
        if ($at !== false && trim(substr($address, 0, $at), '*') !== '') {
            return null;
        }
        $domain = $at === false ? $address : substr($address, $at + 1);
        if (preg_match('/^(\*\.?)?([\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?)*)$/u', $domain, $m) !== 1) {
            return null;
        }
        // "*@*.ru" blocks a whole ending; "*@ru" would be no domain.
        return $m[1] !== '' ? '*.' . $m[2] : (str_contains($m[2], '.') ? $m[2] : null);
    }

    /**
     * By whose invitation members had come, a batch at a time, by the old
     * forum's ids.
     *
     * @param iterable<list<array{member: int, inviter: int, at: int}>> $batches
     */
    protected function invitedMembers(iterable $batches): int
    {
        $count = 0;
        foreach ($batches as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $written = 0;
                foreach ($rows as $row) {
                    [$member, $inviter] = [$this->map->get('user', $row['member']), $this->map->get('user', $row['inviter'])];
                    $written += $member !== null && $inviter !== null && $this->writer->invitedBy($member, $inviter, $row['at']) ? 1 : 0;
                }
                return $written;
            });
        }
        return $count;
    }

    /**
     * The accounts at other services that members signed in to the old forum
     * with, a batch at a time, by the old forum's ids and its names for the
     * services.
     *
     * @param iterable<list<array{member: int, service: string, subject: string, at: int, used?: int}>> $batches
     */
    protected function signInAccounts(iterable $batches): int
    {
        $count = 0;
        foreach ($batches as $rows) {
            $count += $this->atomically(function () use ($rows): int {
                $written = 0;
                foreach ($rows as $row) {
                    $member = $this->map->get('user', $row['member']);
                    $written += $member !== null && $this->signInAccount($member, $row['service'], $row['subject'], $row['at'], $row['used'] ?? 0) ? 1 : 0;
                }
                return $written;
            });
        }
        return $count;
    }

    /** One of them, of a member known by their id here; the report says what it takes to go on using it. */
    protected function signInAccount(int $userId, string $service, string $subject, int $connectedAt, int $lastUsedAt = 0): bool
    {
        $known = SignInService::named($service);
        if ($known === null) {
            $this->leaveSignIns($service);
            return false;
        }
        if (!$this->writer->signInAccount($userId, $known, $subject, $connectedAt, $lastUsedAt)) {
            return false;
        }
        $this->connected[$known->value] = ($this->connected[$known->value] ?? 0) + 1;
        return true;
    }

    /** Members signed in to the old forum with a service whose accounts the board cannot recognise. */
    protected function leaveSignIns(string $service, int $members = 1): void
    {
        $service = substr((string) preg_replace('/[^\w.-]+/', '', $service), 0, 40);
        $this->leftServices[$service] = ($this->leftServices[$service] ?? 0) + $members;
    }

    private function reportSignIns(): void
    {
        if ($this->connected !== []) {
            $this->report->note('Members keep the accounts they signed in with: ' . self::services($this->connected) . '. They work once you set each service up under "Sign-in providers" in the Admin control panel, with a client of the board\'s own.');
        }
        if ($this->leftServices !== []) {
            $this->report->note('Members also signed in with ' . self::services($this->leftServices) . '; these connections could not come over. Whoever has no password chooses one with "Forgot your password?".');
        }
    }

    /**
     * @param array<string, int> $members by service
     */
    private static function services(array $members): string
    {
        $list = [];
        foreach ($members as $service => $count) {
            $list[] = "{$service} ({$count})";
        }
        return implode(', ', $list);
    }

    /**
     * Who leads the groups that members see here too, and who still waits to
     * be let in or to answer an invitation; all by the old forum's ids. The
     * report says who answers now, as an import sends no alerts.
     *
     * @param iterable<array{int, int}> $leaders group, member
     * @param iterable<array{group: int, user: int, note?: string, at?: int, invited?: bool}> $waiting
     * @return int leaders, requests and invitations carried over
     */
    protected function groupRoles(iterable $leaders, iterable $waiting): int
    {
        return $this->atomically(function () use ($leaders, $waiting): int {
            $count = 0;
            foreach ($leaders as [$group, $user]) {
                [$group, $user] = [$this->map->get('group', $group), $this->map->get('user', $user)];
                $count += $group !== null && $user !== null && $this->writer->groupLeader($group, $user) ? 1 : 0;
            }
            $requests = 0;
            foreach ($waiting as $entry) {
                [$group, $user] = [$this->map->get('group', $entry['group']), $this->map->get('user', $entry['user'])];
                $invited = $entry['invited'] ?? false;
                if ($group !== null && $user !== null && $this->writer->groupRequest($group, $user, $entry['note'] ?? '', $entry['at'] ?? 0, $invited)) {
                    $count++;
                    $requests += $invited ? 0 : 1;
                }
            }
            if ($requests > 0) {
                $this->report->note(($requests === 1 ? '1 request' : "{$requests} requests") . ' to join a group had no answer yet: the leaders of the group, or whoever may manage members, find them on its page (/groups).');
            }
            return $count;
        });
    }

    /**
     * The smilies of the old forum. A code the board has an emoji for becomes
     * that emoji, and so do all other codes of the same picture; the pictures
     * of the rest come over as emoji of the board's own. An import that goes
     * on calls this again, as the texts still to come need every code.
     *
     * @param iterable<array{id: int, codes: list<string>, picture: string, path: ?string, name?: string, order?: int, category?: string}> $smilies
     *        picture tells pictures apart; path is where its file lies, null when nobody knows
     * @return int emoji brought over
     */
    protected function importSmilies(iterable $smilies): int
    {
        /** @var array<array-key, non-empty-list<array{id: int, codes: list<string>, picture: string, path: ?string, name?: string, order?: int, category?: string}>> $pictures */
        $pictures = [];
        foreach ($smilies as $smiley) {
            $pictures[$smiley['picture']][] = $smiley;
        }
        [$count, $left] = [0, 0];
        foreach ($pictures as $rows) {
            $codes = [];
            $emoji = null;
            foreach ($rows as $row) {
                foreach ($row['codes'] as $code) {
                    $codes[] = $code;
                    $emoji ??= MarkdownWriter::emoji($code);
                }
            }
            if ($emoji === null) {
                $known = $this->map->many('emoji', array_column($rows, 'id'));
                if ($known === [] && $rows[0]['path'] === null) {
                    $left++;
                    continue;
                }
                $emoji = $known === [] ? $this->ownEmoji($rows, $codes) : $this->writer->emojiCode($known[array_key_first($known)]);
                $count += $known === [] && $emoji !== null ? 1 : 0;
                if ($emoji === null) {
                    continue;
                }
                $emoji = ":{$emoji}:";
            }
            foreach ($codes as $code) {
                $this->smilies[$code] = MarkdownWriter::emoji($code) ?? $emoji;
            }
        }
        if ($left > 0) {
            $this->report->warn(($left === 1 ? '1 smiley' : "{$left} smilies") . " of the forum's own stay text in messages: give the old forum's directory (--path) to bring their pictures over.");
        }
        return $count;
    }

    /**
     * @param non-empty-list<array{id: int, codes: list<string>, picture: string, path: ?string, name?: string, order?: int, category?: string}> $rows of one picture
     * @param list<string> $codes
     * @return string|null its name here; null when the picture is missing or cannot be an emoji
     */
    private function ownEmoji(array $rows, array $codes): ?string
    {
        $name = '';
        foreach ($codes as $code) {
            if ($name === '' && preg_match('/^:([\w+-]+):$/', $code, $m) === 1 && EmojiLibrary::isValid(strtolower($m[1]))) {
                $name = strtolower($m[1]);
            }
        }
        $name = $name !== '' ? $name : EmojiLibrary::codeFrom(pathinfo($rows[0]['picture'], PATHINFO_FILENAME));
        return $this->atomically(function () use ($rows, $name): ?string {
            $emoji = $this->writer->emoji(
                path: (string) $rows[0]['path'],
                code: $name !== '' ? $name : 'smiley',
                name: $rows[0]['name'] ?? '',
                category: $rows[0]['category'] ?? '',
                order: $rows[0]['order'] ?? 0,
            );
            if ($emoji === null) {
                return null;
            }
            foreach ($rows as $row) {
                $this->map->set('emoji', $row['id'], $emoji->id);
            }
            return $emoji->shortcode;
        });
    }

    /**
     * Writes a batch in one transaction, so a batch is either all in or not at all.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    protected function atomically(Closure $work): mixed
    {
        return $this->writer->transaction($work);
    }

    /** Whether the source has a table (with this software's prefix). */
    protected function hasTable(string $name): bool
    {
        return $this->tables()->has($name);
    }

    /** Whether a source table has a column (one an extension or a later version added). */
    protected function hasColumn(string $table, string $column): bool
    {
        return $this->tables()->hasColumn($table, $column);
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    protected function missingTables(array $tables): array
    {
        $missing = array_values(array_filter($tables, fn (string $table): bool => !$this->hasTable($table)));
        return $missing === [] ? [] : ['These tables are missing (is the table prefix "' . $this->from->prefix . '" right?): ' . implode(', ', array_map(fn (string $table): string => $this->from->prefix . $table, $missing))];
    }

    /** A title for a conversation that had none: how its first message begins, without the files placed in it. */
    protected static function titleFrom(string $message): string
    {
        $text = trim(preg_replace(['/\[attach=\d+\]/', '/\s+/u'], ' ', strip_tags($message)) ?? '');
        return mb_strlen($text) > 60 ? rtrim(mb_substr($text, 0, 59)) . '…' : $text;
    }

    /**
     * Everybody with an account is a registered member here, which gives
     * nobody more than the old forum did (see FormerRights).
     *
     * @param array<int, array<int, ForumAccess>> $access forum => group here => what it may; one that gave
     *        members rights there and is no group here has a number below zero
     * @param array<int, array{name: string, parent: int, threads: bool}> $forums the forum each is in, and
     *        whether it holds threads (categories and links do not)
     * @param iterable<array{0: list<int>, 1: int, 2?: Closure(int): ForumAccess}> $members the groups members were
     *        in, the registered ones only if they were, how many were in just these, and what they could do in
     *        a forum, if that was not what any of the groups could
     * @return array<int, array<int, ForumAccess>> without the groups that are none here
     */
    protected function noMoreThanBefore(array $access, array $forums, iterable $members): array
    {
        $rights = new FormerRights($access, $forums, $members);
        $access = $rights->keep();
        if ($rights->refused !== []) {
            $this->report->note('These groups could do less in some forums than registered members, which everybody with an account is here. So they refuse it for good ("Never" in their permissions), whatever other groups their members are in. To give somebody more, take them out of the group: ' . $this->groupForums($rights->refused) . '.');
        }
        if ($rights->lost !== []) {
            $this->report->warn('Some members of these groups could do more there, by another group; that is refused to them now, too: ' . $this->groupForums($rights->lost) . '.');
        }
        if ($rights->lostBelow !== []) {
            $this->report->warn('"Never" holds in all forums below, too. So these groups can do less than before in forums below one where they could do less than registered members; move those forums if that is wrong: ' . $this->groupForums($rights->lostBelow) . '.');
        }
        if ($rights->open !== []) {
            $this->report->warn('Most members of these groups could do in these forums what registered members could, by another group, but a few could not. Here all of them can: ' . $this->groupForums($rights->open) . '. Look through these groups.');
        }
        if ($rights->waited !== []) {
            $this->report->note('What members of these groups wrote waited for approval in some forums, but not what other members wrote. Here it does not wait: ' . $this->groupForums($rights->waited) . '.');
        }
        return $access;
    }

    /**
     * Groups with the forums it is about, for the report: "Readers (News, Market); Newcomers (12 forums)".
     *
     * @param array<int, array<string, true>> $groups group here => by the names of forums
     */
    private function groupForums(array $groups): string
    {
        $list = [];
        foreach ($groups as $group => $forums) {
            $names = array_map(strval(...), array_keys($forums));
            $list[] = $this->writer->groupTitle($group) . ' (' . (count($names) > 6 ? count($names) . ' forums' : implode(', ', $names)) . ')';
        }
        return implode('; ', $list);
    }

    /**
     * Forums with the groups they name, for the report: "News (guests); Staff (Helpers, regular members)".
     *
     * @param array<string, list<string>> $forums
     */
    protected static function forumGroups(array $forums): string
    {
        return implode('; ', array_map(static fn (string $forum, array $groups): string => $forum . ' (' . implode(', ', array_unique($groups)) . ')', array_keys($forums), $forums));
    }

    /** A text column of the old board, with HTML entities turned back into characters. */
    protected static function decode(int|float|string|bool|null $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** A path below the old board's directory, or null when it would lead out of it or is absolute. */
    protected static function relative(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = preg_replace('~^(?:\./)+~', '', $path) ?? $path;
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0") || preg_match('~(?:^|/)\.\.(?:/|$)|^[a-z][a-z0-9+.-]*:~i', $path) === 1) {
            return null;
        }
        return $path;
    }

    /** An IP address as forums store it: 4 or 16 bytes (MyBB 1.8, SMF 2.1), or text. */
    protected static function ip(int|float|string|bool|null $value): string
    {
        $value = (string) $value;
        if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
            return $value;
        }
        return in_array(strlen($value), [4, 16], true) ? (string) inet_ntop($value) : '';
    }
}
