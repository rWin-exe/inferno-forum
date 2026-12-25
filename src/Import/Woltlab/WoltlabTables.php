<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Generator;
use Inferno\Import\MessageSubject;
use Inferno\Import\SourceTables;

/**
 * What a forum of WoltLab's holds, by the tables its version keeps it in:
 * version 2 of Burning Board, version 3, and everything since version 4,
 * which WoltLab Suite Forum continues, have hardly a table in common.
 *
 * All numbers are the old forum's; large things come a batch at a time, in
 * the order of their numbers, after the one given. What a version does not
 * have is left at nothing.
 */
abstract class WoltlabTables
{
    /**
     * @param SourceTables $core those of members and all else a forum shares with other applications
     * @param SourceTables $forum those of the forum itself
     * @param Closure(string): SourceTables $beside those of another application, by how WoltLab calls it for short
     */
    public function __construct(
        protected readonly SourceTables $core,
        protected readonly SourceTables $forum,
        protected readonly int $now,
        protected readonly Closure $beside,
    ) {
    }

    /** What the software calls itself, with its version. */
    abstract public function software(): string;

    /** Where the forum was, without a slash at its end; '' when it does not say. */
    abstract public function address(): string;

    /** @return array<int, WoltlabGroup> */
    abstract public function groups(): array;

    /** @return array{bool, bool} whether guests, and members, saw the profiles of members */
    abstract public function profilesAreSeen(): array;

    /** Something of which the forum does not say in which way it was written. */
    public function guessed(string $text): WoltlabText
    {
        return new WoltlabText($text);
    }

    /** @return list<string> the names of its BBCode, with what the administrators had added */
    public function codes(): array
    {
        return [];
    }

    /** @return list<array{id: int, codes: list<string>, picture: string, name: string}> in their order */
    abstract public function smilies(): array;

    /** @return Generator<int, list<WoltlabMember>> */
    abstract public function members(int $after): Generator;

    /** @return Generator<int, array{int, list<int>}> a member and all groups they are in, those that take in everybody, too */
    abstract public function memberships(): Generator;

    /** @return list<WoltlabField> in their order */
    abstract public function fields(): array;

    /**
     * What members entered in some of them.
     *
     * @param list<int> $fields
     * @return Generator<int, list<array{member: int, field: int, value: string}>>
     */
    abstract public function answers(array $fields): Generator;

    /**
     * Whom some members show their profile, where they do not show it everybody.
     *
     * @param list<int> $members
     * @return array<int, int> see WoltlabMember
     */
    public function hiding(array $members): array
    {
        return [];
    }

    /** @return list<array{int, int}> group and member */
    public function leaders(): array
    {
        return [];
    }

    /** @return iterable<list<array{member: int, ignored: int, at: int}>> */
    public function ignored(): iterable
    {
        return [];
    }

    /** @return iterable<list<array{member: int, followed: int, at: int}>> */
    public function followed(): iterable
    {
        return [];
    }

    /** @return iterable<list<array{member: int, service: string, subject: string, at: int}>> */
    public function accounts(): iterable
    {
        return [];
    }

    /** @return array<int, WoltlabForum> */
    abstract public function forums(): array;

    /** @return array<int, array<int, array<string, bool>>> forum => group => right (see WoltlabRight) => whether it is given there, or taken */
    abstract public function entries(): array;

    /** Whether it was found what groups may where the forum itself says nothing. */
    public function saysWhatGroupsMay(): bool
    {
        return true;
    }

    /** @return array<int, list<string>> forum => who could moderate it, and not all: groups and members, by name */
    abstract public function moderators(): array;

    /** @return array<int, list<string>> forum => members with rights there that were theirs alone, by name */
    public function exceptions(): array
    {
        return [];
    }

    /** @return list<WoltlabPrefix> in their order */
    abstract public function prefixes(): array;

    /** @return list<int> forums where a thread had to have one */
    public function needingPrefix(): array
    {
        return [];
    }

    /** What the forum calls a thread that is done; '' when it does not say. */
    public function done(): string
    {
        return '';
    }

    /** @return list<int> forums with threads that are */
    public function doneIn(): array
    {
        return [];
    }

    /** @return list<array{id: int, title: string, forums: list<int>}> what whoever starts a thread is asked, in some forums */
    public function questions(): array
    {
        return [];
    }

    /**
     * What some threads answered.
     *
     * @param list<int> $threads
     * @return array<int, array<int, string>> thread => question => answer
     */
    public function answered(array $threads): array
    {
        return [];
    }

