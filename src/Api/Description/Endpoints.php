<?php

declare(strict_types=1);

namespace Inferno\Api\Description;

use Inferno\Admin\MemberSearch;
use Inferno\Api\ApiScope;
use Inferno\Forum\SuggestionFilter;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\ThreadSort;
use Inferno\Forum\ThreadType;
use Inferno\Moderation\ApprovalQueue;
use Inferno\Moderation\AuthorNotices;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Report\ReportService;
use Inferno\Search\SearchOrder;
use Inferno\Search\SearchScope;
use Inferno\Warning\WarningRules;
use Inferno\Warning\WarningService;

/**
 * Every call of the REST API, version 1. The tests compare this with the
 * routes there are, and what the calls answer with what it promises.
 *
 * @phpstan-import-type JsonSchema from Schema
 */
final class Endpoints
{
    /** The parts of the reference, with what they are about. */
    public const array TAGS = [
        'Basics' => 'Who the key acts as, and this description.',
        'Forums and threads' => 'Reading and writing.',
        'Posts and reactions' => 'Reading, reacting and reporting.',
        'Changing and deleting' => 'The member’s own content with the scope write, everything else with moderate.',
        'Members and alerts' => 'Profiles, search and the member’s alerts.',
        'Moderation' => 'Approvals, reports, registrations, warnings and bans.',
        'Administration' => 'Members, their groups, forums and the system status. Accounts and groups of the team are out of reach.',
    ];

    /**
     * @return list<Operation>
     */
    public static function all(): array
    {
        return [...self::reading(), ...self::writing(), ...self::changing(), ...self::moderating(), ...self::administering()];
    }

    /**
     * @return list<Operation>
     */
    private static function reading(): array
    {
        $read = [ApiScope::Read];
        return [
            new Operation('GET', '/openapi.json', 'getDescription', 'Basics', [], 'This description', 'Needs no key where guests may view the board. The answer is the OpenAPI document itself.', data: Schema::map()),
            new Operation('GET', '/me', 'getMe', 'Basics', $read, 'The member the key acts as, with the key’s scopes', data: Schema::ref('Me')),
            new Operation('GET', '/forums', 'listForums', 'Forums and threads', $read, 'The forums the member can see', 'In the order of the board, as a tree written flat: depth says how deep each is.', data: Schema::listOf(Schema::ref('ForumInTree'))),
            new Operation('GET', '/forums/{id}', 'getForum', 'Forums and threads', $read, 'One forum', 'With what it asks about its threads, and whether the member may start one.', data: Schema::ref('ForumWithFields')),
            new Operation(
                'GET', '/forums/{id}/threads', 'listThreads', 'Forums and threads', $read, 'Threads of a forum',
                'Pinned threads come first on page 1. Thread fields filter as well: f3={option id}, or for numbers and dates f4_from and f4_to; the forum lists the names.',
                query: [
                    ...self::paging(),
                    'sort' => Schema::oneOf(Schemas::values(ThreadSort::cases()), 'The forum’s own order if left out'),
                    'dir' => Schema::oneOf(['asc', 'desc']),
                    'prefix_id' => Schema::int('Only threads with this prefix', min: 0),
                    'unsolved' => Schema::bool('Only the unsolved questions of a question forum'),
                    'status' => Schema::oneOf(Schemas::values(SuggestionFilter::cases()), 'In a suggestion forum: only suggestions with this status, or mine for those the member voted for'),
                ],
                data: Schema::listOf(Schema::ref('Thread')),
                meta: Schema::object([...Schemas::page(), 'sort' => Schema::oneOf(Schemas::values(ThreadSort::cases())), 'dir' => Schema::oneOf(['asc', 'desc'])]),
            ),
            new Operation('GET', '/threads/{id}', 'getThread', 'Forums and threads', $read, 'One thread', data: Schema::ref('Thread')),
            new Operation('GET', '/threads/{id}/posts', 'listPosts', 'Posts and reactions', $read, 'Posts of a thread in order', 'In pages of the board’s setting; per_page has no effect here.', query: ['page' => self::paging()['page']], data: Schema::listOf(Schema::ref('Post')), meta: Schema::ref('Page')),
            new Operation('GET', '/posts/{id}', 'getPost', 'Posts and reactions', $read, 'One post', data: Schema::ref('Post')),
            new Operation('GET', '/reactions', 'listReactions', 'Posts and reactions', $read, 'The board’s reactions', data: Schema::listOf(Schema::ref('Reaction'))),
            new Operation('GET', '/members/{id}', 'getMember', 'Members and alerts', $read, 'A member’s public profile', 'Needs the permission to view profiles.', data: Schema::ref('Member')),
            new Operation(
                'GET', '/search', 'search', 'Members and alerts', $read, 'Full-text search',
                'Like the search page, and with its limit of 30 searches a minute.',
                query: [
                    'q!' => Schema::text('The words to look for', max: 200),
                    ...self::paging(),
                    'type' => Schema::oneOf(Schemas::values(SearchScope::cases()), 'threads: only their first posts; titles: only their titles'),
                    'order' => Schema::oneOf(Schemas::values(SearchOrder::cases())),
                    'forum_id' => Schema::int('With its subforums', min: 0),
                    'thread_id' => Schema::int(min: 0),
                    'author_id' => Schema::int(min: 0),
                ],
                data: Schema::listOf(Schema::ref('SearchHit')),
                meta: Schema::object([...Schemas::page(), 'capped' => Schema::bool('The board stopped counting at 500'), 'terms' => Schema::listOf(Schema::text(), 'The words to highlight')]),
            ),
            new Operation(
                'GET', '/alerts', 'listAlerts', 'Members and alerts', $read, 'The member’s alerts, newest first', 'Reading them does not mark them as seen.',
                query: self::paging(),
                data: Schema::listOf(Schema::ref('Alert')),
                meta: Schema::object([...Schemas::page(), 'unviewed' => Schema::int()]),
            ),
        ];
    }

