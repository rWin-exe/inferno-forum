<?php

declare(strict_types=1);

namespace Inferno\Database\Schema;

enum ColumnType
{
    /** Auto-incrementing 32-bit primary key. */
    case Id;
    case SmallInteger;
    case Integer;
    case BigInteger;
    /** Stored as a small integer 0/1 on every engine. */
    case Boolean;
    case String;
    case Text;
    /** Up to 16 MB on MySQL (MEDIUMTEXT); TEXT elsewhere. */
    case LongText;
    case Float;
}
