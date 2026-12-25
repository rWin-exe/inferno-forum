<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * What keeps the board running: logs, background work, webhooks, extensions
 * and imports.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('admin_log', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->string('action', 60);
            $t->string('target_type', 30)->default('');
            $t->integer('target_id')->default(0);
            // The name of what was changed (so it still reads well after that is deleted), and the values before and
            // after.
            $t->string('target_label', 191)->default('');
            $t->text('changes')->nullable();
            $t->text('details')->nullable();
            $t->string('ip', 45)->default('');
            $t->timestamp('created_at');
            $t->index('created_at');
            // What administrators changed on a member, for the case file.
            $t->index(['target_type', 'target_id']);
        });

        $schema->create('jobs', static function (Blueprint $t): void {
            $t->id();
            $t->string('queue', 30)->default('default');
            $t->string('job_type', 150);
            $t->longText('payload');
            $t->smallInteger('attempts')->default(0);
            $t->timestamp('available_at');
            $t->timestamp('reserved_at')->default(0);
            $t->timestamp('failed_at')->default(0);
            $t->text('last_error')->nullable();
            $t->timestamp('created_at');
            $t->index(['queue', 'failed_at', 'available_at']);
        });

        // Work that must run on one server at a time, however many there are. A holder that died frees it by running
        // out.
        $schema->create('leases', static function (Blueprint $t): void {
            $t->string('name', 64);
            // A random token of the run that holds it.
            $t->string('holder', 64);
            // After this, anyone may take it over.
            $t->timestamp('expires_at');
            $t->primary('name');
        });

        // Facts the board records about itself, such as when maintenance last ran, so that every web server sees them.
        $schema->create('system_state', static function (Blueprint $t): void {
            $t->string('name', 100);
            $t->text('value');
            $t->timestamp('updated_at');
            $t->primary('name');
        });

        $schema->create('visitor_activity', static function (Blueprint $t): void {
            $t->string('visitor_key', 64)->ascii();
            $t->integer('user_id')->default(0);
            $t->string('ip', 45)->default('');
            $t->boolean('is_robot');
            $t->string('robot_name', 50)->default('');
            $t->string('route', 100)->default('');
            $t->string('route_params', 255)->default('');
            // Where the visitor was, so that a thread or forum page finds its readers through an index.
            $t->integer('thread_id')->default(0);
            $t->integer('node_id')->default(0);
            $t->timestamp('last_activity_at');
            $t->primary('visitor_key');
            $t->index('last_activity_at');
            $t->index(['thread_id', 'last_activity_at']);
            $t->index(['node_id', 'last_activity_at']);
        });

        $schema->create('stats_daily', static function (Blueprint $t): void {
            $t->integer('stat_date');
            $t->integer('registrations')->default(0);
            $t->integer('threads')->default(0);
            $t->integer('posts')->default(0);
            $t->integer('reactions')->default(0);
            $t->integer('active_members')->default(0);
            $t->primary('stat_date');
        });

        // One row per e-mail the board sent, without its subject or text.
        $schema->create('mail_log', static function (Blueprint $t): void {
            $t->id();
            // The e-mail's own mark (in its Message-ID), by which one that comes back is recognised.
            $t->string('token', 32)->ascii();
            $t->integer('user_id')->default(0);
            $t->string('address', 254)->binary();
            $t->string('template', 60)->ascii();
            $t->string('status', 10)->ascii();
            $t->smallInteger('attempts')->default(1);
            $t->string('code', 12)->ascii()->default('');
            $t->string('detail', 500)->default('');
            $t->timestamp('created_at');
            $t->timestamp('updated_at');
            $t->unique('token');
            $t->index(['user_id', 'status', 'updated_at']);
            $t->index(['status', 'updated_at']);
            $t->index('updated_at');
        });

        // Addresses the board notifies about events. One that keeps failing is turned off.
        $schema->create('webhooks', static function (Blueprint $t): void {
            $t->id();
            $t->text('url');
            // Separated by commas.
            $t->string('events', 255);
            // The signing secret, encrypted with a key derived from app.key.
            $t->text('secret');
            $t->boolean('is_active')->default(true);
            // Deliveries that failed one after the other (a success resets it).
            $t->integer('failures')->default(0);
            // Why and when the board turned it off; empty while it is on, or after an administrator turned it on again.
            $t->string('disabled_reason', 255)->default('');
            $t->timestamp('disabled_at')->default(0);
            $t->integer('created_by')->default(0);
            $t->timestamp('created_at');
        });

        $schema->create('webhook_deliveries', static function (Blueprint $t): void {
            $t->id();
            $t->integer('webhook_id');
            $t->string('event', 50);
            $t->string('delivery', 36);
            $t->integer('status')->default(0);
            $t->integer('duration_ms')->default(0);
            $t->string('error', 255)->default('');
            $t->timestamp('created_at');
            $t->index(['webhook_id', 'id']);
            $t->index('created_at');
        });

        // The extensions an administrator installed. Their migrations are recorded in "migrations" under the
        // extension's id ("acme/hello:…").
        $schema->create('extensions', static function (Blueprint $t): void {
            $t->string('id', 100)->ascii();
            // The version whose migrations ran.
            $t->string('version', 40)->ascii();
            $t->boolean('is_enabled')->default(true);
            $t->timestamp('installed_at');
            $t->timestamp('updated_at');
            $t->primary('id');
        });

        // What an import brought over from another forum: the old id of each member, forum, thread, post and so on, and
        // the new one. An interrupted import continues from here, and old addresses are redirected with it.
        $schema->create('import_map', static function (Blueprint $t): void {
            $t->string('source', 20);
            $t->string('content_type', 20);
            // Large enough for a forum of several boards, each of which counts from one.
            $t->bigInteger('old_id');
            $t->integer('new_id');
            $t->primary(['source', 'content_type', 'old_id']);
        });

        // Names an imported forum used in its addresses where others use numbers (NodeBB's /user/jane-doe), and what
        // each became.
        $schema->create('import_names', static function (Blueprint $t): void {
            $t->string('source', 20);
            $t->string('content_type', 20);
            // Compared exactly: "rené" and "rene" are two names.
            $t->string('old_name', 150)->binary();
            // Or, for addresses with a number, what to add to it for import_map.
            $t->bigInteger('new_id');
            $t->primary(['source', 'content_type', 'old_name']);
        });
    }
};