    /**
     * @return list<Operation>
     */
    private static function writing(): array
    {
        $write = [ApiScope::Write];
        $rules = Schema::bool('Where the forum asks members to accept its rules first');
        return [
            new Operation(
                'POST', '/forums/{id}/threads', 'createThread', 'Forums and threads', $write, 'Starts a thread',
                'Answers to the forum’s thread fields go along as field_3, by the names the forum lists.',
                body: [
                    'title!' => Schema::text(max: 150),
                    'message!' => Schema::text('In Markdown'),
                    'tags' => Schema::text('Separated by commas', max: 400),
                    'prefix_id' => Schema::int(min: 0),
                    'type' => Schema::oneOf(Schemas::values(ThreadType::cases()), 'Where the forum leaves the choice between discussion and question'),
                    'accept_rules' => $rules,
                ],
                status: 201, data: Schema::ref('Thread'), threadFields: true,
            ),
            new Operation('POST', '/threads/{id}/posts', 'createPost', 'Forums and threads', $write, 'Replies to a thread', body: ['message!' => Schema::text('In Markdown'), 'accept_rules' => $rules], status: 201, data: Schema::ref('Post')),
            new Operation('PUT', '/threads/{id}/vote', 'voteForSuggestion', 'Forums and threads', $write, 'Votes for a suggestion', 'Voting again changes nothing.', data: Schema::ref('Vote'), conflicts: true),
            new Operation('DELETE', '/threads/{id}/vote', 'withdrawVote', 'Forums and threads', $write, 'Takes the member’s vote back', data: Schema::ref('Vote'), conflicts: true),
            new Operation('PUT', '/posts/{id}/reaction', 'setReaction', 'Posts and reactions', $write, 'Gives a reaction', 'It replaces the member’s previous one.', body: ['reaction_id!' => Schema::int(min: 1)], data: Schema::ref('ReactionState')),
            new Operation('DELETE', '/posts/{id}/reaction', 'removeReaction', 'Posts and reactions', $write, 'Takes the member’s reaction back', data: Schema::ref('ReactionState')),
            new Operation('POST', '/posts/{id}/report', 'reportPost', 'Posts and reactions', $write, 'Reports a post to the team', 'At most 10 an hour, shared with the website.', body: ['reason!' => Schema::text(max: 2000)], status: 204),
            new Operation('POST', '/alerts/viewed', 'markAlertsViewed', 'Members and alerts', $write, 'Marks alerts as seen', 'Either ids or all.', body: ['ids' => Schema::listOf(Schema::int(), 'Up to 100'), 'all' => Schema::bool()], data: Schema::object(['unviewed' => Schema::int()])),
        ];
    }

