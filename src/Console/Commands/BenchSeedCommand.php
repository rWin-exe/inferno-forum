<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Admin\Maintenance;
use Inferno\Cache\Cache;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Permission\PermissionService;
use Inferno\User\PasswordHasher;
use Inferno\User\SystemGroup;
use Inferno\User\UsernamePolicy;
use Override;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Fills a board with members, threads and posts for load and speed tests:
 * written straight into the database in large batches, then the counters,
 * forum totals and the search index are rebuilt the usual way. Posts spread
 * over three years, replies per thread follow a long-tailed distribution with
 * a few very long threads, and messages come from a pool rendered once by the
 * formatter. The same seed gives the same board.
 *
 * Every member's password is "bench-password-1". Refused in production.
 */
#[AsCommand(
    name: 'bench:seed',
    description: 'Fill a board with many members, threads and posts for load tests (refused in production)',
    usage: 'bench:seed [--members=1000] [--threads=5000] [--replies=10] [--seed=7] [--no-search]',
)]
final class BenchSeedCommand extends Command
{
    private const int BATCH = 1000;

    private const string WORDS = 'forum thread post reply garden seed compost kettle bicycle river mountain coffee recipe bread '
        . 'database index query cache template session token permission member alert search engine latency throughput '
        . 'keyboard focus contrast layout grid weather station sensor battery solar panel window door roof brick timber';

    public function __construct(
        private readonly Application $app,
        private readonly Connection $db,
        private readonly UsernamePolicy $usernames,
        private readonly PasswordHasher $hasher,
        private readonly PermissionService $permissions,
        private readonly MessageRenderer $renderer,
        private readonly Maintenance $maintenance,
        private readonly Cache $cache,
        private readonly Clock $clock,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        if ($this->app->environment->isProduction()) {
            $output->error('Refusing to fill a production board with test content.');
            return self::FAILURE;
        }
        $members = $this->count($input, 'members', 1000);
        $threads = $this->count($input, 'threads', 5000);
        $replies = $this->count($input, 'replies', 10);
        if ($members < 1 || $threads < 0 || $replies < 0) {
            $output->error('--members must be at least 1; --threads and --replies cannot be negative.');
            return self::FAILURE;
        }
        $forums = array_map(intval(...), $this->db->column("SELECT id FROM nodes WHERE node_type = 'forum' AND allow_posting = 1 ORDER BY id"));
        if ($forums === []) {
            $output->error('The board has no forum that takes posts.');
            return self::FAILURE;
        }

        $random = new Randomizer(new Xoshiro256StarStar($this->count($input, 'seed', 7)));
        $started = microtime(true);
        $now = $this->clock->timestamp();

        $userIds = $this->seedMembers($members, $random, $now);
        $output->info(sprintf('%d members (%.1f s)', count($userIds), microtime(true) - $started));

        $names = [];
        foreach ($this->db->select('SELECT id, username FROM users WHERE id IN (?)', [$userIds]) as $row) {
            $names[(int) $row['id']] = (string) $row['username'];
        }
        $pool = $this->messagePool($random);
        $posts = 0;
        for ($done = 0; $done < $threads; $done += self::BATCH) {
            $posts += $this->seedThreads(min(self::BATCH, $threads - $done), $replies, $forums, $userIds, $names, $pool, $random, $now);
            $output->info(sprintf('%d threads, %d posts (%.1f s)', min($done + self::BATCH, $threads), $posts, microtime(true) - $started));
        }
        foreach (['threads', 'posts'] as $table) {
            $this->resetIdentity($table);
        }

        $this->db->refreshStatistics(['users', 'nodes', 'threads', 'posts']);
        $this->maintenance->rebuildForums();
        $this->maintenance->rebuildMembers();
        $output->info(sprintf('Counters rebuilt (%.1f s)', microtime(true) - $started));
        if (!$input->flag('no-search')) {
            $output->info(sprintf('%d posts indexed for search (%.1f s)', $this->maintenance->rebuildSearch(), microtime(true) - $started));
        }
        $this->cache->clear();
        $output->success(sprintf('Done in %.1f s. Every new member\'s password is "bench-password-1".', microtime(true) - $started));
        return self::SUCCESS;
    }

    /**
     * @return list<int> ids of the new members
     */
    private function seedMembers(int $count, Randomizer $random, int $now): array
    {
        // One hash for all: hashing each password would take longer than everything else.
        $hash = $this->hasher->hash('bench-password-1');
        $combination = $this->permissions->combinationIdFor([SystemGroup::Registered->value]);
        $base = (int) $this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM users');
        $this->db->transaction(function (Connection $db) use ($count, $random, $now, $hash, $combination, $base): void {
            $rows = [];
            for ($i = 1; $i <= $count; $i++) {
                $name = 'bench' . ($base + $i);
                $rows[] = [
                    'username' => $name, 'username_key' => $this->usernames->key($name), 'username_skeleton' => $this->usernames->skeleton($name),
                    'email' => $name . '@bench.invalid', 'password_hash' => $hash, 'primary_group_id' => SystemGroup::Registered->value,
                    'permission_combination_id' => $combination,
                    'created_at' => $now - $random->getInt(30, 1100) * 86400, 'last_activity_at' => $now - $random->getInt(0, 900) * 86400,
                    'email_verified_at' => $now - 30 * 86400, 'email_confirmed_at' => $now - 30 * 86400,
                ];
                if (count($rows) === self::BATCH) {
                    $db->insertMany('users', $rows);
                    $rows = [];
                }
            }
            $db->insertMany('users', $rows);
        });
        return array_map(intval(...), $this->db->column('SELECT id FROM users WHERE id > ? ORDER BY id', [$base]));
    }

