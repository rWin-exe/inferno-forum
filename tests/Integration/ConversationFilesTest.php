<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Conversation\ConversationService;
use Inferno\Http\UploadedFile;
use Inferno\Kernel\Application;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Storage\Stores;
use Inferno\Tests\Support\MemoryStore;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Override;

/** Files in private conversations, and messages that arrive while the page is open. */
final class ConversationFilesTest extends ForumTestCase
{
    private MemoryStore $files;

    /** @var list<string> */
    private array $temporary = [];

    #[Override]
    protected function prepare(Application $app): Application
    {
        $this->files ??= new MemoryStore();
        $app->container->instance(Stores::class, new Stores($this->files, new MemoryStore(), new MemoryStore()));
        return parent::prepare($app);
    }

    #[Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    public function testFilesInAConversationAreForThoseInIt(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $key = $this->editorKey($mira->get('/conversations/add')->assertOk());
        $photo = $this->upload($mira, $key, 'garden.png', $this->png());
        $notes = $this->upload($mira, $key, 'notes.txt', "Seeds to buy\n");
        $id = $this->start($mira, 'Jonas', "Look:\n\n[attach={$photo}]", $key);

        $page = $jonas->get("/conversations/{$id}")->assertOk();
        $page->assertSee('/attachments/' . $photo . '/thumbnail')->assertSee('notes.txt');
        $jonas->get("/attachments/{$photo}")->assertOk()->assertHeader('Content-Type', 'image/png');
        $jonas->get("/attachments/{$photo}/thumbnail")->assertOk();
        $jonas->get("/attachments/{$notes}")->assertOk()->assertSee('Seeds to buy');

        // Nobody else, not even the team, and not those who left.
        foreach ([$this->memberClient('Lena'), $this->adminClient(), $this->newClient()] as $other) {
            $other->get("/attachments/{$photo}")->assertStatus(404);
            $other->get("/attachments/{$notes}/thumbnail")->assertStatus(404);
        }
        $jonas->post("/conversations/{$id}/leave", ['mode' => 'accept'])->assertRedirect('/conversations');
        $jonas->get("/attachments/{$photo}")->assertStatus(404);