    /**
     * @return list<Operation>
     */
    private static function changing(): array
    {
        $own = [ApiScope::Write, ApiScope::Moderate];
        $moderate = [ApiScope::Moderate];
        $removal = self::removal() + ['permanent' => Schema::bool('Removes it for good; takes the scope moderate')];
        return [
            new Operation(
                'PATCH', '/threads/{id}', 'updateThread', 'Changing and deleting', $own, 'Changes a thread',
                'All of what is named, or with an error nothing. Everything after tags takes the scope moderate. Answers to thread fields go along as field_3; those not named stay.',
                body: [
                    'title' => Schema::text(max: 150),
                    'prefix_id' => Schema::int('0 for none', min: 0),
                    'tags' => ['type' => ['array', 'string'], 'items' => Schema::text(), 'description' => 'Replaces all tags; a list, or a text with commas'],
                    'is_sticky' => Schema::bool(),
                    'is_locked' => Schema::bool(),
                    'is_sunk' => Schema::bool(),
                    'forum_id' => Schema::int('Moves the thread there', min: 1),
                    'suggestion_status' => Schema::oneOf(Schemas::values(SuggestionStatus::cases())),
                    'suggestion_note' => Schema::text('The team’s answer, with a status', max: SuggestionService::NOTE_MAX),
                    'duplicate_of' => Schema::int('With the status duplicate: the thread it repeats', min: 1),
                ],
                data: Schema::ref('Thread'), threadFields: true,
            ),
            new Operation('DELETE', '/threads/{id}', 'deleteThread', 'Changing and deleting', $own, 'Deletes a thread', query: $removal, body: $removal, status: 204, conflicts: true),
            new Operation('POST', '/threads/{id}/restore', 'restoreThread', 'Changing and deleting', $moderate, 'Brings a deleted thread back', data: Schema::ref('Thread'), conflicts: true),
            new Operation('PATCH', '/posts/{id}', 'updatePost', 'Changing and deleting', $own, 'Changes a post', body: ['message!' => Schema::text('In Markdown')], data: Schema::ref('Post')),
            new Operation('DELETE', '/posts/{id}', 'deletePost', 'Changing and deleting', $own, 'Deletes a post', 'The first post takes its thread along.', query: $removal, body: $removal, status: 204, conflicts: true),
            new Operation('POST', '/posts/{id}/restore', 'restorePost', 'Changing and deleting', $moderate, 'Brings a deleted post back', data: Schema::ref('Post'), conflicts: true),
        ];
    }

