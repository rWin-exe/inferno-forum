<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Http;

use Inferno\Http\Request;
use Inferno\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

/**
 * What PHP hands over about a request is checked as it is read.
 */
final class RequestTest extends TestCase
{
    public function testUploadsAreReadFromPhpsFileArray(): void
    {
        $files = UploadedFile::normalize([
            'avatar' => ['name' => 'me.png', 'type' => 'image/png', 'tmp_name' => '/tmp/php1', 'error' => UPLOAD_ERR_OK, 'size' => 1234],
            'attachments' => [
                'name' => ['a.txt', 'b.txt'],
                'type' => ['text/plain', 'text/plain'],
                'tmp_name' => ['/tmp/php2', ''],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE],
                'size' => [10, 0],
            ],
        ]);

        self::assertEquals(new UploadedFile('/tmp/php1', 'me.png', 1234, UPLOAD_ERR_OK), $files['avatar']);
        self::assertEquals([
            new UploadedFile('/tmp/php2', 'a.txt', 10, UPLOAD_ERR_OK),
            new UploadedFile('', 'b.txt', 0, UPLOAD_ERR_NO_FILE),
        ], $files['attachments']);
    }

    public function testMalformedUploadEntriesAreSkippedOrEmpty(): void
    {
        $files = UploadedFile::normalize([
            'no_error' => ['name' => 'x', 'tmp_name' => '/tmp/x'],
            'not_an_array' => 'oops',
            0 => ['name' => 'numbered', 'tmp_name' => '/tmp/y', 'error' => UPLOAD_ERR_OK, 'size' => 1],
            // Parts missing or of the wrong kind read as empty instead of failing.
            'partial' => ['name' => ['n' => 'odd'], 'error' => 'garbled'],
            'list' => ['error' => [UPLOAD_ERR_OK, 'bad'], 'name' => 'not a list'],
        ]);

        self::assertSame(['partial', 'list'], array_keys($files));
        self::assertEquals(new UploadedFile('', '', 0, UPLOAD_ERR_NO_FILE), $files['partial']);
        self::assertEquals([new UploadedFile('', '', 0, UPLOAD_ERR_OK)], $files['list']);
        self::assertFalse($files['partial']->isValid());
    }

    public function testTheMatchedRouteNameIsText(): void
    {
        $request = Request::create('GET', '/forums/1');

        self::assertSame('', $request->routeName());
        self::assertSame('forum', $request->withAttribute('_route', 'forum')->routeName());
        // Routes without a name.
        self::assertSame('', $request->withAttribute('_route', null)->routeName());
    }

    public function testTheClientAddressFallsBackToTheServerValue(): void
    {
        $request = Request::create('GET', '/', server: ['REMOTE_ADDR' => '192.0.2.7']);

        self::assertSame('192.0.2.7', $request->ip());
        self::assertSame('198.51.100.1', $request->withAttribute('client_ip', '198.51.100.1')->ip());
        self::assertSame('0.0.0.0', Request::create('GET', '/', server: ['REMOTE_ADDR' => null])->ip());
    }
}
