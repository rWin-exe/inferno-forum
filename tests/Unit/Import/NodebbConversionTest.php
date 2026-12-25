<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Database\Connection;
use Inferno\Import\ImportException;
use Inferno\Import\Nodebb\MongoExport;
use Inferno\Import\Nodebb\NodebbMarkdown;
use Inferno\Import\Nodebb\SqlStore;
use Inferno\Import\Nodebb\Values;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NodebbConversionTest extends TestCase
{
    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '' && str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-mongo-')) {
            array_map(unlink(...), glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function markdown(): iterable
    {
        yield 'quote, as NodeBB 3 and 4 write it' => ["> @jane-doe said in [A title](/post/12):\n> Hello\n\nThanks", "[quote=\"Jane Doe\" post=112]\nHello\n[/quote]\n\nThanks"];
        yield 'quote in another language, below the forum\'s path' => ["> @jane-doe [sagte](https://forum.example/community/post/12):\n>\n> Hallo", "[quote=\"Jane Doe\" post=112]\nHallo\n[/quote]"];
        yield 'quote with the author above it, as older versions wrote' => ["Text\n@max said in [T](/post/12):\n> Hi\n> there\nAfter", "Text\n\n[quote=\"Jane Doe\" post=112]\nHi\nthere\n[/quote]\n\nAfter"];
        yield 'quote of a post that was not imported names its author' => ["> @max said in [T](/post/99):\n> Hi", "[quote=\"Max\"]\nHi\n[/quote]"];
        yield 'quote of oneself names no one' => ["> Jane [said](/post/99):\n> Hi", "[quote]\nHi\n[/quote]"];
        yield 'nested quotes' => ["> @max said in [T](/post/12):\n> > @max said in [T](/post/12):\n> > inner\n>\n> outer", "[quote=\"Jane Doe\" post=112]\n[quote=\"Jane Doe\" post=112]\ninner\n[/quote]\n\nouter\n[/quote]"];
        yield 'quote that says not where it is from stays' => ["> just quoted @max\n> text", "> just quoted @Max\n> text"];
        yield 'a line ending in a colon with a post link is no header without a quote' => ['See [this](/post/12):', 'See [this](/post/12):'];
        yield 'mentions by address name' => ['Hi @jane-doe, @max. and @nobody!', 'Hi @"Jane Doe", @Max. and @nobody!'];
        yield 'not mentions' => ['mail me@max.example or https://social.example/@max', 'mail me@max.example or https://social.example/@max'];
        yield 'uploads that came over are attachments' => ['![a cat](/forum/assets/uploads/files/1-cat.png "Cat") and [doc](https://forum.example/assets/uploads/files/2%20notes.txt)', '[attach=7] and [attach=8]'];
        yield 'uploads that did not stay links' => ['![x](/assets/uploads/files/3-gone.png)', '![x](/assets/uploads/files/3-gone.png)'];
        yield 'code is left alone' => ["`@max` ``a ` @max``\n```\n@max ![a](/assets/uploads/files/1-cat.png)\n> @max said in [T](/post/12):\n```\n@max", "`@max` ``a ` @max``\n```\n@max ![a](/assets/uploads/files/1-cat.png)\n> @max said in [T](/post/12):\n```\n@Max"];
        yield 'an unclosed code span is text' => ['a ` @max', 'a ` @Max'];
    }

    #[DataProvider('markdown')]
    public function testNodebbMarkdownBecomesTheBoards(string $nodebb, string $expected): void
    {
        self::assertSame($expected, $this->converter()->convert($nodebb, ['files/1-cat.png' => 7, 'files/2 notes.txt' => 8]));
    }

    public function testFindsTheUploadsATextLinksToOutsideCode(): void
    {
        $text = "![a](/assets/uploads/files/1-cat.png) [b](/uploads/files/sub/2-b.pdf?x=1)\n> @max said in [T](/post/12):\n> ![c](/assets/uploads/files/3-c.png)\n`![d](/assets/uploads/files/4-d.png)`\n"
            . "```\n![e](/assets/uploads/files/5-e.png)\n```\n![f](/assets/uploads/profile/uid-1/avatar.png) ![g](/assets/uploads/files/../../etc/passwd)";
        self::assertSame(['files/1-cat.png', 'files/sub/2-b.pdf', 'files/3-c.png', 'files/../../etc/passwd'], $this->converter()->uploads($text));
    }

    public function testValuesAreNodebbsText(): void
    {
        self::assertSame(['a' => '1', 'b' => '0', 'c' => '1700000000000', 'd' => '1.5', 'e' => '[1,"x"]', 'f' => '', 'g' => '12'], Values::fields([
            'a' => true, 'b' => false, 'c' => ['$numberLong' => '1700000000000'], 'd' => 1.5, 'e' => [1, 'x'], 'f' => null, 'g' => 12.0,
        ]));
        self::assertSame(['42', 'abc', '1704067200000', '1704067200000'], [
            Values::text(['$numberInt' => '42']), Values::text(['$oid' => 'abc']), Values::text(['$date' => '2024-01-01T00:00:00Z']), Values::text(['$date' => ['$numberLong' => '1704067200000']]),
        ]);
        self::assertSame([12, null, null, null], [Values::id('12'), Values::id('0'), Values::id('-1'), Values::id('https://x.example/u/1')]);
        self::assertSame([1_700_000_000, 0, 0], [Values::seconds('1700000000999'), Values::seconds(''), Values::seconds('x')]);
    }

    public function testCopiesAMongoExportIntoTheShapeOfNodebbsPostgresqlTables(): void
    {
        $file = $this->file(implode("\n", [
            '{"_id":{"$oid":"1"},"_key":"global","nextUid":{"$numberLong":"3"},"plugin．version":"1.0","expireAt":{"$date":"2030-01-01T00:00:00Z"}}',
            '{"_id":{"$oid":"2"},"_key":"uid:1:upvote","value":"7","score":{"$numberDouble":"1700000000000"}}',
            '{"_id":{"$oid":"3"},"_key":"uid:1:upvote","value":"8","score":1700000000001}',
            '{"_id":{"$oid":"4"},"_key":"topic:1:tags","members":["a","b"]}',
            '{"_id":{"$oid":"5"},"_key":"confirm:byUid:1","data":"c0de"}',
            '{"_id":{"$oid":"6"},"_key":"list","array":["x"]}',
            '',
            '{"_id":{"$oid":"7"},"_key":"user:1","username":"Jane","score":3}',
        ]) . "\n");
        $copy = MongoExport::convert($file);
        $store = new SqlStore(Connection::fromConfig(['driver' => 'sqlite', 'database' => $copy]), 'The export');

        self::assertSame(['global' => ['nextUid' => '3', 'plugin.version' => '1.0'], 'user:1' => ['username' => 'Jane', 'score' => '3']], $store->hashes(['global', 'user:1', 'user:2']));
        self::assertSame(['uid:1:upvote' => [['7', 1_700_000_000_000.0], ['8', 1_700_000_000_001.0]]], $store->sorted(['uid:1:upvote', 'topic:1:tags']));
        self::assertSame(['topic:1:tags' => ['a', 'b'], 'uid:1:upvote' => ['7', '8']], $store->members(['topic:1:tags', 'uid:1:upvote']));
        self::assertSame(['c0de', null], [$store->value('confirm:byUid:1'), $store->value('confirm:byUid:2')]);

        // The same export is not copied again; a changed one is.
        unset($store);
        self::assertSame($copy, MongoExport::convert($file));
        file_put_contents($file, '{"_key":"global","nextUid":5}' . "\n");
        touch($file, time() + 5);
        $store = new SqlStore(Connection::fromConfig(['driver' => 'sqlite', 'database' => MongoExport::convert($file)]), 'The export');
        self::assertSame(['nextUid' => '5'], $store->hashes(['global'])['global'] ?? null);
        unset($store);
        MongoExport::removeCopy($copy);
        self::assertFileDoesNotExist($copy);
        self::assertFileExists($file);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badExports(): iterable
    {
        yield 'a JSON array' => ["[\n{\"_key\":\"global\"}\n]", 'one JSON array (mongoexport --jsonArray)'];
        yield 'not JSON' => ["{\"_key\":\"global\"}\nnot json\n", 'Line 2 of the export is not a JSON document'];
        yield 'no NodeBB objects' => ["{\"name\":\"x\"}\n", 'The export holds no NodeBB objects'];
    }

    #[DataProvider('badExports')]
    public function testRefusesWhatIsNoExportOfNodebbsObjects(string $content, string $message): void
    {
        $file = $this->file($content);
        try {
            MongoExport::convert($file);
            self::fail('The export was copied.');
        } catch (ImportException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame([$file], glob($this->directory . '/*'));
    }

    private function converter(): NodebbMarkdown
    {
        return new NodebbMarkdown(
            static fn (int $pid): ?array => $pid === 12 ? ['id' => 112, 'username' => 'Jane Doe'] : null,
            static fn (string $slug): ?string => ['jane-doe' => 'Jane Doe', 'max' => 'Max'][$slug] ?? null,
        );
    }

    private function file(string $content): string
    {
        $this->directory = sys_get_temp_dir() . '/inferno-mongo-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/objects.json', $content);
        return $this->directory . '/objects.json';
    }
}
