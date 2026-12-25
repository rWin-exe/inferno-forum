<?php

declare(strict_types=1);

namespace Inferno\Database;

use Inferno\Support\Value;
use PDOException;
use RuntimeException;

class DatabaseException extends RuntimeException
{
    public ?string $sql = null;
    public string $sqlState = '';

    public static function fromPdo(PDOException $e, string $sql): self
    {
        $state = Value::string($e->errorInfo[0] ?? null, (string) $e->getCode());
        $driverCode = Value::int($e->errorInfo[1] ?? null);

        // 23505 (PostgreSQL), 23000 + 1062 (MySQL), 23000 + 19/2067/1555 (SQLite)
        $isUnique = $state === '23505'
            || ($state === '23000' && in_array($driverCode, [1062, 19, 1555, 2067], true)
                && !str_contains(strtolower($e->getMessage()), 'not null'));

        $exception = $isUnique
            ? new UniqueConstraintViolation($e->getMessage(), 0, $e)
            : new self($e->getMessage(), 0, $e);
        $exception->sql = $sql;
        $exception->sqlState = $state;
        return $exception;
    }

    /** Whether the statement named a table or a column that is not there. */
    public function isUnknownName(): bool
    {
        // 42S02 and 42S22 (MySQL), 42P01 and 42703 (PostgreSQL), HY000 (SQLite)
        return in_array($this->sqlState, ['42S02', '42S22', '42P01', '42703'], true)
            || preg_match('/no such (?:table|column)/i', $this->getMessage()) === 1;
    }
}