    /**
     * @return list<Operation>
     */
    private static function moderating(): array
    {
        $moderate = [ApiScope::Moderate];
        return [
            new Operation(
                'GET', '/moderation/approvals', 'listApprovals', 'Moderation', $moderate, 'What waits for approval, the longest waiting first',
                query: [...self::paging(), 'filter' => Schema::oneOf(ApprovalQueue::FILTERS), 'forum_id' => Schema::int(min: 0)],
                data: Schema::listOf(Schema::ref('Waiting')), meta: Schema::ref('Page'),
            ),
            new Operation('POST', '/posts/{id}/approve', 'approvePost', 'Moderation', $moderate, 'Approves a waiting reply or thread', 'A thread by its first post.', data: Schema::ref('Post'), conflicts: true),
            new Operation('POST', '/posts/{id}/reject', 'rejectPost', 'Moderation', $moderate, 'Refuses a waiting reply or thread', 'It is deleted and can be restored.', body: self::removal(), status: 204, conflicts: true),
            new Operation('GET', '/moderation/reports', 'listReports', 'Moderation', $moderate, 'Reports, the latest first', query: [...self::paging(), 'filter' => Schema::oneOf(ReportService::FILTERS)], data: Schema::listOf(Schema::ref('Report')), meta: Schema::ref('Page')),
            new Operation('GET', '/moderation/reports/{id}', 'getReport', 'Moderation', $moderate, 'One report with what was said about it', data: Schema::ref('ReportWithComments')),
            new Operation(
                'PATCH', '/moderation/reports/{id}', 'updateReport', 'Moderation', $moderate, 'Closes, opens or hands on a report',
                body: [
                    'state' => Schema::oneOf(['open', 'resolved', 'rejected']),
                    'comment' => Schema::text('With a state', max: 2000),
                    'assigned_to' => Schema::int('A moderator’s id, or 0 for nobody', min: 0),
                ],
                data: Schema::ref('ReportWithComments'), conflicts: true,
            ),
            new Operation('GET', '/moderation/registrations', 'listRegistrations', 'Moderation', $moderate, 'Accounts that wait for approval, the oldest first', data: Schema::listOf(Schema::ref('Registration')), meta: Schema::object(['total' => Schema::int()])),
            new Operation('POST', '/moderation/registrations/{id}/approve', 'approveRegistration', 'Moderation', $moderate, 'Makes a waiting account a member', data: Schema::ref('Member'), conflicts: true),
            new Operation('POST', '/moderation/registrations/{id}/reject', 'rejectRegistration', 'Moderation', $moderate, 'Turns a registration down', 'The account is deleted; the applicant gets the reason by e-mail.', body: ['reason' => Schema::text(max: RegistrationQueue::REASON_MAX)], status: 204, conflicts: true),
            new Operation('GET', '/moderation/log', 'listModerationLog', 'Moderation', $moderate, 'The moderation log, newest first', query: self::paging(), data: Schema::listOf(Schema::ref('LogEntry')), meta: Schema::ref('Page')),
            new Operation('GET', '/moderation/warning-reasons', 'listWarningReasons', 'Moderation', $moderate, 'The reasons for warnings the team prepared', data: Schema::listOf(Schema::ref('WarningReason'))),
            new Operation('GET', '/members/{id}/warnings', 'listWarnings', 'Moderation', $moderate, 'A member’s warnings, newest first', data: Schema::listOf(Schema::ref('Warning')), meta: Schema::object(['points' => Schema::int('How many points count now')])),
            new Operation(
                'POST', '/members/{id}/warnings', 'warnMember', 'Moderation', $moderate, 'Warns a member', 'For a prepared reason, or a reason of the moderator’s own with its points and days.',
                body: [
                    'reason_id' => Schema::int(min: 0),
                    'reason' => Schema::text(max: WarningRules::MAX_TITLE),
                    'points' => Schema::int(min: 0, max: WarningService::MAX_POINTS),
                    'days' => Schema::int('0: never expires', min: 0, max: WarningRules::MAX_DAYS),
                    'post_id' => Schema::int('The post it is about', min: 0),
                    'member_message' => Schema::text(max: WarningRules::MAX_MESSAGE),
                    'staff_note' => Schema::text(max: WarningRules::MAX_MESSAGE),
                    'public_note' => Schema::text('Shown under the post', max: WarningService::MAX_PUBLIC_NOTE),
                ],
                status: 201, data: Schema::ref('Warning'),
                meta: Schema::object(['points' => Schema::int('The member’s points now'), 'consequences' => Schema::listOf(Schema::ref('Consequence'), 'What they led to')]),
            ),
            new Operation('POST', '/warnings/{id}/withdraw', 'withdrawWarning', 'Moderation', $moderate, 'Takes a warning back', 'It stays on record.', data: Schema::ref('Warning'), conflicts: true),
            new Operation('GET', '/members/{id}/ban', 'getBan', 'Moderation', $moderate, 'The member’s ban, or null', data: Schema::nullable(Schema::ref('Ban'))),
            new Operation('PUT', '/members/{id}/ban', 'banMember', 'Moderation', $moderate, 'Bans a member, or changes their ban', body: ['days!' => Schema::int('0: until lifted', min: 0, max: 3650), 'reason!' => Schema::text(max: 255)], data: Schema::ref('Ban')),
            new Operation('DELETE', '/members/{id}/ban', 'liftBan', 'Moderation', $moderate, 'Lifts a ban, if there is one', status: 204),
        ];
    }

