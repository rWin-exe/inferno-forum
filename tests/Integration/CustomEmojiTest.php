<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Appearance\LookFiles;
use Inferno\Emoji\EmojiException;
use Inferno\Emoji\EmojiImage;
use Inferno\Emoji\EmojiLibrary;
use Inferno\Emoji\EmojiRepository;
use Inferno\Http\UploadedFile;
use Inferno\Kernel\Application;
use Inferno\Storage\Stores;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\Tests\Support\MemoryStore;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;

/** The board's own emoji: adding and changing them, and what they become in messages, the editor and the API. */
final class CustomEmojiTest extends ForumTestCase
{
    private MemoryStore $look;
    /** @var list<string> */
    private array $temporary = [];

    #[Override]
    protected function setUp(): void
    {
        $this->look = new MemoryStore();
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
        parent::tearDown();
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        $app->container->instance(Stores::class, new Stores(new MemoryStore(), new MemoryStore(), $this->look));
        return $app;
    }

    public function testAnAdministratorAddsPicturesAndMembersUseThem(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/emoji')->assertOk()->assertSee('no emoji of its own yet');
        $admin->post('/admin/emoji', ['category' => 'Party'], files: ['pictures' => [
            $this->upload('Party Parrot!.png', $this->picture(200, 100)),
            $this->upload('campfire.gif', $this->animation(32, 32)),
        ]])->assertRedirect('/admin/emoji');
        $page = $admin->get('/admin/emoji')->assertOk()->assertSee('2 emoji added.')->assertSee(':party_parrot:')->assertSee(':campfire:')->assertSee('Party');
        self::assertSame(['campfire', 'party_parrot'], static::$db->strings('SELECT shortcode FROM custom_emoji ORDER BY shortcode'));
        // Large pictures become smaller, keeping their shape; an animation also gets a still.
        $parrot = $this->row("SELECT * FROM custom_emoji WHERE shortcode = 'party_parrot'");
        self::assertSame([128, 64, ''], [(int) $parrot['width'], (int) $parrot['height'], $parrot['still']]);
        $fire = $this->row("SELECT * FROM custom_emoji WHERE shortcode = 'campfire'");
        self::assertStringEndsWith('.gif', (string) $fire['file']);
        self::assertStringEndsWith('.webp', (string) $fire['still']);
        self::assertEqualsCanonicalizing([$parrot['file'], $fire['file'], $fire['still']], array_keys($this->look->files));
        $page->assertSee('/data/appearance/' . $parrot['file']);
        $this->newClient()->get('/data/appearance/' . $parrot['file'])->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->newClient()->get('/data/appearance/' . $fire['file'])->assertOk()->assertHeader('Content-Type', 'image/gif');

        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Our new pictures', 'Look :party_parrot: and :campfire:, :fire: and :nobody_knows_it:.', self::GENERAL);
        $first = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        // The text keeps the names; what they show is decided when somebody reads it.
        self::assertStringContainsString('<span data-emoji="party_parrot">:party_parrot:</span>', (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$first]));
        $html = $this->newClient()->follow($this->newClient()->get('/threads/' . $thread))->assertOk()->body();
        self::assertStringContainsString('Look <img class="emoji" src="' . BoardDirectory::strip(LookFiles::url((string) $parrot['file'])) . '" alt="party parrot" title=":party_parrot:" width="128" height="64" loading="lazy" decoding="async" data-emoji="party_parrot"> and ', $html);
        self::assertStringContainsString(BoardDirectory::strip('<picture><source srcset="' . LookFiles::url((string) $fire['still']) . '" media="(prefers-reduced-motion: reduce)"><img class="emoji" src="' . LookFiles::url((string) $fire['file']) . '" alt="campfire"'), $html);
        self::assertStringContainsString('🔥 and :nobody_knows_it:.', $html);

        // An emoji added later appears in the texts that already name it, a deleted one leaves its name.
        $admin->post('/admin/emoji', [], files: ['pictures' => [$this->upload('nobody-knows-it.png', $this->picture(20, 20))]])->assertRedirect('/admin/emoji');
        $admin->post('/admin/emoji/' . $parrot['id'] . '/delete')->assertRedirect('/admin/emoji');
        $html = $this->newClient()->follow($this->newClient()->get('/threads/' . $thread))->assertOk()->body();
        self::assertStringContainsString('Look :party_parrot: and ', $html);
        self::assertStringContainsString('title=":nobody_knows_it:"', $html);
        self::assertArrayNotHasKey((string) $parrot['file'], $this->look->files);
        $this->newClient()->get('/data/appearance/' . $parrot['file'])->assertStatus(404);

