<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Http\UploadedFile;
use Inferno\Kernel\Application;
use Inferno\Storage\LocalStore;
use Inferno\Storage\Stores;
use Inferno\System\BackgroundTasks;
use Inferno\Tests\Support\MemoryStore;
use Inferno\Tests\Support\Photo;
use Override;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use ZipArchive;

/**
 * A board whose files are kept in a bucket that several web servers share:
 * attachments, avatars and the files of the board's look go there and come
 * back from there, nothing depends on a file on this server's disk, and a
 * bucket that cannot be reached costs a clear error, not lost files.
 */
final class FileStorageTest extends ForumTestCase
{
    private const string COPIES = 'inferno-test-copies-';

    private MemoryStore $attachments;
    private MemoryStore $avatars;
    private MemoryStore $appearance;
    /** This server's copies of the appearance files (public/data/appearance on a real board). */
    private string $copies = '';
    /** @var list<string> */
    private array $temporary = [];

    #[Override]
    protected function setUp(): void
    {
        $this->attachments = new MemoryStore();
        $this->avatars = new MemoryStore();
        $this->appearance = new MemoryStore();
        $this->copies = sys_get_temp_dir() . '/' . self::COPIES . getmypid() . '-' . bin2hex(random_bytes(4));
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        // Only this test's own directory, which holds files and nothing else.
        if (str_starts_with($this->copies, sys_get_temp_dir() . '/' . self::COPIES) && is_dir($this->copies)) {
            array_map(unlink(...), array_filter(glob($this->copies . '/*') ?: [], is_file(...)));
            rmdir($this->copies);
        }
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        $app->container->instance(Stores::class, new Stores(
            $this->attachments,
            $this->avatars,
            $this->appearance,
            remote: true,
            appearanceCopies: new LocalStore($this->copies, 0o755, 0o644),
        ));
        return $app;
    }