        // A text rendered anew keeps its files.
        static::$db->update('conversation_messages', ['render_version' => 0, 'message_html' => ''], ['conversation_id' => $id]);
        $mira->get("/conversations/{$id}")->assertOk()->assertSee('/attachments/' . $photo . '/thumbnail');
    }

    public function testMembersFindAndRemoveTheirFiles(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $photo = $this->upload($mira, 'cn1-aa', 'garden.png', $this->png());
        $notes = $this->upload($mira, 'cn1-aa', 'notes.txt', "Seeds to buy\n");
        $id = $this->start($mira, 'Jonas', "Look: [attach={$photo}]", 'cn1-aa');
        $message = (int) $this->scalar('SELECT first_message_id FROM conversations WHERE id = ?', [$id]);

        $mira->get('/account/attachments')->assertOk()
            ->assertSee('In the conversation <a href="/conversations/messages/' . $message . '">Garden</a>')
            ->assertSee('Remove notes.txt from its message');
        $jonas->post("/account/attachments/{$photo}/delete")->assertStatus(404);

        // While the team looks into a reported message, its files stay, and the team can see them.
        $admin = $this->adminClient();
        $jonas->post("/conversations/messages/{$message}/report", ['reason' => 'I did not ask for this'])->assertRedirect();
        $mira->post("/account/attachments/{$photo}/delete")->assertStatus(403)->assertSee('This message was reported.');
        $mira->get('/account/attachments')->assertDontSee('Remove notes.txt from its message');
        $report = (int) $this->scalar('SELECT id FROM reports WHERE content_id = ?', [$message]);
        $admin->get("/mod/reports/{$report}")->assertOk()->assertSee('/attachments/' . $photo . '/thumbnail')->assertSee('notes.txt');
        $admin->get("/attachments/{$photo}")->assertOk();
        $admin->post("/mod/reports/{$report}", ['state' => 'rejected', 'comment' => ''])->assertRedirect();

        $mira->post("/account/attachments/{$photo}/delete")->assertRedirect('/account/attachments');
        $jonas->get("/conversations/{$id}")->assertOk()->assertDontSee('/attachments/' . $photo)->assertSee('notes.txt');
        self::assertSame(1, (int) $this->scalar('SELECT attach_count FROM conversation_messages WHERE id = ?', [$message]));

        // Once they have left, the page does not name the conversation; the file can still go.
        $mira->post("/conversations/{$id}/leave", ['mode' => 'ignore'])->assertRedirect();
        $mira->get('/account/attachments')->assertSee('In a conversation you have left')->assertDontSee('>Garden<');
        $mira->get("/attachments/{$notes}")->assertStatus(404);
        $mira->post("/account/attachments/{$notes}/delete")->assertRedirect('/account/attachments');
        self::assertSame([], array_keys($this->files->files), 'Nothing is left in storage.');
    }

    public function testFilesGoWithTheirConversation(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        foreach (['cn1-bb', 'cn1-cc'] as $key) {
            $this->upload($mira, $key, 'garden.png', $this->png());
        }
        $first = $this->start($mira, 'Jonas', 'Here you are.', 'cn1-bb');
        $second = $this->start($mira, 'Jonas', 'And another one.', 'cn1-cc');
        foreach ([$mira, $jonas] as $client) {
            $client->post("/conversations/{$first}/leave", ['mode' => 'accept'])->assertRedirect();
        }
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertNotSame([], array_keys($this->files->files));

        // A reported conversation waits for the team, even when everyone has left it.
        $message = (int) $this->scalar('SELECT first_message_id FROM conversations WHERE id = ?', [$second]);
        $jonas->post("/conversations/messages/{$message}/report", ['reason' => 'I did not ask for this'])->assertRedirect();
        foreach ([$jonas, $mira] as $client) {
            $client->post("/conversations/{$second}/leave", ['mode' => 'accept'])->assertRedirect();
        }
        $conversations = $this->app()->container->get(ConversationService::class);
        self::assertSame(0, $conversations->pruneAbandoned());
        $admin = $this->adminClient();
        $report = (int) $this->scalar('SELECT id FROM reports WHERE content_id = ?', [$message]);
        $admin->get("/mod/reports/{$report}")->assertOk()->assertSee('garden.png');
        $admin->post("/mod/reports/{$report}", ['state' => 'resolved', 'comment' => 'Warned'])->assertRedirect();
        self::assertSame(1, $conversations->pruneAbandoned());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertSame([], array_keys($this->files->files));
    }

    public function testUploadsNeedPermissionWhereTheyGo(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $photo = $this->upload($mira, 'cn1-dd', 'garden.png', $this->png());
        $permissions = $this->app()->container->get(PermissionService::class);

        // Not in this forum: its editors offer no uploads, and a key sent anyway brings no files.
        $permissions->saveEntries(SystemGroup::Registered->value, self::GENERAL, [Permission::UploadAttachments->value => PermissionValue::Never]);
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()->assertDontSee('data-upload')->assertDontSee('name="attachment_key"');
        $mira->get('/forums/7/post-thread')->assertOk()->assertSee('data-upload');
        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'My garden', 'message' => "Look: [attach={$photo}]", 'attachment_key' => 'cn1-dd'])->assertRedirect('/threads/');
        $this->pass();
        self::assertSame(0, (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$photo]));

        // Conversations have a permission of their own.
        static::$db->execute('DELETE FROM permission_entries WHERE permission = ?', [Permission::AttachInConversations->value]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira->get('/conversations/add')->assertOk()->assertDontSee('data-upload');
        $id = $this->start($mira, 'Jonas', "Look: [attach={$photo}]", 'cn1-dd');
        $mira->get("/conversations/{$id}")->assertOk()->assertDontSee('/attachments/' . $photo)->assertDontSee('data-upload');
        self::assertSame(0, (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$photo]));
        static::$db->execute('DELETE FROM permission_entries WHERE permission = ?', [Permission::UploadAttachments->value]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira->postJson('/attachments/upload', ['attachment_key' => 'cn1-dd'], ['file' => $this->file('notes.txt', 'x')])->assertStatus(403);
    }

    public function testFilesWaitWithTheDraftOfAMessage(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $id = $this->start($mira, 'Jonas', 'Hello', '');
        $key = $this->editorKey($mira->get("/conversations/{$id}")->assertOk());
        $this->upload($mira, $key, 'garden.png', $this->png());
        $mira->postJson('/api/drafts', ['key' => 'conversation:' . $id, 'message' => 'My garden', 'attachment_key' => $key])->assertOk();
        self::assertSame($key, $this->editorKey($mira->get("/conversations/{$id}")->assertSee('My garden')->assertSee('Remove garden.png')));
        $mira->post("/conversations/{$id}/reply", ['message' => '', 'attachment_key' => $key], ['Referer' => 'http://localhost/conversations/' . $id])->assertRedirect("/conversations/{$id}#reply");
        $mira->post("/conversations/{$id}/reply", ['message' => 'My garden', 'attachment_key' => $key])->assertRedirect('/conversations/messages/');
        self::assertSame(1, (int) $this->scalar('SELECT attach_count FROM conversation_messages WHERE id = (SELECT last_message_id FROM conversations WHERE id = ?)', [$id]));
        self::assertNotSame($key, $this->editorKey($mira->get("/conversations/{$id}")->assertDontSee('Remove garden.png')));
    }

    public function testMessagesArriveWhileThePageIsOpen(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $id = $this->start($mira, 'Jonas', 'Hello', '');
        $first = (int) $this->scalar('SELECT first_message_id FROM conversations WHERE id = ?', [$id]);
        $jonas->get("/conversations/{$id}")->assertOk()
            ->assertSee('data-live-updates="/conversations/' . $id . '/updates"')->assertSee('data-last-post="' . $first . '"');
        self::assertSame(['count' => 0], $jonas->get("/conversations/{$id}/updates?after={$first}")->assertOk()->json());

        $mira->post("/conversations/{$id}/reply", ['message' => 'Are you there?'])->assertRedirect();
        $this->pass();
        self::assertSame(['count' => 1], $jonas->get("/conversations/{$id}/updates?after={$first}")->json());
        self::assertSame(1, $jonas->get('/api/badges')->json()['conversations'], 'Asking whether something is new reads nothing.');
        $new = $jonas->get("/conversations/{$id}/updates?after={$first}&render=1")->assertOk()->json();
        self::assertSame([1, 0], [$new['count'], $new['unread']]);
        self::assertStringContainsString('Are you there?', $new['html']);
        self::assertStringContainsString('Message #2', $new['html']);
        self::assertSame(0, $jonas->get('/api/badges')->json()['conversations']);
        $this->memberClient('Lena')->get("/conversations/{$id}/updates?after=0&render=1")->assertStatus(404);

        // A reply brings along what others wrote meanwhile.
        $mira->post("/conversations/{$id}/reply", ['message' => 'Hello again!'])->assertRedirect();
        $this->pass();
        $sent = $jonas->postJson("/conversations/{$id}/reply", ['message' => 'Yes, I am.', 'after' => (string) $new['last_id'], 'last_page' => '1'])->assertOk()->json();
        self::assertStringContainsString('Hello again!', $sent['html']);
        self::assertStringContainsString('Yes, I am.', $sent['html']);
        self::assertSame([$sent['post_id'], 0], [$sent['last_id'], $sent['unread']]);
        $this->pass();

        // From an earlier page, it leads to where the reply is.
        $sent = $jonas->postJson("/conversations/{$id}/reply", ['message' => 'And here?', 'last_page' => '0'])->assertOk()->json();
        self::assertSame('/conversations/messages/' . $sent['post_id'], $sent['redirect']);
        self::assertArrayNotHasKey('html', $sent);
    }

    private function start(TestClient $client, string $recipients, string $message, string $key): int
    {
        $location = $client->post('/conversations/add', ['recipients' => $recipients, 'title' => 'Garden', 'message' => $message, 'attachment_key' => $key])->assertRedirect('/conversations/')->location();
        $this->pass();
        return (int) basename($location);
    }

    private function upload(TestClient $client, string $key, string $name, string $contents): int
    {
        return (int) $client->postJson('/attachments/upload', ['attachment_key' => $key], ['file' => $this->file($name, $contents)])->assertOk()->json()['id'];
    }

    private function file(string $name, string $contents): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return new UploadedFile($path, $name, strlen($contents), UPLOAD_ERR_OK);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(900, 300);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 90, 160, 70));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** The key new uploads wait under, as the editor on a page has it. */
    private function editorKey(TestResponse $page): string
    {
        self::assertSame(1, preg_match('/name="attachment_key" value="([a-z0-9-]+)"/', $page->body(), $m));
        return $m[1];
    }
}