    /**
     * @param list<int> $forums
     * @param list<int> $userIds
     * @param array<int, string> $names
     * @param list<array{string, string}> $pool
     * @return int posts written
     */
    private function seedThreads(int $count, int $averageReplies, array $forums, array $userIds, array $names, array $pool, Randomizer $random, int $now): int
    {
        return $this->db->transaction(function (Connection $db) use ($count, $averageReplies, $forums, $userIds, $names, $pool, $random, $now): int {
            $version = $this->renderer->version();
            $nextThread = (int) $db->scalar('SELECT COALESCE(MAX(id), 0) FROM threads') + 1;
            $nextPost = (int) $db->scalar('SELECT COALESCE(MAX(id), 0) FROM posts') + 1;
            $start = $now - 3 * 365 * 86400;
            $threadRows = [];
            $postRows = [];
            $written = 0;
            for ($i = 0; $i < $count; $i++) {
                $threadId = $nextThread++;
                $created = $random->getInt($start, $now - 3600);
                // Long-tailed: most threads get a few replies, one in a thousand gets thousands.
                $replies = $random->getInt(0, 999) === 0
                    ? $random->getInt(1500, 3000)
                    : (int) floor(-log(max(1e-9, $random->getFloat(0, 1))) * $averageReplies);
                $author = $userIds[$random->getInt(0, count($userIds) - 1)];
                $time = $created;
                $first = $nextPost;
                $lastUser = $author;
                // Replies spread over the thread's lifetime, never into the future.
                $gap = max(60, intdiv($now - 60 - $created, $replies + 1));
                for ($position = 0; $position <= $replies; $position++) {
                    $userId = $position === 0 ? $author : $userIds[$random->getInt(0, count($userIds) - 1)];
                    $time = $position === 0 ? $created : min($now - 60, $time + $random->getInt(intdiv($gap, 10) + 1, $gap));
                    [$source, $html] = $pool[$random->getInt(0, count($pool) - 1)];
                    $postRows[] = [
                        'id' => $nextPost++, 'thread_id' => $threadId, 'user_id' => $userId, 'username' => $names[$userId] ?? '',
                        'created_at' => $time, 'position' => $position, 'message' => $source, 'message_html' => $html,
                        'render_version' => $version, 'ip' => '',
                    ];
                    $lastUser = $userId;
                    if (count($postRows) === self::BATCH) {
                        $db->insertMany('posts', $postRows);
                        $written += count($postRows);
                        $postRows = [];
                    }
                }
                $threadRows[] = [
                    'id' => $threadId, 'node_id' => $forums[$random->getInt(0, count($forums) - 1)], 'user_id' => $author, 'username' => $names[$author] ?? '',
                    'title' => mb_substr(self::sentence($random, $random->getInt(3, 9)), 0, 150), 'created_at' => $created,
                    'reply_count' => $replies, 'view_count' => $replies * 9 + $random->getInt(5, 200),
                    'first_post_id' => $first, 'last_post_id' => $nextPost - 1, 'last_post_at' => $time, 'bumped_at' => $time,
                    'last_post_user_id' => $lastUser, 'last_post_username' => $names[$lastUser] ?? '',
                ];
            }
            $db->insertMany('threads', $threadRows);
            $db->insertMany('posts', $postRows);
            return $written + count($postRows);
        });
    }

    /**
     * Messages rendered once by the formatter: paragraphs, and now and then code and lists.
     *
     * @return list<array{string, string}> source => HTML
     */
    private function messagePool(Randomizer $random): array
    {
        $pool = [];
        for ($i = 0; $i < 300; $i++) {
            $paragraphs = [];
            for ($p = 0, $n = $random->getInt(1, 4); $p < $n; $p++) {
                $paragraphs[] = self::sentence($random, $random->getInt(8, 40)) . ' ' . self::sentence($random, $random->getInt(5, 20));
            }
            if ($i % 7 === 0) {
                $paragraphs[] = "```php\n\$doubled = array_map(fn (int \$v): int => \$v * 2, \$list);\n```";
            }
            if ($i % 5 === 0) {
                $paragraphs[] = '- ' . self::sentence($random, 4) . "\n- **" . self::sentence($random, 3) . '**';
            }
            $source = implode("\n\n", $paragraphs);
            $pool[] = [$source, $this->renderer->render($source)->html];
        }
        return $pool;
    }

    private static function sentence(Randomizer $random, int $words): string
    {
        $vocabulary = explode(' ', self::WORDS);
        $picked = [];
        for ($i = 0; $i < $words; $i++) {
            $picked[] = $vocabulary[$random->getInt(0, count($vocabulary) - 1)];
        }
        return ucfirst(implode(' ', $picked)) . '.';
    }

    private function count(Input $input, string $name, int $default): int
    {
        $value = $input->option($name);
        return $value !== null && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $default;
    }

    /** After rows with explicit ids, PostgreSQL's sequence has to continue after them. */
    private function resetIdentity(string $table): void
    {
        $sql = $this->db->dialect->resetIdentity($table);
        if ($sql !== null) {
            $this->db->scalar($sql);
        }
    }
}
