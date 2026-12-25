<?php

declare(strict_types=1);

namespace Inferno\Api\Description;

use Inferno\Admin\MemberSearch;
use Inferno\Api\ApiScope;
use Inferno\Forum\ContentState;
use Inferno\Forum\Fields\FieldType;
use Inferno\Forum\ForumMode;
use Inferno\Forum\NodeType;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\ThreadSort;
use Inferno\Forum\ThreadType;
use Inferno\System\CheckState;
use Inferno\Warning\WarningStep;

/**
 * The objects the REST API answers with, as ApiPresenter builds them. The
 * tests hold every answer they get against these.
 *
 * @phpstan-import-type JsonSchema from Schema
 */
final class Schemas
{
    /**
     * @return array<string, JsonSchema>
     */
    public static function all(): array
    {
        return [
            'Member' => Schema::object([
                'id' => Schema::int(),
                'username' => Schema::text(),
                'title' => Schema::text('The title under the name'),
                'avatar_url' => Schema::nullable(Schema::url()),
                'joined_at' => Schema::nullable(Schema::time()),
                'message_count' => Schema::nullable(Schema::int()),
                'reaction_score' => Schema::nullable(Schema::int()),
                'solution_count' => Schema::nullable(Schema::int('Answers of theirs that solved a question')),
                'trophy_points' => Schema::nullable(Schema::int()),
                'url' => Schema::url(),
            ], 'A member’s public profile.'),
            'Me' => Schema::object([
                'id' => Schema::int(),
                'username' => Schema::text(),
                'title' => Schema::text(),
                'avatar_url' => Schema::nullable(Schema::url()),
                'joined_at' => Schema::nullable(Schema::time()),
                'message_count' => Schema::nullable(Schema::int()),
                'reaction_score' => Schema::nullable(Schema::int()),
                'solution_count' => Schema::nullable(Schema::int()),
                'trophy_points' => Schema::nullable(Schema::int()),
                'url' => Schema::url(),
                'scopes' => Schema::listOf(Schema::oneOf(self::values(ApiScope::cases())), 'What the key may do'),
            ], 'The member a key acts as.'),
            'Author' => Schema::object([
                'id' => Schema::int('0 for someone without an account, such as a deleted member'),
                'username' => Schema::text(),
            ]),
            'ForumInTree' => Schema::object([...self::forum(), 'depth' => Schema::int('How deep it is in the tree, from 0')], 'A category, a forum or a link.'),
            'ForumWithFields' => Schema::object([
                ...self::forum(),
                'can_post_thread' => Schema::bool('Whether the key’s member may start threads there'),
                'fields' => Schema::listOf(Schema::ref('Field')),
            ]),
            'Field' => Schema::object([
                'id' => Schema::int(),
                'name' => Schema::text('The name its answer is sent with, such as field_3'),
                'title' => Schema::text(),
                'description' => Schema::text(),
                'type' => Schema::oneOf(self::values(FieldType::cases())),
                'unit' => Schema::text('For numbers'),
                'decimals' => Schema::nullable(Schema::int('For numbers')),
                'max_length' => Schema::nullable(Schema::int('For texts')),
                'required' => Schema::bool(),
                'filter' => Schema::nullable(Schema::text('The parameter that filters the forum’s threads by it, such as f3; numbers and dates take f3_from and f3_to')),
                'options' => Schema::listOf(Schema::object(['id' => Schema::int(), 'title' => Schema::text()]), 'For choices'),
            ], 'What a forum asks about its threads.'),
            'Thread' => Schema::object([
                'id' => Schema::int(),
                'forum_id' => Schema::int(),
                'title' => Schema::text(),
                'author' => Schema::ref('Author'),
                'created_at' => Schema::nullable(Schema::time()),
                'reply_count' => Schema::int(),
                'view_count' => Schema::int(),
                'state' => Schema::oneOf(self::values(ContentState::cases()), 'moderated: it waits for approval'),
                'type' => Schema::oneOf(self::values(ThreadType::cases())),
                'is_sticky' => Schema::bool('Pinned'),
                'is_locked' => Schema::bool('Closed for replies'),
                'is_sunk' => Schema::bool('Replies do not bring it back to the top'),
                'is_solved' => Schema::bool(),
                'suggestion' => Schema::nullable(Schema::object([
                    'status' => Schema::oneOf(self::values(SuggestionStatus::cases())),
                    'votes' => Schema::int(),
                    'voted?' => Schema::bool('Whether the key’s member voted for it'),
                ], 'For suggestions')),
                'article' => Schema::nullable(Schema::object([
                    'teaser' => Schema::text(),
                    'words' => Schema::int(),
                    'reading_minutes' => Schema::int(),
                    'cover' => Schema::nullable(Schema::object([
                        'url' => Schema::url(),
                        'width' => Schema::int(),
                        'height' => Schema::int(),
                        'description' => Schema::text(),
                    ])),
                ], 'For articles')),
                'has_poll' => Schema::bool(),
                'prefix_id' => Schema::int('0 for none'),
                'tags' => Schema::listOf(Schema::text()),
                'fields' => Schema::listOf(Schema::object([
                    'id' => Schema::int(),
                    'title' => Schema::text(),
                    'value' => ['description' => 'An option’s id, a list of them, a number or a text, as the type of the field has it'],
                    'text' => Schema::text('As readers see it'),
                ]), 'What it says to the fields of its forum'),
                'first_post_id' => Schema::int(),
                'last_post' => Schema::object(['id' => Schema::int(), 'at' => Schema::nullable(Schema::time()), 'username' => Schema::text()]),
                'url' => Schema::url(),
            ]),
            'Post' => Schema::object([
                'id' => Schema::int(),
                'thread_id' => Schema::int(),
                'position' => Schema::int('Its place in the thread, from 0'),
                'author' => Schema::object(['id' => Schema::int(), 'username' => Schema::text(), 'avatar_url' => Schema::nullable(Schema::url())]),
                'created_at' => Schema::nullable(Schema::time()),
                'edited_at' => Schema::nullable(Schema::time()),
                'state' => Schema::oneOf(self::values(ContentState::cases())),
                'message' => Schema::text('As written, in Markdown'),
                'html' => Schema::text('As the board shows it, sanitised'),
                'reaction_score' => Schema::int(),
                'reactions' => Schema::listOf(Schema::ref('ReactionCount')),
                'own_reaction_id' => Schema::nullable(Schema::int('The reaction the key’s member gave')),
                'url' => Schema::url(),
            ]),
            'ReactionCount' => Schema::object(['reaction_id' => Schema::int(), 'count' => Schema::int()]),
            'Reaction' => Schema::object([
                'id' => Schema::int(),
                'name' => Schema::text(),
                'emoji' => Schema::text(),
                'score' => Schema::int(),
                'is_active' => Schema::bool('Retired reactions stay listed, because posts can still carry them'),
            ]),
            'ReactionState' => Schema::object([
                'post_id' => Schema::int(),
                'own_reaction_id' => Schema::nullable(Schema::int()),
                'reactions' => Schema::listOf(Schema::ref('ReactionCount')),
                'reaction_score' => Schema::int(),
            ]),
            'Vote' => Schema::object([
                'thread_id' => Schema::int(),
                'voted' => Schema::bool(),
                'votes' => Schema::int(),
                'votes_left' => Schema::nullable(Schema::int('How many votes the member has left in this forum; null without a limit')),
            ]),
            'Alert' => Schema::object([
                'id' => Schema::int(),
                'type' => Schema::text(),
                'content' => Schema::object(['type' => Schema::text(), 'id' => Schema::int()]),
                'actor' => Schema::nullable(Schema::ref('Author')),
                'others' => Schema::int('How many more did the same'),
                'text' => Schema::text('In the member’s language'),
                'created_at' => Schema::nullable(Schema::time()),
                'viewed_at' => Schema::nullable(Schema::time()),
                'read_at' => Schema::nullable(Schema::time()),
                'url' => Schema::url(),
            ]),
            'SearchHit' => Schema::object([
                'post_id' => Schema::int(),
                'thread_id' => Schema::int(),
                'forum_id' => Schema::int(),
                'thread_title' => Schema::text(),
                'is_first_post' => Schema::bool(),
                'excerpt' => Schema::text(),
                'author' => Schema::ref('Author'),
                'created_at' => Schema::nullable(Schema::time()),
                'url' => Schema::url(),
            ]),
            'Waiting' => Schema::object([
                'is_thread' => Schema::bool('Whether the thread itself waits, with its first post'),
                'waiting_since' => Schema::nullable(Schema::time()),
                'reason' => Schema::nullable(Schema::text('In the member’s language')),
                'report_id' => Schema::nullable(Schema::int('The report that took it out of sight')),
                'thread' => Schema::ref('Thread'),
                'post' => Schema::ref('Post'),
            ], 'Something that waits for approval.'),
            'Report' => Schema::object(self::report()),
            'ReportWithComments' => Schema::object([...self::report(), 'comments' => Schema::listOf(Schema::ref('ReportComment'))]),
            'ReportComment' => Schema::object([
                'id' => Schema::int(),
                'author' => Schema::ref('Author'),
                'is_report' => Schema::bool('Whether this is a report, and not a note of the team'),
                'subject' => Schema::nullable(Schema::text('What of a member was reported, such as avatar')),
                'message' => Schema::text(),
                'reported' => Schema::nullable(Schema::map('What was reported as it was then')),
                'change' => Schema::nullable(Schema::text('What the team did: open, resolved, rejected, assigned, unassigned')),
                'created_at' => Schema::nullable(Schema::time()),
            ]),
            'Registration' => Schema::object([
                'member' => Schema::ref('Author'),
                'email' => Schema::text('Only its domain, unless the key’s member manages members'),
                'note' => Schema::text('What the applicant wrote to the team'),
                'provider' => Schema::nullable(Schema::text('The provider they signed in with')),
                'texts' => Schema::listOf(Schema::object(['title' => Schema::text(), 'message' => Schema::text()]), 'What they wrote before signing up; it is posted with the approval'),
                'registered_at' => Schema::nullable(Schema::time()),
            ]),
            'Warning' => Schema::object([
                'id' => Schema::int(),
                'member_id' => Schema::int(),
                'reason' => Schema::text(),
                'reason_id' => Schema::nullable(Schema::int('The prepared reason it was given with')),
                'points' => Schema::int(),
                'counts' => Schema::bool('Whether its points count: neither expired nor withdrawn'),
                'post_id' => Schema::nullable(Schema::int()),
                'member_message' => Schema::text(),
                'staff_note' => Schema::text('Only the team sees it'),
                'public_note' => Schema::text('Shown under the post'),
                'given_by' => Schema::ref('Author'),
                'created_at' => Schema::nullable(Schema::time()),
                'expires_at' => Schema::nullable(Schema::time('null: never')),
                'withdrawn_at' => Schema::nullable(Schema::time()),
            ]),
            'WarningReason' => Schema::object([
                'id' => Schema::int(),
                'title' => Schema::text(),
                'points' => Schema::int(),
                'days' => Schema::int('0: never expires'),
                'member_message' => Schema::text(),
            ]),
            'Consequence' => Schema::object([
                'points' => Schema::int('The points that lead to it'),
                'action' => Schema::oneOf(WarningStep::ACTIONS, 'hold: new posts wait for approval'),
                'duration' => Schema::oneOf(WarningStep::DURATIONS, 'points: as long as the points stay that high'),
                'days' => Schema::nullable(Schema::int()),
            ]),
            'Ban' => Schema::object([
                'member_id' => Schema::int(),
                'reason' => Schema::text(),
                'banned_by' => Schema::int(),
                'created_at' => Schema::nullable(Schema::time()),
                'expires_at' => Schema::nullable(Schema::time('null: until lifted')),
            ]),
            'LogEntry' => Schema::object([
                'id' => Schema::int(),
                'action' => Schema::text('Such as thread_move'),
                'content' => Schema::object(['type' => Schema::text(), 'id' => Schema::int(), 'title' => Schema::text()]),
                'actor' => Schema::nullable(Schema::ref('Author', 'null for what the board did by itself')),
                'member_id' => Schema::nullable(Schema::int('Whose content it was')),
                'details' => Schema::nullable(Schema::map()),
                'created_at' => Schema::nullable(Schema::time()),
            ]),
            'Account' => Schema::object([
                'id' => Schema::int(),
                'username' => Schema::text(),
                'email' => Schema::text(),
                'email_confirmed' => Schema::bool(),
                'email_unreachable' => Schema::bool('E-mails to the address come back, so notifications no longer go there'),
                'state' => Schema::oneOf(array_values(array_diff(MemberSearch::states(), [MemberSearch::BANNED, MemberSearch::UNREACHABLE]))),
                'is_banned' => Schema::bool(),
                'is_team' => Schema::bool('Accounts of the team are not changed over the API'),
                'primary_group_id' => Schema::int(),
                'group_ids' => Schema::listOf(Schema::int(), 'The other groups'),
                'custom_title' => Schema::text(),
                'message_count' => Schema::int(),
                'joined_at' => Schema::nullable(Schema::time()),
                'last_active_at' => Schema::nullable(Schema::time()),
                'url' => Schema::url(),
            ], 'An account as administrators see it.'),
            'Group' => Schema::object([
                'id' => Schema::int(),
                'title' => Schema::text(),
                'description' => Schema::text(),
                'user_title' => Schema::text('The title its members get'),
                'member_count' => Schema::int(),
                'is_team' => Schema::bool('Groups of the team are not given or taken over the API'),
            ]),
            'ForumSettings' => Schema::object(['id' => Schema::int(), ...self::forumSettings()]),
            'Status' => Schema::object([
                'state' => Schema::oneOf(['ok', 'warning', 'problem']),
                'problems' => Schema::int(),
                'warnings' => Schema::int(),
                'checks' => Schema::listOf(Schema::object([
                    'group' => Schema::text(),
                    'name' => Schema::text(),
                    'state' => Schema::oneOf(self::values(CheckState::cases())),
                    'detail' => Schema::text(),
                    'hint' => Schema::text('How to put it right'),
                ])),
            ]),
            'Page' => Schema::object(self::page(), 'Where in a list the answer is.'),
            'Error' => Schema::object([
                'error' => Schema::text('In the member’s language; it may change between versions'),
                'code' => Schema::text('For programs: it stays the same across versions and languages. New ones may be added'),
                'errors?' => Schema::map('With invalid_input: the message for each field'),
                'reference?' => Schema::nullable(Schema::text('Finds an error of the board in its log')),
                'reopens_at?' => Schema::nullable(Schema::time('With board_closed, if it is known')),
            ]),
        ];
    }

