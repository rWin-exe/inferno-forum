<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * Reports, warnings, bans, the team's tools, and the messages of the contact
 * form.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('reports', static function (Blueprint $t): void {
            $t->id();
            $t->string('content_type', 30);
            $t->integer('content_id');
            $t->integer('content_user_id')->default(0);
            $t->string('content_username', 50)->default('');
            $t->string('content_title', 150)->default('');
            $t->integer('node_id')->default(0);
            $t->string('state', 16)->default('open');
            $t->integer('report_count')->default(0);
            $t->timestamp('first_report_at');
            $t->timestamp('last_report_at');
            // When the board put the reported post into the approval queue because enough established members reported
            // it; 0 while it was not, or once a moderator decided.
            $t->timestamp('held_at')->default(0);
            $t->integer('assigned_user_id')->default(0);
            $t->timestamp('assigned_at')->default(0);
            $t->integer('resolved_by_user_id')->default(0);
            $t->timestamp('resolved_at')->default(0);
            $t->unique(['content_type', 'content_id']);
            $t->index(['state', 'last_report_at']);
            $t->index(['assigned_user_id', 'state']);
            $t->index('content_user_id');
        });

        $schema->create('report_comments', static function (Blueprint $t): void {
            $t->id();
            $t->integer('report_id');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->text('message')->nullable();
            $t->boolean('is_report');
            // For a report about a member, what it is about: their name, avatar, signature, profile or something else.
            $t->string('subject', 20)->default('');
            // What was reported as it was then (JSON), as members can change their profile before a moderator gets to
            // the report.
            $t->text('snapshot')->nullable();
            $t->string('state_change', 16)->default('');
            // Who the report was handed to, with the state change "assigned" (0 and "unassigned": nobody).
            $t->integer('assigned_user_id')->default(0);
            $t->string('assigned_username', 50)->default('');
            $t->timestamp('created_at');
            $t->index(['report_id', 'created_at']);
            $t->index(['user_id', 'is_report']);
        });

        $schema->create('warnings', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->integer('post_id')->default(0);
            $t->string('content_title', 150)->default('');
            $t->integer('preset_id')->default(0);
            $t->smallInteger('points');
            $t->string('reason', 255);
            // What the member reads, what only staff see, and what stands under the post.
            $t->text('member_message')->nullable();
            $t->text('staff_note')->nullable();
            $t->string('public_note', 300)->default('');
            $t->integer('warned_by_user_id');
            $t->string('warned_by_username', 50);
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->default(0);
            $t->boolean('expired');
            $t->timestamp('withdrawn_at')->default(0);
            $t->integer('withdrawn_by_user_id')->default(0);
            $t->string('withdrawn_by_username', 50)->default('');
            $t->index(['user_id', 'created_at']);
            $t->index(['expired', 'expires_at']);
            $t->index('post_id');
        });

        // Reasons administrators prepare, with points, an expiry and a message for the member.
        $schema->create('warning_presets', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 255);
            $t->smallInteger('points');
            // 0: never.
            $t->smallInteger('expiry_days')->default(0);
            $t->text('member_message')->nullable();
            $t->integer('display_order')->default(10);
            $t->timestamp('created_at');
        });

        // What reaching a number of points does: hold the member's posts for approval or ban them, for some days, until
        // lifted, or (holds only) for as long as their points stay that high.
        $schema->create('warning_steps', static function (Blueprint $t): void {
            $t->id();
            $t->smallInteger('points');
            $t->string('action', 10);
            $t->string('duration', 10);
            $t->smallInteger('days')->default(0);
            $t->timestamp('created_at');
        });

        // Members whose posts need approval because of a step.
        $schema->create('posting_holds', static function (Blueprint $t): void {
            $t->integer('user_id');
            // 0: until a moderator lifts it.
            $t->timestamp('expires_at')->default(0);
            $t->string('reason', 255)->default('');
            $t->integer('created_by_user_id')->default(0);
            $t->timestamp('created_at');
            $t->primary('user_id');
            $t->index('expires_at');
        });

        $schema->create('bans', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('banned_by_user_id');
            $t->string('reason', 255)->default('');
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->default(0);
            $t->primary('user_id');
            $t->index('expires_at');
        });

        // Members who may not reply in one thread, for a while or until lifted.
        $schema->create('thread_reply_bans', static function (Blueprint $t): void {
            $t->integer('thread_id');
            $t->integer('user_id');
            $t->integer('banned_by_user_id')->default(0);
            $t->string('reason', 200)->default('');
            // 0: until a moderator lifts it.
            $t->timestamp('expires_at')->default(0);
            $t->timestamp('created_at');
            $t->primary(['thread_id', 'user_id']);
            $t->index('user_id');
            $t->index('expires_at');
        });

        // What staff noted about a member, for the member's case file.
        $schema->create('member_notes', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->integer('author_user_id');
            $t->string('author_username', 50);
            $t->text('body');
            $t->timestamp('created_at');
            $t->index(['user_id', 'created_at']);
            $t->index('author_user_id');
        });

        $schema->create('moderation_log', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->string('username', 50);
            $t->string('action', 40);
            $t->string('content_type', 30);
            $t->integer('content_id');
            $t->string('content_title', 150)->default('');
            $t->integer('content_user_id')->default(0);
            $t->text('details')->nullable();
            $t->string('ip', 45)->default('');
            $t->timestamp('created_at');
            $t->index('created_at');
            $t->index(['content_type', 'content_id']);
            $t->index(['user_id', 'created_at']);
            $t->index(['content_user_id', 'created_at']);
        });

        $schema->create('deletion_log', static function (Blueprint $t): void {
            $t->string('content_type', 30);
            $t->integer('content_id');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->string('reason', 255)->default('');
            $t->timestamp('deleted_at');
            $t->primary(['content_type', 'content_id']);
        });

        // Several moderation steps run together on a thread.
        $schema->create('mod_macros', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 100);
            $t->string('description', 255)->default('');
            // JSON list of the forums it is offered in; null or [] for every forum.
            $t->text('node_ids')->nullable();
            // JSON object of what it does (see Moderation\MacroSteps).
            $t->text('steps');
            $t->integer('display_order')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('updated_at')->default(0);
        });

        // Texts the team inserts into replies.
        $schema->create('saved_replies', static function (Blueprint $t): void {
            $t->id();
            // Whose it is; a shared reply is the team's and keeps its author (0 once that account is gone).
            $t->integer('user_id')->default(0);
            $t->boolean('is_shared');
            $t->string('title', 100);
            $t->text('message');
            // JSON list of the forums it is offered in; null or [] for every forum.
            $t->text('node_ids')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('updated_at')->default(0);
            $t->index('user_id');
        });

        // Threads or members found by criteria, changed in the background in chunks.
        $schema->create('batch_jobs', static function (Blueprint $t): void {
            $t->id();
            // threads or members
            $t->string('kind', 10);
            // Who started it; it runs with their rights at the time (0 once that account is gone).
            $t->integer('user_id');
            $t->string('username', 50);
            $t->string('ip', 45)->default('');
            // JSON of what it looks for and what it does.
            $t->text('criteria');
            $t->text('action');
            // queued, running, done or failed
            $t->string('state', 10)->default('queued');
            // How many matched when it started, how far it got, and the last thread or member dealt with.
            $t->integer('total')->default(0);
            $t->integer('processed')->default(0);
            $t->integer('changed')->default(0);
            $t->integer('skipped')->default(0);
            $t->integer('last_id')->default(0);
            $t->text('error')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('finished_at')->default(0);
            $t->index('created_at');
        });

        // At most one staff e-mail of each kind goes out in a quarter of an hour; this counts what came in since.
        $schema->create('staff_alert_state', static function (Blueprint $t): void {
            $t->integer('user_id');
            // See StaffAlerts.
            $t->string('kind', 16);
            $t->timestamp('last_sent_at')->default(0);
            // What came in since the last e-mail, for the summary.
            $t->integer('pending')->default(0);
            $t->timestamp('pending_since')->default(0);
            $t->primary(['user_id', 'kind']);
        });

        // What guests and members send through the contact form.
        $schema->create('contact_messages', static function (Blueprint $t): void {
            $t->id();
            // The member who wrote, or 0 for a guest.
            $t->integer('user_id')->default(0);
            $t->string('name', 100);
            // Where replies go (a member's address as it was).
            $t->string('email', 254);
            $t->string('subject', 150);
            $t->text('message');
            $t->string('ip', 45)->default('');
            // The language replies are written around.
            $t->string('locale', 16)->default('');
            // open or closed
            $t->string('state', 16)->default('open');
            $t->integer('assigned_user_id')->default(0);
            $t->timestamp('assigned_at')->default(0);
            $t->integer('closed_by_user_id')->default(0);
            $t->timestamp('closed_at')->default(0);
            $t->timestamp('replied_at')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('last_activity_at');
            $t->index(['state', 'last_activity_at']);
            $t->index('user_id');
            $t->index('created_at');
        });

        // What the team did with each: replies sent by e-mail, notes among themselves, handing it on, closing and
        // opening it again.
        $schema->create('contact_entries', static function (Blueprint $t): void {
            $t->id();
            $t->integer('message_id');
            $t->integer('user_id');
            $t->string('username', 50);
            // reply, note, closed, reopened, assigned or unassigned
            $t->string('kind', 16);
            $t->text('body')->nullable();
            $t->integer('assigned_user_id')->default(0);
            $t->string('assigned_username', 50)->default('');
            $t->timestamp('created_at');
            $t->index(['message_id', 'created_at']);
            $t->index('user_id');
        });
    }
};
