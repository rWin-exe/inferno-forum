<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\DatabaseException;

/**
 * Values come out of the connection as scalars and nulls on every database,
 * which the static analysis relies on.
 */
final class ConnectionValuesTest extends IntegrationTestCase
{
    // Creating a table ends a transaction on MariaDB.
    protected static bool $transactional = false;

    protected function setUp(): void
    {
        parent::setUp();
        static::$db->execute('CREATE TABLE value_probe (id INTEGER NOT NULL, label VARCHAR(20) NULL, amount INTEGER NULL)');
        static::$db->insertMany('value_probe', [
            ['id' => 1, 'label' => 'one', 'amount' => 5],
            ['id' => 2, 'label' => null, 'amount' => 7],
            ['id' => 3, 'label' => '42', 'amount' => null],
        ]);
    }

    protected function tearDown(): void
    {
        static::$db->execute('DROP TABLE IF EXISTS value_probe');
        parent::tearDown();
    }

    public function testRowsHoldIntegersTextAndNulls(): void
    {
        $rows = static::$db->select('SELECT id, label, amount FROM value_probe ORDER BY id');

        self::assertSame([
            ['id' => 1, 'label' => 'one', 'amount' => 5],
            ['id' => 2, 'label' => null, 'amount' => 7],
            ['id' => 3, 'label' => '42', 'amount' => null],
        ], $rows);
        self::assertSame(['id' => 2, 'label' => null], static::$db->first('SELECT id, label FROM value_probe WHERE id = ?', [2]));
        self::assertNull(static::$db->first('SELECT id FROM value_probe WHERE id = ?', [9]));
        self::assertSame(3, static::$db->scalar('SELECT COUNT(*) FROM value_probe'));
        self::assertNull(static::$db->scalar('SELECT id FROM value_probe WHERE id = ?', [9]));
        self::assertSame([1 => 'one', 2 => null, 3 => '42'], static::$db->pairs('SELECT id, label FROM value_probe ORDER BY id'));
        self::assertSame([3 => ['id' => 3, 'amount' => null]], static::$db->keyed('SELECT id, amount FROM value_probe WHERE id = ?', [3]));
        self::assertSame([5, 7, null], static::$db->column('SELECT amount FROM value_probe ORDER BY id'));
    }

    /** What a page asks once goes to PostgreSQL in one message; only what is asked again is prepared there. */
    public function testTheSameQuestionGivesTheSameAnswerHoweverItIsSent(): void
    {
        $sql = 'SELECT id, label, amount FROM value_probe WHERE id IN (?) AND (label = ? OR amount > ?) ORDER BY id';
        $kept = static fn (): int => static::$db->driver() === 'pgsql'
            ? (int) static::$db->scalar("SELECT COUNT(*) FROM pg_prepared_statements WHERE statement LIKE 'SELECT id, label, amount FROM value_probe WHERE id IN%'")
            : -1;
        $before = $kept();
        $first = static::$db->select($sql, [[1, 2, 3], 'one', 6]);
        self::assertSame([['id' => 1, 'label' => 'one', 'amount' => 5], ['id' => 2, 'label' => null, 'amount' => 7]], $first);
        self::assertSame($before, $kept());
        self::assertSame($first, static::$db->select($sql, [[1, 2, 3], 'one', 6]));
        self::assertSame([['id' => 3, 'label' => '42', 'amount' => null]], static::$db->select($sql, [[1, 2, 3], '42', 7]));
        self::assertSame(static::$db->driver() === 'pgsql' ? $before + 1 : -1, $kept());
        // Values are never a part of the SQL.
        self::assertSame([], static::$db->select('SELECT id FROM value_probe WHERE label = ?', ["one' OR '1' = '1"]));
    }

    public function testWholeNumbersComeAsIntegersAlsoWhereTheDatabaseSendsText(): void
    {
        self::assertSame([1, 2, 3], static::$db->ints('SELECT id FROM value_probe ORDER BY id'));
        // Some databases sum integers as decimals, which arrive as text.
        self::assertSame([12], static::$db->ints('SELECT SUM(amount) FROM value_probe'));
        self::assertSame([], static::$db->ints('SELECT id FROM value_probe WHERE id > ?', [9]));

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Expected whole numbers, got null');
        static::$db->ints('SELECT amount FROM value_probe ORDER BY id');
    }

    public function testIntegerKeyedPairs(): void
    {
        self::assertSame([1 => 5, 2 => 7, 3 => null], static::$db->intPairs('SELECT id, amount FROM value_probe ORDER BY id'));
        // Keys that are whole numbers as text count too.
        self::assertSame([42 => 3], static::$db->intPairs("SELECT label, id FROM value_probe WHERE label = '42'"));

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Expected whole numbers, got string');
        static::$db->intPairs("SELECT label, id FROM value_probe WHERE label = 'one'");
    }

    public function testTextListsTurnNumbersIntoTextButRefuseNulls(): void
    {
        self::assertSame(['1', '2', '3'], static::$db->strings('SELECT id FROM value_probe ORDER BY id'));
        self::assertSame(['42', 'one'], static::$db->strings('SELECT label FROM value_probe WHERE label IS NOT NULL ORDER BY label'));

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('Expected text, got null');
        static::$db->strings('SELECT label FROM value_probe ORDER BY id');
    }

    public function testBinaryValuesArriveAsStrings(): void
    {
        // PostgreSQL hands bytea over as a stream, the others as a string.
        $sql = match (static::$db->driver()) {
            'pgsql' => "SELECT decode('686900ff', 'hex') AS data",
            'mysql' => "SELECT X'686900ff' AS data",
            default => "SELECT X'686900ff' AS data",
        };

        self::assertSame(['data' => "hi\x00\xff"], static::$db->first($sql));
        self::assertSame("hi\x00\xff", static::$db->scalar($sql));
        self::assertSame(["hi\x00\xff"], static::$db->column($sql));
        self::assertSame(["hi\x00\xff"], static::$db->strings($sql));
    }
}
