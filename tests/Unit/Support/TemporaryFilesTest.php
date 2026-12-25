<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\TemporaryFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class TemporaryFilesTest extends TestCase
{
    public function testFilesAreForTheirOwnerOnlyAndGoTogether(): void
    {
        $files = new TemporaryFiles();
        $before = umask(0);
        try {
            $one = $files->create('inferno-files-test-');
            $two = $files->begin($one . '.zip.part');
        } finally {
            umask($before);
        }
        foreach ([$one, $two] as $path) {
            self::assertFileExists($path);
            self::assertSame(0o600, fileperms($path) & 0o777);
        }
        file_put_contents($one, 'something private');
        $files->remove();
        self::assertFileDoesNotExist($one);
        self::assertFileDoesNotExist($two);
        // Once more does no harm, such as when a file was renamed in between.
        $files->remove();
    }

    public function testAFileThatIsKeptStays(): void
    {
        $files = new TemporaryFiles();
        $kept = $files->create('inferno-files-test-');
        $gone = $files->create('inferno-files-test-');
        $files->keep($kept);
        $files->remove();
        try {
            self::assertFileExists($kept);
            self::assertFileDoesNotExist($gone);
        } finally {
            unlink($kept);
        }
    }

    public function testAnArchiveThatIsNotFinishedIsNotWritten(): void
    {
        $files = new TemporaryFiles();
        $path = $files->create('inferno-files-test-');
        $part = $files->create('inferno-files-test-');
        file_put_contents($part, 'something private');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $zip->addFile($part, 'part.txt');
        $files->remove($zip);
        // PHP writes an archive that is still open when its object goes.
        unset($zip);
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($part);
    }

    public function testAFinishedArchiveIsLeftAlone(): void
    {
        $files = new TemporaryFiles();
        $path = $files->create('inferno-files-test-');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $zip->addFromString('part.txt', 'content');
        self::assertTrue($zip->close());
        $files->keep($path);
        $files->remove($zip);
        try {
            self::assertTrue($zip->open($path, ZipArchive::RDONLY));
            self::assertSame('content', $zip->getFromName('part.txt'));
            $zip->close();
        } finally {
            unlink($path);
        }
    }

    public function testAFileWhereNobodyMayWriteSaysSo(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/does/not/exist/backup.zip.part cannot be written.');
        new TemporaryFiles()->begin('/does/not/exist/backup.zip.part');
    }
}
