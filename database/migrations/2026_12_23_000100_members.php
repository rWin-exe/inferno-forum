<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * Members, the groups they are in, and what these groups may do.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('user_groups', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 100);
            $t->string('user_title', 100)->default('');
            $t->string('style', 30)->default('');
            $t->text('description')->nullable();
            $t->text('description_html')->nullable();
            $t->integer('render_version')->default(0);
            $t->integer('display_priority')->default(0);
            $t->boolean('is_system');
            $t->boolean('is_staff');
            // Who sees the group and how one gets in (see GroupAccess).
            $t->string('access', 16)->default('internal');
            // Whether its members get titles by message count (title_ladder).
            $t->boolean('ladder_titles');
            // Written after "@"; empty when the group cannot be mentioned.
            $t->string('mention_name', 50)->default('');
            // Compared like usernames, which may not take a group's name.
            $t->string('mention_key', 50)->binary()->default('');
            $t->string('mention_skeleton', 200)->binary()->default('');
            // Who may alert the group: staff (and its own members), or every member who may post.
            $t->string('mentionable_by', 16)->default('staff');
            // Megabytes of files a member may keep, 0 for no limit; they get the most space any of their groups gives.
            $t->integer('upload_quota_mb')->default(0);
            $t->timestamp('created_at');
        });

        $schema->create('users', static function (Blueprint $t): void {
            $t->id();
            $t->string('username', 50);
            $t->string('username_key', 50)->binary();
            $t->string('username_skeleton', 200)->binary();
            $t->string('email', 254)->binary();
            // When the address became usable. Where the board does not ask for confirmation, that is at registration.
            $t->timestamp('email_verified_at')->default(0);
            // When the member proved they receive mail there: by a confirmation link, a password reset link or a
            // sign-in provider that vouched for it. Mail about the account's security only goes to confirmed addresses.
            $t->timestamp('email_confirmed_at')->default(0);
            // Since when, and why, the member gets no more notifications by e-mail (0 while the address works).
            $t->timestamp('email_unreachable_at')->default(0);
            $t->string('email_bounce', 10)->ascii()->default('');
            $t->string('password_hash', 255);
            $t->string('totp_secret', 255)->default('');
            $t->timestamp('totp_enabled_at')->default(0);
            $t->bigInteger('totp_last_step')->default(0);
            // A random handle that authenticators store instead of anything identifying.
            $t->string('passkey_handle', 64)->ascii()->default('');
            $t->string('state', 20)->default('valid');
            $t->boolean('is_banned');
            $t->boolean('is_staff');
            $t->integer('primary_group_id');
            $t->integer('permission_combination_id')->default(0);
            $t->string('custom_title', 100)->default('');
            $t->integer('avatar_version')->default(0);
            $t->text('about')->nullable();
            $t->text('signature')->nullable();
            $t->text('signature_html')->nullable();
            $t->integer('signature_render_version')->default(0);
            $t->string('location', 100)->default('');
            $t->string('website', 255)->default('');
            // Shared by choice (0: not given); the year only by members who want their age shown.
            $t->smallInteger('birth_day')->default(0);
            $t->smallInteger('birth_month')->default(0);
            $t->smallInteger('birth_year')->default(0);
            $t->string('timezone', 50)->default('UTC');
            // Whether it follows the member's browser; so does the language with locale_auto.
            $t->boolean('timezone_auto');
            $t->string('locale', 10)->default('en');
            $t->boolean('locale_auto');
            // The languages of forums their lists show, separated by commas ('' for none of them); null as long as they
            // follow the interface language.
            $t->string('forum_languages', 255)->ascii()->nullable();
            $t->string('theme', 10)->default('auto');
            $t->boolean('show_online')->default(true);
            $t->boolean('show_signatures')->default(true);
            $t->boolean('auto_watch')->default(true);
            $t->boolean('email_on_watch');
            $t->boolean('allow_conversations')->default(true);
            // Who may write on the member's profile: members, followed (the members they follow) or nobody.
            $t->string('profile_posts_from', 10)->default('members');
            // Alert types the member turned off, separated by commas.
            $t->string('alerts_off', 255)->default('');
            // How e-mails about watched content arrive: instant, daily, weekly or never.
            $t->string('email_frequency', 10)->default('instant');
            $t->timestamp('digest_sent_at')->default(0);
            // Whether the member wants an e-mail about what they missed while they were away, and when the last one
            // went.
            $t->boolean('missed_email');
            $t->timestamp('missed_sent_at')->default(0);
            // The staff e-mails the member asked for, separated by commas (see StaffAlerts).
            $t->string('staff_emails', 40)->default('');
            $t->boolean('sign_in_alerts')->default(true);
            // When the account recorded its first browser, which is never reported (0: none yet).
            $t->timestamp('browsers_recorded_at')->default(0);
            // The versions of the terms and the privacy policy the member accepted.
            $t->integer('terms_version')->default(0);
            $t->integer('privacy_version')->default(0);
            // Counters, kept up to date with every change (Maintenance recounts them).
            $t->integer('message_count')->default(0);
            $t->integer('thread_count')->default(0);
            $t->integer('reaction_score')->default(0);
            $t->integer('solution_count')->default(0);
            $t->integer('mention_count')->default(0);
            $t->integer('trophy_points')->default(0);
            $t->integer('warning_points')->default(0);
            $t->integer('alerts_unread')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('last_activity_at')->default(0);
            $t->timestamp('last_post_at')->default(0);
            $t->timestamp('forum_read_at')->default(0);
            // When the member asked for the account to be deleted (0: not asked).
            $t->timestamp('deletion_requested_at')->default(0);
            $t->unique('username_key');
            $t->unique('username_skeleton');
            $t->unique('email');
            $t->index('primary_group_id');
            $t->index('last_activity_at');
            $t->index('deletion_requested_at');
            $t->index('passkey_handle');
            $t->index(['email_frequency', 'digest_sent_at']);
            $t->index(['birth_month', 'birth_day']);
            // The member list, page by page: the order, the id that settles ties, and whether a member is listed at all
            // (see Query::page()).
            $t->index(['message_count', 'id', 'state']);
            $t->index(['reaction_score', 'id', 'state']);
            $t->index(['created_at', 'id', 'state']);
            $t->index(['username_key', 'id', 'state']);
            $t->index(['missed_email', 'last_activity_at']);
        });

        $schema->create('user_group_members', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('group_id');
            $t->primary(['user_id', 'group_id']);
            $t->index('group_id');
        });

        // Who decides about a group's requests, invites members and removes them. A leader need not be in the group.
        $schema->create('group_leaders', static function (Blueprint $t): void {
            $t->integer('group_id');
            $t->integer('user_id');
            $t->timestamp('created_at');
            $t->primary(['group_id', 'user_id']);
            $t->index('user_id');
        });

        // At most one row per member and group. "requested" and "invited" wait for an answer; "declined", "removed" and
        // "refused" keep the last answer, so that nobody asks or is invited again right away. It goes when the member
        // is in the group.
        $schema->create('group_requests', static function (Blueprint $t): void {
            $t->integer('group_id');
            $t->integer('user_id');
            $t->string('state', 16);
            $t->string('note', 500)->default('');
            $t->string('reason', 300)->default('');
            // The leader who invited, declined or removed.
            $t->integer('actor_user_id')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('decided_at')->default(0);
            $t->primary(['group_id', 'user_id']);
            $t->index('user_id');
        });

        $schema->create('permission_entries', static function (Blueprint $t): void {
            $t->integer('group_id');
            $t->integer('node_id')->default(0);
            $t->string('permission', 60)->ascii();
            $t->smallInteger('value');
            $t->primary(['group_id', 'node_id', 'permission']);
            $t->index('node_id');
        });

        // What each combination of groups adds up to, worked out from permission_entries.
        $schema->create('permission_combinations', static function (Blueprint $t): void {
            $t->id();
            $t->string('group_key', 191)->ascii();
            $t->bigInteger('global_mask')->default(0);
            $t->longText('node_masks')->nullable();
            $t->string('version', 32)->ascii()->default('');
            $t->timestamp('built_at')->default(0);
            $t->unique('group_key');
        });

        // Titles by message count, for members without a title of their own, in the groups that use them.
        $schema->create('title_ladder', static function (Blueprint $t): void {
            $t->id();
            $t->integer('min_messages');
            $t->string('title', 100);
            $t->unique('min_messages');
        });

        // Who was called what until when, so old mentions keep finding a member and a name given up stays theirs for a
        // while.
        $schema->create('username_changes', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->string('old_name', 50);
            // Compared like usernames: folded, and by the look-alike skeleton.
            $t->string('old_key', 50)->binary();
            $t->string('old_skeleton', 200)->binary();
            $t->string('new_name', 50);
            $t->integer('changed_by_user_id')->default(0);
            $t->timestamp('created_at');
            $t->index(['user_id', 'created_at']);
            $t->index('old_key');
            $t->index('old_skeleton');
        });

        // Extra fields of profiles that administrators define; what members fill in is in user_field_values.
        $schema->create('profile_fields', static function (Blueprint $t): void {
            $t->id();
            $t->string('title', 60);
            $t->string('description', 255)->default('');
            // text, textarea, url or choice
            $t->string('field_type', 10);
            // For choice fields: the options, one per line.
            $t->text('choices')->nullable();
            $t->integer('max_length')->default(100);
            $t->boolean('is_required');
            // everyone, members or staff (the member always sees their own)
            $t->string('audience', 10)->default('everyone');
            $t->boolean('show_in_posts');
            $t->integer('display_order')->default(10);
            $t->timestamp('created_at');
        });

        $schema->create('user_field_values', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('field_id');
            $t->text('value');
            $t->primary(['user_id', 'field_id']);
            $t->index('field_id');
        });

        // What applicants tell the team while the board approves new members, and from where they registered.
        $schema->create('registration_requests', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->text('note');
            $t->string('ip', 45)->default('');
            $t->timestamp('created_at');
            $t->primary('user_id');
        });

        // Addresses that may not register for a while: an IPv4 address, or the /64 network of an IPv6 address.
        $schema->create('registration_blocks', static function (Blueprint $t): void {
            $t->id();
            $t->string('ip', 45);
            // The account the address was taken from, if any.
            $t->integer('user_id')->default(0);
            $t->string('reason', 200)->default('');
            $t->integer('created_by_user_id');
            $t->timestamp('created_at');
            $t->timestamp('expires_at');
            $t->unique('ip');
            $t->index('expires_at');
        });

        // Links that bring new members to the board: personal ones that members give away, and links of the board. The
        // link carries a signature over id and secret, so a copy of this table alone opens nothing.
        $schema->create('invitations', static function (Blueprint $t): void {
            $t->id();
            $t->string('secret', 32);
            $t->integer('created_by_user_id');
            // A link of the board, made in the Admin control panel.
            $t->boolean('for_board');
            $t->string('title', 100)->default('');
            $t->string('note', 500)->default('');
            $t->integer('group_id')->default(0);
            $t->boolean('skips_approval');
            // 0: any number of people.
            $t->integer('max_uses')->default(1);
            $t->integer('uses')->default(0);
            $t->timestamp('created_at');
            // 0: never.
            $t->timestamp('expires_at')->default(0);
            $t->timestamp('revoked_at')->default(0);
            $t->index(['created_by_user_id', 'created_at']);
            $t->index(['for_board', 'created_at']);
        });

        // Who came through which invitation, and by whom.
        $schema->create('invited_members', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->integer('invitation_id');
            // 0: a link of the board, or the inviter's account is gone.
            $t->integer('inviter_user_id')->default(0);
            // Kept here, as the address may be confirmed when the invitation is long gone.
            $t->boolean('skips_approval');
            $t->timestamp('created_at');
            $t->primary('user_id');
            $t->index('invitation_id');
            $t->index('inviter_user_id');
        });
    }
};
