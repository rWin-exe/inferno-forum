<?php

declare(strict_types=1);

namespace Inferno\Database;

use Closure;
use Inferno\Database\Dialect\Dialect;
use Inferno\Database\Dialect\MysqlDialect;
use Inferno\Database\Dialect\PgsqlDialect;
use Inferno\Database\Dialect\SqliteDialect;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Thin, fast wrapper around a driver-specific PDO instance (PHP 8.4
 * PDO::connect() returns Pdo\Sqlite, Pdo\Mysql or Pdo\Pgsql).
 *
 * - Values always travel apart from the SQL, in native prepared statements,
 *   never put into it ("emulated"); errors are exceptions.
 * - Positional "?" placeholders accept arrays, expanded for IN (...) lists.
 * - Nested transaction() calls use savepoints.
 * - Optional query log for the debug toolbar and N+1 detection in tests.
 * - Rows hold only scalars and nulls, checked as they are fetched: integer
 *   columns come back as int, text as string, decimals as float or string,
 *   and booleans (only in other software's databases, which imports read)
 *   as bool. Binary columns that PostgreSQL hands over as streams are read
 *   into strings.
 */
final class Connection
{
    private int $transactionDepth = 0;
    /** @var list<array{sql: string, params: list<mixed>|array<string, mixed>, ms: float}> */
    private array $log = [];
    private int $queryCount = 0;
    /** @var array<string, PDOStatement> */
    private array $statements = [];
    /** @var array<string, true> */
    private array $askedOnce = [];

    public function __construct(
        private readonly PDO $pdo,
        public readonly Dialect $dialect,
        private bool $logging = false,
    ) {
    }

    /**
     * @param array<string, mixed> $config driver, database, host, port, username, password, socket, persistent
     */
    public static function fromConfig(array $config, bool $logging = false): self
    {
        $config = self::settings($config);
        $driver = $config['driver'];
        // Reusing server connections across requests (MySQL/PostgreSQL only) saves the
        // TCP and authentication handshake, which with SCRAM costs several milliseconds.
        $persistent = (bool) ($config['persistent'] ?? false) && $driver !== 'sqlite';
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_PERSISTENT => $persistent,
        ];

        $pdo = match ($driver) {
            'sqlite' => PDO::connect('sqlite:' . ($config['database'] ?? ':memory:'), null, null, $options),
            // Note: "+" rather than spread — PDO attribute keys are integers and
            // [...$options] would renumber them.
            'mysql' => PDO::connect(self::mysqlDsn($config), $config['username'] ?? null, $config['password'] ?? null, $options + [
                \Pdo\Mysql::ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00', "
                    . "sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
                \Pdo\Mysql::ATTR_FOUND_ROWS => false,
            ]),
            'pgsql' => PDO::connect(self::pgsqlDsn($config), $config['username'] ?? null, $config['password'] ?? null, $options),
            default => throw new DatabaseException("Unsupported database driver '{$driver}'."),
        };

        $dialect = match (true) {
            $pdo instanceof \Pdo\Sqlite => new SqliteDialect(),
            $pdo instanceof \Pdo\Mysql => new MysqlDialect(),
            $pdo instanceof \Pdo\Pgsql => new PgsqlDialect(),
            default => throw new DatabaseException('Unexpected PDO driver class ' . $pdo::class),
        };

        if ($persistent && $pdo->inTransaction()) {
            // A previous request on this worker died inside a transaction.
            $pdo->rollBack();
        }

        if ($pdo instanceof \Pdo\Sqlite) {
            // Writers take the RESERVED lock at BEGIN, avoiding lock-upgrade deadlocks.
            $pdo->setAttribute(\Pdo\Sqlite::ATTR_TRANSACTION_MODE, \Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE);
            foreach ($dialect->connectionStatements() as $statement) {
                $pdo->exec($statement);
            }
        } elseif ($pdo instanceof \Pdo\Pgsql) {
            // In one message.
            $pdo->exec(implode('; ', $dialect->connectionStatements()));
        }

        return new self($pdo, $dialect, $logging);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->dialect->name();
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @return list<array<string, scalar|null>>
     */
    public function select(string $sql, array $params = []): array
    {
        $rows = [];
        foreach ($this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = self::row($row);
        }
        return $rows;
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @return array<string, scalar|null>|null
     */
    public function first(string $sql, array $params = []): ?array
    {
        $statement = $this->run($sql, $params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $row = $row === false ? null : self::row($row);
        $statement->closeCursor();
        return $row;
    }

    /**
     * First column of the first row; null without a row.
     *
     * @param list<mixed>|array<string, mixed> $params
     */
    public function scalar(string $sql, array $params = []): int|float|string|bool|null
    {
        $statement = $this->run($sql, $params);
        $value = $statement->fetchColumn();
        $value = $value === false ? null : self::value($value);
        $statement->closeCursor();
        return $value;
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     * @return list<scalar|null>
     */
    public function column(string $sql, array $params = []): array
    {
        $values = [];
        foreach ($this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $values[] = $value === null || is_scalar($value) ? $value : self::value($value);
        }
        return $values;
    }

    /**
     * The first column of each row as integers, such as a list of ids. A
     * null or a value that is not a whole number is a mistake in the query
     * and throws.
     *
     * @param list<mixed>|array<string, mixed> $params
     * @return list<int>
     */
    public function ints(string $sql, array $params = []): array
    {
        $values = [];
        foreach ($this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $values[] = is_int($value) ? $value : self::int($value, $sql);
        }
        return $values;
    }

    /**
     * The first column of each row as strings; a null throws.
     *
     * @param list<mixed>|array<string, mixed> $params
     * @return list<string>
     */
    public function strings(string $sql, array $params = []): array
    {
        $values = [];
        foreach ($this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN) as $value) {
            $values[] = is_string($value) ? $value : self::string($value, $sql);
        }
        return $values;
    }

    /**
     * Two-column result as an associative array (first column => second).
     *
     * @param list<mixed>|array<string, mixed> $params
     * @return array<array-key, scalar|null>
     */
    public function pairs(string $sql, array $params = []): array
    {
        $pairs = [];
        foreach ($this->run($sql, $params)->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $value) {
            $pairs[$key] = $value === null || is_scalar($value) ? $value : self::value($value);
        }
        return $pairs;
    }

    /**
     * Two-column result keyed by a whole-number first column, such as
     * id => count.
     *
     * @param list<mixed>|array<string, mixed> $params
     * @return array<int, scalar|null>
     */
    public function intPairs(string $sql, array $params = []): array
    {
        $pairs = [];
        foreach ($this->pairs($sql, $params) as $key => $value) {
            $pairs[is_int($key) ? $key : self::int($key, $sql)] = $value;
        }
        return $pairs;
    }

    /**
     * Rows keyed by their first column.
     *
     * @param list<mixed>|array<string, mixed> $params
     * @return array<array-key, array<string, scalar|null>>
     */
    public function keyed(string $sql, array $params = []): array
    {
        $rows = [];
        foreach ($this->run($sql, $params) as $row) {
            $row = self::row($row);
            $key = array_first($row);
            $rows[is_int($key) ? $key : (string) $key] = $row;
        }
        return $rows;
    }

    /**
     * Executes a statement and returns the number of affected rows.
     *
     * @param list<mixed>|array<string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @param array<string, mixed> $values
     * @param string|null $idColumn identity column to return, or null for tables without one
     * @return int the generated id (0 when $idColumn is null)
     */
    public function insert(string $table, array $values, ?string $idColumn = 'id'): int
    {
        $columns = array_keys($values);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->dialect->quote($table),
            implode(', ', array_map($this->dialect->quote(...), $columns)),
            implode(', ', array_fill(0, count($columns), '?')),
        );

        if ($idColumn === null) {
            $this->run($sql, array_values($values));
            return 0;
        }
        if ($this->dialect->name() === 'pgsql') {
            // One round-trip instead of INSERT + SELECT lastval().
            return (int) $this->run($sql . ' RETURNING ' . $this->dialect->quote($idColumn), array_values($values))->fetchColumn();
        }
        $this->run($sql, array_values($values));
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Multi-row insert in batches.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function insertMany(string $table, array $rows, int $batchSize = 200): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_keys($rows[0]);
        $placeholderRow = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        $prefix = sprintf(
            'INSERT INTO %s (%s) VALUES ',
            $this->dialect->quote($table),
            implode(', ', array_map($this->dialect->quote(...), $columns)),
        );

        foreach (array_chunk($rows, max(1, $batchSize)) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $params[] = $row[$column] ?? null;
                }
            }
            $this->run($prefix . implode(', ', array_fill(0, count($chunk), $placeholderRow)), $params);
        }
    }

    /**
     * Inserts, or updates $update columns when a row with the same
     * $conflict key already exists.
     *
     * @param array<string, mixed> $values
     * @param list<string> $conflict
     * @param list<string>|null $update columns to overwrite (default: all non-conflict columns)
     */
    public function upsert(string $table, array $values, array $conflict, ?array $update = null): int
    {
        $columns = array_keys($values);
        $update ??= array_values(array_diff($columns, $conflict));
        return $this->execute($this->dialect->upsert($table, $columns, $conflict, $update), array_values($values));
    }

    /**
     * Inserts unless a row with the same unique key exists (no error).
     *
     * @param array<string, mixed> $values
     * @param list<string> $conflict
     * @return bool whether a row was inserted
     */
    public function insertIgnore(string $table, array $values, array $conflict): bool
    {
        return $this->execute($this->dialect->insertIgnore($table, array_keys($values), $conflict), array_values($values)) > 0;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $where column => value (ANDed equality)
     */
    public function update(string $table, array $values, array $where): int
    {
        $set = implode(', ', array_map(fn (string $c): string => $this->dialect->quote($c) . ' = ?', array_keys($values)));
        [$whereSql, $whereParams] = $this->compileWhere($where);
        return $this->execute(
            "UPDATE {$this->dialect->quote($table)} SET {$set} WHERE {$whereSql}",
            [...array_values($values), ...$whereParams],
        );
    }

    /**
     * @param array<string, mixed> $where
     */
    public function delete(string $table, array $where): int
    {
        [$whereSql, $params] = $this->compileWhere($where);
        return $this->execute("DELETE FROM {$this->dialect->quote($table)} WHERE {$whereSql}", $params);
    }

    public function table(string $table, ?string $alias = null): Query
    {
        return new Query($this, $table, $alias);
    }

    /**
     * Runs $callback inside a transaction (or savepoint when nested) and
     * commits on success; rolls back and rethrows on any exception.
     *
     * @template T
     * @param Closure(self): T $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        $this->begin();
        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function begin(): void
    {
        if ($this->transactionDepth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT sp' . $this->transactionDepth);
        }
        $this->transactionDepth++;
    }

    public function commit(): void
    {
        if ($this->transactionDepth === 0) {
            throw new DatabaseException('commit() called without an active transaction.');
        }
        $this->transactionDepth--;
        if ($this->transactionDepth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT sp' . $this->transactionDepth);
        }
    }

    public function rollBack(): void
    {
        if ($this->transactionDepth === 0) {
            return;
        }
        $this->transactionDepth--;
        if ($this->transactionDepth === 0) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT sp' . $this->transactionDepth);
        }
    }

    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    /**
     * Has the query planner look at the size of tables where the engine does
     * not do so by itself (all of SQLite's, small ones in PostgreSQL), or on
     * every engine at tables that were just filled: until then, it plans as
     * if they were empty, which can take minutes instead of a second.
     *
     * @param list<string> $filled
     * @return bool whether anything was done
     */
    public function refreshStatistics(array $filled = []): bool
    {
        // MariaDB and MySQL would end an open transaction for it.
        $statements = $this->driver() === 'mysql' && $this->inTransaction() ? [] : $this->dialect->statisticsStatements($filled);
        foreach ($statements as $statement) {
            // Some answer with rows, which have to be read.
            $this->select($statement);
        }
        return $statements !== [];
    }

    /**
     * @return list<array{sql: string, params: list<mixed>|array<string, mixed>, ms: float}>
     */
    public function queryLog(): array
    {
        return $this->log;
    }

    public function queryCount(): int
    {
        return $this->queryCount;
    }

    public function resetQueryLog(): void
    {
        $this->log = [];
        $this->queryCount = 0;
    }

    /**
     * A fetched row, checked to hold only scalars and nulls.
     *
     * @return array<string, scalar|null>
     */
    private static function row(mixed $row): array
    {
        if (!is_array($row)) {
            throw new DatabaseException('The database driver returned a row that is not an array.');
        }
        if (self::isPlain($row)) {
            return $row;
        }
        $plain = [];
        foreach ($row as $column => $value) {
            $plain[(string) $column] = self::value($value);
        }
        return $plain;
    }

    /**
     * Whether a row already holds only scalars and nulls, which is all but
     * always the case; checking costs about 13 ns a value, copying more.
     * Keys are the column names PDO gives.
     *
     * @param array<mixed> $row
     * @phpstan-assert-if-true array<string, scalar|null> $row
     */
    private static function isPlain(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && !is_scalar($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return scalar|null
     */
    private static function value(mixed $value): int|float|string|bool|null
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        // PostgreSQL returns bytea columns as streams.
        if (is_resource($value)) {
            $contents = stream_get_contents($value);
            if ($contents !== false) {
                return $contents;
            }
        }
        throw new DatabaseException('The database driver returned a value of type ' . get_debug_type($value) . '.');
    }

    private static function int(mixed $value, string $sql): int
    {
        // PostgreSQL returns SUM() and other numeric results as strings.
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new DatabaseException('Expected whole numbers, got ' . get_debug_type($value) . ' from: ' . $sql);
    }

    private static function string(mixed $value, string $sql): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_resource($value)) {
            return (string) self::value($value);
        }
        throw new DatabaseException('Expected text, got ' . get_debug_type($value) . ' from: ' . $sql);
    }

    /**
     * Produces "?, ?, ?" for manual IN clauses.
     *
     * @param array<mixed> $values
     */
    public static function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, max(1, count($values)), '?'));
    }

    /**
     * @param list<mixed>|array<string, mixed> $params
     */
    private function run(string $sql, array $params): PDOStatement
    {
        if ($params !== [] && array_is_list($params) && array_any($params, is_array(?))) {
            [$sql, $params] = $this->expandLists($sql, $params);
        }

        $started = $this->logging ? hrtime(true) : 0;
        try {
            $statement = $this->statements[$sql] ?? $this->prepare($sql);
            foreach ($params as $key => $value) {
                $statement->bindValue(
                    is_int($key) ? $key + 1 : $key,
                    is_bool($value) ? (int) $value : ($value instanceof \BackedEnum ? $value->value : $value),
                    match (true) {
                        is_int($value), is_bool($value) => PDO::PARAM_INT,
                        $value === null => PDO::PARAM_NULL,
                        default => PDO::PARAM_STR,
                    },
                );
            }
            $statement->execute();
        } catch (PDOException $e) {
            throw DatabaseException::fromPdo($e, $sql);
        }

        $this->queryCount++;
        if ($this->logging) {
            $this->log[] = ['sql' => $sql, 'params' => $params, 'ms' => (hrtime(true) - $started) / 1e6];
        }
        if (count($this->statements) > 200) {
            $this->statements = array_slice($this->statements, -100, null, true);
        }
        return $statement;
    }

    /**
     * Most of what a page asks, it asks once. PostgreSQL takes such a question
     * and its values together, still apart from each other, in one message
     * instead of three. What is asked again is prepared then, and kept.
     */
    private function prepare(string $sql): PDOStatement
    {
        if ($this->pdo instanceof \Pdo\Pgsql && !isset($this->askedOnce[$sql])) {
            if (count($this->askedOnce) > 500) {
                $this->askedOnce = [];
            }
            $this->askedOnce[$sql] = true;
            return $this->pdo->prepare($sql, [\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true]);
        }
        return $this->statements[$sql] = $this->pdo->prepare($sql);
    }

    /**
     * Expands "?" placeholders bound to arrays into "?, ?, ?" (string literals are skipped).
     *
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    private function expandLists(string $sql, array $params): array
    {
        $out = '';
        $flat = [];
        $index = 0;
        $length = strlen($sql);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                $out .= $char;
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === "'" || $char === '"') {
                $quote = $char;
                $out .= $char;
                continue;
            }
            if ($char === '?') {
                $value = $params[$index++] ?? null;
                if (is_array($value)) {
                    if ($value === []) {
                        // An empty IN () is invalid SQL; NULL never matches.
                        $out .= 'NULL';
                        continue;
                    }
                    $out .= self::placeholders($value);
                    array_push($flat, ...array_values($value));
                } else {
                    $out .= '?';
                    $flat[] = $value;
                }
                continue;
            }
            $out .= $char;
        }

        return [$out, $flat];
    }

    /**
     * @param array<string, mixed> $where
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileWhere(array $where): array
    {
        if ($where === []) {
            throw new DatabaseException('Refusing to run an UPDATE/DELETE without a WHERE clause.');
        }
        $clauses = [];
        $params = [];
        foreach ($where as $column => $value) {
            $quoted = $this->dialect->quote($column);
            if ($value === null) {
                $clauses[] = "{$quoted} IS NULL";
            } elseif (is_array($value)) {
                $clauses[] = "{$quoted} IN (" . ($value === [] ? 'NULL' : self::placeholders($value)) . ')';
                array_push($params, ...array_values($value));
            } else {
                $clauses[] = "{$quoted} = ?";
                $params[] = $value;
            }
        }
        return [implode(' AND ', $clauses), $params];
    }

    /**
     * The settings with their types checked: they come from configuration
     * files, environment variables and the installer's form.
     *
     * @param array<string, mixed> $config
     * @return array{driver: string, database?: string, host?: string, port?: int, username?: string, password?: string, socket?: string, persistent?: bool}
     */
    private static function settings(array $config): array
    {
        $driver = $config['driver'] ?? null;
        if (!is_string($driver) || $driver === '') {
            throw new DatabaseException('The database settings name no driver.');
        }
        $settings = ['driver' => $driver];
        if (($database = self::text($config, 'database')) !== null) {
            $settings['database'] = $database;
        }
        if (($host = self::text($config, 'host')) !== null) {
            $settings['host'] = $host;
        }
        if (isset($config['port']) && $config['port'] !== '') {
            $port = filter_var($config['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                throw new DatabaseException('The database port must be a number from 1 to 65535.');
            }
            $settings['port'] = $port;
        }
        if (($username = self::text($config, 'username')) !== null) {
            $settings['username'] = $username;
        }
        if (($password = self::text($config, 'password')) !== null) {
            $settings['password'] = $password;
        }
        if (($socket = self::text($config, 'socket')) !== null) {
            $settings['socket'] = $socket;
        }
        if (isset($config['persistent'])) {
            $settings['persistent'] = (bool) $config['persistent'];
        }
        return $settings;
    }

    /** @param array<string, mixed> $config */
    private static function text(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            is_int($value) => (string) $value,
            default => throw new DatabaseException("The database setting '{$key}' must be text."),
        };
    }

    /**
     * @param array{driver: string, database?: string, host?: string, port?: int, username?: string, password?: string, socket?: string, persistent?: bool} $config
     */
    private static function mysqlDsn(array $config): string
    {
        $dsn = 'mysql:dbname=' . ($config['database'] ?? 'inferno') . ';charset=utf8mb4';
        if (!empty($config['socket'])) {
            return $dsn . ';unix_socket=' . $config['socket'];
        }
        return $dsn . ';host=' . ($config['host'] ?? '127.0.0.1') . ';port=' . ($config['port'] ?? 3306);
    }

    /**
     * @param array{driver: string, database?: string, host?: string, port?: int, username?: string, password?: string, socket?: string, persistent?: bool} $config
     */
    private static function pgsqlDsn(array $config): string
    {
        $dsn = 'pgsql:dbname=' . ($config['database'] ?? 'inferno');
        if (!empty($config['host'])) {
            $dsn .= ';host=' . $config['host'] . ';port=' . ($config['port'] ?? 5432);
        }
        return $dsn;
    }
}
