<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Closure;
use Generator;

/**
 * What a vBulletin forum holds, whichever way its version keeps it: up to
 * version 4 in tables for forums, threads, posts and messages, since
 * version 5 all of these as "nodes" of one tree. Members, groups and what
 * the team knew are the same in both, and read by the importer itself.
 *
 * All numbers are the old forum's; large things come a batch at a time, in
 * the order of their numbers, after the one given.
 */
interface VbulletinContent
{
    /** @return array<int, VbulletinForum> */
    public function forums(): array;

    /**
     * What forums give groups in place of what they may everywhere.
     *
     * @return array<int, array<int, array{int, bool}>> forum => group => its permissions (see VbulletinBits), and whether all it writes waits
     */
    public function permissions(): array;

    /** @return array<string, list<int>> thread prefix => forums it was used in, or offered in */
    public function prefixForums(): array;

    /** @return Generator<int, list<VbulletinThread>> */
    public function threads(int $after): Generator;

    /** @return iterable<array{int, int}> a thread that only leads to another, and the other */
    public function redirects(): iterable;

    /** @return Generator<int, list<array{thread: int, user: int, name: string, at: int}>> */
    public function tags(): Generator;

    /** @return Generator<int, list<VbulletinFile>> */
    public function files(int $after): Generator;

    /**
     * How the texts of some posts or messages call their files.
     *
     * @param list<int> $ids
     * @return array<int, array<int, int>> post or message => number in its text => file
     */
    public function filesOf(bool $posts, array $ids): array;

    /**
     * The table with what is in files, when the database holds it.
     *
     * @return array{string, string} its name, and that of its number
     */
    public function fileTable(): array;

    /** @return Generator<int, list<VbulletinPost>> */
    public function posts(int $after): Generator;

    /** @return Generator<int, list<array{id: int, post: int, text: string, user: int, username: string, since: int, until: int}>> what posts said before an edit */
    public function versions(): Generator;

    /** @return Generator<int, list<array{thread: VbulletinThread, post: VbulletinPost}>> threads that were to appear later */
    public function scheduled(): Generator;

    /** @return Generator<int, list<VbulletinPoll>> */
    public function polls(): Generator;

    /**
     * @param Closure(list<int>): array<int, int> $done those of some numbers that are here already
     * @return Generator<int, list<VbulletinConversation>> all others
     */
    public function conversations(Closure $done): Generator;

    /** @return Generator<int, list<array{member: int, thread: int, forum: int, email: bool}>> thread or forum is 0 */
    public function watches(): Generator;

    /** @return array<string, int> what stays behind => how much there is of it */
    public function leftBehind(): array;
}
