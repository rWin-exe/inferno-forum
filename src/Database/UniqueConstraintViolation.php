<?php

declare(strict_types=1);

namespace Inferno\Database;

/**
 * A UNIQUE/PRIMARY KEY constraint rejected a write. Callers use this for
 * race-free "insert if absent" logic instead of check-then-insert.
 */
final class UniqueConstraintViolation extends DatabaseException
{
}
