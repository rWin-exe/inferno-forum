<?php

declare(strict_types=1);

namespace Inferno\Database;

use Inferno\Database\Schema\Schema;

abstract class Migration
{
    abstract public function up(Schema $schema): void;

    /**
     * Undoes up(). The board's own migrations only go forward; an
     * extension's are undone in reverse order when it is uninstalled, so
     * they drop the tables they created here.
     */
    public function down(Schema $schema): void
    {
    }
}
