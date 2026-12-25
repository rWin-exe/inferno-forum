<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Query;
use SortDirection;

/**
 * Pages of long lists: counted off from the nearer end and by ids first, they
 * hold exactly what plain skipping would show.
 */
final class LongListTest extends IntegrationTestCase
{
    private const int ROWS = 743;

    public function testEveryPageIsTheOnePlainSkippingShows(): void
    {
        $this->members();
        foreach ([SortDirection::Descending, SortDirection::Ascending] as $direction) {
            // Many share a number, so the order depends on the id as well.
            $list = fn (): Query => static::$db->table('users', 'u')->select('u.id', 'u.username', 'g.title')->leftJoin('user_groups g', 'g.id = u.primary_group_id')
                ->where('u.state', 'valid')->orderBy('u.message_count', $direction)->orderBy('u.id', $direction);
            $total = $list()->count();
            foreach ([30, 100] as $perPage) {
                $seen = [];
                for ($page = 1; $page <= (int) ceil($total / $perPage) + 1; $page++) {
                    $rows = $list()->page($page, $perPage, $total, 'u.id');
                    self::assertSame($list()->forPage($page, $perPage)->get(), $rows, "Page {$page} of {$perPage}, {$direction->name}");
                    array_push($seen, ...array_column($rows, 'id'));
                }
                self::assertCount($total, $seen);
                self::assertCount($total, array_unique($seen));
            }
        }
    }

    public function testConditionsJoinsAndRawOrdersAreKept(): void
    {
        $this->members();
        $group = static::$db->insert('user_groups', ['title' => 'Supporters', 'created_at' => 1]);
        static::$db->execute('UPDATE users SET primary_group_id = ? WHERE message_count < 40', [$group]);
        $lists = [
            'a join that decides' => static fn (): Query => static::$db->table('users', 'u')->select('u.id', 'g.title')->join('user_groups g', 'g.id = u.primary_group_id')->where('g.title', 'Supporters')->orderBy('u.id'),
            'a left join that decides' => static fn (): Query => static::$db->table('users', 'u')->select('u.id')->leftJoin('user_groups g', 'g.id = u.primary_group_id')->where('g.title', 'Supporters')->orderBy('u.id'),
            'a left join to order by' => static fn (): Query => static::$db->table('users', 'u')->select('u.id')->leftJoin('user_groups g', 'g.id = u.primary_group_id')->orderBy('g.title')->orderBy('u.id'),
            'an order in SQL' => static fn (): Query => static::$db->table('users', 'u')->select('u.id')->orderByRaw('CASE WHEN u.message_count = 7 THEN 0 ELSE 1 END')->orderBy('u.id'),
        ];
        foreach ($lists as $what => $list) {
            $total = $list()->count();
            self::assertGreaterThan(400, $total);
            foreach ([1, 11, 12, (int) ceil($total / 25)] as $page) {
                self::assertSame($list()->forPage($page, 25)->get(), $list()->page($page, 25, $total, 'u.id'), "{$what}, page {$page}");
            }
        }
    }

    /** The lists that use it, at their far end. */
    public function testTheLastPagesOfForumsAndMembersAreRight(): void
    {
        $this->members();
        $rows = [];
        for ($i = 1; $i <= 450; $i++) {
            $rows[] = ['node_id' => 5, 'user_id' => 1, 'username' => 'Admin', 'title' => sprintf('Thread number %03d', $i), 'created_at' => 1_000 + $i, 'last_post_at' => 5_000 + $i % 50, 'bumped_at' => 5_000 + $i % 50, 'state' => 'visible'];
        }
        static::$db->insertMany('threads', $rows);
        static::$db->execute('UPDATE nodes SET thread_count = 450 WHERE id = 5');
        $expected = static::$db->strings('SELECT title FROM threads WHERE node_id = 5 ORDER BY bumped_at DESC, id DESC');
        $guest = $this->newClient();
        $guest->get('/forums/5');
        $found = [];
        for ($page = 1; $page <= 23; $page++) {
            preg_match_all('/>(Thread number \d{3})</', $guest->follow($guest->get('/forums/5' . ($page > 1 ? "?page={$page}" : '')))->assertOk()->body(), $m);
            array_push($found, ...$m[1]);
        }
        self::assertSame($expected, array_slice(array_values(array_unique($found)), 0, 450));

        $names = [];
        $last = (int) ceil((self::ROWS + 1) / 30);
        foreach ([$last - 1, $last] as $page) {
            preg_match_all('/>(reader\d+)</', $guest->get("/members?sort=name&page={$page}")->assertOk()->body(), $m);
            array_push($names, ...$m[1]);
        }
        $all = static::$db->strings("SELECT username FROM users WHERE state = 'valid' ORDER BY username_key");
        self::assertSame(array_slice($all, ($last - 2) * 30), array_values(array_unique($names)));
    }

    private function members(): void
    {
        $rows = [];
        for ($i = 1; $i <= self::ROWS; $i++) {
            $name = 'reader' . $i;
            $rows[] = [
                'username' => $name, 'username_key' => $name, 'username_skeleton' => $name, 'email' => "{$name}@example.test", 'password_hash' => '', 'primary_group_id' => 2,
                'state' => 'valid', 'created_at' => 1_000 + $i, 'last_activity_at' => 1, 'message_count' => $i * 7 % 61, 'locale' => 'en', 'timezone' => 'UTC',
            ];
        }
        static::$db->insertMany('users', $rows);
    }
}
