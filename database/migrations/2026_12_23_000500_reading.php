<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * What members have read, watch, keep and leave out, and how they hear of
 * what is new.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('thread_reads', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('thread_id');
            $t->timestamp('read_at');
            $t->primary(['user_id', 'thread_id']);
            $t->index('read_at');
        });

        $schema->create('node_reads', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('node_id');
            $t->timestamp('read_at');
            $t->primary(['user_id', 'node_id']);
        });

        $schema->create('thread_watches', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('thread_id');
            $t->boolean('notify_email');
            // One e-mail per watched thread until the member has looked at it again.
            $t->timestamp('emailed_at')->default(0);
            $t->timestamp('created_at');
            $t->primary(['user_id', 'thread_id']);
            $t->index('thread_id');
        });

        $schema->create('node_watches', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('node_id');
            $t->string('notify_on', 10)->default('thread');
            // Covers the forums below the node as well (always so for a category, which holds no threads of its own).
            $t->boolean('include_children');
            $t->boolean('notify_email');
            // No further e-mail goes out while the last one is newer than the last visit to the node or below it.
            $t->timestamp('emailed_at')->default(0);
            $t->timestamp('visited_at')->default(0);
            $t->timestamp('created_at');
            $t->primary(['user_id', 'node_id']);
            $t->index('node_id');
        });

        $schema->create('tag_watches', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('tag_id');
            $t->timestamp('created_at');
            $t->primary(['user_id', 'tag_id']);
            $t->index('tag_id');
        });

        // Forums members ignore: left out of What's new, never unread, and no new threads from there through followed
        // members or tags.
        $schema->create('node_ignores', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('node_id');
            $t->timestamp('created_at');
            $t->primary(['user_id', 'node_id']);
            $t->index('node_id');
        });

        $schema->create('member_follows', static function (Blueprint $t): void {
            // user_id follows followed_user_id.
            $t->integer('user_id');
            $t->integer('followed_user_id');
            $t->timestamp('created_at');
            $t->primary(['user_id', 'followed_user_id']);
            $t->index(['followed_user_id', 'created_at']);
        });

        $schema->create('user_ignores', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('ignored_user_id');
            $t->timestamp('created_at');
            $t->primary(['user_id', 'ignored_user_id']);
            $t->index('ignored_user_id');
        });

        $schema->create('bookmarks', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('post_id');
            $t->string('note', 250)->default('');
            $t->timestamp('created_at');
            $t->primary(['user_id', 'post_id']);
            $t->index(['user_id', 'created_at']);
            $t->index('post_id');
        });

        $schema->create('alerts', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->integer('actor_id')->default(0);
            $t->string('actor_name', 50)->default('');
            $t->string('alert_type', 30);
            $t->string('content_type', 30);
            $t->integer('content_id');
            $t->text('data')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('viewed_at')->default(0);
            $t->timestamp('read_at')->default(0);
            $t->index(['user_id', 'created_at']);
            $t->index(['content_type', 'content_id']);
        });

        // The board's VAPID key pair.
        $schema->create('push_keys', static function (Blueprint $t): void {
            $t->id();
            $t->string('public_key', 100);
            // PEM, encrypted with a key derived from app.key.
            $t->text('private_key');
            $t->timestamp('created_at');
        });

        // One per browser a member turned notifications on in.
        $schema->create('push_subscriptions', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->text('endpoint');
            // SHA-256 of the endpoint: endpoints are too long for a portable unique index.
            $t->string('endpoint_hash', 64);
            $t->string('public_key', 100);
            $t->string('auth_secret', 40);
            // The keyed hash of its known-browser cookie, so that signing out there, or everywhere else, ends it too.
            $t->string('browser_hash', 64)->ascii()->default('');
            // A label such as "Firefox on Linux", so members can tell their devices apart.
            $t->string('device', 100)->default('');
            $t->timestamp('created_at');
            $t->timestamp('last_sent_at')->default(0);
            $t->unique('endpoint_hash');
            $t->index('user_id');
        });
    }
};
