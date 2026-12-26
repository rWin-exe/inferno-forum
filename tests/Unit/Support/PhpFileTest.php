<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Cache\FileCache;
use Inferno\Kernel\SystemClock;
use Inferno\Support\PhpFile;
use Inferno\Tests\Support\FileReader;
use Inferno\View\Engine;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Files that several processes read and replace at the same time. Windows
 * refuses to replace one that is open; elsewhere it always works.
 */
final class PhpFileTest extends TestCase
{
    private const bool WINDOWS = PHP_OS_FAMILY === 'Windows';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-php-file-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->directory) ?: [], ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }
        rmdir($this->directory);
    }

    public function testAFileThatIsBeingReadIsReplacedAMomentLater(): void
    {
        $file = $this->directory . '/local.php';
        PhpFile::write($file, 'old');

        $reader = FileReader::open($file, 60);
        PhpFile::write($file, 'written');
        self::assertSame("<?php return 'written';\n", file_get_contents($file));
        proc_close($reader);

        $reader = FileReader::open($file, 60);
        self::assertTrue(PhpFile::cache($file, 'cached'));
        self::assertSame("<?php return 'cached';\n", file_get_contents($file));
        proc_close($reader);
        $this->assertNothingElseIn('local.php');
    }

    public function testAFileThatIsBeingReplacedIsLoadedAMomentLater(): void
    {
        $file = $this->directory . '/cache.php';
        PhpFile::cache($file, ['phrase' => 'text']);

        $other = FileReader::openAlone($file, 60);

        self::assertSame(['phrase' => 'text'], PhpFile::load($file));
        proc_close($other);
    }

    public function testAFileThatStaysOpenIsAnErrorOnlyWhereItMustBeWritten(): void
    {
        $file = $this->directory . '/local.php';
        PhpFile::write($file, 'old');
        $open = fopen($file, 'rb');

        self::assertSame(!self::WINDOWS, PhpFile::cache($file, 'cached'));
        self::assertSame(self::WINDOWS ? "<?php return 'old';\n" : "<?php return 'cached';\n", file_get_contents($file));

        $error = null;
        try {
            @PhpFile::write($file, 'written');
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
        self::assertSame(self::WINDOWS ? "Cannot move cache file into place: {$file}" : null, $error);
        self::assertSame(self::WINDOWS ? "<?php return 'old';\n" : "<?php return 'written';\n", file_get_contents($file));

        self::assertIsResource($open);
        fclose($open);
        $this->assertNothingElseIn('local.php');
    }

    /** Nobody would notice a board that works everything out anew for every page. */
    public function testACacheThatCannotBeWrittenAtAllIsAnError(): void
    {
        file_put_contents($this->directory . '/file', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot create directory');
        PhpFile::cache($this->directory . '/file/cache.php', 'cached');
    }

    public function testACachedValueThatCannotBeReplacedIsForgotten(): void
    {
        $cache = new FileCache($this->directory, new SystemClock());
        $cache->set('settings', 'old');
        $open = fopen((glob($this->directory . '/settings.*.php') ?: [''])[0], 'rb');
        self::assertIsResource($open);

        $cache->set('settings', 'new');

        self::assertSame('new', $cache->get('settings'));
        self::assertSame(self::WINDOWS ? 'none' : 'new', new FileCache($this->directory, new SystemClock())->get('settings', 'none'));
        fclose($open);
    }

    public function testAPageUsesTheCurrentTemplateAlsoWhenItCannotBeKept(): void
    {
        file_put_contents($this->directory . '/page.html', 'Old: {{ $name }}');
        $engine = fn (): Engine => new Engine($this->directory, $this->directory, checkFreshness: true);
        self::assertSame('Old: &lt;Mira&gt;', $engine()->render('page', ['name' => '<Mira>']));

        $open = fopen($this->directory . '/page.php', 'rb');
        self::assertIsResource($open);
        file_put_contents($this->directory . '/page.html', 'New: {{ $name }}');

        self::assertSame('New: &lt;Mira&gt;', $engine()->render('page', ['name' => '<Mira>']));
        fclose($open);
    }

    private function assertNothingElseIn(string $name): void
    {
        self::assertSame([$name], array_values(array_diff(scandir($this->directory) ?: [], ['.', '..'])));
    }
}