    /**
     * The settings of a forum that can be read and changed.
     *
     * @return array<string, JsonSchema>
     */
    public static function forumSettings(): array
    {
        return [
            'title' => Schema::text(max: 150),
            'description' => Schema::text(max: 2000),
            'type' => Schema::oneOf(self::values(NodeType::cases())),
            'parent_id' => Schema::int('0 at the top', min: 0),
            'display_order' => Schema::int(min: 0),
            'icon' => Schema::text('The name of an icon of the board', max: 50),
            'link_url' => Schema::text('For links', max: 500),
            'allow_posting' => Schema::bool(),
            'moderate_threads' => Schema::bool('New threads wait for approval'),
            'moderate_replies' => Schema::bool(),
            'count_messages' => Schema::bool('Posts count for the members’ message counts'),
            'require_prefix' => Schema::bool(),
            'mode' => Schema::oneOf(self::values(ForumMode::cases()), 'The kind of threads'),
            'vote_limit' => Schema::int('For suggestions: how many votes a member has; 0 for no limit', min: 0, max: 1000),
            'language' => Schema::nullable(Schema::text('What members write in, such as de; null, or an empty text in a request, for everyone')),
            'default_sort' => Schema::oneOf(self::values(ThreadSort::cases())),
            'rules' => Schema::text('In Markdown', max: 20_000),
            'rules_ack' => Schema::bool('Members accept the rules before they first write there'),
            'thread_template' => Schema::text('What the editor starts with', max: 10_000),
        ];
    }

