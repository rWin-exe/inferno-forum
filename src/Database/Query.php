<?php

declare(strict_types=1);

namespace Inferno\Database;

use SortDirection;

/**
 * Small fluent SELECT/UPDATE/DELETE builder for dynamic queries (filters,
 * sorting, pagination). Static queries are written as plain SQL.
 *
 * Column arguments come from code, never from user input; values are always
 * bound as parameters.
 */
final class Query
{
    /** Up to here, one query that skips whole rows is faster than two. */
    private const int PLAIN_OFFSET = 200;

    /** @var list<string> */
    private array $columns = ['*'];
    /** @var list<string> */
    private array $joins = [];
    /** @var list<string> */
    private array $wheres = [];
    /** @var list<mixed> */
    private array $params = [];
    /** @var list<string> */
    private array $orders = [];
    /** @var list<string>|null the same orders the other way round; null once one of them is raw SQL */
    private ?array $reversed = [];
    /** @var list<string> */
    private array $groups = [];
    private ?int $limit = null;
    private ?int $offset = null;

    public function __construct(
        private readonly Connection $db,
        private readonly string $table,
        private readonly ?string $alias = null,
    ) {
    }

    public function select(string ...$columns): self
    {
        $this->columns = array_values($columns);
        return $this;
    }

    public function join(string $table, string $on, string $type = 'INNER'): self
    {
        $this->joins[] = "{$type} JOIN {$table} ON {$on}";
        return $this;
    }

