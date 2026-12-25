<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\DatabaseException;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * What a migration does to a table that has rows in it, on every database.
 * The board's own tables are made in one go, so only extensions, and the
 * migrations after the first release, need this.
 */
final class SchemaChangesTest extends IntegrationTestCase
{
    // Changing a table ends a transaction on MariaDB.
    protected static bool $transactional = false;

    private Schema $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = new Schema(static::$db);
        $this->schema->create('change_probe', static function (Blueprint $t): void {
            $t->id();
            $t->string('name', 40);
            $t->integer('amount');
            $t->index('amount');
        });
        static::$db->insertMany('change_probe', [['name' => 'first', 'amount' => 3], ['name' => 'second', 'amount' => 5]]);
    }

    protected function tearDown(): void
    {
        $this->schema->dropIfExists('change_probe');
        parent::tearDown();
    }

    public function testColumnsAreAddedToATableWithRows(): void
    {
        $this->schema->alter('change_probe', static function (Blueprint $t): void {
            $t->string('state', 20)->ascii()->default('new');
            $t->boolean('pinned');
            $t->bigInteger('owner_id')->nullable();
            $t->text('note')->nullable();
            $t->index(['state', 'id']);
            $t->unique('owner_id');
        });

        self::assertSame([
            ['id' => 1, 'name' => 'first', 'state' => 'new', 'pinned' => 0, 'owner_id' => null, 'note' => null],
            ['id' => 2, 'name' => 'second', 'state' => 'new', 'pinned' => 0, 'owner_id' => null, 'note' => null],
        ], static::$db->select('SELECT id, name, state, pinned, owner_id, note FROM change_probe ORDER BY id'));

        static::$db->update('change_probe', ['owner_id' => 7], ['id' => 1]);
        $this->expectException(DatabaseException::class);
        static::$db->update('change_probe', ['owner_id' => 7], ['id' => 2]);
    }

    public function testIndexesAndColumnsAreDropped(): void
    {
        $this->schema->dropIndex('change_probe', 'amount');
        // The name is free again, so the index is really gone.
        $this->schema->alter('change_probe', static fn (Blueprint $t) => $t->index('amount'));
        $this->schema->dropIndex('change_probe', 'amount');
        $this->schema->dropColumn('change_probe', 'amount');

        self::assertSame(['id' => 1, 'name' => 'first'], static::$db->first('SELECT * FROM change_probe WHERE id = 1'));
        self::assertTrue($this->schema->hasTable('change_probe'));
        $this->schema->drop('change_probe');
        self::assertFalse($this->schema->hasTable('change_probe'));
    }
}
