<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Privacy;

use Inferno\Support\Value;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Whoever downloads their data learns from its readme what each file holds. */
final class ExportReadmeTest extends TestCase
{
    #[TestWith(['en'])]
    #[TestWith(['de'])]
    public function testTheReadmeNamesEveryFileOfTheExport(string $locale): void
    {
        $root = dirname(__DIR__, 3);
        preg_match_all('/\'([a-z_]+\.json)\'/', (string) file_get_contents($root . '/src/Privacy/DataExporter.php'), $exported);
        self::assertContains('posts.json', $exported[1]);
        $phrases = Value::map(require "{$root}/resources/lang/{$locale}/privacy.php");
        preg_match_all('/[a-z_]+\.json/', Value::string($phrases['export_readme'] ?? null), $named);
        self::assertSame([], array_values(array_diff($exported[1], $named[0])), 'Not explained');
        self::assertSame([], array_values(array_diff($named[0], $exported[1])), 'Explained, but not in the export');
    }
}
