<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Appearance\AppearanceService;
use Inferno\Console\Command;
use Inferno\Console\Commands\StorageCheckCommand;
use Inferno\Console\Commands\StorageCopyCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Kernel\Application;
use Inferno\Kernel\Config;
use Inferno\Kernel\Paths;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Storage\FileRemover;
use Inferno\Storage\StorageCopier;
use Inferno\Storage\Stores;
use Inferno\Support\Logger;
use Inferno\Tests\Support\FakeS3;
use Inferno\Tests\Support\MemoryStore;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * bin/inferno storage:copy, which moves a board's files into a bucket (here
 * the S3 stand-in, tests/Support/s3-server.php) and back, storage:check,
 * and the file storage line of the system status.
 */
#[RequiresPhpExtension('curl')]
final class StorageCommandsTest extends ForumTestCase
{
    private const string ROOT = 'inferno-test-root-';
    private const string LOGO = 'logo-0123456789abcdef-320x80.webp';

    private static ?FakeS3 $s3 = null;
    /** @var list<string> */
    private array $roots = [];
    private ?Stores $stores = null;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$s3 = FakeS3::start();
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        self::$s3?->stop();
        self::$s3 = null;
        parent::tearDownAfterClass();
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::removeRoot($root);
        }
        parent::tearDown();
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        if ($this->stores !== null) {
            $app->container->instance(Stores::class, $this->stores);
        }
        return $app;
    }

    public function testCopyMovesEveryFileIntoTheBucketAndBack(): void
    {
        $root = $this->root();
        $mira = $this->createMember('Mira');
        $this->attachment($root, 'ab/one.png', 'image/png', 'PNG bytes', 'thumbnail bytes');
        $this->attachment(null, 'ab/lost.pdf', 'application/pdf', 'never written');
        static::$db->update('users', ['avatar_version' => 3], ['id' => $mira->id]);
        $this->write($root, "public/data/avatars/0/{$mira->id}-sm.webp", 'small avatar');
        $this->write($root, "public/data/avatars/0/{$mira->id}-lg.webp", 'large avatar');
        $this->app()->container->get(Settings::class)->save([Setting::Logo->value => self::LOGO]);
        $this->write($root, 'public/data/appearance/' . self::LOGO, 'logo bytes');

        [$code, $output] = $this->copy($root);
        self::assertSame(Command::SUCCESS, $code, $output);
        self::assertSame([5, 0, 1, 0], self::counts($output), $output);
        self::assertStringContainsString('attachments/ab/lost.pdf: not found where it is copied from', $output);
        self::assertStringContainsString('Next: set "driver" => "s3" under "storage" in config/local.php on every web server', $output);

        $bucket = $this->bucket($root);
        self::assertSame('PNG bytes', $bucket->attachments->get('ab/one.png'));
        self::assertSame('thumbnail bytes', $bucket->attachments->get('ab/one.png.thumb.webp'));
        self::assertSame('small avatar', $bucket->avatars->get("0/{$mira->id}-sm.webp"));
        self::assertSame('logo bytes', $bucket->appearance->get(self::LOGO));
        self::assertSame(['size' => 9, 'type' => 'image/png'], $bucket->s3?->head('board/attachments/ab/one.png'));
        self::assertFileExists($root . '/storage/attachments/ab/one.png', 'Nothing is removed where the files come from.');

        // A second run (after the switch) only copies what is new.
        $this->attachment($root, 'cd/two.txt', 'text/plain', 'uploaded in between');
        [$code, $output] = $this->copy($root);
        self::assertSame(Command::SUCCESS, $code, $output);
        self::assertSame([1, 5, 1, 0], self::counts($output), $output);

        // And back onto another server's disk; a dry run first copies nothing.
        $other = $this->root();
        [$code, $output] = $this->copy($other, ['--to-local', '--dry-run']);
        self::assertSame([6, 0, 1, 0], self::counts($output), $output);
        self::assertFileDoesNotExist($other . '/storage/attachments/ab/one.png');
        [$code, $output] = $this->copy($other, ['--to-local']);
        self::assertSame(Command::SUCCESS, $code, $output);
        self::assertSame('PNG bytes', file_get_contents($other . '/storage/attachments/ab/one.png'));
        self::assertSame('uploaded in between', file_get_contents($other . '/storage/attachments/cd/two.txt'));
        self::assertSame('large avatar', file_get_contents($other . "/public/data/avatars/0/{$mira->id}-lg.webp"));
        self::assertSame('logo bytes', file_get_contents($other . '/public/data/appearance/' . self::LOGO));
    }

    public function testCopyNeedsTheBucketsSettings(): void
    {
        [$code, $output] = $this->copy($this->root(), [], ['bucket' => '']);
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('The bucket is not set up: storage.s3.bucket is not set.', $output);
    }

    public function testCheckWritesReadsAndRemovesATestFileInEachStore(): void
    {
        $avatars = new MemoryStore();
        $stores = new Stores(new MemoryStore(), $avatars, new MemoryStore(), remote: true, appearanceCopies: new MemoryStore());
        [$code, $output] = $this->check($stores);
        self::assertSame(Command::SUCCESS, $code, $output);
        self::assertStringContainsString('Files can be written, read and removed in every store.', $output);
        self::assertSame([], $avatars->files, 'The test files are gone again.');

        $avatars->down = true;
        static::$db->insert('file_deletions', ['store' => 'avatars', 'file_key' => '0/1-sm.webp', 'attempts' => 1, 'created_at' => 1]);
        [$code, $output] = $this->check($stores);
        self::assertSame(Command::FAILURE, $code);
        self::assertMatchesRegularExpression('/avatars\s+memory:\/\/test-bucket\s+The test bucket cannot be reached\./', $output);
        self::assertStringContainsString('1 file waits to be removed', $output);
        self::assertStringContainsString('One store does not work.', $output);

        // Against the S3 stand-in, through the real client.
        $bucket = $this->bucket($this->root());
        [$code, $output] = $this->check($bucket);
        self::assertSame(Command::SUCCESS, $code, $output);
        self::assertMatchesRegularExpression('/copies of the look\s+\S+\/public\/data\/appearance\s+OK/', $output);
        self::assertMatchesRegularExpression('/attachments\s+http:\/\/127\.0\.0\.1:\d+\/test-bucket\/board\/attachments\/\s+OK \(\d+ ms\)/', $output);

        $broken = Stores::fromConfig(new Config(['storage' => ['driver' => 's3', 's3' => self::fakeS3()->settings(['bucket' => ''])]]), new Paths($this->root()));
        [$code, $output] = $this->check($broken);
        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('storage.s3.bucket is not set.', $output);
    }

    public function testTheSystemStatusNamesWhereFilesAreKept(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertSee('File storage')->assertSee('This server’s disk (storage/attachments, public/data)');

        $this->stores = Stores::fromConfig(new Config(['storage' => ['driver' => 's3', 's3' => self::fakeS3()->settings(['secret' => ''])]]), new Paths($this->root()));
        $admin->get('/admin/system')->assertOk()->assertSee('storage.s3.secret is not set.')->assertSee('Uploads, avatars and changes to the board’s look fail');

        $this->stores = $this->bucket($this->root());
        static::$db->insert('file_deletions', ['store' => 'attachments', 'file_key' => 'a/b.png', 'attempts' => 2, 'created_at' => 1]);
        $admin->get('/admin/system')->assertOk()->assertSee('S3 bucket http://127.0.0.1:' . self::fakeS3()->port . '/test-bucket')
            ->assertSee('1 file could not be removed from storage yet');
    }

    /**
     * @param list<string> $options
     * @param array<string, mixed> $settings
     * @return array{int, string}
     */
    private function copy(string $root, array $options = [], array $settings = []): array
    {
        $command = new StorageCopyCommand(
            new StorageCopier(static::$db, $this->app()->container->get(AppearanceService::class)),
            new Config(['storage' => ['driver' => 'local', 's3' => self::fakeS3()->settings($settings + ['prefix' => 'board'])]]),
            new Paths($root),
        );
        return self::execute($command, $options);
    }

    /** @return array{int, string} */
    private function check(Stores $stores): array
    {
        $app = $this->app();
        return self::execute(new StorageCheckCommand($stores, new FileRemover($stores, static::$db, $this->clock, $app->container->get(Logger::class)), $app->paths));
    }

    /**
     * @param list<string> $options
     * @return array{int, string}
     */
    private static function execute(Command $command, array $options = []): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = $command->run(new Input($options, false), new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    /**
     * The numbers in the summary: copied, already there, not found, failed.
     *
     * @return list<int>
     */
    private static function counts(string $output): array
    {
        self::assertSame(1, preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/m', $output, $m), $output);
        return array_map(intval(...), array_slice($m, 1));
    }

    private function bucket(string $root): Stores
    {
        return Stores::s3(self::fakeS3()->settings(['prefix' => 'board']), new Paths($root));
    }

    private static function fakeS3(): FakeS3
    {
        self::assertNotNull(self::$s3);
        return self::$s3;
    }

    private function attachment(?string $root, string $key, string $mime, string $contents, ?string $thumbnail = null): void
    {
        static::$db->insert('attachments', [
            'user_id' => 1, 'content_type' => 'post', 'content_id' => 1, 'temp_key' => '', 'filename' => basename($key),
            'extension' => pathinfo($key, PATHINFO_EXTENSION), 'mime' => $mime, 'file_size' => strlen($contents), 'width' => 0, 'height' => 0,
            'file_hash' => hash('sha256', $contents), 'storage_key' => $key, 'has_thumbnail' => $thumbnail !== null, 'view_count' => 0,
            'created_at' => 1_800_000_000, 'animated' => false,
        ]);
        if ($root !== null) {
            $this->write($root, 'storage/attachments/' . $key, $contents);
            if ($thumbnail !== null) {
                $this->write($root, 'storage/attachments/' . $key . '.thumb.webp', $thumbnail);
            }
        }
    }

    private function write(string $root, string $path, string $contents): void
    {
        $file = $root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o755, true);
        }
        file_put_contents($file, $contents);
    }

    /** A board directory of its own: where this "server" keeps files on its disk. */
    private function root(): string
    {
        $root = sys_get_temp_dir() . '/' . self::ROOT . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($root);
        $this->roots[] = $root;
        return $root;
    }

    /** Removes a directory root() made, and nothing outside it. */
    private static function removeRoot(string $root): void
    {
        if (!str_starts_with($root, sys_get_temp_dir() . '/' . self::ROOT) || strlen($root) <= strlen(sys_get_temp_dir() . '/' . self::ROOT) || !is_dir($root) || is_link($root)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            $entry->isDir() && !$entry->isLink() ? rmdir($path) : unlink($path);
        }
        rmdir($root);
    }
}