    /** @return Generator<int, list<WoltlabThread>> */
    abstract public function threads(int $after): Generator;

    /** @return Generator<int, list<array{forum: int, title: string, post: WoltlabPost, at: int}>> threads that were to appear by themselves later, by their first post */
    public function scheduled(): Generator
    {
        yield from [];
    }

    /** @return Generator<int, list<array{int, int}>> a thread and the post that is its best answer */
    public function solutions(): Generator
    {
        yield from [];
    }

    /** @return Generator<int, array{int, int}> a thread that only leads to another, and the other */
    abstract public function redirects(): Generator;

    /** @return array<int, string> the names of tags, by number */
    public function tagNames(): array
    {
        return [];
    }

    /** @return Generator<int, list<array{thread: int, tag: int, user: int, at: int}>> threads with their tags, by whom and when they were started */
    public function tags(): Generator
    {
        yield from [];
    }

    /** @return Generator<int, list<WoltlabFile>> */
    abstract public function files(int $after): Generator;

    /**
     * @param bool $ofPosts else of messages
     * @param list<int> $ids
     * @return array<int, list<int>> post or message => its files
     */
    abstract public function filesOf(bool $ofPosts, array $ids): array;

    /** @return Generator<int, list<WoltlabPost>> */
    abstract public function posts(int $after): Generator;

    /** @return Generator<int, list<array{id: int, post: int, text: WoltlabText, user: int, username: string, since: int, until: int}>> what posts said before an edit */
    public function versions(): Generator
    {
        yield from [];
    }

    /**
     * @param bool $first those in the first post of a thread, or all others
     * @return Generator<int, list<WoltlabPoll>>
     */
    abstract public function polls(bool $first): Generator;

    /** @return array<int, array{title: string, picture: string}> the kinds of reactions, by number; 1 and -1 are likes and dislikes where there are no others */
    public function kinds(): array
    {
        return [];
    }

    /** @return Generator<int, list<array{post: int, user: int, kind: int, at: int}>> */
    public function reactions(): Generator
    {
        yield from [];
    }

    /**
     * @param Closure(list<int>): array<int, int> $done those of some numbers that are here already
     * @return Generator<int, list<WoltlabConversation>> all others
     */
    abstract public function conversations(Closure $done): Generator;

    /** @return Generator<int, list<array{id: int, profile: int, user: int, username: string, text: WoltlabText, at: int}>> what members wrote on each other's profiles */
    public function comments(int $after): Generator
    {
        yield from [];
    }

    /** @return Generator<int, list<array{member: int, reason: string, at: int, ends: int}>> */
    abstract public function bans(): Generator;

    /** @return iterable<list<array{member: int, by: int, title: string, reason: string, points: int, at: int, ends: int, isWithdrawn: bool}>> */
    public function warnings(): iterable
    {
        return [];
    }

    /** @return iterable<list<array{member: int, text: string}>> what the administrators noted in members' profiles for each other */
    public function notes(): iterable
    {
        return [];
    }

    /** @return list<array{post?: int, member?: int, by: int, reason: string, at: int}> reports nobody had dealt with yet */
    public function reports(): array
    {
        return [];
    }

    /** @return array<int, string> number of posts => title of whoever has as many */
    public function titles(): array
    {
        return [];
    }

    /** @return array{list<string>, list<string>} names and addresses nobody could register with */
    abstract public function refused(): array;

    /** @return list<array{id: int, slug: string, title: string, text: WoltlabText, isPublic: bool}> */
    public function pages(): array
    {
        return [];
    }

    /** @return Generator<int, list<array{member: int, thread: int, forum: int, email: bool, ignores: bool, everyPost?: bool}>> thread or forum is 0; everyPost: in a forum, not only new threads */
    abstract public function watches(): Generator;

    /** @return array<string, int> what stays behind => how much there is of it */
    abstract public function leftBehind(): array;

