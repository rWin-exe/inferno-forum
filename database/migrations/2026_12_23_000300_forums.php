<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * The tree of categories, forums and links, and what each forum asks of its
 * threads.
 *
 * Counters (threads, posts, last post) are denormalised onto parents and
 * maintained transactionally by the services, so listing pages never need
 * COUNT() or MAX() over large tables.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('nodes', static function (Blueprint $t): void {
            $t->id();
            $t->integer('parent_id')->default(0);
            $t->string('node_type', 20)->default('forum');
            $t->string('title', 150);
            $t->string('slug', 150)->default('');
            $t->text('description')->nullable();
            $t->string('icon', 50)->default('');
            $t->string('link_url', 500)->default('');
            $t->integer('display_order')->default(0);
            // The language its members write in, with everything below it; '' for a forum for everyone.
            $t->string('language', 20)->ascii()->default('');
            // Which kind of threads it holds (see ForumMode).
            $t->string('forum_mode', 16)->ascii()->default('discussions');
            // How many open suggestions a member may support there at a time (0: any number).
            $t->integer('vote_limit')->default(0);
            $t->string('default_sort', 20)->default('last_post');
            $t->boolean('allow_posting')->default(true);
            $t->boolean('moderate_threads');
            $t->boolean('moderate_replies');
            $t->boolean('count_messages')->default(true);
            $t->boolean('require_prefix');
            // In Markdown, and as rendered when saved (null or empty for none: MariaDB gives text columns no default).
            $t->text('rules')->nullable();
            $t->text('rules_html')->nullable();
            // Raised when the rules are first written and after each change administrators call substantial; 0 while
            // there are none.
            $t->integer('rules_version')->default(0);
            // Members accept the rules before their first message there, and again for each new version.
            $t->boolean('rules_ack');
            // What the editor starts with for a new thread there.
            $t->text('thread_template')->nullable();
            $t->integer('thread_count')->default(0);
            $t->integer('post_count')->default(0);
            $t->integer('last_post_id')->default(0);
            $t->timestamp('last_post_at')->default(0);
            $t->integer('last_post_user_id')->default(0);
            $t->string('last_post_username', 50)->default('');
            $t->integer('last_thread_id')->default(0);
            $t->string('last_thread_title', 150)->default('');
            $t->timestamp('created_at');
            $t->index(['parent_id', 'display_order']);
        });

        // Which version of a forum's rules each member accepted.
        $schema->create('node_rule_acceptances', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('node_id');
            $t->integer('version');
            $t->timestamp('accepted_at');
            $t->primary(['user_id', 'node_id']);
            $t->index('node_id');
        });

        // Short labels such as "Question" or "Guide" that administrators define and make available per forum.
        $schema->create('thread_prefixes', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 50);
            $t->string('style', 20)->default('neutral');
            $t->integer('display_order')->default(0);
            $t->timestamp('created_at');
        });

        $schema->create('node_prefixes', static function (Blueprint $t): void {
            $t->integer('node_id');
            $t->integer('prefix_id');
            $t->primary(['node_id', 'prefix_id']);
            $t->index('prefix_id');
        });

        // What a forum asks about its threads besides their text, such as a price, a place or a condition.
        $schema->create('thread_fields', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 60);
            $t->string('description', 255)->default('');
            // text, number, choice, choices, date or url; fixed once the field exists.
            $t->string('field_type', 10)->ascii();
            // Of a number: what it counts ("€", "km") and its decimal places.
            $t->string('unit', 20)->default('');
            $t->smallInteger('decimals')->default(0);
            $t->integer('max_length')->default(100);
            $t->boolean('is_required');
            $t->boolean('show_in_lists');
            $t->boolean('is_filterable');
            $t->integer('display_order')->default(10);
            $t->timestamp('created_at');
        });

        // Options have ids of their own, so that threads keep theirs when it is renamed.
        $schema->create('thread_field_options', static function (Blueprint $t): void {
            $t->id();
            $t->integer('field_id');
            $t->string('title', 100);
            $t->integer('display_order')->default(0);
            $t->index('field_id');
        });

        $schema->create('thread_field_nodes', static function (Blueprint $t): void {
            $t->integer('field_id');
            $t->integer('node_id');
            $t->primary(['field_id', 'node_id']);
            $t->index('node_id');
        });
    }
};
