<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use ErrorException;
use Inferno\Kernel\Environment;
use Inferno\Kernel\ErrorHandler;
use Inferno\Support\Logger;
use Override;
use PHPUnit\Framework\TestCase;

final class ErrorHandlerTest extends TestCase
{
    private string $directory;
    private int $reporting;

    #[Override]
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-errors-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        // PHPUnit takes warnings out of it while a test runs.
        $this->reporting = error_reporting(E_ALL);
    }

    #[Override]
    protected function tearDown(): void
    {
        error_reporting($this->reporting);
        foreach (glob("{$this->directory}/inferno-*.log") ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testInProductionThePageGoesOnAndTheLogSaysWhere(): void
    {
        $handler = new ErrorHandler(Environment::Production, new Logger($this->directory));
        self::assertTrue($handler->handleError(E_WARNING, 'Undefined array key "x"', '/board/src/A.php', 12));
        // In a loop, once is enough; another place is another matter.
        self::assertTrue($handler->handleError(E_WARNING, 'Undefined array key "x"', '/board/src/A.php', 12));
        self::assertTrue($handler->handleError(E_DEPRECATED, 'Old habit', '/board/src/A.php', 13));
        self::assertSame(
            [['error', 'PHP: Undefined array key "x"', ['file' => '/board/src/A.php', 'line' => 12]], ['warning', 'PHP: Old habit', ['file' => '/board/src/A.php', 'line' => 13]]],
            $this->logged(),
        );
    }

    public function testDuringDevelopmentItEndsWhatIsRunning(): void
    {
        $handler = new ErrorHandler(Environment::Development, new Logger($this->directory));
        try {
            $handler->handleError(E_WARNING, 'Undefined array key "x"', '/board/src/A.php', 12);
            self::fail('Nobody would have noticed.');
        } catch (ErrorException $e) {
            self::assertSame(['Undefined array key "x"', '/board/src/A.php', 12], [$e->getMessage(), $e->getFile(), $e->getLine()]);
        }
        self::assertSame([], $this->logged());
    }

    public function testWhatCodeExpectsToFailIsLeftAlone(): void
    {
        $production = new ErrorHandler(Environment::Production, new Logger($this->directory));
        $development = new ErrorHandler(Environment::Development, new Logger($this->directory));
        self::assertSame([false, false], [
            @self::silenced(static fn (): bool => $production->handleError(E_WARNING, 'No such file', '/board/src/B.php', 1)),
            @self::silenced(static fn (): bool => $development->handleError(E_WARNING, 'No such file', '/board/src/B.php', 1)),
        ]);
        self::assertSame([], $this->logged());
    }

    /** The two ways into the board turn it on, with the settings a careless server has. */
    public function testBothEntryPointsTurnItOn(): void
    {
        foreach (['public/index.php', 'bin/inferno'] as $file) {
            $code = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $file);
            self::assertMatchesRegularExpression('/ErrorHandler::class\)->register\(\);.*(?:handle|run)\(/s', $code, $file);
        }
        $script = 'require $argv[1]; $app = new Inferno\Kernel\Application($argv[2], ["app" => ["env" => "production"]]);'
            . '$app->container->instance(Inferno\Support\Logger::class, new Inferno\Support\Logger($argv[3]));'
            . '$app->container->get(Inferno\Kernel\ErrorHandler::class)->register(); echo [][1], "The page goes on.";';
        $root = dirname(__DIR__, 3);
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'display_errors=1', '-r', $script, '--', "{$root}/src/autoload.php", $root, $this->directory])) . ' 2>&1', $output, $code);
        self::assertSame([0, ['The page goes on.']], [$code, $output]);
        self::assertSame('PHP: Undefined array key 1', $this->logged()[0][1] ?? '');
    }

    private static function silenced(callable $call): mixed
    {
        return $call();
    }

    /** @return list<array{string, string, array<string, mixed>}> */
    private function logged(): array
    {
        $entries = [];
        foreach (glob("{$this->directory}/inferno-*.log") ?: [] as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $entry = json_decode($line, true);
                $entries[] = [$entry['level'], $entry['message'], $entry['context'] ?? []];
            }
        }
        return $entries;
    }
}