    /**
     * @return list<Operation>
     */
    private static function administering(): array
    {
        $admin = [ApiScope::Admin];
        $settings = Schemas::forumSettings() + ['rules_again' => Schema::bool('Members accept changed rules again')];
        return [
            new Operation(
                'GET', '/admin/members', 'listAccounts', 'Administration', $admin, 'Accounts, the newest first',
                query: [
                    ...self::paging(),
                    'q' => Schema::text('Part of a name, former name or e-mail address', max: 100),
                    'email' => Schema::text('A complete e-mail address', max: 255),
                    'state' => Schema::oneOf(MemberSearch::states()),
                    'group_id' => Schema::int('Only members of this group', min: 0),
                ],
                data: Schema::listOf(Schema::ref('Account')), meta: Schema::ref('Page'),
            ),
            new Operation('GET', '/admin/members/{id}', 'getAccount', 'Administration', $admin, 'One account', data: Schema::ref('Account')),
            new Operation(
                'POST', '/admin/members', 'createAccount', 'Administration', $admin, 'Creates an account that works at once',
                'Without a password, the member sets one through “Forgot your password?”. No e-mail is sent.',
                body: [
                    'username!' => Schema::text(max: 50),
                    'email!' => Schema::text(),
                    'password' => Schema::text(),
                    'primary_group_id' => Schema::int(min: 1),
                    'group_ids' => Schema::listOf(Schema::int(), 'The other groups'),
                    'email_confirmed' => Schema::bool('Whether you know that the address is theirs'),
                ],
                status: 201, data: Schema::ref('Account'),
            ),
            new Operation(
                'PATCH', '/admin/members/{id}', 'updateAccount', 'Administration', $admin, 'Changes an account',
                body: [
                    'username' => Schema::text(max: 50),
                    'state' => Schema::oneOf(['valid', 'disabled']),
                    'custom_title' => Schema::text(max: 100),
                    'primary_group_id' => Schema::int(min: 1),
                    'group_ids' => Schema::listOf(Schema::int(), 'All of the other groups'),
                ],
                data: Schema::ref('Account'),
            ),
            new Operation('DELETE', '/admin/members/{id}', 'deleteAccount', 'Administration', $admin, 'Deletes an account at once', 'Its posts stay or go as the board’s privacy setting says.', query: ['confirm_username!' => Schema::text('The member’s name, to be sure')], body: ['confirm_username' => Schema::text('Instead of the query')], status: 204),
            new Operation('PUT', '/admin/members/{id}/groups/{group}', 'addToGroup', 'Administration', $admin, 'Adds a member to a group', 'Their other groups stay.', data: Schema::ref('Account')),
            new Operation('DELETE', '/admin/members/{id}/groups/{group}', 'removeFromGroup', 'Administration', $admin, 'Takes a member out of a group', data: Schema::ref('Account')),
            new Operation('GET', '/admin/groups', 'listGroups', 'Administration', $admin, 'The groups', data: Schema::listOf(Schema::ref('Group'))),
            new Operation('GET', '/admin/forums/{id}', 'getForumSettings', 'Administration', $admin, 'A category, forum or link with its settings', data: Schema::ref('ForumSettings')),
            new Operation('POST', '/admin/forums', 'createForum', 'Administration', $admin, 'Creates a category, forum or link', 'Only the title is needed; allow_posting and count_messages are on if left out.', body: ['title!' => $settings['title']] + array_diff_key($settings, ['title' => true]), status: 201, data: Schema::ref('ForumSettings')),
            new Operation('PATCH', '/admin/forums/{id}', 'updateForum', 'Administration', $admin, 'Changes a category, forum or link', body: $settings, data: Schema::ref('ForumSettings')),
            new Operation('DELETE', '/admin/forums/{id}', 'deleteForum', 'Administration', $admin, 'Deletes an empty category, forum or link', status: 204, conflicts: true),
            new Operation('GET', '/admin/status', 'getStatus', 'Administration', $admin, 'The system status, for monitoring', 'By keys of full administrators.', data: Schema::ref('Status')),
        ];
    }

    /**
     * @return array<string, JsonSchema>
     */
    private static function paging(): array
    {
        return ['page' => Schema::int('From 1', min: 1), 'per_page' => Schema::int(min: 1, max: 100)];
    }

    /**
     * @return array<string, JsonSchema>
     */
    private static function removal(): array
    {
        return ['reason' => Schema::text(max: AuthorNotices::REASON_MAX), 'tell_author' => Schema::bool('The author gets an alert with the reason')];
    }
}