    public function testAttachmentsGoToTheBucketAndAreSentFromIt(): void
    {
        $mira = $this->memberClient('Mira');
        $key = 'n1-5-bucket';
        $data = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('photo.png', $this->png(900, 300))])->assertOk()->json();
        $stored = (string) $this->scalar('SELECT storage_key FROM attachments WHERE id = ?', [$data['id']]);
        self::assertArrayHasKey($stored, $this->attachments->files);
        self::assertArrayHasKey($stored . '.thumb.webp', $this->attachments->files);
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/storage/attachments/' . $stored, 'Nothing is kept on this server.');
        $mira->post('/forums/5/post-thread', ['title' => 'Kept in a bucket', 'message' => '[attach=' . $data['id'] . ']', 'attachment_key' => $key])->assertRedirect();

        $file = $this->attachments->files[$stored]['contents'];
        $size = strlen($file);
        $url = '/attachments/' . $data['id'];
        $whole = $this->newClient()->get($url)->assertOk();
        self::assertSame($file, $whole->body());
        self::assertSame((string) $size, $whole->header('Content-Length'));
        self::assertSame('bytes', $whole->header('Accept-Ranges'));
        $etag = (string) $whole->header('ETag');

        $first = $this->newClient()->get($url, ['Range' => 'bytes=0-9'])->assertStatus(206);
        self::assertSame(substr($file, 0, 10), $first->body());
        self::assertSame("bytes 0-9/{$size}", $first->header('Content-Range'));
        self::assertSame('10', $first->header('Content-Length'));
        $last = $this->newClient()->get($url, ['Range' => 'bytes=-5'])->assertStatus(206);
        self::assertSame(substr($file, -5), $last->body());
        $middle = $this->newClient()->get($url, ['Range' => 'bytes=20-29'])->assertStatus(206);
        self::assertSame(substr($file, 20, 10), $middle->body());
        $this->newClient()->get($url, ['Range' => 'bytes=' . ($size + 10) . '-'])->assertStatus(416)->assertHeader('Content-Range', "bytes */{$size}");
        // A range for an older version of the file is answered with the whole file.
        self::assertSame($file, $this->newClient()->get($url, ['Range' => 'bytes=0-9', 'If-Range' => '"older"'])->assertOk()->body());
        $this->newClient()->get($url, ['If-None-Match' => $etag])->assertStatus(304);

        $thumbnail = $this->newClient()->get($url . '/thumbnail')->assertOk();
        self::assertSame($this->attachments->files[$stored . '.thumb.webp']['contents'], $thumbnail->body());
        // The whole file, the range from the start and the If-Range answer count; the pieces further in do not.
        self::assertSame(3, (int) $this->scalar('SELECT view_count FROM attachments WHERE id = ?', [$data['id']]));
    }

    public function testABucketThatCannotBeReachedGivesAClearAnswer(): void
    {
        $mira = $this->memberClient('Mira');
        $this->attachments->down = true;
        $refused = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-down'], ['file' => $this->file('photo.png', $this->png(300, 200))])->assertStatus(422)->json();
        self::assertSame('The upload failed. Please try again.', $refused['error']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'), 'No attachment without its file.');

        $this->attachments->down = false;
        $data = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-down'], ['file' => $this->file('photo.png', $this->png(300, 200))])->assertOk()->json();
        $this->attachments->down = true;
        $mira->get('/attachments/' . $data['id'])->assertStatus(503)->assertHeader('Retry-After', '30');

        // A page that has to write a file explains what is wrong instead of failing silently.
        $this->appearance->down = true;
        $this->adminClient()->post('/admin/appearance/theme', ['accent' => 'custom', 'accent_colour' => '#1f7ab8', 'tone' => 'cool', 'corners' => 'round', 'default_theme' => 'auto'])
            ->assertStatus(503)->assertSee('Files cannot be reached right now.');
        self::assertSame('', (string) json_decode((string) ($this->scalar("SELECT value FROM options WHERE name = 'appearance_theme_file'") ?? '""')), 'Nothing points to a file that was not written.');
    }

    public function testAvatarsAreSentFromTheBucketInTheirCurrentVersion(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/account/avatar', [], [], ['avatar' => $this->file('me.png', $this->png(400, 400))])->assertRedirect();
        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        $jonasId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Jonas'");
        $version = (int) $this->scalar('SELECT avatar_version FROM users WHERE id = ?', [$id]);
        self::assertGreaterThan(0, $version);
        self::assertSame(['0/' . $id . '-lg.webp', '0/' . $id . '-sm.webp'], $this->sorted(array_keys($this->avatars->files)));
        $this->newClient()->get('/')->assertOk();

        $address = "/data/avatars/0/{$id}-sm.webp";
        $current = $this->newClient()->get($address . '?v=' . $version)->assertOk()->assertHeader('Content-Type', 'image/webp');
        self::assertSame($this->avatars->files["0/{$id}-sm.webp"]['contents'], $current->body());
        self::assertSame('public, max-age=31536000, immutable', $current->header('Cache-Control'));
        // A page made before a change names the old version: it gets today's picture, kept only briefly.
        self::assertSame('public, max-age=300', $this->newClient()->get($address . '?v=' . ($version + 7))->assertOk()->header('Cache-Control'));
        $reads = $this->avatars->reads;
        $this->newClient()->get($address . '?v=' . $version, ['If-None-Match' => (string) $current->header('ETag')])->assertStatus(304);
        $this->newClient()->get("/data/avatars/0/{$jonasId}-sm.webp?v=1")->assertStatus(404);
        $this->newClient()->get("/data/avatars/1/{$id}-sm.webp?v={$version}")->assertStatus(404);
        $this->newClient()->get("/data/avatars/0/{$id}-xl.webp?v={$version}")->assertStatus(404);
        $this->newClient()->get("/data/avatars/0/{$id}-sm.png?v={$version}")->assertStatus(404);
        self::assertSame($reads, $this->avatars->reads, 'Only avatars that exist are fetched from the bucket.');

        $mira->post('/account/avatar', ['delete' => '1'])->assertRedirect();
        self::assertSame([], $this->avatars->files);
        $this->newClient()->get($address . '?v=' . $version)->assertStatus(404);
        $jonas->get('/')->assertOk();
    }

    #[RequiresPhpExtension('exif')]
    public function testAnAvatarTakenWithAPhoneStandsUpright(): void
    {
        // Held upright, the camera writes the scene lying on its left side: what is up comes first in each row.
        $image = imagecreatetruecolor(80, 40);
        imagefill($image, 0, 0, 0xFFFFFF);
        imagefilledrectangle($image, 0, 0, 39, 39, 0xCC0000);
        $this->memberClient('Mira')->post('/account/avatar', [], [], ['avatar' => $this->file('selfie.jpg', Photo::jpeg($image, 6))])->assertRedirect();

        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        $avatar = imagecreatefromstring($this->avatars->files["0/{$id}-lg.webp"]['contents']);
        self::assertInstanceOf(\GdImage::class, $avatar);
        $size = imagesx($avatar);
        $top = imagecolorsforindex($avatar, (int) imagecolorat($avatar, intdiv($size, 2), intdiv($size, 8)));
        $bottom = imagecolorsforindex($avatar, (int) imagecolorat($avatar, intdiv($size, 2), $size - intdiv($size, 8)));
        self::assertEqualsWithDelta([204, 0], [$top['red'], $top['green']], 6);
        self::assertEqualsWithDelta([255, 255], [$bottom['red'], $bottom['green']], 6);
    }

    public function testFilesThatCannotBeRemovedYetAreRemovedLater(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->post('/account/avatar', [], [], ['avatar' => $this->file('me.png', $this->png(400, 400))])->assertRedirect();
        $this->avatars->down = true;
        $mira->post('/account/avatar', ['delete' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar("SELECT avatar_version FROM users WHERE username = 'Mira'"), 'The avatar is gone for everyone at once.');
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM file_deletions WHERE store = 'avatars'"));
        self::assertCount(2, $this->avatars->files);

        $tasks = $this->app()->container->get(BackgroundTasks::class);
        $tasks->run('file_deletions');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM file_deletions'), 'Still out of reach: they wait.');
        // One more try for the first; the rest are not tried against a bucket known to be away.
        self::assertSame([2, 1], array_map(intval(...), static::$db->column('SELECT attempts FROM file_deletions ORDER BY id')));

        $this->avatars->down = false;
        $tasks->run('file_deletions');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM file_deletions'));
        self::assertSame([], $this->avatars->files);

        // A row naming no store of the board is dropped instead of stopping the others.
        static::$db->insert('file_deletions', ['store' => 'elsewhere', 'file_key' => 'a.txt', 'attempts' => 1, 'created_at' => 1]);
        static::$db->insert('file_deletions', ['store' => 'avatars', 'file_key' => '../escape', 'attempts' => 1, 'created_at' => 1]);
        $tasks->run('file_deletions');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM file_deletions'));
    }

    public function testEachServerKeepsCopiesOfTheBoardsLook(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/appearance/logo', [], [], ['logo' => $this->file('logo.png', $this->png(400, 100))])->assertRedirect('/admin/appearance#logo');
        $logo = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_logo'"));
        self::assertArrayHasKey($logo, $this->appearance->files);
        self::assertSame('image/webp', $this->appearance->files[$logo]['type']);
        self::assertFileExists($this->copies . '/' . $logo, 'The server that took the upload has its copy at once.');

        // Another server has no copy yet: the first request fetches one.
        unlink($this->copies . '/' . $logo);
        $reads = $this->appearance->reads;
        $response = $this->newClient()->get('/data/appearance/' . $logo)->assertOk()->assertHeader('Content-Type', 'image/webp');
        self::assertSame($this->appearance->files[$logo]['contents'], $response->body());
        self::assertSame('public, max-age=31536000, immutable', $response->header('Cache-Control'));
        self::assertSame($this->appearance->files[$logo]['contents'], file_get_contents($this->copies . '/' . $logo));
        self::assertSame($reads + 1, $this->appearance->reads);

        // Names the board does not use now never reach the bucket.
        $this->newClient()->get('/data/appearance/logo-0123456789abcdef-320x80.webp')->assertStatus(404);
        $this->newClient()->get('/data/appearance/..%2F..%2Fconfig%2Flocal.php')->assertStatus(404);
        self::assertSame($reads + 1, $this->appearance->reads);

        $admin->post('/admin/appearance/theme', ['accent' => 'custom', 'accent_colour' => '#3a8f2f', 'tone' => 'cool', 'corners' => 'round', 'default_theme' => 'auto'])->assertRedirect();
        $theme = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_theme_file'"));
        self::assertSame('text/css; charset=utf-8', $this->appearance->files[$theme]['type']);
        self::assertFileExists($this->copies . '/' . $theme);
        $this->newClient()->get('/')->assertSee('/data/appearance/' . $theme);

        // A new logo replaces the old one in the bucket and here.
        $admin->post('/admin/appearance/logo', [], [], ['logo' => $this->file('logo.png', $this->png(400, 100, [200, 40, 40]))])->assertRedirect();
        self::assertArrayNotHasKey($logo, $this->appearance->files);
        self::assertFileDoesNotExist($this->copies . '/' . $logo);

        $admin->post('/admin/appearance/icon', [], [], ['icon' => $this->file('icon.png', $this->png(256, 256))])->assertRedirect();
        $icon = (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'appearance_icon'"));
        foreach (['32', '180', '192', '512', 'maskable'] as $size) {
            self::assertArrayHasKey("{$icon}-{$size}.png", $this->appearance->files);
        }
        unlink($this->copies . "/{$icon}-192.png");
        $this->newClient()->get("/data/appearance/{$icon}-192.png")->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function testTheDataExportFetchesTheFilesFromTheBucket(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->post('/account/avatar', [], [], ['avatar' => $this->file('me.png', $this->png(400, 400))])->assertRedirect();
        $data = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-export'], ['file' => $this->file('notes.txt', "Line one\nLine two\n")])->assertOk()->json();
        $mira->post('/forums/5/post-thread', ['title' => 'With notes', 'message' => '[attach=' . $data['id'] . ']', 'attachment_key' => 'n1-5-export'])->assertRedirect();
        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");

        $files = $this->unzip($mira->post('/account/privacy/export', ['export_password' => 'Member-pass-4-x'])->assertOk()->body());
        self::assertSame($this->avatars->files["0/{$id}-lg.webp"]['contents'], $files['avatar.webp']);
        self::assertSame("Line one\nLine two\n", $files['uploads/' . $data['id'] . '-notes.txt']);

        // Half an archive would look complete: without the bucket, there is none.
        $this->attachments->down = true;
        $mira->post('/account/privacy/export', ['export_password' => 'Member-pass-4-x'])->assertStatus(503)->assertSee('Files cannot be reached right now.');
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);
        return $values;
    }

    private function file(string $name, string $contents): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'inferno-upload-');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return new UploadedFile($path, $name, strlen($contents), UPLOAD_ERR_OK);
    }

    /** @param array{int, int, int} $colour */
    private function png(int $width, int $height, array $colour = [220, 90, 40]): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$colour));
        imagefilledrectangle($image, 10, 10, intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocate($image, 30, 120, 200));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** @return array<string, string> */
    private function unzip(string $archive): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'inferno-test-');
        $this->temporary[] = $path;
        file_put_contents($path, $archive);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        return $files;
    }
}
