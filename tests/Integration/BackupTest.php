<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Backup\BackupCrypto;
use Inferno\Backup\BackupRestorer;
use Inferno\Backup\BackupWriter;
use Inferno\Backup\FileLinks;
use Inferno\Console\Command;
use Inferno\Console\Commands\BackupCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Connection;
use Inferno\Kernel\Paths;
use Inferno\Storage\Stores;
use Inferno\User\AvatarService;
use RuntimeException;
use ZipArchive;

/**
 * A backup of the test database (whichever kind the suite runs on) restored
 * into a new SQLite database: the move between databases the backup is for.
 */
final class BackupTest extends ForumTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/inferno-test-backup-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        // Only this test's own directory under the system's temporary directory.
        if (str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-test-backup-') && is_dir($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    public function testABackupRestoresIntoAnotherDatabaseWithEverything(): void
    {
        $admin = $this->adminClient();
        $thread = $this->startThread($admin, 'Grüße aus Köln 🔥', "Ein Beitrag mit Umlauten: äöü ß, und 日本語.\n\nZweiter Absatz.");
        $this->reply($this->memberClient('Mira'), $thread, 'Eine Antwort darauf.');
        // An avatar, as a file in storage.
        $avatars = $this->app()->container->get(Stores::class)->named('avatars');
        foreach (array_keys(AvatarService::SIZES) as $size) {
            $avatars->putContents(AvatarService::key(1, $size), "avatar {$size}", 'image/webp');
        }
        static::$db->execute('UPDATE users SET avatar_version = 1 WHERE id = 1');
        $file = $this->directory . '/backup.zip';
        $summary = $this->app()->container->get(BackupWriter::class)->write($file);
        self::assertGreaterThan(50, $summary['tables']);
        self::assertSame(count(AvatarService::SIZES), $summary['files']);
        // Gone from storage, as on a new server.
        foreach (array_keys(AvatarService::SIZES) as $size) {
            $avatars->delete(AvatarService::key(1, $size));
        }

        $zip = new ZipArchive();
        self::assertTrue($zip->open($file));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $zip->close();
        self::assertIsArray($manifest);
        self::assertArrayHasKey('posts', $manifest['tables']);
        // Sessions would sign people in with a stolen backup; the search index is rebuilt instead.
        self::assertArrayNotHasKey('sessions', $manifest['tables']);
        self::assertArrayNotHasKey('search_index', $manifest['tables']);

        $target = $this->sqlite('restored.sqlite');
        $result = $this->appOn($target)->container->get(BackupRestorer::class)->restore($file);
        self::assertSame([], $result['warnings']);
        self::assertSame(count(AvatarService::SIZES), $result['files']);
        foreach (array_keys(AvatarService::SIZES) as $size) {
            self::assertSame("avatar {$size}", $avatars->get(AvatarService::key(1, $size)));
            $avatars->delete(AvatarService::key(1, $size));
        }
        foreach (['users', 'threads', 'posts', 'nodes', 'permission_entries', 'options'] as $table) {
            self::assertSame(
                (int) $this->scalar("SELECT COUNT(*) FROM {$table}"),
                (int) $target->scalar("SELECT COUNT(*) FROM {$table}"),
                $table,
            );
        }
        self::assertSame('Grüße aus Köln 🔥', $target->scalar('SELECT title FROM threads WHERE id = ?', [$thread]));
        self::assertStringContainsString('日本語', (string) $target->scalar('SELECT message FROM posts WHERE thread_id = ? ORDER BY id LIMIT 1', [$thread]));
        // The search index is built again, and new rows continue after the restored ones.
        self::assertGreaterThan(0, (int) $target->scalar('SELECT COUNT(*) FROM search_index'));
        $next = $target->insert('tags', ['name' => 'after-restore', 'name_key' => 'after-restore', 'use_count' => 0, 'created_at' => 1]);
        self::assertGreaterThan((int) $target->scalar("SELECT COALESCE(MAX(id), 0) FROM tags WHERE name_key <> 'after-restore'"), $next);
        self::assertSame((int) $this->scalar('SELECT COUNT(*) FROM migrations'), (int) $target->scalar('SELECT COUNT(*) FROM migrations'));

        // A database that is not empty is refused, and replaced only when asked.
        try {
            $this->appOn($target)->container->get(BackupRestorer::class)->restore($file);
            self::fail('Restoring over a board went through.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('not empty', $e->getMessage());
        }
        $again = $this->appOn($target)->container->get(BackupRestorer::class)->restore($file, force: true);
        self::assertSame($result['rows'], $again['rows']);
        self::assertSame(1, (int) $target->scalar("SELECT COUNT(*) FROM threads WHERE id = ?", [$thread]));
    }

    /** No second copy of every upload: the files get another name until the archive has them. */
    public function testFilesAreHeldByLinksAndStayAsTheyWere(): void
    {
        $avatars = $this->app()->container->get(Stores::class)->named('avatars');
        $keys = array_map(static fn (string $size): string => AvatarService::key(1, $size), array_keys(AvatarService::SIZES));
        foreach ($keys as $key) {
            $avatars->putContents($key, "avatar {$key}", 'image/webp');
        }
        static::$db->execute('UPDATE users SET avatar_version = 1 WHERE id = 1');
        $links = $this->app()->container->get(Paths::class)->storage(BackupWriter::LINKS);
        // What a backup that was killed left behind, a day and more ago, and one that may still run.
        [$old, $recent] = ["{$links}/00000000000000aa", "{$links}/00000000000000bb"];
        foreach ([$old, $recent] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o700, true);
            }
            file_put_contents("{$directory}/0", 'x');
        }
        touch($old, time() - 90_000);

        $during = [];
        $file = $this->directory . '/backup.zip';
        try {
            $summary = $this->app()->container->get(BackupWriter::class)->write($file, progress: function (string $what) use (&$during, $links, $old, $recent, $avatars, $keys): void {
                if ($what !== 'files') {
                    return;
                }
                foreach (array_diff(glob("{$links}/*", GLOB_ONLYDIR) ?: [], [$old, $recent]) as $directory) {
                    $during['modes'][] = decoct(fileperms($directory) & 0o777);
                    foreach (glob("{$directory}/*") ?: [] as $name) {
                        $during['names'][] = stat($name)['nlink'] ?? 0;
                    }
                }
                $during['copies'] = count(self::temporaryFilesWith('inferno-backup-file-', 'avatar'));
                // Deleted and replaced before the archive is written.
                $avatars->delete($keys[0]);
                $avatars->putContents($keys[1], 'a new picture', 'image/webp');
            });
            self::assertSame(['modes' => ['700'], 'names' => array_fill(0, count($keys), 2), 'copies' => 0], $during);
            self::assertSame([count($keys), 0], [$summary['files'], $summary['missing']]);
            $zip = new ZipArchive();
            $zip->open($file);
            foreach ($keys as $key) {
                self::assertSame("avatar {$key}", $zip->getFromName("files/avatars/{$key}"));
            }
            $zip->close();
            clearstatcache();
            self::assertSame([false, true], [is_dir($old), is_dir($recent)]);
            self::assertSame([$recent], glob("{$links}/*"));
            self::assertSame('a new picture', $avatars->get($keys[1]), 'The board’s own files are untouched.');
        } finally {
            foreach ([$old, $recent] as $directory) {
                if (is_file("{$directory}/0")) {
                    unlink("{$directory}/0");
                }
                if (is_dir($directory)) {
                    rmdir($directory);
                }
            }
            @rmdir($links);
        }
    }

    public function testFilesAreCopiedWhereLinksDoNotWork(): void
    {
        $source = $this->directory . '/picture';
        file_put_contents($source, 'picture');
        // A file where the directory should be: nothing can be linked there.
        $links = new FileLinks($source);
        self::assertNull($links->hold($source));
        $links->release();
        self::assertSame('picture', file_get_contents($source));

        $links = new FileLinks($this->directory . '/links');
        self::assertNull($links->hold($this->directory . '/missing'));
        $name = $links->hold($source);
        self::assertIsString($name);
        unlink($source);
        self::assertSame('picture', file_get_contents($name));
        $links->release();
        self::assertDirectoryDoesNotExist($this->directory . '/links');
    }

    public function testAnEncryptedBackupNeedsItsPassphrase(): void
    {
        $file = $this->directory . '/backup.zip.enc';
        $this->app()->container->get(BackupWriter::class)->write($file, withFiles: false, passphrase: 'correct horse battery staple');
        self::assertStringStartsWith("INFERNO-BACKUP-ENC\x01", (string) file_get_contents($file, length: 19));

        $target = $this->sqlite('encrypted.sqlite');
        $restorer = $this->appOn($target)->container->get(BackupRestorer::class);
        foreach ([null, 'wrong horse'] as $passphrase) {
            try {
                $restorer->restore($file, $passphrase);
                self::fail('An encrypted backup was restored without its passphrase.');
            } catch (RuntimeException) {
            }
        }
        $result = $restorer->restore($file, 'correct horse battery staple');
        self::assertSame((int) $this->scalar('SELECT COUNT(*) FROM users'), (int) $target->scalar('SELECT COUNT(*) FROM users'));
        self::assertGreaterThan(0, $result['rows']);
    }

    public function testNothingStaysOfABackupThatStopsHalfway(): void
    {
        $name = 'Halfway' . bin2hex(random_bytes(4));
        $this->createMember($name);
        $file = $this->directory . '/backup.zip';
        $stop = static function (string $what): void {
            if ($what === 'users') {
                throw new RuntimeException('The disk is full.');
            }
        };
        foreach ([null, 'correct horse battery staple'] as $passphrase) {
            try {
                $this->app()->container->get(BackupWriter::class)->write($file, withFiles: false, passphrase: $passphrase, progress: $stop);
                self::fail('The backup went on.');
            } catch (RuntimeException $e) {
                self::assertSame('The disk is full.', $e->getMessage());
            }
            self::assertSame([], glob($this->directory . '/*'));
            self::assertSame([], self::temporaryFilesWith('inferno-backup-', $name));
        }
        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('No backup made with bin/inferno backup yet');
    }

    public function testNothingStaysOfADamagedBackupThatWasDecryptedInPart(): void
    {
        $secret = 'secret-' . bin2hex(random_bytes(8));
        $plain = $this->directory . '/plain.zip';
        $file = $this->directory . '/backup.zip.enc';
        file_put_contents($plain, $secret . random_bytes(200_000));
        BackupCrypto::encrypt($plain, $file, 'correct horse battery staple');
        // The first blocks can be read, then the file ends.
        file_put_contents($file, substr((string) file_get_contents($file), 0, 150_000));

        try {
            $this->appOn($this->sqlite('damaged.sqlite'))->container->get(BackupRestorer::class)->restore($file, 'correct horse battery staple');
            self::fail('A damaged backup was restored.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('damaged', $e->getMessage());
        }
        self::assertSame([], self::temporaryFilesWith('inferno-restore-', $secret));
    }

    public function testABackupIsReadableForItsOwnerOnlyFromTheStart(): void
    {
        $file = $this->directory . '/backup.zip';
        $modes = [];
        $before = umask(0);
        try {
            foreach ([null, 'correct horse battery staple'] as $passphrase) {
                $this->app()->container->get(BackupWriter::class)->write($file, withFiles: false, passphrase: $passphrase, progress: function () use (&$modes, $file): void {
                    $modes[] = decoct(fileperms($file . '.part') & 0o777);
                });
                clearstatcache();
                $modes[] = decoct(fileperms($file) & 0o777);
            }
        } finally {
            umask($before);
        }
        self::assertSame(['600'], array_values(array_unique($modes)));
        self::assertSame([$file], glob($this->directory . '/*'));
    }

    public function testTheCommandKeepsTheNewestBackupsOfADirectory(): void
    {
        foreach (['2023-01-01-000000.zip', '2023-01-02-000000.zip.enc', '2023-01-03-000000.zip', '2023-01-03-000000.zip.part', '2023-01-04-000000.zip.part'] as $name) {
            file_put_contents("{$this->directory}/inferno-backup-{$name}", 'older');
        }
        file_put_contents($this->directory . '/notes.txt', 'not a backup');
        touch($this->directory . '/inferno-backup-2023-01-03-000000.zip.part', $this->clock->timestamp() - 90_000);
        touch($this->directory . '/inferno-backup-2023-01-04-000000.zip.part', $this->clock->timestamp() - 600);

        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $code = $this->app()->container->get(BackupCommand::class)->run(new Input(["--dir={$this->directory}", '--keep=2', '--without-files'], false), new Output($stream));
        rewind($stream);
        self::assertSame(Command::SUCCESS, $code, (string) stream_get_contents($stream));

        $today = 'inferno-backup-' . gmdate('Y-m-d-His', $this->clock->timestamp()) . '.zip';
        $left = array_map(basename(...), glob($this->directory . '/*') ?: []);
        sort($left);
        $expected = ['inferno-backup-2023-01-03-000000.zip', 'inferno-backup-2023-01-04-000000.zip.part', $today, 'notes.txt'];
        sort($expected);
        self::assertSame($expected, $left);
    }

    public function testTheSystemPageShowsTheLastBackup(): void
    {
        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('No backup made with bin/inferno backup yet');
        $this->app()->container->get(BackupWriter::class)->write($this->directory . '/backup.zip', withFiles: false);
        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Last backup')->assertDontSee('No backup made with bin/inferno backup yet');
    }

    /** @return list<string> the temporary files that hold a text only this test knows (others may be running) */
    private static function temporaryFilesWith(string $prefix, string $text): array
    {
        return array_values(array_filter(
            glob(sys_get_temp_dir() . "/{$prefix}*") ?: [],
            static fn (string $path): bool => str_contains((string) @file_get_contents($path), $text),
        ));
    }

    private function sqlite(string $name): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->directory . '/' . $name]);
    }
}
