<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * Extensions name their tables after themselves, so they never meet the
 * board's or another extension's. down() undoes up() when the extension is
 * uninstalled.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('example_welcome_wall', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->timestamp('joined_at');
            $t->index('joined_at');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('example_welcome_wall');
    }
};
