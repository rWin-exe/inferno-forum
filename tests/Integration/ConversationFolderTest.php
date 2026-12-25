<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Conversation\ConversationFolders;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;

/** The folders members sort their conversations into. */
final class ConversationFolderTest extends ForumTestCase
{
    public function testSortsConversationsIntoFolders(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $trip = $this->converse($jonas, 'Mira', 'The trip');
        $work = $this->converse($jonas, 'Mira', 'The report');

        // Without folders the list is as it always was.
        $mira->get('/conversations')->assertOk()->assertSee('The trip')->assertDontSee('bulk-conversations')->assertDontSee('Inbox');
        $mira->post('/conversations/folders', ['title' => '  Work   stuff '])->assertRedirect('/conversations/folders');
        $folder = (int) $this->scalar("SELECT id FROM conversation_folders WHERE title = 'Work stuff'");
        $mira->get('/conversations')->assertSee('Inbox')->assertSee('Work stuff')->assertSee('bulk-conversations');

        $mira->post('/conversations/folders/move', ['ids' => [(string) $work], 'folder' => (string) $folder, 'return' => '/conversations'])->assertRedirect('/conversations');
        $mira->follow($mira->get('/conversations'))->assertSee('Moved to the folder “Work stuff”.')->assertSee('The trip')->assertDontSee('The report');
        $mira->get("/conversations?folder={$folder}")->assertOk()->assertSee('The report')->assertDontSee('The trip');
        // Unread ones come from everywhere, and the folder says how many it has.
        $mira->get('/conversations?filter=unread')->assertSee('The report')->assertSee('The trip');
        $mira->get("/conversations/{$work}")->assertOk()->assertSee("/conversations?folder={$folder}");

        // It stays there when somebody replies.
        $jonas->post("/conversations/{$work}/reply", ['message' => 'Is it done?']);
        $mira->get("/conversations?folder={$folder}")->assertSee('The report');
        $mira->get('/conversations')->assertDontSee('The report');
        // Jonas has it where he had it, and sees nothing of her folders.
        $jonas->get('/conversations')->assertSee('The report')->assertDontSee('Work stuff');
        $jonas->get("/conversations?folder={$folder}")->assertRedirect('/conversations');

        // A new folder needs a name; the dialog that asked for it says so.
        $mira->post('/conversations/folders/move', ['ids' => [(string) $trip], 'folder' => 'new', 'title' => ''], ['Referer' => "http://localhost/conversations/{$trip}"])->assertRedirect("/conversations/{$trip}");
        $mira->get("/conversations/{$trip}")->assertSee('id="title-error"')->assertSee('name="folder" value="new" checked');
        // Into a new folder at once, and back.
        $mira->post('/conversations/folders/move', ['ids' => [(string) $trip, (string) $work], 'folder' => 'new', 'title' => 'Later', 'return' => "/conversations/{$trip}"])->assertRedirect("/conversations/{$trip}");
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM conversation_participants p INNER JOIN conversation_folders f ON f.id = p.folder_id WHERE f.title = 'Later'"));
        $mira->get('/conversations')->assertSee('Nothing here');
        $mira->post('/conversations/folders/move', ['ids' => [(string) $trip], 'folder' => '0'])->assertRedirect('/conversations');
        $mira->get('/conversations')->assertSee('The trip')->assertDontSee('The report');
    }

    public function testFoldersAreRenamedAndDeleted(): void
    {
        $mira = $this->memberClient('Mira');
        $conversation = $this->converse($this->memberClient('Jonas'), 'Mira', 'The trip');
        $folders = $this->app()->container->get(ConversationFolders::class);
        $id = $this->userId('Mira');
        $trips = $folders->create($id, 'Trips');
        $folders->create($id, 'Äpfel');
        $folders->move($id, [$conversation], $trips);

        $this->refused($mira->post('/conversations/folders', ['title' => 'TRIPS'], ['Referer' => 'http://localhost/conversations/folders']), $mira, 'You already have a folder with this name.');
        $this->refused($mira->post('/conversations/folders', ['title' => ' '], ['Referer' => 'http://localhost/conversations/folders']), $mira, 'This field is required.');
        $mira->post("/conversations/folders/{$trips}", ['title' => 'trips'])->assertRedirect('/conversations/folders');
        self::assertSame('trips', $this->scalar('SELECT title FROM conversation_folders WHERE id = ?', [$trips]));
        $mira->get('/conversations/folders')->assertOk()->assertSee('1 conversation')->assertSee('no conversations');

        $mira->post("/conversations/folders/{$trips}/delete")->assertRedirect('/conversations/folders');
        $mira->get('/conversations')->assertSee('The trip');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE folder_id > 0'));

        for ($i = 1; $i < ConversationFolders::MAX; $i++) {
            $folders->create($id, "Folder {$i}");
        }
        $mira->get('/conversations/folders')->assertOk()->assertSee('You can have at most 20 folders.');
        $this->refused($mira->post('/conversations/folders', ['title' => 'One more'], ['Referer' => 'http://localhost/conversations/folders']), $mira, 'You can have at most 20 folders.');
    }

    public function testNobodyTouchesTheFoldersOfOthers(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lea = $this->memberClient('Lea');
        $conversation = $this->converse($jonas, 'Mira', 'The trip');
        $jonas->post('/conversations/folders', ['title' => 'Private matters']);
        $folder = (int) $this->scalar('SELECT id FROM conversation_folders');

        $mira->post("/conversations/folders/{$folder}", ['title' => 'Mine'])->assertStatus(404);
        $mira->post("/conversations/folders/{$folder}/delete")->assertStatus(404);
        $mira->post('/conversations/folders/move', ['ids' => [(string) $conversation], 'folder' => (string) $folder])->assertStatus(404);
        // A conversation Lea has no part in stays as it is.
        $lea->post('/conversations/folders/move', ['ids' => [(string) $conversation], 'folder' => 'new', 'title' => 'Found'])->assertRedirect('/conversations');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE folder_id > 0'));
        self::assertSame('Private matters', $this->scalar('SELECT title FROM conversation_folders WHERE id = ?', [$folder]));
        $this->newClient()->get('/conversations/folders')->assertRedirect('/login');
    }

    private function refused(TestResponse $response, TestClient $client, string $why): void
    {
        $response->assertRedirect('/conversations/folders');
        $client->get('/conversations/folders')->assertSee($why);
    }

    private function converse(TestClient $from, string $to, string $title): int
    {
        $from->post('/conversations/add', ['recipients' => $to, 'title' => $title, 'message' => 'Have a look.'])->assertRedirect('/conversations/');
        $this->pass();
        return (int) $this->scalar('SELECT MAX(id) FROM conversations');
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