    /**
     * @return array<string, JsonSchema>
     */
    public static function page(): array
    {
        return ['page' => Schema::int(), 'per_page' => Schema::int(), 'total' => Schema::int(), 'pages' => Schema::int()];
    }

    /**
     * @return array<string, JsonSchema>
     */
    private static function forum(): array
    {
        return [
            'id' => Schema::int(),
            'parent_id' => Schema::int('0 at the top'),
            'type' => Schema::oneOf(self::values(NodeType::cases())),
            'title' => Schema::text(),
            'description' => Schema::text(),
            'language' => Schema::nullable(Schema::text('What members write in there, such as de or pt-BR; null in a forum for everyone')),
            'thread_count' => Schema::int(),
            'post_count' => Schema::int(),
            'last_post_at' => Schema::nullable(Schema::time()),
            'url' => Schema::url(),
        ];
    }

    /**
     * @return array<string, JsonSchema>
     */
    private static function report(): array
    {
        return [
            'id' => Schema::int(),
            'state' => Schema::oneOf(['open', 'resolved', 'rejected']),
            'content' => Schema::object(['type' => Schema::text(), 'id' => Schema::int(), 'title' => Schema::text()]),
            'author' => Schema::ref('Author', 'Whose content was reported'),
            'forum_id' => Schema::nullable(Schema::int('null for what is in no forum')),
            'report_count' => Schema::int(),
            'first_report_at' => Schema::nullable(Schema::time()),
            'last_report_at' => Schema::nullable(Schema::time()),
            'assigned_to' => Schema::nullable(Schema::int()),
            'is_held' => Schema::bool('Whether the reports took it out of sight'),
            'resolved_at' => Schema::nullable(Schema::time()),
            'resolved_by' => Schema::nullable(Schema::int()),
            'url' => Schema::url(),
        ];
    }

    /**
     * @param list<\BackedEnum> $cases
     * @return list<string>
     */
    public static function values(array $cases): array
    {
        return array_map(static fn (\BackedEnum $case): string => (string) $case->value, $cases);
    }
}
