<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\ImportCoverage;

/**
 * Every table of the board is something importers bring along or something
 * they leave for a reason. A new one fails this test until ImportCoverage
 * lists it; so does a new column of the most important ones.
 */
final class ImportCoverageTest extends IntegrationTestCase
{
    public function testEveryTableIsAccountedFor(): void
    {
        $listed = [...array_keys(ImportCoverage::CONTENT), ...array_merge(...array_values(ImportCoverage::LEFT))];
        self::assertSame([], array_values(array_diff_assoc($listed, array_unique($listed))), 'Listed twice');
        self::assertSame([], array_values(array_diff(array_merge(...array_values(ImportCoverage::LACKING)), array_keys(ImportCoverage::CONTENT))), 'Lacking, but nothing other forums have');

        $known = [];
        foreach ($this->databaseColumns() as [$table, $column]) {
            $table = strtolower($table);
            // SQLite keeps its search index in tables of its own.
            if (!str_starts_with($table, 'search_fts')) {
                $known[in_array($table, ImportCoverage::IN_DETAIL, true) ? $table . '.' . strtolower($column) : $table] = true;
            }
        }
        self::assertSame([], array_values(array_diff(array_keys($known), $listed)), 'Neither brought along nor left for a reason');
        self::assertSame([], array_values(array_diff($listed, array_keys($known))), 'Listed, but not in the database');
    }
}
