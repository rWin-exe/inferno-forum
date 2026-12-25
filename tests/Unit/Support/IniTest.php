<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\Ini;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Ini::class)]
final class IniTest extends TestCase
{
    public function testReadsSizes(): void
    {
        self::assertSame(
            [2_097_152, 2_097_152, 524_288, 1_073_741_824, 1000, -1, -1, 0],
            array_map(Ini::bytes(...), ['2M', ' 2m ', '512K', '1G', '1000', '-1', '', '0']),
        );
    }

    public function testTheSmallerLimitCountsForAFile(): void
    {
        // Neither can be changed while PHP runs.
        [$file, $request] = [Ini::bytes((string) ini_get('upload_max_filesize')), Ini::bytes((string) ini_get('post_max_size'))];
        self::assertSame($request > 0 ? $request : PHP_INT_MAX, Ini::largestRequest());
        self::assertSame(min($file > 0 ? $file : PHP_INT_MAX, Ini::largestRequest()), Ini::largestUpload());
    }
}
