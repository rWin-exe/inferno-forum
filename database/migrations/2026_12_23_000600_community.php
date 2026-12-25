<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * Private conversations, profile posts, trophies and automatic promotions.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('conversations', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 150);
            $t->integer('starter_user_id');
            $t->string('starter_username', 50);
            $t->timestamp('created_at');
            $t->integer('reply_count')->default(0);
            $t->integer('participant_count')->default(0);
            $t->integer('first_message_id')->default(0);
            $t->integer('last_message_id')->default(0);
            $t->timestamp('last_message_at');
            $t->integer('last_message_user_id')->default(0);
            $t->string('last_message_username', 50)->default('');
            $t->boolean('is_open')->default(true);
        });

        $schema->create('conversation_participants', static function (Blueprint $t): void {
            $t->integer('conversation_id');
            $t->integer('user_id');
            $t->string('state', 16)->default('active');
            // 0: none, it stands in the inbox.
            $t->integer('folder_id')->default(0);
            $t->boolean('is_starred');
            $t->boolean('is_unread');
            $t->timestamp('last_read_at')->default(0);
            $t->timestamp('last_message_at');
            $t->timestamp('joined_at');
            $t->primary(['conversation_id', 'user_id']);
            $t->index(['user_id', 'state', 'last_message_at']);
            // The badge in the header counts from here.
            $t->index(['user_id', 'is_unread', 'state']);
        });

        // Folders members sort their conversations into. Nobody else sees them.
        $schema->create('conversation_folders', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->string('title', 50);
            $t->timestamp('created_at');
            $t->index('user_id');
        });

        $schema->create('conversation_messages', static function (Blueprint $t): void {
            $t->id();
            $t->integer('conversation_id');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->timestamp('created_at');
            $t->longText('message');
            $t->longText('message_html')->nullable();
            $t->integer('render_version')->default(0);
            $t->smallInteger('attach_count')->default(0);
            $t->string('ip', 45)->default('');
            $t->index(['conversation_id', 'created_at']);
            $t->index(['ip', 'user_id']);
            $t->index(['user_id', 'created_at']);
        });

        // Short messages on a member's profile.
        $schema->create('profile_posts', static function (Blueprint $t): void {
            $t->id();
            // Whose profile it is written on.
            $t->integer('profile_user_id');
            $t->integer('user_id');
            $t->string('username', 50);
            $t->text('message');
            $t->text('message_html');
            $t->integer('render_version')->default(0);
            // visible or deleted
            $t->string('state', 16)->default('visible');
            $t->string('ip', 45)->default('');
            $t->timestamp('created_at');
            $t->timestamp('deleted_at')->default(0);
            $t->integer('deleted_by_user_id')->default(0);
            $t->index(['profile_user_id', 'state', 'created_at']);
            $t->index(['user_id', 'created_at']);
        });

        $schema->create('trophies', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 100);
            $t->string('description', 255)->default('');
            $t->integer('points')->default(0);
            $t->string('icon', 30)->default('trophy');
            $t->string('style', 20)->default('orange');
            // Criteria; 0 means "no requirement".
            $t->integer('min_messages')->default(0);
            $t->integer('min_threads')->default(0);
            $t->integer('min_reaction_score')->default(0);
            $t->integer('min_reactions')->default(0);
            $t->integer('min_mentions')->default(0);
            $t->integer('min_solutions')->default(0);
            $t->integer('min_days')->default(0);
            $t->boolean('needs_avatar');
            $t->boolean('is_active')->default(true);
            $t->integer('display_order')->default(10);
            // 0 until the first awarding run, which awards quietly (no alerts for old merits).
            $t->timestamp('evaluated_at')->default(0);
            $t->timestamp('created_at');
        });

        $schema->create('user_trophies', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('trophy_id');
            $t->timestamp('awarded_at');
            $t->primary(['user_id', 'trophy_id']);
            $t->index('trophy_id');
        });

        $schema->create('promotions', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 100);
            $t->integer('group_id');
            $t->integer('min_messages')->default(0);
            $t->integer('min_threads')->default(0);
            $t->integer('min_reaction_score')->default(0);
            $t->integer('min_reactions')->default(0);
            $t->integer('min_mentions')->default(0);
            $t->integer('min_solutions')->default(0);
            $t->integer('min_days')->default(0);
            $t->integer('min_trophy_points')->default(0);
            $t->boolean('needs_avatar');
            $t->boolean('is_active')->default(true);
            $t->timestamp('created_at');
        });

        // Who a promotion put into its group. The row stays when an administrator takes the member out again, so the
        // promotion does not undo that.
        $schema->create('user_promotions', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('promotion_id');
            $t->timestamp('promoted_at');
            $t->primary(['user_id', 'promotion_id']);
            $t->index('promotion_id');
        });
    }
};