        $admin->get('/admin/log')->assertOk()->assertSee('Added emoji')->assertSee(':party_parrot: :campfire:')->assertSee('Deleted emoji');
    }

    public function testAnEmojiCanBeRenamedDescribedAndGivenAnotherPicture(): void
    {
        $fox = $this->library()->add($this->write($this->picture(24, 24)), 'fox', 'Animals');
        $admin = $this->adminClient();
        $admin->get('/admin/emoji/' . $fox->id . '/edit')->assertOk()->assertSee('value="fox"')->assertSee('value="Animals"');

        $admin->post('/admin/emoji/' . $fox->id . '/edit', ['shortcode' => ':red_fox:', 'name' => 'A sleeping fox', 'category' => 'Forest', 'display_order' => '5'], files: ['picture' => $this->upload('new.png', $this->picture(30, 30, [200, 80, 10]))])
            ->assertRedirect('/admin/emoji');
        $changed = $this->app()->container->get(EmojiRepository::class)->find($fox->id);
        self::assertNotNull($changed);
        self::assertSame(['red_fox', 'A sleeping fox', 'Forest', 5, 30], [$changed->shortcode, $changed->label(), $changed->category, $changed->displayOrder, $changed->width]);
        self::assertNotSame($fox->file, $changed->file);
        self::assertSame([$changed->file], array_keys($this->look->files), 'the old picture is gone');

        // The old name is free text again, the new one shows the picture with its description.
        $mira = $this->memberClient('Mira');
        $data = $mira->postJson('/api/preview', ['message' => ':fox: :red_fox:'])->assertOk()->json();
        self::assertStringContainsString('<p>:fox: <img class="emoji"', $data['html']);
        self::assertStringContainsString('alt="A sleeping fox" title=":red_fox:"', $data['html']);

        // Taken codes and those of built-in emoji are refused, with what was entered kept.
        $this->library()->add($this->write($this->picture(24, 24, [1, 2, 3])), 'owl');
        foreach (['owl' => 'is taken by another emoji', 'heart' => 'is the built-in ❤️', 'UPPER' => 'small letters', '1234' => 'at least one letter'] as $code => $problem) {
            $admin->post('/admin/emoji/' . $fox->id . '/edit', ['shortcode' => (string) $code, 'name' => 'Kept', 'category' => ''])->assertRedirect('/admin/emoji/' . $fox->id . '/edit');
            $admin->get('/admin/emoji/' . $fox->id . '/edit')->assertOk()->assertSee($problem)->assertSee('value="' . $code . '"')->assertSee('value="Kept"');
        }
        $admin->post('/admin/emoji/' . $fox->id . '/edit', ['shortcode' => 'red_fox', 'name' => '', 'category' => ''], files: ['picture' => $this->upload('text.png', 'no picture')])->assertRedirect('/admin/emoji/' . $fox->id . '/edit');
        $admin->get('/admin/emoji/' . $fox->id . '/edit')->assertOk()->assertSee('This is no picture the board can use.');
        self::assertSame('red_fox', $this->scalar('SELECT shortcode FROM custom_emoji WHERE id = ?', [$fox->id]));

        $admin->get('/admin/emoji/999/edit')->assertStatus(404);
        $admin->get('/admin/log')->assertOk()->assertSee('Changed emoji')->assertSee('A sleeping fox');
    }

    public function testFilesThatCannotBeUsedAreNamedAndTheOthersAdded(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/emoji', files: ['pictures' => [
            $this->upload('fine.png', $this->picture(16, 16)),
            $this->upload('notes.txt', 'just text'),
            $this->upload('huge-dance.gif', $this->animation(200, 40)),
            $this->upload('!!!.png', $this->picture(8, 8)),
            $this->upload('heart.png', $this->picture(9, 9)),
            $this->upload('fine.webp', $this->picture(17, 17)),
            new UploadedFile('', 'cut-off.png', 0, UPLOAD_ERR_PARTIAL),
            new UploadedFile('', 'enormous.png', 0, UPLOAD_ERR_INI_SIZE),
        ]])->assertRedirect('/admin/emoji');
        $page = $admin->get('/admin/emoji')->assertOk()->assertSee('3 emoji added.')
            ->assertSee('notes.txt')->assertSee('This is no picture the board can use.')
            ->assertSee('huge-dance.gif')->assertSee('at most 128 pixels')
            ->assertSee('!!!.png')->assertSee('no letters or digits')
            ->assertSee('cut-off.png')->assertSee('enormous.png')->assertSee('larger than 1,024 KB');
        // Names that are taken, by another file or a built-in emoji, get a number.
        self::assertSame(['fine', 'fine_2', 'heart_2'], static::$db->strings('SELECT shortcode FROM custom_emoji ORDER BY shortcode'));
        $page->assertDontSee('fine.png');
        // Said once.
        $admin->get('/admin/emoji')->assertOk()->assertDontSee('notes.txt');

        $admin->post('/admin/emoji')->assertRedirect('/admin/emoji');
        $admin->get('/admin/emoji')->assertOk()->assertSee('Choose at least one picture.');
    }

    public function testOnlyAdministratorsWhoMayChangeSettingsManageEmoji(): void
    {
        $fox = $this->library()->add($this->write($this->picture(24, 24)), 'fox');
        $mira = $this->memberClient('Mira');
        foreach (['/admin/emoji', '/admin/emoji/' . $fox->id . '/edit'] as $path) {
            $mira->get($path)->assertStatus(403);
            $mira->post($path, ['shortcode' => 'mine'])->assertStatus(403);
        }
        $mira->post('/admin/emoji/' . $fox->id . '/delete')->assertStatus(403);
        self::assertSame('fox', $this->scalar('SELECT shortcode FROM custom_emoji'));
    }

    public function testTheEditorAsksForAllEmojiOnceAndThenOnlyWhetherTheyChanged(): void
    {
        $this->library()->add($this->write($this->picture(24, 24)), 'fox', 'Animals', 'A sleeping fox');
        $this->library()->add($this->write($this->animation(20, 20)), 'zigzag');
        $guest = $this->newClient();
        $response = $guest->get('/emoji')->assertOk()->assertHeader('Content-Type', 'application/json; charset=UTF-8');
        $groups = $response->json()['groups'];
        self::assertSame(['Of this board', 'Animals', 'Faces', 'Gestures', 'Symbols', 'Things and nature'], array_column($groups, 'title'));
        [$own, $animals, $faces] = $groups;
        self::assertSame('zigzag', $own['emoji'][0][0]);
        self::assertStringEndsWith('.gif', $own['emoji'][0][1]);
        self::assertStringEndsWith('.webp', $own['emoji'][0][3]);
        self::assertSame(['fox', 'A sleeping fox', null], [$animals['emoji'][0][0], $animals['emoji'][0][2], $animals['emoji'][0][3]]);
        self::assertSame([true, false], [$own['own'], $faces['own']]);
        self::assertContains(['smile', '😄', 'happy laugh joy'], $faces['emoji']);
        // Found by their other names, too, and every one by a word in either language.
        self::assertContains(['+1', '👍', 'thumbsup thumbs up yes agree like good'], $groups[3]['emoji']);
        self::assertSame([], array_filter(array_merge(...array_column($groups, 'emoji')), static fn (array $emoji): bool => !is_string($emoji[0])), 'names made of digits are names, too');

        $etag = (string) $response->header('ETag');
        self::assertNotSame('', $etag);
        $guest->get('/emoji', ['If-None-Match' => $etag])->assertStatus(304);
        // Other people's proxies keep nothing: the group names are in the reader's language.
        self::assertStringContainsString('private', (string) $response->header('Cache-Control'));
        $german = $guest->get('/emoji', ['Accept-Language' => 'de'])->assertOk()->json()['groups'];
        self::assertSame('Aus diesem Forum', $german[0]['title']);
        self::assertContains(['+1', '👍', 'thumbsup daumen hoch ja gut stimme zu'], $german[3]['emoji']);
        foreach (array_merge(...array_column([...$groups, ...$german], 'emoji')) as $emoji) {
            self::assertStringNotContainsString('emoji_words', $emoji[2], "\"{$emoji[0]}\" has no words to find it by");
        }
        $this->library()->add($this->write($this->picture(12, 12)), 'owl');
        $guest->get('/emoji', ['If-None-Match' => $etag])->assertOk();
    }

    public function testEmojiLookTheSameWhereverMessagesAreShown(): void
    {
        $fox = $this->library()->add($this->write($this->picture(24, 24)), 'fox');
        $picture = BoardDirectory::strip('src="' . $fox->url() . '"');
        $mira = $this->memberClient('Mira');
        $this->createMember('Jonas');
        $mira->post('/account', ['signature' => 'Signed :fox:'])->assertRedirect('/account');
        $thread = $this->startThread($mira, 'A :fox: in the title', "Text :fox:\n\n> quoted :fox:\n\n||hidden :fox:||\n\n`:fox:` stays code", self::GENERAL);
        $page = $mira->follow($mira->get('/threads/' . $thread))->assertOk();
        // In the text, a quote, a spoiler and the signature; not in the title and not in code.
        self::assertSame(4, substr_count($page->body(), $picture));
        $page->assertSee('Signed <img class="emoji" ' . $picture)->assertSee('<code>:fox:</code>')->assertSee('A :fox: in the title');

        $mira->post('/conversations/add', ['recipients' => 'Jonas', 'title' => 'Hello', 'message' => 'Hi :fox:'])->assertRedirect('/conversations/');
        $mira->follow($mira->get('/conversations/' . $this->scalar('SELECT MAX(id) FROM conversations')))->assertOk()->assertSee('Hi <img class="emoji" ' . $picture);
        // The formatting help shows what there is.
        $this->newClient()->get('/help/formatting')->assertOk()->assertSee('This board’s own emoji')->assertSee('<code>:fox:</code>')->assertSee($picture);
        // Excerpts are text and keep the name.
        $this->newClient()->get('/forums/' . self::GENERAL . '/threads.atom')->assertOk()->assertSee('Text :fox:')->assertDontSee($fox->file);
    }

    /** @return iterable<string, array{string, string}> */
    public static function fileNames(): iterable
    {
        yield 'words' => ['Party Parrot!', 'party_parrot'];
        yield 'accents' => ['Bär-Umarmung', 'bar_umarmung'];
        yield 'digits only' => ['100', 'emoji_100'];
        yield 'one letter' => ['b', 'b_b'];
        yield 'nothing usable' => ['…', ''];
        yield 'long' => [str_repeat('very-long-name-', 5), 'very_long_name_very_long_name'];
    }

    #[DataProvider('fileNames')]
    public function testCodesAreMadeFromFileNames(string $name, string $code): void
    {
        self::assertSame($code, EmojiLibrary::codeFrom($name));
        self::assertTrue($code === '' || EmojiLibrary::isValid($code));
    }

    public function testPicturesAreCheckedAndTwoEmojiMayShareOne(): void
    {
        $library = $this->library();
        $first = $library->add($this->write($this->picture(24, 24)), 'one_fox');
        $second = $library->add($this->write($this->picture(24, 24)), 'two_foxes');
        self::assertSame($first->file, $second->file);
        $library->delete($first);
        self::assertArrayHasKey($second->file, $this->look->files, 'the other emoji still shows it');
        $library->delete($second);
        self::assertSame([], $this->look->files);

        foreach ([
            'emoji.not_an_image' => '<svg xmlns="http://www.w3.org/2000/svg"/>',
            'emoji.too_large' => $this->picture(10, 10) . str_repeat("\0", EmojiImage::MAX_BYTES),
            'emoji.animated_too_large' => $this->animation(EmojiImage::MAX_SIDE + 1, 10),
        ] as $problem => $contents) {
            try {
                $library->add($this->write($contents), 'refused');
                self::fail($problem);
            } catch (EmojiException $e) {
                self::assertSame($problem, $e->getMessage());
            }
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM custom_emoji'));
        self::assertSame([], $this->look->files);
    }

    private function library(): EmojiLibrary
    {
        return $this->app()->container->get(EmojiLibrary::class);
    }

    private function write(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'emoji');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;
        return $path;
    }

    private function upload(string $name, string $contents): UploadedFile
    {
        return new UploadedFile($this->write($contents), $name, strlen($contents), UPLOAD_ERR_OK);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @param array{int<0, 255>, int<0, 255>, int<0, 255>} $colour
     */
    private function picture(int $width, int $height, array $colour = [30, 120, 200]): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$colour));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /**
     * A GIF of two equal pictures.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function animation(int $width, int $height): string
    {
        $image = imagecreate($width, $height);
        imagecolorallocate($image, 220, 90, 40);
        ob_start();
        imagegif($image);
        $still = (string) ob_get_clean();
        $packed = ord($still[10]);
        $start = 13 + (($packed & 0x80) !== 0 ? 3 * (2 << ($packed & 0x07)) : 0);
        $frame = substr($still, $start, -1);
        return substr($still, 0, $start) . "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00" . $frame . $frame . "\x3b";
    }
}