    public function leftJoin(string $table, string $on): self
    {
        return $this->join($table, $on, 'LEFT');
    }

    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        [$operator, $value] = func_num_args() === 2 ? ['=', $operatorOrValue]
            : [is_string($operatorOrValue) ? $operatorOrValue : throw new \InvalidArgumentException('The operator must be text, such as ">=".'), $value];
        $operator = strtoupper($operator);
        if (!in_array($operator, ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'ILIKE'], true)) {
            throw new DatabaseException("Unsupported operator '{$operator}'.");
        }
        if ($value === null) {
            $this->wheres[] = $this->column($column) . ($operator === '=' ? ' IS NULL' : ' IS NOT NULL');
            return $this;
        }
        if ($operator === 'ILIKE') {
            $operator = $this->db->dialect->iLike();
        }
        $this->wheres[] = "{$this->column($column)} {$operator} ?";
        $this->params[] = $value;
        return $this;
    }

    /**
     * @param array<mixed> $values
     */
    public function whereIn(string $column, array $values): self
    {
        if ($values === []) {
            $this->wheres[] = '1 = 0';
            return $this;
        }
        $this->wheres[] = $this->column($column) . ' IN (' . Connection::placeholders($values) . ')';
        array_push($this->params, ...array_values($values));
        return $this;
    }

    /**
     * @param array<mixed> $values
     */
    public function whereNotIn(string $column, array $values): self
    {
        if ($values === []) {
            return $this;
        }
        $this->wheres[] = $this->column($column) . ' NOT IN (' . Connection::placeholders($values) . ')';
        array_push($this->params, ...array_values($values));
        return $this;
    }

    /**
     * @param list<mixed> $params
     */
    public function whereRaw(string $sql, array $params = []): self
    {
        $this->wheres[] = "({$sql})";
        array_push($this->params, ...$params);
        return $this;
    }

    /**
     * Applies $callback only when $condition is truthy (keeps call chains linear).
     *
     * @param \Closure(self, mixed): mixed $callback
     */
    public function when(mixed $condition, \Closure $callback): self
    {
        if ($condition) {
            $callback($this, $condition);
        }
        return $this;
    }

    public function orderBy(string $column, SortDirection $direction = SortDirection::Ascending): self
    {
        $column = $this->column($column);
        [$forwards, $backwards] = $direction === SortDirection::Descending ? [' DESC', ' ASC'] : [' ASC', ' DESC'];
        $this->orders[] = $column . $forwards;
        if ($this->reversed !== null) {
            $this->reversed[] = $column . $backwards;
        }
        return $this;
    }

    public function orderByRaw(string $expression): self
    {
        $this->orders[] = $expression;
        $this->reversed = null;
        return $this;
    }

    public function groupBy(string ...$columns): self
    {
        array_push($this->groups, ...array_map($this->column(...), $columns));
        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = max(0, $limit);
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = max(0, $offset);
        return $this;
    }

    public function forPage(int $page, int $perPage): self
    {
        return $this->limit($perPage)->offset((max(1, $page) - 1) * $perPage);
    }

    /**
     * One page of a list that can be very long, by its number.
     *
     * Skipping rows costs as much as reading them. So a page is counted off
     * from the end of the list that is nearer, which makes the last pages as
     * fast as the first; and beyond the first pages only ids are skipped,
     * which an index can answer by itself, before the page's rows are read.
     * Left joins are taken to add columns, not rows, and wait until then.
     *
     * @param int $total how many rows there are without the limit; it has to be right, because pages are counted from the end as well
     * @param string $key the column that identifies a row, and the last to order by
     * @return list<array<string, scalar|null>>
     */
    public function page(int $page, int $perPage, int $total, string $key): array
    {
        $offset = (max(1, $page) - 1) * $perPage;
        if ($offset < self::PLAIN_OFFSET || $this->groups !== []) {
            return $this->limit($perPage)->offset($offset)->get();
        }
        if ($offset >= $total) {
            return [];
        }
        $after = $total - $offset - $perPage;
        $skipping = clone $this;
        $skipping->joins = array_values(array_filter($this->joins, $this->decidesAboutRows(...)));
        if ($this->reversed !== null && $after < $offset) {
            $skipping->orders = $this->reversed;
            // Fewer rows are on the last page.
            $keys = array_reverse($skipping->limit($perPage + min(0, $after))->offset(max(0, $after))->pluck($key));
        } else {
            $keys = $skipping->limit($perPage)->offset($offset)->pluck($key);
        }
        if ($keys === []) {
            return [];
        }
        // The keys alone say which rows: with the other conditions, MariaDB would
        // rather walk through the list again than look up these few.
        $reading = clone $this;
        [$reading->wheres, $reading->params, $reading->limit, $reading->offset] = [[], [], null, null];
        return $reading->whereIn($key, $keys)->get();
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    public function get(): array
    {
        return $this->db->select($this->toSql(), $this->params);
    }

    /**
     * @return array<string, scalar|null>|null
     */
    public function first(): ?array
    {
        $limit = $this->limit;
        $this->limit = 1;
        $row = $this->db->first($this->toSql(), $this->params);
        $this->limit = $limit;
        return $row;
    }

    public function value(string $column): int|float|string|bool|null
    {
        $columns = $this->columns;
        $this->columns = [$this->column($column)];
        $row = $this->first();
        $this->columns = $columns;
        return $row === null ? null : array_first($row);
    }

    /**
     * @return list<scalar|null>
     */
    public function pluck(string $column): array
    {
        $columns = $this->columns;
        $this->columns = [$this->column($column)];
        $values = $this->db->column($this->toSql(), $this->params);
        $this->columns = $columns;
        return $values;
    }

    public function count(string $expression = '*'): int
    {
        $sql = 'SELECT COUNT(' . $expression . ') FROM ' . $this->from() . $this->joinSql() . $this->whereSql();
        return (int) $this->db->scalar($sql, $this->params);
    }

    public function exists(): bool
    {
        $sql = 'SELECT 1 FROM ' . $this->from() . $this->joinSql() . $this->whereSql() . ' LIMIT 1';
        return $this->db->scalar($sql, $this->params) !== null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(array $values): int
    {
        $this->assertFiltered();
        $set = implode(', ', array_map(fn (string $c): string => $this->db->dialect->quote($c) . ' = ?', array_keys($values)));
        return $this->db->execute(
            "UPDATE {$this->db->dialect->quote($this->table)} SET {$set}" . $this->whereSql(),
            [...array_values($values), ...$this->params],
        );
    }

    /**
     * Atomically adjusts a counter column (negative $amount decrements).
     *
     * @param array<string, mixed> $extra additional columns to set
     */
    public function increment(string $column, int $amount = 1, array $extra = []): int
    {
        $this->assertFiltered();
        $quoted = $this->db->dialect->quote($column);
        $set = ["{$quoted} = {$quoted} + ?"];
        foreach (array_keys($extra) as $c) {
            $set[] = $this->db->dialect->quote($c) . ' = ?';
        }
        return $this->db->execute(
            "UPDATE {$this->db->dialect->quote($this->table)} SET " . implode(', ', $set) . $this->whereSql(),
            [$amount, ...array_values($extra), ...$this->params],
        );
    }

    public function delete(): int
    {
        $this->assertFiltered();
        return $this->db->execute("DELETE FROM {$this->db->dialect->quote($this->table)}" . $this->whereSql(), $this->params);
    }

    public function toSql(): string
    {
        $sql = 'SELECT ' . implode(', ', $this->columns) . ' FROM ' . $this->from() . $this->joinSql() . $this->whereSql();
        if ($this->groups !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }
        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }
        if ($this->offset !== null && $this->offset > 0) {
            $sql .= ' OFFSET ' . $this->offset;
        }
        return $sql;
    }

    /**
     * @return list<mixed>
     */
    public function bindings(): array
    {
        return $this->params;
    }

    /** Whether a join has a say in which rows there are, or in their order: every join but a left one that only adds columns. */
    private function decidesAboutRows(string $join): bool
    {
        if (preg_match('/^LEFT JOIN \w+ (\w+) ON /', $join, $m) !== 1) {
            return true;
        }
        return array_any([...$this->wheres, ...$this->orders], static fn (string $sql): bool => preg_match("/\b{$m[1]}[\"`]?\\./", $sql) === 1);
    }

    private function from(): string
    {
        $table = $this->db->dialect->quote($this->table);
        return $this->alias !== null ? "{$table} {$this->alias}" : $table;
    }

    private function joinSql(): string
    {
        return $this->joins === [] ? '' : ' ' . implode(' ', $this->joins);
    }

    private function whereSql(): string
    {
        return $this->wheres === [] ? '' : ' WHERE ' . implode(' AND ', $this->wheres);
    }

    private function column(string $column): string
    {
        return preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/i', $column) === 1
            ? $this->db->dialect->quote($column)
            : $column;
    }

    private function assertFiltered(): void
    {
        if ($this->wheres === []) {
            throw new DatabaseException('Refusing to UPDATE/DELETE an entire table through the query builder.');
        }
    }
}
