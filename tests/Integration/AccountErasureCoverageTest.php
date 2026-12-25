<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\AccountEraser;

/**
 * Deleting an account must reach every table that records something about
 * a member. A new table with a user_id fails this test until it is either
 * deleted with the account or handled on its own, and listed here.
 */
final class AccountErasureCoverageTest extends IntegrationTestCase
{
    /** Tables with a user_id that the eraser handles on its own, and how. */
    private const array HANDLED_OTHERWISE = [
        'admin_log' => 'kept, without the member or their IP address',
        'batch_jobs' => 'kept, as started by "Deleted member"; one still running stops',
        'attachments' => 'files that never became part of a message are deleted, the others kept without the member',
        'conversation_messages' => 'kept, as written by "Deleted member"',
        'conversation_participants' => 'the member leaves every conversation',
        'deletion_log' => 'kept, without the member',
        'member_follows' => 'deleted in both directions',
        'moderation_log' => 'kept, without the member or their IP address',
        'node_experts' => 'the member stops being an expert',
        'page_revisions' => 'kept, without the member',
        'contact_messages' => 'deleted with the account (their own); kept without the member where they handled one',
        'contact_entries' => 'deleted with the member’s own messages; kept as written by "Deleted member" where they handled one',
        'post_reactions' => 'withdrawn, and the counts recounted',
        'post_revisions' => 'kept, as written by "Deleted member"',
        'post_votes' => 'withdrawn, and the counts recounted',
        'thread_votes' => 'withdrawn, and the counts recounted',
        'posts' => 'kept as written by "Deleted member", or removed, as the board says',
        'profile_posts' => 'those on the profile go; those elsewhere are kept without the member, or removed',
        'registration_blocks' => 'kept in force, without the member',
        'saved_replies' => 'their own are deleted; those shared with the team are kept without them',
        'report_comments' => 'kept, as written by "Deleted member"',
        'search_index' => 'kept, without the member',
        'thread_events' => 'kept, without the member',
        'thread_tags' => 'kept, without the member',
        'threads' => 'kept as started by "Deleted member", or removed, as the board says',
        'user_ignores' => 'deleted in both directions',
        'websites' => 'kept; somebody else has to start the threads',
    ];

    public function testEveryTableWithAMemberIsHandled(): void
    {
        $tables = array_values(array_unique(array_map(
            static fn (array $column): string => strtolower($column[0]),
            array_filter($this->databaseColumns(), static fn (array $column): bool => strtolower($column[1]) === 'user_id'),
        )));
        $handled = [...AccountEraser::DELETED_WITH_ACCOUNT, ...array_keys(self::HANDLED_OTHERWISE)];

        self::assertSame([], array_values(array_diff($tables, $handled)), 'Tables with a user_id that deleting an account leaves alone');
        self::assertSame([], array_values(array_diff($handled, $tables)), 'Tables listed here that have no user_id');
        self::assertSame($handled, array_values(array_unique($handled)), 'A table listed twice');
    }
}
