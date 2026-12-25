<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Attachment\AttachmentService;
use Inferno\Http\UploadedFile;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Ini;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Time\Duration;

final class AttachmentTest extends ForumTestCase
{
    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        foreach (static::$db->column('SELECT storage_key FROM attachments') as $key) {
            @unlink(dirname(__DIR__, 2) . '/storage/attachments/' . $key);
            @unlink(dirname(__DIR__, 2) . '/storage/attachments/' . $key . '.thumb.webp');
        }
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    private function file(string $name, string $contents): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return new UploadedFile($path, $name, strlen($contents), UPLOAD_ERR_OK);
    }

    private function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 220, 90, 40));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    public function testImagesAreReencodedAttachedAndServedSafely(): void
    {
        $mira = $this->memberClient('Mira');
        $key = 'n1-5-abcdef';
        $data = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('photo.png', $this->png(900, 300))])->assertOk()->json();
        self::assertTrue($data['is_image']);
        self::assertSame('[attach=' . $data['id'] . ']', $data['markdown']);

        // Before posting, only the uploader can fetch it.
        $this->newClient()->get('/attachments/' . $data['id'])->assertStatus(404);
        $mira->get('/attachments/' . $data['id'])->assertOk();

        $mira->post('/forums/5/post-thread', ['title' => 'With attachment', 'message' => "Look:\n\n" . $data['markdown'], 'attachment_key' => $key])->assertRedirect();
        $response = $this->newClient()->get('/attachments/' . $data['id'])->assertOk();
        self::assertSame('image/png', $response->header('Content-Type'));
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertStringContainsString('sandbox', (string) $response->header('Content-Security-Policy'));
        self::assertSame("\x89PNG", substr($response->body(), 0, 4));
        $this->newClient()->get('/attachments/' . $data['id'] . '/thumbnail')->assertOk();
    }

    public function testLargePicturesAreScaledDown(): void
    {
        $this->app()->container->get(Settings::class)->save([Setting::MaxImageSide->value => 1000]);
        $mira = $this->memberClient('Mira');

        // Half of it transparent, as in a logo or a screenshot of a window.
        $image = imagecreatetruecolor(3000, 1500);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 1500, 0, 2999, 1499, (int) imagecolorallocate($image, 200, 30, 40));
        $stored = $this->stored($mira, 'logo.png', self::encoded(imagepng(...), $image));
        self::assertSame([1000, 500], [imagesx($stored), imagesy($stored)]);
        self::assertSame(['red' => 0, 'green' => 0, 'blue' => 0, 'alpha' => 127], self::colour($stored, 100, 250));
        self::assertSame(['red' => 200, 'green' => 30, 'blue' => 40, 'alpha' => 0], self::colour($stored, 900, 250));

        // Upright, with a palette of two colours.
        $image = imagecreate(1500, 3000);
        imagecolorallocate($image, 250, 240, 230);
        imagefilledrectangle($image, 0, 0, 1499, 1499, (int) imagecolorallocate($image, 10, 20, 30));
        $stored = $this->stored($mira, 'chart.png', self::encoded(imagepng(...), $image));
        self::assertSame([500, 1000], [imagesx($stored), imagesy($stored)]);
        self::assertSame(['red' => 10, 'green' => 20, 'blue' => 30, 'alpha' => 0], self::colour($stored, 250, 100));
        self::assertSame(['red' => 250, 'green' => 240, 'blue' => 230, 'alpha' => 0], self::colour($stored, 250, 900));

        // What fits stays as it is, and a GIF whatever its size.
        self::assertSame(900, imagesx($this->stored($mira, 'fits.png', $this->png(900, 300))));
        self::assertSame(1200, imagesx($this->stored($mira, 'banner.gif', self::encoded(imagegif(...), imagecreate(1200, 20)))));

        // An import brings the pictures of the old forum over at their size.
        $path = $this->file('old.png', $this->png(1200, 20))->path;
        $imported = $this->app()->container->get(AttachmentService::class)->import($path, 'old.png', 1, 'import:1', $this->clock->timestamp());
        self::assertSame([1200, 20], [$imported->width, $imported->height]);

        $this->app()->container->get(Settings::class)->save([Setting::MaxImageSide->value => 0]);
        self::assertSame(1200, imagesx($this->stored($mira, 'as-it-is.png', $this->png(1200, 20))));
    }

    /** Uploads a picture and returns what the board made of it. */
    private function stored(TestClient $client, string $name, string $contents): \GdImage
    {
        $id = $client->postJson('/attachments/upload', ['attachment_key' => 'n1-5-pictures'], ['file' => $this->file($name, $contents)])->assertOk()->json()['id'];
        $image = imagecreatefromstring($client->get('/attachments/' . $id)->assertOk()->body());
        self::assertInstanceOf(\GdImage::class, $image);
        $row = $this->row('SELECT width, height FROM attachments WHERE id = ?', [$id]);
        self::assertSame([imagesx($image), imagesy($image)], [(int) $row['width'], (int) $row['height']]);
        return $image;
    }

    /**
     * @param callable(\GdImage): bool $write
     */
    private static function encoded(callable $write, \GdImage $image): string
    {
        ob_start();
        $write($image);
        return (string) ob_get_clean();
    }

    /**
     * @return array{red: int, green: int, blue: int, alpha: int}
     */
    private static function colour(\GdImage $image, int $x, int $y): array
    {
        return imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
    }

    public function testFilesUploadedBeforeTheSessionEndedArriveWithTheText(): void
    {
        $mira = $this->memberClient('Mira');
        $key = 'n1-5-expired';
        $upload = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('photo.png', $this->png(90, 30))])->assertOk()->json();
        $mira->post('/logout');
        $mira->post('/forums/5/post-thread', ['title' => 'After a long break', 'message' => "Look:\n\n" . $upload['markdown'], 'attachment_key' => $key])->assertRedirect('/login');
        // The clean-up leaves the file alone while the text waits for its author.
        $this->clock->advance(Duration::fromMinutes(23 * 60 + 58));
        $attachments = $this->app()->container->get(AttachmentService::class);
        static::$db->update('attachments', ['created_at' => $this->clock->timestamp() - 90_000], ['id' => $upload['id']]);
        self::assertSame(0, $attachments->pruneOrphans());

        // Whoever else signs in there does not get at it.
        $other = $this->newClient();
        $other->post('/forums/5/post-thread', ['title' => 'Someone else', 'message' => 'Mine now? ' . $upload['markdown'], 'attachment_key' => $key])->assertRedirect('/login');
        $this->createMember('Jonas', 'Member-pass-5-x');
        $other->login('Jonas', 'Member-pass-5-x')->assertRedirect('/posts/');
        self::assertSame(0, (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$upload['id']]));

        $mira->login('Mira', 'Member-pass-4-x')->assertRedirect('/posts/');
        $post = (int) $this->scalar("SELECT first_post_id FROM threads WHERE title = 'After a long break'");
        self::assertSame($post, (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$upload['id']]));
        self::assertSame(1, (int) $this->scalar('SELECT attach_count FROM posts WHERE id = ?', [$post]));
    }

    /** A GIF made by GD, its image block repeated to make it animated. */
    private function gif(int $width, int $height, bool $animated): string
    {
        $image = imagecreate($width, $height);
        imagecolorallocate($image, 220, 90, 40);
        ob_start();
        imagegif($image);
        $still = (string) ob_get_clean();
        if (!$animated) {
            return $still;
        }
        $packed = ord($still[10]);
        $start = 13 + (($packed & 0x80) !== 0 ? 3 * (2 << ($packed & 0x07)) : 0);
        $frame = substr($still, $start, -1);
        return substr($still, 0, $start) . "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00" . $frame . $frame . "\x3b";
    }

    public function testAnimatedGifsGetAStillAndAreMarkedInPosts(): void
    {
        $mira = $this->memberClient('Mira');
        $key = 'n1-5-gifs';
        $uploads = [];
        foreach (['wide.gif' => $this->gif(600, 20, true), 'tiny.gif' => $this->gif(4, 4, true), 'still.gif' => $this->gif(4, 4, false)] as $name => $bytes) {
            $uploads[$name] = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file($name, $bytes)])->assertOk()->json();
        }
        $message = implode("\n\n", array_map(static fn (array $upload): string => $upload['markdown'], $uploads));
        $mira->post('/forums/5/post-thread', ['title' => 'Moving pictures', 'message' => $message, 'attachment_key' => $key])->assertRedirect();
        $postId = (int) $this->scalar('SELECT MAX(id) FROM posts');
        $html = (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$postId]);

        // Animated GIFs, wide or narrow, show a still and link to the animation.
        foreach (['wide.gif', 'tiny.gif'] as $name) {
            $id = $uploads[$name]['id'];
            self::assertMatchesRegularExpression('~<a href="[^"]*/attachments/' . $id . '" class="attachment attachment--image attachment--animated"><img src="[^"]*/attachments/' . $id . '/thumbnail"~', $html, $name);
            $still = $this->newClient()->get('/attachments/' . $id . '/thumbnail')->assertOk();
            self::assertSame('image/webp', $still->header('Content-Type'));
            $animation = $this->newClient()->get('/attachments/' . $id)->assertOk();
            self::assertSame('image/gif', $animation->header('Content-Type'));
            self::assertSame(2, substr_count($animation->body(), "\x2c\x00\x00\x00\x00"), 'both frames are kept');
        }
        $tiny = $uploads['tiny.gif']['id'];
        self::assertSame(4, (int) $this->scalar('SELECT width FROM attachments WHERE id = ?', [$tiny]));

        // A still GIF stays a plain image.
        $still = $uploads['still.gif']['id'];
        self::assertMatchesRegularExpression('~<a href="[^"]*/attachments/' . $still . '" class="attachment attachment--image"><img src="[^"]*/attachments/' . $still . '"~', $html);

        // GIFs uploaded before stills were made show the animation itself.
        static::$db->update('attachments', ['has_thumbnail' => 0], ['id' => $tiny]);
        static::$db->update('posts', ['render_version' => 0], ['id' => $postId]);
        $guest = $this->newClient();
        $guest->follow($guest->get('/threads/' . $this->scalar('SELECT thread_id FROM posts WHERE id = ?', [$postId])))->assertOk();
        $html = (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$postId]);
        self::assertMatchesRegularExpression('~<a href="([^"]*/attachments/' . $tiny . ')" class="attachment attachment--image attachment--animated"><img src="\1"~', $html);
    }

    public function testDisguisedFilesAreRejected(): void
    {
        $mira = $this->memberClient('Mira');
        $error = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-x'], ['file' => $this->file('evil.png', "<?php system('id'); ?>")])->assertStatus(422)->json();
        self::assertStringContainsString('contents do not match', $error['error']);
        $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-x'], ['file' => $this->file('run.exe', 'MZ...')])->assertStatus(422);
        $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-x'], ['file' => $this->file('page.html', '<script>x</script>')])->assertStatus(422);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
    }

    public function testMembersSeeTheirFilesAndWhereTheyAreUsed(): void
    {
        $this->countersMayDrift = true; // moves a thread to another forum by hand
        $mira = $this->memberClient('Mira');
        $mira->get('/account/attachments')->assertOk()->assertSee('No files yet')->assertSee('href="/account/attachments"');
        $key = 'n1-5-files01';
        $photo = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('garden.png', $this->png(400, 300))])->assertOk()->json();
        $notes = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('notes.txt', "Seeds to buy\n")])->assertOk()->json();

        // Before posting, both are waiting and can be removed.
        $page = $mira->get('/account/attachments')->assertOk();
        $page->assertSee('2 files');
        self::assertSame(2, substr_count($page->body(), 'Not in a post yet'));
        $mira->post('/account/attachments/' . $notes['id'] . '/delete')->assertRedirect('/account/attachments');
        $mira->get('/account/attachments')->assertOk()->assertSee('notes.txt was deleted.')->assertSee('One file');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments WHERE id = ?', [$notes['id']]));

        // Posted, the file names its thread and can be taken out of the post while Mira may edit it; the preview does not count as a view.
        $mira->post('/forums/5/post-thread', ['title' => 'Spring planting', 'message' => $photo['markdown'], 'attachment_key' => $key])->assertRedirect();
        $row = $this->fileRow($mira->get('/account/attachments')->assertOk()->body(), (int) $photo['id']);
        self::assertStringContainsString('Spring planting', $row);
        self::assertStringContainsString('/attachments/' . $photo['id'] . '/thumbnail', $row);
        self::assertStringContainsString('Remove from post', $row);
        $mira->get('/attachments/' . $photo['id'] . '/thumbnail')->assertOk();
        self::assertSame(0, (int) $this->scalar('SELECT view_count FROM attachments WHERE id = ?', [$photo['id']]));

        // Nobody else sees or deletes them.
        $jonas = $this->memberClient('Jonas');
        $jonas->get('/account/attachments')->assertOk()->assertSee('No files yet')->assertDontSee('garden.png');
        $other = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-files02'], ['file' => $this->file('mine.txt', "Only mine\n")])->assertOk()->json();
        $jonas->post('/account/attachments/' . $other['id'] . '/delete')->assertStatus(404);
        $this->newClient()->get('/account/attachments')->assertRedirect('/login');

        // A post moved out of sight is not named, and its file is not linked.
        $threadId = (int) $this->scalar('SELECT id FROM threads WHERE title = ?', ['Spring planting']);
        $this->app()->container->get(\Inferno\Permission\PermissionService::class)->saveEntries(2, 3, ['forum.view_threads' => \Inferno\Permission\PermissionValue::Never]);
        static::$db->execute('UPDATE threads SET node_id = 3 WHERE id = ?', [$threadId]);
        $row = $this->fileRow($mira->get('/account/attachments')->assertOk()->body(), (int) $photo['id']);
        self::assertStringNotContainsString('Spring planting', $row);
        self::assertStringContainsString('In a post you can no longer see', $row);
        self::assertStringNotContainsString('href="/attachments/', $row);
    }

    public function testMembersTakeTheirFilesOutOfPostsTheyMayStillEdit(): void
    {
        $mira = $this->memberClient('Mira');
        $key = 'n1-5-takeout1';
        $photo = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('garden.png', $this->png(400, 300))])->assertOk()->json();
        $notes = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('notes.txt', "Seeds to buy\n")])->assertOk()->json();
        $message = "Our garden:\n\n" . $photo['markdown'];
        $mira->post('/forums/5/post-thread', ['title' => 'Spring planting', 'message' => $message, 'attachment_key' => $key])->assertRedirect();
        $postId = (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$photo['id']]);
        $threadId = (int) $this->scalar('SELECT thread_id FROM posts WHERE id = ?', [$postId]);
        $stored = dirname(__DIR__, 2) . '/storage/attachments/' . $this->scalar('SELECT storage_key FROM attachments WHERE id = ?', [$photo['id']]);
        self::assertFileExists($stored);
        self::assertStringContainsString('/attachments/' . $photo['id'], (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$postId]));

        // Nobody else can take it out.
        $this->memberClient('Jonas')->post('/account/attachments/' . $photo['id'] . '/delete')->assertStatus(404);

        // Mira takes the photo out: the post shows without it, its text stays, and the space is free again.
        $mira->post('/account/attachments/' . $photo['id'] . '/delete')->assertRedirect('/account/attachments');
        $mira->get('/account/attachments')->assertOk()->assertSee('garden.png was deleted.')->assertSee('One file');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments WHERE id = ?', [$photo['id']]));
        self::assertFileDoesNotExist($stored);
        self::assertFileDoesNotExist($stored . '.thumb.webp');
        $post = $this->row('SELECT message, message_html, attach_count FROM posts WHERE id = ?', [$postId]);
        self::assertSame($message, $post['message']);
        self::assertSame(1, (int) $post['attach_count']);
        self::assertStringNotContainsString('/attachments/' . $photo['id'], (string) $post['message_html']);
        $guest = $this->newClient();
        $page = $guest->follow($guest->get('/threads/' . $threadId))->assertOk();
        $page->assertSee('Our garden:')->assertSee('notes.txt');
        self::assertStringNotContainsString('/attachments/' . $photo['id'], $page->body());

        // Once the thread is locked, Mira may no longer edit the post, so the file stays.
        static::$db->update('threads', ['is_locked' => true], ['id' => $threadId]);
        $row = $this->fileRow($mira->get('/account/attachments')->assertOk()->body(), (int) $notes['id']);
        self::assertStringNotContainsString('/delete', $row);
        $mira->post('/account/attachments/' . $notes['id'] . '/delete')->assertStatus(404);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM attachments WHERE id = ?', [$notes['id']]));
    }

    /** The key new uploads wait under, as the editor on a page has it. */
    private function editorKey(TestResponse $page): string
    {
        self::assertSame(1, preg_match('/name="attachment_key" value="([a-z0-9-]+)"/', $page->body(), $m));
        return $m[1];
    }

    /** PHP may take less than the board, as on many hosting packages; trying again would not help. */
    public function testAFileThatPhpTurnedDownIsTooLarge(): void
    {
        $mira = $this->memberClient('Mira');
        $most = min(Ini::largestUpload(), $this->app()->container->get(Settings::class)->int(Setting::MaxAttachmentKilobytes) * 1024);
        foreach ([UPLOAD_ERR_INI_SIZE => 'The file is too large (maximum ' . intdiv($most, 1024) . ' KB).', UPLOAD_ERR_PARTIAL => 'The upload failed. Please try again.'] as $error => $message) {
            $answer = $mira->postJson('/attachments/upload', ['attachment_key' => 'n1-5-large'], ['file' => new UploadedFile('', 'photo.jpg', 0, $error)])->assertStatus(422)->json();
            self::assertSame($message, $answer['error']);
        }

        $mira->post('/account/avatar', files: ['avatar' => new UploadedFile('', 'me.jpg', 0, UPLOAD_ERR_INI_SIZE)])->assertRedirect();
        $mira->get('/account')->assertSee('That image is too large (maximum ');

        // Of a request larger than PHP reads, nothing arrives, not even the token.
        $sent = ['Content-Length' => (string) (Ini::largestRequest() + 1)];
        $mira->post('/account/avatar', headers: $sent, withToken: false)->assertStatus(413)->assertSee('Too large')->assertSee('That was more than this server takes at once');
        self::assertSame('too_large', $mira->post('/attachments/upload', headers: $sent + ['Accept' => 'application/json'], withToken: false)->assertStatus(413)->json()['code']);
        // Everything else without a token is still turned away for that.
        $mira->post('/account/avatar', headers: ['Content-Length' => '20'], withToken: false)->assertStatus(419);
    }

    public function testUploadsSurviveARejectedFormAndWaitWithTheDraft(): void
    {
        $form = '/forums/5/post-thread';
        $mira = $this->memberClient('Mira');
        $key = $this->editorKey($mira->get($form)->assertOk()->assertDontSee('data-file='));
        $photo = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('garden.png', $this->png(400, 300))])->assertOk()->json();
        self::assertStringContainsString('data-file="' . $photo['markdown'] . '" data-delete-url="/attachments/' . $photo['id'] . '/delete"', $photo['html']);

        // Without a title the form comes back, with the photo.
        $mira->post($form, ['title' => '', 'message' => $photo['markdown'], 'attachment_key' => $key], ['Referer' => $form])->assertRedirect($form);
        $page = $mira->get($form)->assertOk()->assertSee('data-file="' . $photo['markdown'] . '"');
        self::assertSame($key, $this->editorKey($page));
        self::assertNotSame($key, $this->editorKey($mira->get($form)->assertDontSee('data-file=')), 'Only the form that came back.');

        // A draft keeps it, for days and on other devices.
        $mira->postJson('/api/drafts', ['key' => 'node:5', 'title' => 'Spring planting', 'message' => $photo['markdown'], 'attachment_key' => $key])->assertOk();
        static::$db->update('attachments', ['created_at' => $this->clock->timestamp() - 20 * 86400], ['id' => $photo['id']]);
        $attachments = $this->app()->container->get(AttachmentService::class);
        self::assertSame(0, $attachments->pruneOrphans());
        $phone = $this->newClient();
        $phone->login('Mira', 'Member-pass-4-x');
        self::assertSame($key, $this->editorKey($phone->get($form)->assertSee('Spring planting')->assertSee('aria-label="Insert garden.png"')->assertSee('aria-label="Remove garden.png"')));
        self::assertStringContainsString('In a draft you have not posted yet', $this->fileRow($phone->get('/account/attachments')->body(), (int) $photo['id']));
        // A file alone is worth keeping, too; a key that names nothing of theirs shows other members nothing.
        $phone->postJson('/api/drafts', ['key' => 'node:5', 'message' => '', 'attachment_key' => $key])->assertOk();
        $phone->get($form)->assertSee('data-file=');
        $jonas = $this->memberClient('Jonas');
        $jonas->postJson('/api/drafts', ['key' => 'node:5', 'message' => $photo['markdown'], 'attachment_key' => $key])->assertOk();
        $jonas->get($form)->assertDontSee('garden.png');

        // Posting takes it along; a draft given up leaves its files to the clean-up.
        $phone->post($form, ['title' => 'Spring planting', 'message' => $photo['markdown'], 'attachment_key' => $key])->assertRedirect();
        self::assertGreaterThan(0, (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$photo['id']]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM drafts WHERE draft_key = 'node:5' AND user_id = (SELECT id FROM users WHERE username = 'Mira')"));
        $notes = $phone->postJson('/attachments/upload', ['attachment_key' => 'r1-2-notes'], ['file' => $this->file('notes.txt', "Seeds to buy\n")])->assertOk()->json();
        $phone->postJson('/api/drafts', ['key' => 'thread:1', 'message' => 'See my notes.', 'attachment_key' => 'r1-2-notes'])->assertOk();
        static::$db->update('attachments', ['created_at' => $this->clock->timestamp() - 90_000], ['id' => $notes['id']]);
        self::assertSame(0, $attachments->pruneOrphans());
        $phone->postJson('/api/drafts', ['key' => 'thread:1', 'message' => ''])->assertOk();
        self::assertSame(1, $attachments->pruneOrphans());
    }

    public function testFilesFollowATextThatGoesBackToItsDraft(): void
    {
        $this->app()->container->get(Settings::class)->save(['filtered_words' => 'blockchain', 'filtered_words_action' => 'reject']);
        $form = '/forums/5/post-thread';
        $mira = $this->memberClient('Mira');
        foreach (['n1-5-first' => 'first.txt', 'n1-5-second' => 'second.txt'] as $key => $name) {
            $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file($name, "Seeds to buy\n")])->assertOk();
        }
        $mira->postJson('/api/drafts', ['key' => 'node:5', 'title' => 'Plans', 'message' => 'Begun last week.', 'attachment_key' => 'n1-5-first'])->assertOk();

        // Sent after the session ended, the text cannot be posted as it is, and goes on in the draft with the files of both.
        $mira->post('/logout');
        $mira->post($form, ['title' => 'Plans', 'message' => 'Put it on the blockchain.', 'attachment_key' => 'n1-5-second'])->assertRedirect('/login');
        $mira->login('Mira', 'Member-pass-4-x')->assertRedirect('/early-posts');
        $mira->post('/early-posts/' . $this->scalar('SELECT id FROM early_posts') . '/edit')->assertRedirect($form);
        $page = $mira->get($form)->assertSee('Begun last week.')->assertSee('Put it on the blockchain.')->assertSee('Remove first.txt')->assertSee('Remove second.txt');
        self::assertSame('n1-5-first', $this->editorKey($page));
    }

    public function testEditingAPostShowsItsFilesAndTakesThemOut(): void
    {
        $mira = $this->memberClient('Mira');
        $upload = fn (TestClient $client, string $key, string $name): array => $client->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file($name, str_ends_with($name, '.png') ? $this->png(400, 300) : "Seeds to buy\n")])->assertOk()->json();
        [$photo, $notes] = [$upload($mira, 'n1-5-edit', 'garden.png'), $upload($mira, 'n1-5-edit', 'notes.txt')];
        $mira->post('/forums/5/post-thread', ['title' => 'Spring planting', 'message' => "Our garden:\n\n{$photo['markdown']}", 'attachment_key' => 'n1-5-edit'])->assertRedirect();
        $post = (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$photo['id']]);
        $edit = "/posts/{$post}/edit";
        $page = $mira->get($edit)->assertOk()->assertSee('name="remove_files[]" value="' . $photo['id'] . '"')->assertSee('name="remove_files[]" value="' . $notes['id'] . '"')->assertSee('Files you tick are deleted when you save.');
        self::assertStringNotContainsString('data-delete-url', $page->body(), 'Files in a post only go when it is saved.');

        // The preview knows the post's own files, for whoever may edit it.
        $preview = ['message' => $photo['markdown'], 'post_id' => (string) $post];
        self::assertStringContainsString('/attachments/' . $photo['id'], $mira->postJson('/api/preview', $preview)->assertOk()->json()['html']);
        $jonas = $this->memberClient('Jonas');
        self::assertStringNotContainsString('/attachments/', $jonas->postJson('/api/preview', $preview)->assertOk()->json()['html']);

        // Out goes the photo, with its place in the text; files of other posts stay where they are.
        $foreign = $upload($jonas, 'n2-5-other', 'other.png');
        $jonas->post('/forums/5/post-thread', ['title' => 'Mine', 'message' => $foreign['markdown'], 'attachment_key' => 'n2-5-other'])->assertRedirect();
        $stored = dirname(__DIR__, 2) . '/storage/attachments/' . $this->scalar('SELECT storage_key FROM attachments WHERE id = ?', [$photo['id']]);
        self::assertFileExists($stored);
        $mira->post($edit, ['message' => "Our garden:\n\n{$photo['markdown']}", 'remove_files' => [(string) $photo['id'], (string) $foreign['id']]])->assertRedirect();
        $row = $this->row('SELECT message, message_html, attach_count FROM posts WHERE id = ?', [$post]);
        self::assertSame(['Our garden:', 1], [trim((string) $row['message']), (int) $row['attach_count']]);
        self::assertStringNotContainsString('/attachments/', (string) $row['message_html']);
        self::assertSame([(int) $notes['id'], (int) $foreign['id']], static::$db->ints('SELECT id FROM attachments ORDER BY id'));
        self::assertFileDoesNotExist($stored);
        self::assertStringContainsString($photo['markdown'], (string) $this->scalar('SELECT message FROM post_revisions WHERE post_id = ?', [$post]));

        // Nothing would be left of this one: the form comes back with the tick, and the file is still there.
        $jonasPost = (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$foreign['id']]);
        $jonas->post("/posts/{$jonasPost}/edit", ['message' => $foreign['markdown'], 'remove_files' => [(string) $foreign['id']]], ['Referer' => "/posts/{$jonasPost}/edit"])->assertRedirect("/posts/{$jonasPost}/edit");
        $jonas->get("/posts/{$jonasPost}/edit")->assertSee('name="remove_files[]" value="' . $foreign['id'] . '" checked')->assertSee('id="message-error"');

        // What moderators take out of others' posts is on record.
        $this->adminClient()->postJson($edit, ['message' => 'Our garden:', 'remove_files' => [(string) $notes['id']]])->assertOk();
        self::assertSame(0, (int) $this->scalar('SELECT attach_count FROM posts WHERE id = ?', [$post]));
        $this->adminClient()->get('/mod/log')->assertOk()->assertSee('Deleted files')->assertSee('notes.txt');
    }

    public function testGroupsLimitTheUploadSpaceOfTheirMembers(): void
    {
        // Without a limit, nothing is measured against one.
        $mira = $this->memberClient('Mira');
        $mira->get('/account/attachments')->assertOk()->assertDontSee('data-upload-quota');

        // The administrator gives registered members 1 MB.
        $admin = $this->adminClient();
        $admin->get('/admin/groups/2/edit')->assertOk()->assertSee('id="upload_quota_mb"');
        $admin->post('/admin/groups/2/edit', ['title' => 'Registered', 'ladder_titles' => '1', 'upload_quota_mb' => '1'])->assertRedirect('/admin/groups');
        self::assertSame(1, (int) $this->scalar('SELECT upload_quota_mb FROM user_groups WHERE id = 2'));
        $admin->get('/admin/groups')->assertOk()->assertSee("1\u{a0}MB upload space");
        $admin->get('/admin/log')->assertOk()->assertSee('Upload space per member (MB)')->assertSee('No limit');
        $admin->post('/admin/groups/2/edit', ['title' => 'Registered', 'upload_quota_mb' => '-1'])->assertRedirect('/admin/groups/2/edit');
        self::assertSame(1, (int) $this->scalar('SELECT upload_quota_mb FROM user_groups WHERE id = 2'));

        // Files fit until the space is used up; the files page shows how much is left.
        $key = 'n1-5-quota001';
        $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('first.txt', str_repeat('a', 600 * 1024))])->assertOk();
        $page = $mira->get('/account/attachments')->assertOk();
        $page->assertSee('data-upload-quota')->assertSee("Upload space: 600\u{a0}KB of 1\u{a0}MB in use (59%).")->assertSee('max="1048576"')->assertDontSee('nearly full');
        $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('second.txt', str_repeat('b', 350 * 1024))])->assertOk();
        $mira->get('/account/attachments')->assertOk()->assertSee('(93%).')->assertSee('It is nearly full.');
        $refused = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('third.txt', str_repeat('c', 100 * 1024))])->assertStatus(422)->json();
        self::assertSame("This file does not fit into your upload space: 950\u{a0}KB of 1\u{a0}MB are in use. Your files page lists what you have uploaded.", $refused['error']);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM attachments WHERE user_id = (SELECT id FROM users WHERE username = ?)', ['Mira']));

        // The most generous of a member's groups counts: 2 MB from a second group lets the file in.
        $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('first-again.txt', str_repeat('d', 80 * 1024))])->assertStatus(422);
        $miraId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Mira']);
        $groupId = static::$db->insert('user_groups', ['title' => 'Supporters', 'is_system' => false, 'is_staff' => false, 'upload_quota_mb' => 2, 'created_at' => 1_800_000_000]);
        $this->joinGroups($miraId, $groupId);
        $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('third.txt', str_repeat('c', 100 * 1024))])->assertOk();
        $mira->get('/account/attachments')->assertOk()->assertSee("of 2\u{a0}MB in use");

        // A group without a limit lifts it.
        static::$db->update('user_groups', ['upload_quota_mb' => 0], ['id' => $groupId]);
        $mira->get('/account/attachments')->assertOk()->assertDontSee('data-upload-quota');
        $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('big.txt', str_repeat('e', 2048 * 1024))])->assertOk();
    }

    public function testFilesThatGrowWhenCleanedStillHaveToFit(): void
    {
        // A low-quality JPEG grows when the board cleans it; the space is checked again with the stored file.
        $image = imagecreatetruecolor(600, 400);
        for ($y = 0; $y < 400; $y += 2) {
            for ($x = 0; $x < 600; $x += 2) {
                imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagejpeg($image, null, 5);
        $jpeg = (string) ob_get_clean();
        static::$db->update('user_groups', ['upload_quota_mb' => 1], ['id' => 2]);

        $mira = $this->memberClient('Mira');
        $key = 'n1-5-quota002';
        // Leave 1 KB more than the upload needs.
        $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('filler.txt', str_repeat('a', 1_048_576 - strlen($jpeg) - 1024))])->assertOk();
        $before = $this->storedFiles();
        $refused = $mira->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file('photo.jpg', $jpeg)])->assertStatus(422)->json();
        self::assertStringStartsWith('This file does not fit into your upload space:', $refused['error']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertSame($before, $this->storedFiles(), 'the cleaned file and its thumbnail are removed again');
    }

    /** @return list<string> */
    private function storedFiles(): array
    {
        $root = dirname(__DIR__, 2) . '/storage/attachments';
        $files = [];
        if (is_dir($root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $files[] = (string) $file;
            }
        }
        sort($files);
        return $files;
    }

    private function fileRow(string $html, int $id): string
    {
        $start = strpos($html, 'data-attachment="' . $id . '"');
        self::assertNotFalse($start, "file {$id} is listed");
        $end = strpos($html, '</li>', $start);
        return substr($html, $start, $end === false ? null : $end - $start);
    }
}