    /**
     * Prefixes that were only words before version 4: the same words are the
     * same prefix, in whichever forums.
     *
     * @param array<int, string> $offered forum => those it offered, a line each
     * @param list<array<string, scalar|null>> $used rows with a prefix and a forum it was used in
     * @param array<string, string> $phrases for those that are names of phrases
     * @return list<WoltlabPrefix>
     */
    protected static function words(array $offered, array $used, array $phrases = []): array
    {
        $forums = [];
        foreach ($offered as $forum => $lines) {
            foreach (self::lines($lines) as $prefix) {
                $forums[$prefix][] = $forum;
            }
        }
        foreach ($used as $row) {
            [$prefix, $forum] = [trim((string) $row['prefix']), (int) $row['forum']];
            if ($prefix !== '') {
                $forums[$prefix][] = $forum;
            }
        }
        $prefixes = [];
        foreach ($forums as $prefix => $in) {
            // Many wrote brackets around them, which the board has no need of.
            $title = self::line($phrases[$prefix] ?? $prefix);
            $prefixes[] = new WoltlabPrefix((string) $prefix, preg_match('/^\[(.+)\]$/u', $title, $m) === 1 ? trim($m[1]) : $title, '', array_values(array_unique($in)));
        }
        return $prefixes;
    }

    /**
     * Private messages as a conversation of those who wrote them, and to whom
     * they went openly. Whoever got them as a blind copy has them alone.
     *
     * @param non-empty-list<WoltlabPost> $messages in the order of time, all to the same people
     * @param array<int, list<array{member: int, isBlind: bool, isRead: bool, isGone: bool, folder: string}>> $copies message => to whom it went
     * @param array<int, bool> $kept message => whether whoever wrote it kept it, too
     */
    protected static function exchange(string $title, array $messages, array $copies, array $kept): WoltlabConversation
    {
        [$people, $aside, $folders] = [[], [], []];
        $takesPart = static function (int $member, bool $isRead, bool $isKept) use (&$people): void {
            $known = $people[$member] ?? ['read' => true, 'left' => true];
            $people[$member] = ['read' => $known['read'] && $isRead, 'left' => $known['left'] && !$isKept];
        };
        foreach ($messages as $message) {
            if ($message->user > 0) {
                $takesPart($message->user, true, $kept[$message->id] ?? true);
            }
            foreach ($copies[$message->id] ?? [] as $copy) {
                if (!$copy['isBlind']) {
                    $takesPart($copy['member'], $copy['isRead'], !$copy['isGone']);
                } elseif (!$copy['isGone']) {
                    $aside[$copy['member']] = [0, 0];
                }
                if ($copy['folder'] !== '') {
                    $folders[$copy['member']] = $copy['folder'];
                }
            }
        }
        return new WoltlabConversation($messages[0]->id, $title, $people, $messages, array_diff_key($aside, $people), $folders);
    }

    /**
     * The title of a post, if it says something: the first has the thread's, and forums wrote "RE: …" by themselves.
     */
    protected static function title(string $title, string $topic): string
    {
        $title = trim($title);
        $bare = MessageSubject::bare($title);
        return $bare === mb_strtolower($title) && $bare !== MessageSubject::bare($topic) ? $title : '';
    }

    /**
     * Files by what they are of.
     *
     * @param list<array<string, scalar|null>> $rows with an owner and a file
     * @return array<int, list<int>>
     */
    protected static function byOwner(array $rows): array
    {
        $files = [];
        foreach ($rows as $row) {
            $files[(int) $row['owner']][] = (int) $row['file'];
        }
        return $files;
    }

    /** Text without its HTML, on one line. */
    protected static function line(int|float|string|bool|null $text): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>~i', ' ', (string) $text) ?? (string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * One column of some rows by another that holds numbers.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array<int, string>
     */
    protected static function byNumber(array $rows, string $number, string $value): array
    {
        $by = [];
        foreach ($rows as $row) {
            $by[(int) $row[$number]] = (string) $row[$value];
        }
        return $by;
    }

    /**
     * The same by one that holds names.
     *
     * @param list<array<string, scalar|null>> $rows
     * @return array<string, string>
     */
    protected static function byName(array $rows, string $name, string $value): array
    {
        $by = [];
        foreach ($rows as $row) {
            $by[(string) $row[$name]] = (string) $row[$value];
        }
        return $by;
    }

    /**
     * How many rows there are, where a table is that not every forum has.
     *
     * @param list<mixed> $parameters
     */
    protected function many(SourceTables $tables, string $table, string $condition = '1 = 1', array $parameters = []): int
    {
        return $tables->has($table) ? (int) $tables->scalar("SELECT COUNT(*) FROM {$tables->name($table)} WHERE {$condition}", $parameters) : 0;
    }

    /**
     * @param list<string> $lines
     * @return list<string> those that say something
     */
    protected static function filled(array $lines): array
    {
        return array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== ''));
    }

    /**
     * The lines of a text that say something.
     *
     * @return list<string>
     */
    protected static function lines(int|float|string|bool|null $text): array
    {
        return self::filled(preg_split('/\R/u', (string) $text) ?: []);
    }
}
