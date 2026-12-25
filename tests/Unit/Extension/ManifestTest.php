<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Extension;

use Inferno\Extension\InvalidManifest;
use Inferno\Extension\Manifest;
use Inferno\Kernel\Application;
use Inferno\Tests\Support\ExtensionFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = ExtensionFixtures::directory();
    }

    protected function tearDown(): void
    {
        ExtensionFixtures::remove($this->root);
    }

    public function testReadsAnExtensionJson(): void
    {
        $directory = ExtensionFixtures::write($this->root, 'acme/hello', [
            'name' => 'Hello',
            'description' => 'Says hello.',
            'version' => '1.2.0',
            'author' => 'Acme',
            'url' => 'https://acme.example/hello',
            'namespace' => 'Acme\\Hello\\',
            'class' => 'Acme\\Hello\\Hello',
            'requires' => ['inferno' => '^0.1', 'php' => '>=8.6', 'acme/base' => '^2.1'],
            'hooks' => ['layout.head' => 'head', 'post.author' => 'parts/badge'],
        ], ['views/head.html' => '', 'views/parts/badge.html' => '', 'src/Hello.php' => '<?php']);

        $manifest = Manifest::load($directory, 'acme/hello');

        self::assertSame(['acme/hello', 'Hello', 'Says hello.', '1.2.0', 'Acme', 'https://acme.example/hello'], [$manifest->id, $manifest->name, $manifest->description, $manifest->version, $manifest->author, $manifest->url]);
        self::assertSame(['Acme\\Hello\\', 'Acme\\Hello\\Hello'], [$manifest->namespace, $manifest->class]);
        self::assertSame(['layout.head' => 'head', 'post.author' => 'parts/badge'], $manifest->hooks);
        self::assertSame(['acme/base' => '^2.1'], $manifest->requiredExtensions());
        self::assertSame($directory . '/views/head.html', $manifest->path('/views/head.html'));
        self::assertNull($manifest->incompatibility());
    }

    public function testOnlyNameAndVersionAreRequired(): void
    {
        $manifest = Manifest::load(ExtensionFixtures::write($this->root, 'acme/tiny', ['name' => 'Tiny', 'version' => '0.1.0']), 'acme/tiny');

        self::assertSame(['', '', [], []], [$manifest->namespace, $manifest->class, $manifest->requires, $manifest->hooks]);
    }

    public function testMissingFilesAreToldApartFromMistakes(): void
    {
        try {
            Manifest::load($this->root . '/acme/gone', 'acme/gone');
            self::fail('A missing extension.json was accepted.');
        } catch (InvalidManifest $e) {
            self::assertTrue($e->missing);
        }

        ExtensionFixtures::put($this->root . '/acme/broken/extension.json', '{"id": "acme/broken",');
        try {
            Manifest::load($this->root . '/acme/broken', 'acme/broken');
            self::fail('Broken JSON was accepted.');
        } catch (InvalidManifest $e) {
            self::assertFalse($e->missing);
            self::assertStringContainsString('not valid JSON', $e->problems[0]);
        }

        ExtensionFixtures::put($this->root . '/acme/list/extension.json', '["acme/list"]');
        $this->assertProblems('acme/list', ['must hold an object']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, 2?: array<string, string>}>
     */
    public static function mistakes(): iterable
    {
        yield 'another id' => [['id' => 'acme/other'], ['"id" must be "acme/hello"']];
        yield 'no name or version' => [['name' => '', 'version' => null], ['"name" is missing', '"version" is missing']];
        yield 'a line break in the name' => [['name' => "Hello\nthere"], ['"name" must be text']];
        yield 'spaces around the name' => [['name' => ' Hello'], ['"name" must be text']];
        yield 'a name that is too long' => [['name' => str_repeat('x', 81)], ['"name" must be text of at most 80']];
        yield 'a number as the name' => [['name' => 7], ['"name" must be text']];
        yield 'not a version' => [['version' => 'one'], ['"version" must be a version']];
        yield 'a script as the address' => [['url' => 'javascript:alert(1)'], ['"url" must be a web address']];
        yield 'the board\'s namespace' => [['namespace' => 'Inferno\\Hello\\', 'class' => 'Inferno\\Hello\\Hello'], ['must not be the board\'s own']];
        yield 'a namespace without a trailing backslash' => [['namespace' => 'Acme\\Hello'], ['"namespace" must be a PHP namespace']];
        yield 'a class outside the namespace' => [['namespace' => 'Acme\\Hello\\', 'class' => 'Other\\Hello'], ['"class" must be a class in the extension\'s namespace']];
        yield 'code without a namespace' => [[], ['"namespace" is needed for the code in src/'], ['src/Hello.php' => '<?php']];
        yield 'requiring something unknown' => [['requires' => ['mysql' => '>=8']], ['only "inferno", "php" and other extensions']];
        yield 'requiring itself' => [['requires' => ['acme/hello' => '^1.0']], ['names the extension itself']];
        yield 'a constraint that is not one' => [['requires' => ['inferno' => 'newest']], ['"newest" for "inferno"']];
        yield 'requirements as a list' => [['requires' => ['inferno']], ['"requires" must be an object of texts']];
        yield 'a hook the board does not have' => [['hooks' => ['thread.bottom' => 'box']], ['"thread.bottom", which the board does not have'], ['views/box.html' => '']];
        yield 'a hook view outside views/' => [['hooks' => ['layout.head' => '../secret']], ['name a view in views/']];
        yield 'a hook view with its file extension' => [['hooks' => ['layout.head' => 'head.html']], ['name a view in views/']];
        yield 'a hook view that does not exist' => [['hooks' => ['layout.head' => 'head']], ['views/head.html does not exist']];
    }

    /**
     * @param array<string, mixed> $changes
     * @param list<string> $expected
     * @param array<string, string> $files
     */
    #[DataProvider('mistakes')]
    public function testRefusesMistakes(array $changes, array $expected, array $files = []): void
    {
        $manifest = [...['id' => 'acme/hello', 'name' => 'Hello', 'version' => '1.0.0'], ...$changes];
        ExtensionFixtures::write($this->root, 'acme/hello', $manifest, $files);
        $this->assertProblems('acme/hello', $expected);
    }

    public function testTellsWhichVersionOfTheBoardOrPhpItNeeds(): void
    {
        $board = Manifest::load(ExtensionFixtures::write($this->root, 'acme/future', ['name' => 'Future', 'version' => '1.0.0', 'requires' => ['inferno' => '^99.0']]), 'acme/future');
        $problem = $board->incompatibility();
        self::assertNotNull($problem);
        self::assertSame(['needs', ['what' => 'Inferno Forum', 'constraint' => '^99.0', 'actual' => Application::VERSION]], [$problem->key, $problem->arguments]);

        $php = Manifest::load(ExtensionFixtures::write($this->root, 'acme/old', ['name' => 'Old', 'version' => '1.0.0', 'requires' => ['php' => '<8.0']]), 'acme/old');
        self::assertSame('PHP', $php->incompatibility()?->arguments['what']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function ids(): iterable
    {
        yield 'plain' => ['acme/hello', true];
        yield 'short' => ['a/b', true];
        yield 'digits and hyphens' => ['acme-2/hello-world-3', true];
        yield 'capitals' => ['Acme/hello', false];
        yield 'no vendor' => ['hello', false];
        yield 'three parts' => ['acme/hello/world', false];
        yield 'leading hyphen' => ['-acme/hello', false];
        yield 'trailing hyphen' => ['acme-/hello', false];
        yield 'dots' => ['acme/../hello', false];
        yield 'underscore' => ['acme_x/hello', false];
        yield 'too long' => [str_repeat('a', 41) . '/hello', false];
    }

    #[DataProvider('ids')]
    public function testChecksIds(string $id, bool $valid): void
    {
        self::assertSame($valid, Manifest::isValidId($id));
    }

    /**
     * @param list<string> $expected parts of the problems, all of which must be reported
     */
    private function assertProblems(string $id, array $expected): void
    {
        try {
            Manifest::load($this->root . '/' . $id, $id);
            self::fail('The manifest was accepted.');
        } catch (InvalidManifest $e) {
            self::assertFalse($e->missing);
            $all = implode(' | ', $e->problems);
            foreach ($expected as $part) {
                self::assertStringContainsString($part, $all);
            }
        }
    }
}
