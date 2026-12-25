<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * Threads and posts, and everything that hangs on them.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('threads', static function (Blueprint $t): void {
            $t->id();
            $t->integer('node_id');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->string('title', 150);
            $t->integer('prefix_id')->default(0);
            // discussion, question, suggestion or article
            $t->string('thread_type', 16)->default('discussion');
            $t->string('state', 16)->default('visible');
            $t->boolean('is_sticky');
            $t->boolean('is_locked');
            // Sunk by the team: new replies no longer bring it back to the top.
            $t->boolean('is_sunk');
            $t->boolean('has_poll');
            $t->integer('solution_post_id')->default(0);
            // Of a suggestion: its status, and the suggestion it repeats. '' and 0 for other threads.
            $t->string('suggestion_status', 16)->ascii()->default('');
            $t->integer('duplicate_of')->default(0);
            // The post in another thread that this one answers.
            $t->integer('reply_to_post_id')->default(0);
            $t->timestamp('created_at');
            // What lists of recent threads sort by: the last post's time, or for a sunk thread when it was started.
            // last_post_at keeps telling when the last post was written, which is what unread threads are found by.
            $t->timestamp('bumped_at')->default(0);
            $t->integer('reply_count')->default(0);
            $t->integer('view_count')->default(0);
            // The number of rows in thread_votes.
            $t->integer('vote_count')->default(0);
            $t->integer('first_post_id')->default(0);
            $t->integer('last_post_id')->default(0);
            $t->timestamp('last_post_at');
            $t->integer('last_post_user_id')->default(0);
            $t->string('last_post_username', 50)->default('');
            $t->index(['user_id', 'created_at']);
            $t->index('last_post_at');
            $t->index(['reply_count', 'created_at']);
            $t->index(['node_id', 'prefix_id', 'bumped_at']);
            $t->index(['node_id', 'thread_type', 'solution_post_id', 'bumped_at']);
            $t->index('bumped_at');
            $t->index(['node_id', 'is_sticky', 'vote_count']);
            $t->index(['node_id', 'suggestion_status', 'state', 'is_sticky']);
            $t->index('duplicate_of');
            // A forum's pages: the order, the id that settles ties, and the state that decides whether a row is listed
            // at all, so that the database counts off a page without looking at the rows (see Query::page()).
            $t->index(['node_id', 'is_sticky', 'bumped_at', 'id', 'state']);
            // Also for the newest threads of a forum, pinned or not.
            $t->index(['node_id', 'created_at', 'id', 'is_sticky', 'state']);
            $t->index('created_at');
        });

        $schema->create('posts', static function (Blueprint $t): void {
            $t->id();
            $t->integer('thread_id');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->timestamp('created_at');
            $t->integer('position')->default(0);
            $t->string('state', 16)->default('visible');
            // Why it waits for approval (see HoldReason); for a new thread, on its first post.
            $t->string('hold_reason', 120)->default('');
            $t->longText('message');
            $t->longText('message_html')->nullable();
            $t->integer('render_version')->default(0);
            $t->integer('edit_count')->default(0);
            $t->timestamp('last_edit_at')->default(0);
            $t->integer('last_edit_user_id')->default(0);
            // What its reactions add up to and how many there are of each (JSON), and its helpful votes.
            $t->integer('reaction_score')->default(0);
            $t->string('reaction_counts', 500)->default('');
            $t->integer('vote_count')->default(0);
            $t->smallInteger('attach_count')->default(0);
            // What a warning says under the post, kept here so that showing a thread needs no look at the warnings.
            $t->string('warning_note', 300)->default('');
            $t->string('ip', 45)->default('');
            $t->index(['thread_id', 'position']);
            $t->index(['thread_id', 'created_at']);
            $t->index(['user_id', 'created_at']);
            $t->index('created_at');
            // Which other accounts used a member's addresses.
            $t->index(['ip', 'user_id']);
            // IndexNow looks for what was edited since its last run.
            $t->index('last_edit_at');
        });

        // Earlier versions of edited posts: who wrote each version, when, and when it was replaced (for the retention
        // period).
        $schema->create('post_revisions', static function (Blueprint $t): void {
            $t->id();
            $t->integer('post_id');
            $t->longText('message');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->timestamp('created_at');
            $t->timestamp('replaced_at');
            $t->index(['post_id', 'id']);
            $t->index('replaced_at');
        });

        // One row per answer, and one per chosen option of a field with options.
        $schema->create('thread_field_values', static function (Blueprint $t): void {
            $t->id();
            $t->integer('thread_id');
            $t->integer('field_id');
            // The chosen option, 0 for other fields.
            $t->integer('option_id')->default(0);
            $t->string('value', 1000)->default('');
            // What a list is filtered by: the number itself, or a date as 20261224.
            $t->float('number_value')->nullable();
            $t->unique(['thread_id', 'field_id', 'option_id']);
            $t->index(['field_id', 'option_id', 'thread_id']);
            $t->index(['field_id', 'number_value', 'thread_id']);
        });

        // What a thread shows as an article beyond its text. The first three columns are the author's choice; the rest
        // is worked out from the opening post and kept, so that a list need not read every article.
        $schema->create('articles', static function (Blueprint $t): void {
            $t->integer('thread_id');
            // An image attached to the opening post (0: the first one, -1: none), described for those who cannot see
            // it.
            $t->integer('cover_id')->default(0);
            $t->string('cover_alt', 200)->default('');
            // Null where the text speaks for itself.
            $t->text('teaser')->nullable();
            $t->text('opening')->nullable();
            $t->integer('words')->default(0);
            // The version of the post this was worked out from; any other version is worked out anew.
            $t->string('counted_for', 60)->ascii()->default('');
            $t->primary('thread_id');
        });

        // Votes are stored one row per chosen option, and the counters on polls and options are maintained with every
        // vote.
        $schema->create('polls', static function (Blueprint $t): void {
            $t->integer('thread_id');
            $t->string('question', 200);
            // 1 = one answer; 0 = any number of answers; n = up to n answers.
            $t->smallInteger('max_choices')->default(1);
            $t->boolean('change_vote');
            $t->string('results', 16)->default('always');
            $t->timestamp('close_at')->default(0);
            $t->integer('voter_count')->default(0);
            $t->timestamp('created_at');
            $t->primary('thread_id');
        });

        $schema->create('poll_options', static function (Blueprint $t): void {
            $t->id();
            $t->integer('thread_id');
            $t->smallInteger('display_order')->default(0);
            $t->string('label', 150);
            $t->integer('vote_count')->default(0);
            $t->index(['thread_id', 'display_order']);
        });

        $schema->create('poll_votes', static function (Blueprint $t): void {
            $t->integer('thread_id');
            $t->integer('user_id');
            $t->integer('option_id');
            $t->timestamp('voted_at');
            $t->primary(['thread_id', 'user_id', 'option_id']);
            $t->index('option_id');
            $t->index('user_id');
        });

        $schema->create('tags', static function (Blueprint $t): void {
            $t->id();
            $t->string('name', 30);
            // Lower-cased name: "PHP" and "php" are the same tag.
            $t->string('name_key', 30);
            $t->integer('use_count')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('last_used_at')->default(0);
            $t->unique('name_key');
            $t->index('use_count');
        });

        $schema->create('thread_tags', static function (Blueprint $t): void {
            $t->integer('thread_id');
            $t->integer('tag_id');
            $t->integer('user_id')->default(0);
            $t->timestamp('created_at');
            $t->primary(['thread_id', 'tag_id']);
            $t->index(['tag_id', 'thread_id']);
        });

        // Who supports which suggestion.
        $schema->create('thread_votes', static function (Blueprint $t): void {
            $t->integer('thread_id');
            $t->integer('user_id');
            // The duplicate the vote was passed on from (0: the member voted here), so that reopening it can take back
            // what it brought.
            $t->integer('via_thread_id')->default(0);
            $t->timestamp('created_at');
            $t->primary(['thread_id', 'user_id']);
            $t->index('user_id');
            $t->index('via_thread_id');
        });

        // Who found which answer helpful.
        $schema->create('post_votes', static function (Blueprint $t): void {
            $t->integer('post_id');
            $t->integer('user_id');
            $t->timestamp('created_at');
            $t->primary(['post_id', 'user_id']);
            $t->index('user_id');
        });

        // Who earned expert status in a forum through solutions and helpful votes (and, for a while, who lost it).
        $schema->create('node_experts', static function (Blueprint $t): void {
            $t->integer('node_id');
            $t->integer('user_id');
            $t->integer('solutions')->default(0);
            $t->integer('votes')->default(0);
            $t->timestamp('since');
            // When the member stopped being an expert (0: still is). Kept a while, so coming back soon isn't announced
            // again.
            $t->timestamp('lapsed_at')->default(0);
            $t->primary(['node_id', 'user_id']);
            $t->index('user_id');
        });

        $schema->create('reactions', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 50);
            // The phrase of a built-in name (reactions.name_<phrase>), or empty for a name an administrator wrote.
            $t->string('phrase', 30)->default('');
            $t->string('emoji', 16);
            $t->smallInteger('score')->default(1);
            $t->integer('display_order')->default(0);
            $t->boolean('is_active')->default(true);
        });

        $schema->create('post_reactions', static function (Blueprint $t): void {
            $t->integer('post_id');
            $t->integer('user_id');
            $t->integer('reaction_id');
            $t->integer('post_user_id')->default(0);
            $t->timestamp('created_at');
            $t->primary(['post_id', 'user_id']);
            $t->index(['post_user_id', 'created_at']);
            $t->index('user_id');
            $t->index('reaction_id');
            $t->index('created_at');
            $t->index(['post_id', 'created_at']);
        });

        // The board's own emoji: pictures members write as ":name:". Messages keep the text; the picture is put in when
        // a message is shown.
        $schema->create('custom_emoji', static function (Blueprint $t): void {
            $t->id();
            $t->string('shortcode', 32)->ascii();
            $t->string('name', 60)->default('');
            $t->string('category', 40)->default('');
            // Files in the appearance store, named after their content; "still" is an animation's first picture.
            $t->string('file', 80)->ascii();
            $t->string('still', 80)->ascii()->default('');
            $t->smallInteger('width');
            $t->smallInteger('height');
            $t->integer('display_order')->default(0);
            $t->timestamp('created_at');
            $t->unique('shortcode');
        });

        // What happened to a thread (locked, moved, renamed, merged …), shown between its posts.
        $schema->create('thread_events', static function (Blueprint $t): void {
            $t->id();
            $t->integer('thread_id');
            $t->string('event', 16);
            $t->integer('user_id')->default(0);
            // JSON: what the event needs to be described (forums, titles, counts).
            $t->text('data')->nullable();
            $t->boolean('scheduled');
            // The newest post on the board when it happened: posts with a higher id came after it.
            $t->integer('post_mark')->default(0);
            $t->timestamp('created_at');
            $t->index(['thread_id', 'post_mark']);
            $t->index('user_id');
        });

        // Threads that were merged into another one, or emptied by moving their posts, lead to where the posts went.
        $schema->create('thread_redirects', static function (Blueprint $t): void {
            $t->integer('thread_id');
            $t->integer('target_thread_id');
            $t->timestamp('created_at');
            $t->primary('thread_id');
            $t->index('target_thread_id');
        });

        // Threads shown in other forums than their own, with the pinned ones, from a start until an end.
        $schema->create('thread_announcements', static function (Blueprint $t): void {
            $t->integer('thread_id');
            // 0: every forum.
            $t->integer('node_id');
            $t->timestamp('starts_at');
            // 0: no end.
            $t->timestamp('ends_at')->default(0);
            $t->primary(['thread_id', 'node_id']);
            $t->index(['node_id', 'starts_at']);
        });

        // Threads the team features: listed on the forum index, on a page of their own and in a feed.
        $schema->create('featured_threads', static function (Blueprint $t): void {
            $t->integer('thread_id');
            // 0 once that account is gone.
            $t->integer('featured_by_user_id')->default(0);
            $t->timestamp('featured_at');
            // What the list shows instead of the start of the first post; null for that start.
            $t->text('excerpt')->nullable();
            $t->primary('thread_id');
            $t->index('featured_at');
        });

        // Changes to a thread at a set time, carried out with the rights their moderator has then.
        $schema->create('thread_schedules', static function (Blueprint $t): void {
            $t->id();
            $t->integer('thread_id');
            // lock, unlock, stick, unstick or move
            $t->string('action', 10);
            $t->integer('target_node_id')->default(0);
            $t->timestamp('run_at');
            $t->integer('created_by_user_id');
            $t->timestamp('created_at');
            $t->index(['thread_id', 'run_at']);
            $t->index('run_at');
            $t->index('created_by_user_id');
        });

        // Threads written now and published later: everything the new-thread form took is kept until the time comes.
        $schema->create('scheduled_threads', static function (Blueprint $t): void {
            $t->id();
            $t->integer('node_id');
            $t->integer('user_id');
            $t->string('title', 150);
            $t->longText('message');
            // Uploads wait under this key until the thread is published.
            $t->string('attachment_key', 64)->ascii()->default('');
            $t->integer('prefix_id')->default(0);
            $t->string('thread_type', 16)->default('discussion');
            // JSON: the tag names, the poll as it was filled in, and the answers to the thread fields.
            $t->text('tags')->nullable();
            $t->text('poll')->nullable();
            $t->text('field_values')->nullable();
            $t->integer('reply_to_post_id')->default(0);
            $t->string('ip', 45)->default('');
            $t->timestamp('publish_at');
            // Why the last attempt to publish failed; empty while it waits.
            $t->string('failure', 16)->default('');
            $t->timestamp('failed_at')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('updated_at')->default(0);
            $t->index('publish_at');
            $t->index(['node_id', 'publish_at']);
            $t->index('user_id');
            $t->index('attachment_key');
        });

        // Replies and threads written before their author had an account, or while they were signed out. They are shown
        // to nobody else until the author signs up or in.
        $schema->create('early_posts', static function (Blueprint $t): void {
            $t->id();
            // 0: nobody's yet; the guest's session holds the id.
            $t->integer('user_id')->default(0);
            $t->integer('node_id');
            // 0: a new thread for the forum. For a reply, title is the thread's title at the time.
            $t->integer('thread_id')->default(0);
            $t->string('title', 150)->default('');
            $t->longText('message');
            $t->integer('prefix_id')->default(0);
            $t->string('thread_type', 16)->default('discussion');
            // JSON: the tag names, and the answers to the thread fields.
            $t->text('tags')->nullable();
            $t->text('field_values')->nullable();
            // The version of the forum's rules the author accepted with the form; 0 when the form did not ask.
            $t->integer('rules_version')->default(0);
            // Files a member had uploaded when their session ended wait under this key.
            $t->string('attachment_key', 64)->ascii()->default('');
            $t->string('ip', 45)->default('');
            // Why it could not be posted (see EarlyPost::FAILURES).
            $t->string('failure', 16)->default('');
            $t->timestamp('failed_at')->default(0);
            $t->timestamp('created_at');
            $t->index(['user_id', 'created_at']);
        });

        $schema->create('drafts', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->string('draft_key', 100)->ascii();
            $t->longText('message');
            $t->text('extra')->nullable();
            // The uploads that wait for the text to be posted (attachments.temp_key); '' when it has none.
            $t->string('attachment_key', 64)->ascii()->default('');
            $t->timestamp('updated_at');
            $t->primary(['user_id', 'draft_key']);
            $t->index('updated_at');
        });

        $schema->create('attachments', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            // post or conversation_message
            $t->string('content_type', 20)->default('post');
            $t->integer('content_id')->default(0);
            $t->string('temp_key', 64)->ascii()->default('');
            $t->string('filename', 255);
            $t->string('extension', 10);
            $t->string('mime', 100);
            $t->integer('file_size');
            $t->integer('width')->default(0);
            $t->integer('height')->default(0);
            // Whether a GIF moves, so that showing a post need not read the file.
            $t->boolean('animated');
            $t->string('file_hash', 64)->ascii();
            $t->string('storage_key', 100)->ascii();
            $t->boolean('has_thumbnail');
            $t->integer('view_count')->default(0);
            $t->timestamp('created_at');
            $t->index(['content_type', 'content_id']);
            $t->index('temp_key');
            $t->index(['user_id', 'created_at']);
        });

        // Files that could not be removed from storage right away (a bucket out of reach); cron tries again.
        $schema->create('file_deletions', static function (Blueprint $t): void {
            $t->id();
            // attachments, avatars or appearance
            $t->string('store', 20)->ascii();
            $t->string('file_key', 512)->ascii();
            $t->integer('attempts')->default(0);
            $t->timestamp('created_at');
            $t->unique(['store', 'file_key']);
        });

        // What pages elsewhere say about themselves, for the cards that links on a line of their own become. One row
        // for each address, whoever linked to it.
        $schema->create('link_previews', static function (Blueprint $t): void {
            $t->id();
            $t->string('url_hash', 64)->ascii();
            $t->text('url');
            // Empty until a page was read, and when it had nothing to say.
            $t->string('title', 200)->default('');
            $t->string('description', 300)->default('');
            $t->text('image_url')->nullable();
            $t->smallInteger('failures')->default(0);
            $t->timestamp('requested_at')->default(0);
            $t->timestamp('fetched_at')->default(0);
            // From when on showing the link asks for the page again.
            $t->timestamp('due_at')->default(0);
            $t->unique('url_hash');
            $t->index('due_at');
        });

        // Threads and posts that wait for approval are few among many, so SQLite and PostgreSQL index only them; MySQL
        // and MariaDB, which have no such indexes, get one that starts with the state.
        $partial = in_array($schema->dialect()->name(), ['sqlite', 'pgsql'], true);
        foreach (['threads', 'posts'] as $table) {
            $schema->raw($partial
                ? "CREATE INDEX {$table}_waiting_idx ON {$table} (created_at) WHERE state = 'moderated'"
                : "CREATE INDEX {$table}_waiting_idx ON {$table} (state, created_at)");
        }
        // The posts readers valued most in a stretch of time, by reactions and by helpful votes. Most have neither.
        foreach (['reaction_score', 'vote_count'] as $column) {
            $schema->raw("CREATE INDEX posts_best_{$column}_idx ON posts ({$column}, created_at)" . ($partial ? " WHERE {$column} > 0" : ''));
        }
    }
};
