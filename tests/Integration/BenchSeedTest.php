<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Console\ConsoleApplication;
use Inferno\Console\Output;
use Inferno\Kernel\Application;

final class BenchSeedTest extends ForumTestCase
{
    public function testItFillsTheBoardConsistently(): void
    {
        $threadsBefore = (int) $this->scalar('SELECT COUNT(*) FROM threads');
        [$code, $out] = $this->console(['inferno', 'bench:seed', '--members=12', '--threads=40', '--replies=3', '--no-search']);
        self::assertSame(0, $code, $out);
        self::assertSame(12, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE username LIKE 'bench%'"));
        self::assertSame($threadsBefore + 40, (int) $this->scalar('SELECT COUNT(*) FROM threads'));
        self::assertGreaterThanOrEqual(40, (int) $this->scalar('SELECT COUNT(*) FROM posts'));
        // No post lies in the future, and every member can sign in.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE created_at > ?', [$this->clock->timestamp()]));
        $this->newClient()->login('bench1', 'bench-password-1')->assertRedirect('/');

        // The board keeps working on top: new ids follow the seeded ones (PostgreSQL's sequences too).
        $mira = $this->memberClient('Mira');
        $id = $this->startThread($mira, 'After the seed', 'Still works');
        $this->reply($mira, $id, 'And replies too');
        $mira->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk();
        // The counters it wrote match a recount: ForumTestCase checks that after every test.
    }

    public function testTheSameSeedGivesTheSameBoard(): void
    {
        $this->console(['inferno', 'bench:seed', '--members=3', '--threads=5', '--replies=2', '--no-search', '--seed=11']);
        $first = static::$db->select('SELECT title, reply_count FROM threads ORDER BY id DESC LIMIT 5');
        $ids = static::$db->ints('SELECT id FROM threads ORDER BY id DESC LIMIT 5');
        static::$db->execute('DELETE FROM posts WHERE thread_id IN (?)', [$ids]);
        static::$db->execute('DELETE FROM threads WHERE id IN (?)', [$ids]);
        $this->countersMayDrift = true; // the threads above were removed by hand
        $this->console(['inferno', 'bench:seed', '--members=3', '--threads=5', '--replies=2', '--no-search', '--seed=11']);
        self::assertSame($first, static::$db->select('SELECT title, reply_count FROM threads ORDER BY id DESC LIMIT 5'));
    }

    public function testItIsRefusedInProduction(): void
    {
        $app = $this->app();
        $production = new Application($app->paths->base, ['app' => ['env' => 'production', 'key' => self::KEY]]);
        [$code, $out] = $this->consoleOn($production, ['inferno', 'bench:seed', '--members=2', '--threads=1']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Refusing', $out);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE username LIKE 'bench%'"));
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function console(array $argv): array
    {
        return $this->consoleOn($this->app(), $argv);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function consoleOn(Application $app, array $argv): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new ConsoleApplication($app)->run($argv, new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }
}
