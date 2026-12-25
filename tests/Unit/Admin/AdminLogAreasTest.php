<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Admin;

use FilesystemIterator;
use Inferno\Admin\AdminLog;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The administration log can be filtered by area. An action that belongs to
 * none would show only in the unfiltered log, so everything the code records
 * is looked up here.
 */
final class AdminLogAreasTest extends TestCase
{
    public function testEveryRecordedActionBelongsToOneArea(): void
    {
        $actions = self::recordedActions();
        self::assertGreaterThan(60, count($actions), 'The recorded actions were not found.');
        foreach (['settings_update', 'reaction_retire', 'tag_merge', 'batch_members', 'tool_search', 'extension_enable', 'maintenance_on'] as $known) {
            self::assertContains($known, $actions);
        }

        $misplaced = [];
        foreach ($actions as $action) {
            $areas = array_keys(array_filter(
                AdminLog::AREAS,
                static fn (array $prefixes): bool => array_any($prefixes, static fn (string $prefix): bool => str_starts_with($action, $prefix)),
            ));
            if (count($areas) !== 1) {
                $misplaced[$action] = $areas;
            }
        }
        self::assertSame([], $misplaced, 'Give each action an area in AdminLog::AREAS');
    }

    /**
     * The actions given to AdminLog::record() anywhere in src/: written out,
     * as one of two, or put together from a prefix.
     *
     * @return list<string>
     */
    private static function recordedActions(): array
    {
        $actions = [
            // Put together from a prefix and a variable.
            'batch_threads', 'batch_members', 'tool_search', 'maintenance_on', 'maintenance_off', 'maintenance_update',
            'extension_install', 'extension_update', 'extension_enable', 'extension_disable', 'extension_uninstall',
        ];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (preg_match('/(?<!\w)AdminLog \$(\w+)/', $source, $property) !== 1) {
                continue;
            }
            preg_match_all('/->' . $property[1] . '\s*->record\(\s*\$\w+,\s*([^,)]+)/', $source, $calls);
            foreach ($calls[1] as $argument) {
                preg_match_all("/'([a-z0-9]+(?:_[a-z0-9]+)+)'/", $argument, $names);
                $actions = [...$actions, ...$names[1]];
            }
        }
        return array_values(array_unique($actions));
    }
}
