<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * What importers bring along, table by table: everything a forum's members
 * and team made has a place here, or a reason why it stays behind.
 *
 * A table that is new to the board, or a column of the most important ones,
 * fails ImportCoverageTest until it is listed here. An importer that does not
 * fill what it should, or fills what a reason says it cannot, fails the test
 * every importer shares (ImportTestCase).
 */
final class ImportCoverage
{
    private const string NONE = 'It has nothing like it.';
    private const string EXTENSIONS = 'Only extensions by others have it, each in a way of its own.';
    private const string GROUPS = 'Only its social groups have it, and those stay behind.';
    private const string TAGS = 'Its tags do that, and are tags here.';
    private const string BIRTHDAY = 'It does not say who may see a birthday.';

    /** Tables whose columns are listed one by one. */
    public const array IN_DETAIL = ['users', 'user_groups', 'nodes', 'threads', 'posts', 'polls'];

    /**
     * Filled by every importer, except where a reason is given.
     *
     * @var array<string, array<string, string>> table or table.column => importer => reason
     */
    public const array CONTENT = [
        // Members and groups
        'users.username' => [],
        'users.email' => [],
        'users.password_hash' => [],
        'users.state' => [],
        'users.is_banned' => [],
        'users.primary_group_id' => [],
        'users.custom_title' => ['nodebb' => 'Titles belong to groups there.', 'flarum' => self::NONE],
        'users.avatar_version' => [],
        'users.about' => ['phpbb' => self::NONE, 'smf' => 'Its personal text is a line below the avatar.'],
        'users.signature' => [],
        'users.location' => ['flarum' => 'A profile field there, and one here.'],
        'users.website' => ['flarum' => 'A profile field there, and one here.', 'vanilla' => self::NONE],
        'users.birth_day' => ['phpbb' => self::BIRTHDAY, 'smf' => self::BIRTHDAY, 'nodebb' => self::BIRTHDAY, 'flarum' => self::NONE, 'discourse' => self::BIRTHDAY, 'vanilla' => self::BIRTHDAY],
        'users.timezone' => ['nodebb' => self::NONE, 'flarum' => self::NONE],
        'users.locale' => ['vanilla' => self::NONE],
        'users.show_online' => ['vanilla' => self::NONE, 'invision' => 'It is among switches of a member whose order is not public.'],
        'users.allow_conversations' => ['vanilla' => self::NONE],
        'users.profile_posts_from' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE],
        'users.created_at' => [],
        'users.last_activity_at' => [],
        'user_groups.title' => [],
        'user_groups.style' => ['nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE],
        'user_groups.description' => ['flarum' => self::NONE, 'xenforo' => self::NONE],
        'user_groups.access' => ['vanilla' => 'Members cannot join its roles.', 'xenforo' => 'Members cannot join its groups; they are given by the team, or bought.'],
        'user_group_members' => [],
        'group_leaders' => ['flarum' => self::NONE, 'vanilla' => self::GROUPS, 'xenforo' => self::NONE],
        'group_requests' => ['flarum' => self::NONE, 'vanilla' => self::GROUPS, 'xenforo' => self::NONE, 'woltlab' => 'How it keeps them is not public.'],
        'profile_fields' => [],
        'user_field_values' => [],
        'username_changes' => [
            'phpbb' => 'Only its log of what the team did has them.', 'mybb' => self::EXTENSIONS, 'smf' => 'Only its log of changes to profiles has them.', 'nodebb' => 'Only the team sees them there, and everybody would here.', 'flarum' => self::EXTENSIONS,
            'discourse' => 'Only the team sees them there, and everybody would here.', 'vanilla' => self::NONE,
            'vbulletin' => 'Only the team saw former names, in a log of all changes to members; they stay there.',
        ],
        'title_ladder' => ['nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => 'Its trust levels take more than posts.', 'woltlab' => 'Its ranks take points for more than posts. Burning Board 2 counted posts; its test sees to that.'],
        'invited_members' => ['phpbb' => self::NONE, 'smf' => self::NONE, 'flarum' => self::EXTENSIONS, 'xenforo' => self::EXTENSIONS, 'woltlab' => self::EXTENSIONS],
        'auth_providers' => ['mybb' => self::NONE, 'smf' => self::NONE, 'vanilla' => 'Its plugins connected services the board does not know.', 'vbulletin' => 'Only Facebook, whose accounts cannot come over.'],
        'user_identities' => ['mybb' => self::NONE, 'smf' => self::NONE, 'vanilla' => 'Its plugins connected services the board does not know.', 'vbulletin' => 'Only Facebook, whose accounts cannot come over.'],
        'user_ignores' => [],
        'member_follows' => [
            'phpbb' => 'A friend here would be somebody whose threads bring alerts.', 'mybb' => 'A buddy here would be somebody whose threads bring alerts.', 'smf' => 'A buddy here would be somebody whose threads bring alerts.',
            'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE,
        ],

        // Forums
        'nodes.title' => [],
        'nodes.parent_id' => [],
        'nodes.node_type' => ['flarum' => 'Every tag can hold discussions.', 'discourse' => 'Every category can hold topics.'],
        'nodes.description' => [],
        'nodes.link_url' => ['flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE],
        'nodes.display_order' => [],
        'nodes.language' => [
            'phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE, 'xenforo' => self::NONE,
            'invision' => self::NONE,
            'vbulletin' => self::NONE,
            'woltlab' => self::NONE,
        ],
        'nodes.forum_mode' => ['mybb' => self::NONE, 'smf' => self::NONE, 'vbulletin' => self::NONE],
        'nodes.default_sort' => ['smf' => self::NONE, 'nodebb' => 'One setting for the whole forum.'],
        'nodes.allow_posting' => ['smf' => 'Only permissions close a board.', 'flarum' => 'Only permissions close a tag.', 'discourse' => 'Only permissions close a category.', 'invision' => 'Only permissions close a forum.'],
        'nodes.moderate_threads' => ['nodebb' => 'Its queue goes by members, not by categories.', 'flarum' => self::NONE, 'vanilla' => 'Its queue goes by roles, not by categories.'],
        'nodes.moderate_replies' => ['nodebb' => 'Its queue goes by members, not by categories.', 'flarum' => self::NONE, 'vanilla' => 'Its queue goes by roles, not by categories.'],
        'nodes.count_messages' => ['nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE],
        'nodes.require_prefix' => ['phpbb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::TAGS, 'flarum' => self::TAGS, 'discourse' => self::TAGS, 'vanilla' => self::NONE, 'invision' => 'A prefix is a tag there, which nobody has to choose.'],
        'nodes.rules' => ['smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE, 'xenforo' => 'Its notices do that, and those stay behind.', 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'nodes.thread_template' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'vanilla' => self::NONE, 'xenforo' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'permission_entries' => [],
        'thread_prefixes' => ['phpbb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::TAGS, 'flarum' => self::TAGS, 'discourse' => self::TAGS, 'vanilla' => self::NONE],
        'node_prefixes' => ['phpbb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::TAGS, 'flarum' => self::TAGS, 'discourse' => self::TAGS, 'vanilla' => self::NONE],

        // Threads and posts
        'threads.node_id' => [],
        'threads.user_id' => [],
        'threads.username' => [],
        'threads.title' => [],
        'threads.created_at' => [],
        'threads.view_count' => [],
        'threads.prefix_id' => ['phpbb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::TAGS, 'flarum' => self::TAGS, 'discourse' => self::TAGS, 'vanilla' => self::NONE],
        'thread_fields' => ['phpbb' => self::NONE, 'mybb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE, 'invision' => self::EXTENSIONS, 'vbulletin' => self::EXTENSIONS],
        'thread_field_options' => ['phpbb' => self::NONE, 'mybb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE, 'invision' => self::EXTENSIONS, 'vbulletin' => self::EXTENSIONS, 'woltlab' => 'What its forms gave to choose from is not public; answers read as they did.'],
        'thread_field_nodes' => ['phpbb' => self::NONE, 'mybb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE, 'invision' => self::EXTENSIONS, 'vbulletin' => self::EXTENSIONS],
        'thread_field_values' => ['phpbb' => self::NONE, 'mybb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE, 'invision' => self::EXTENSIONS, 'vbulletin' => self::EXTENSIONS],
        'threads.thread_type' => ['mybb' => self::NONE, 'smf' => self::NONE, 'vbulletin' => self::NONE],
        'threads.state' => ['vanilla' => 'What is deleted or waits leaves its tables for a log.'],
        'threads.is_sticky' => [],
        'threads.is_locked' => [],
        'threads.is_sunk' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'xenforo' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'threads.solution_post_id' => ['phpbb' => self::EXTENSIONS, 'mybb' => self::EXTENSIONS, 'smf' => self::NONE, 'vbulletin' => self::NONE],
        'threads.suggestion_status' => ['mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => 'Topics are voted for there, but have no status.', 'invision' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'posts.user_id' => [],
        'posts.username' => [],
        'posts.created_at' => [],
        'posts.message' => [],
        'posts.state' => ['vanilla' => 'What is deleted or waits leaves its tables for a log.'],
        'posts.edit_count' => [],
        'posts.last_edit_at' => [],
        'post_revisions' => [
            'phpbb' => self::NONE, 'mybb' => self::EXTENSIONS, 'smf' => self::NONE, 'nodebb' => 'It keeps what changed, not what a post said.', 'flarum' => self::NONE,
            'discourse' => 'The history of its posts stays with the old forum.', 'vanilla' => 'The history of its posts is in a log that stays with the old forum.',
        ],
        'posts.vote_count' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => 'Votes for a post are reactions here.', 'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE, 'vbulletin' => 'Likes and reputation stay behind: not everybody saw who gave them.', 'woltlab' => self::NONE],
        'post_votes' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => 'Votes for a post are reactions here.', 'flarum' => self::EXTENSIONS, 'discourse' => self::EXTENSIONS, 'vanilla' => self::NONE, 'vbulletin' => 'Likes and reputation stay behind: not everybody saw who gave them.', 'woltlab' => self::NONE],
        'posts.attach_count' => [],
        'posts.ip' => ['discourse' => 'It keeps an address for each member, not for each post.'],
        'attachments' => [],
        'custom_emoji' => ['flarum' => 'Its emoji are those everybody has.', 'vanilla' => 'Its emoji are those everybody has.'],
        'tags' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE],
        'thread_tags' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE],
        'thread_votes' => ['mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => 'Votes for a topic are votes for its first post, and reactions here.', 'flarum' => self::EXTENSIONS, 'invision' => 'Votes for a question have no place here, where only suggestions have some.', 'vbulletin' => 'Threads are given stars there, which are no votes for them.', 'woltlab' => 'Threads were given stars in Burning Board 3, which are no votes for them.'],
        'post_reactions' => [],
        'polls.question' => [],
        'polls.max_choices' => ['vanilla' => 'One answer for everybody.'],
        'polls.change_vote' => ['mybb' => 'Which groups may take a vote back is a permission there.', 'invision' => 'It does not say so of a poll.', 'vbulletin' => 'A vote stays as it was given there.'],
        'polls.results' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'vanilla' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE],
        'polls.close_at' => ['vanilla' => self::NONE],
        'poll_options' => [],
        'poll_votes' => [],
        'thread_announcements' => [
            'smf' => self::NONE, 'nodebb' => 'A pinned topic is pinned in its category alone.', 'flarum' => 'A sticky discussion is sticky under its tags alone.', 'vanilla' => 'Announcements show in their category; its list of everything has no place here.',
            'xenforo' => 'A sticky thread is sticky in its forum alone, and notices are no threads.',
            'invision' => 'Its announcements are notices, not topics.',
        ],
        'featured_threads' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'discourse' => 'A topic pinned everywhere is an announcement here.', 'vanilla' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'thread_schedules' => ['smf' => self::NONE, 'flarum' => self::NONE, 'vanilla' => self::NONE, 'xenforo' => self::NONE, 'woltlab' => self::NONE],
        'scheduled_threads' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'flarum' => self::EXTENSIONS, 'discourse' => 'Its timers move a topic that is there already.', 'vanilla' => self::NONE, 'xenforo' => self::NONE, 'vbulletin' => 'Only version 5 has them; its test sees to that.'],
        'pages' => ['smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'discourse' => 'Its legal texts are topics, and threads here.', 'vanilla' => self::EXTENSIONS, 'invision' => 'Its Pages are made of blocks and templates, which mean nothing here.', 'vbulletin' => 'Its articles are a product of their own, and stay behind.'],
        'page_translations' => ['smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'discourse' => 'Its legal texts are topics, and threads here.', 'vanilla' => self::EXTENSIONS, 'invision' => 'Its Pages are made of blocks and templates, which mean nothing here.', 'vbulletin' => 'Its articles are a product of their own, and stay behind.'],
        'page_revisions' => ['smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'discourse' => 'Its legal texts are topics, and threads here.', 'vanilla' => self::EXTENSIONS, 'invision' => 'Its Pages are made of blocks and templates, which mean nothing here.', 'vbulletin' => 'Its articles are a product of their own, and stay behind.'],
        'websites' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'xenforo' => self::EXTENSIONS, 'invision' => self::EXTENSIONS, 'vbulletin' => self::EXTENSIONS, 'woltlab' => self::EXTENSIONS],
        'website_pages' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::EXTENSIONS, 'flarum' => self::EXTENSIONS, 'xenforo' => self::EXTENSIONS, 'invision' => self::EXTENSIONS, 'vbulletin' => self::EXTENSIONS, 'woltlab' => self::EXTENSIONS],

        // What members keep for themselves
        'thread_watches' => [],
        'node_watches' => [],
        'tag_watches' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'vanilla' => 'Members follow categories, not tags.', 'xenforo' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'node_ignores' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'xenforo' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE],
        'bookmarks' => ['mybb' => self::NONE, 'smf' => self::NONE, 'flarum' => self::EXTENSIONS, 'vanilla' => 'A bookmarked discussion is a watched thread.', 'invision' => self::NONE, 'vbulletin' => 'A watched thread is all it has.', 'woltlab' => self::EXTENSIONS],
        'conversations' => [],
        'conversation_participants' => [],
        'conversation_messages' => [],
        'conversation_folders' => ['nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE, 'xenforo' => self::NONE],
        'profile_posts' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::EXTENSIONS, 'discourse' => self::NONE],

        // What the team knows and decided
        'bans' => [],
        'posting_holds' => ['phpbb' => self::NONE, 'flarum' => self::NONE, 'vanilla' => self::NONE, 'xenforo' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => 'What it suspended members from is not kept in a way that is public.'],
        'thread_reply_bans' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'warnings' => ['nodebb' => self::NONE],
        'posts.warning_note' => ['phpbb' => self::NONE, 'mybb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => 'Its notices on posts are about more than warnings, and stay behind.', 'vanilla' => self::NONE, 'invision' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        'member_notes' => ['xenforo' => self::EXTENSIONS, 'invision' => 'What the team notes there is part of a warning.'],
        'reports' => ['vanilla' => 'A report is a discussion there, and a thread here.', 'vbulletin' => 'Reports are e-mails, or threads in a forum of the team.'],
        'report_comments' => ['vanilla' => 'A report is a discussion there, and a thread here.', 'vbulletin' => 'Reports are e-mails, or threads in a forum of the team.'],
        'deletion_log' => ['vanilla' => 'What is deleted leaves its tables for a log.'],
        'mod_macros' => ['phpbb' => self::NONE, 'smf' => self::NONE, 'nodebb' => self::NONE, 'flarum' => self::NONE, 'discourse' => self::NONE, 'vanilla' => self::NONE, 'xenforo' => self::NONE, 'vbulletin' => self::NONE, 'woltlab' => self::NONE],
        // Reserved names, blocked e-mail domains
        'options' => ['nodebb' => self::NONE, 'flarum' => self::NONE],
    ];

    /**
     * What forums that are lean on purpose have nothing like, extensions of their makers included.
     *
     * @var array<string, list<string>> importer => tables and columns of CONTENT
     */
    public const array LACKING = [
        // FluxBB, and PunBB, which it came from
        'fluxbb' => [
            'users.about', 'users.birth_day', 'users.show_online', 'users.profile_posts_from', 'username_changes', 'user_groups.style', 'user_groups.description',
            'user_groups.access', 'group_leaders', 'group_requests', 'invited_members', 'auth_providers', 'user_identities', 'member_follows', 'nodes.language', 'nodes.forum_mode',
            'nodes.allow_posting', 'nodes.moderate_threads', 'nodes.moderate_replies', 'nodes.count_messages', 'nodes.require_prefix', 'nodes.rules',
            'nodes.thread_template', 'thread_prefixes', 'node_prefixes', 'thread_fields', 'thread_field_options', 'thread_field_nodes', 'thread_field_values',
            'threads.prefix_id', 'threads.thread_type', 'threads.state', 'threads.is_sunk', 'threads.solution_post_id', 'threads.suggestion_status', 'posts.state',
            'custom_emoji', 'thread_votes', 'post_votes', 'posts.vote_count', 'post_revisions', 'post_reactions', 'polls.max_choices', 'featured_threads',
            'thread_announcements', 'thread_schedules', 'scheduled_threads', 'websites', 'website_pages', 'tag_watches', 'node_ignores', 'bookmarks',
            'conversation_folders', 'profile_posts', 'posting_holds', 'thread_reply_bans', 'warnings', 'posts.warning_note', 'deletion_log', 'mod_macros',
        ],
        // bbPress, with BuddyPress beside it. The website keeps its pages; other plugins have this and that, each in a way of its own.
        'bbpress' => [
            'users.custom_title', 'users.location', 'users.birth_day', 'users.timezone', 'users.show_online', 'users.allow_conversations', 'users.profile_posts_from', 'username_changes', 'user_groups.style', 'title_ladder',
            'auth_providers', 'user_identities', 'user_ignores', 'nodes.link_url', 'nodes.language', 'nodes.forum_mode', 'nodes.default_sort', 'nodes.moderate_threads', 'nodes.moderate_replies', 'nodes.count_messages',
            'nodes.require_prefix', 'nodes.rules', 'nodes.thread_template', 'thread_prefixes', 'node_prefixes', 'thread_fields', 'thread_field_options', 'thread_field_nodes', 'thread_field_values',
            'threads.view_count', 'threads.prefix_id', 'threads.thread_type', 'threads.is_sunk', 'threads.solution_post_id', 'threads.suggestion_status', 'custom_emoji', 'thread_votes', 'post_votes',
            'posts.vote_count', 'polls.question', 'polls.max_choices', 'polls.change_vote', 'polls.results', 'polls.close_at', 'poll_options', 'poll_votes', 'featured_threads', 'thread_schedules',
            'pages', 'page_translations', 'page_revisions', 'websites', 'website_pages', 'node_ignores', 'conversation_folders', 'posting_holds', 'thread_reply_bans', 'warnings', 'posts.warning_note',
            'member_notes', 'reports', 'report_comments', 'mod_macros',
        ],
        // wpForo. Its titles follow from points for more than posts, what it calls revisions are drafts, and reports are mails; the tables of its makers' add-ons
        // (polls, messages, fields of topics and of profiles) are not public. BuddyPress's groups have no forums there.
        'wpforo' => [
            'users.birth_day', 'users.show_online', 'users.allow_conversations', 'users.profile_posts_from', 'username_changes', 'user_groups.access', 'group_leaders', 'group_requests', 'title_ladder',
            'auth_providers', 'user_identities', 'user_ignores', 'nodes.link_url', 'nodes.default_sort', 'nodes.count_messages', 'nodes.require_prefix', 'nodes.rules', 'nodes.thread_template',
            'thread_fields', 'thread_field_options', 'thread_field_nodes', 'thread_field_values', 'threads.is_sunk', 'threads.suggestion_status', 'post_revisions', 'posts.ip', 'custom_emoji', 'thread_votes',
            'polls.question', 'polls.max_choices', 'polls.change_vote', 'polls.results', 'polls.close_at', 'poll_options', 'poll_votes', 'thread_announcements', 'featured_threads', 'thread_schedules',
            'scheduled_threads', 'pages', 'page_translations', 'page_revisions', 'websites', 'website_pages', 'tag_watches', 'node_ignores', 'conversation_folders', 'posting_holds', 'thread_reply_bans',
            'warnings', 'posts.warning_note', 'member_notes', 'reports', 'report_comments', 'mod_macros',
        ],
    ];

    /**
     * Filled by none, and why.
     *
     * @var array<string, list<string>> reason => tables and columns
     */
    public const array LEFT = [
        'Follows from the rest, or the board keeps count of it.' => [
            'users.id', 'users.username_key', 'users.username_skeleton', 'users.email_verified_at', 'users.is_staff', 'users.permission_combination_id', 'users.signature_html', 'users.signature_render_version',
            'users.birth_month', 'users.birth_year', 'users.message_count', 'users.thread_count', 'users.reaction_score', 'users.solution_count', 'users.mention_count', 'users.trophy_points', 'users.warning_points',
            'users.alerts_unread', 'users.last_post_at', 'users.digest_sent_at', 'users.missed_sent_at',
            'user_groups.id', 'user_groups.description_html', 'user_groups.render_version', 'user_groups.is_system', 'user_groups.created_at',
            'nodes.id', 'nodes.slug', 'nodes.rules_html', 'nodes.rules_version', 'nodes.thread_count', 'nodes.post_count', 'nodes.last_post_id', 'nodes.last_post_at', 'nodes.last_post_user_id', 'nodes.last_post_username',
            'nodes.last_thread_id', 'nodes.last_thread_title', 'nodes.created_at',
            'threads.id', 'threads.has_poll', 'threads.bumped_at', 'threads.reply_count', 'threads.vote_count', 'threads.first_post_id', 'threads.last_post_id', 'threads.last_post_at', 'threads.last_post_user_id', 'threads.last_post_username',
            'posts.id', 'posts.thread_id', 'posts.position', 'posts.message_html', 'posts.render_version', 'posts.last_edit_user_id', 'posts.reaction_score', 'posts.reaction_counts',
            'polls.thread_id', 'polls.voter_count', 'polls.created_at',
            'permission_combinations', 'search_index', 'stats_daily', 'user_trophies', 'user_promotions', 'link_previews', 'import_map', 'import_names',
        ],
        'Belongs to how members sign in here, and to their devices.' => [
            'users.email_confirmed_at', 'users.email_unreachable_at', 'users.email_bounce', 'users.totp_secret', 'users.totp_enabled_at', 'users.totp_last_step', 'users.passkey_handle', 'users.browsers_recorded_at',
            'sessions', 'remember_tokens', 'user_tokens', 'totp_recovery_codes', 'passkeys', 'known_browsers', 'login_log', 'push_keys', 'push_subscriptions', 'api_keys',
        ],
        'Members choose it anew: other forums ask it in other ways, or not at all.' => [
            'users.timezone_auto', 'users.locale_auto', 'users.forum_languages', 'users.theme', 'users.show_signatures', 'users.auto_watch', 'users.email_on_watch', 'users.alerts_off',
            'users.email_frequency', 'users.missed_email', 'users.staff_emails', 'users.sign_in_alerts',
        ],
        'The administrators decide about it here.' => [
            'user_groups.user_title', 'user_groups.display_priority', 'user_groups.is_staff', 'user_groups.ladder_titles', 'user_groups.mention_name', 'user_groups.mention_key', 'user_groups.mention_skeleton',
            'user_groups.mentionable_by', 'user_groups.upload_quota_mb', 'nodes.icon', 'nodes.vote_limit', 'nodes.rules_ack',
            'reactions', 'trophies', 'promotions', 'warning_presets', 'warning_steps', 'notices', 'menu_items', 'blocks', 'phrase_overrides', 'content_translations', 'webhooks', 'extensions', 'saved_replies',
        ],
        'Members must agree to it, so the administrators publish it themselves.' => ['legal_documents', 'legal_acceptances', 'node_rule_acceptances', 'users.terms_version', 'users.privacy_version'],
        'Everything from before the import counts as read.' => ['thread_reads', 'node_reads', 'users.forum_read_at'],
        'Old news: nobody needs to be told twice.' => ['alerts', 'notice_dismissals'],
        'No other software has it, or none in a way that fits.' => [
            'articles', 'node_experts', 'threads.duplicate_of', 'threads.reply_to_post_id', 'posts.hold_reason',
        ],
        'Logs and history of the old forum stay with it.' => ['moderation_log', 'admin_log', 'thread_events', 'mail_log'],
        'Somebody who waits starts again here: a link or an answer of the old forum would not work.' => ['invitations', 'registration_requests', 'registration_blocks', 'contact_messages', 'contact_entries', 'users.deletion_requested_at'],
        'Unfinished texts are deleted here after a while.' => ['drafts', 'early_posts'],
        'Old addresses lead on without it.' => ['thread_redirects'],
        'The board works with it from one moment to the next.' => ['migrations', 'jobs', 'leases', 'system_state', 'visitor_activity', 'rate_limits', 'webhook_deliveries', 'staff_alert_state', 'batch_jobs', 'file_deletions'],
    ];

    /**
     * What a column holds when nobody chose anything, where that is neither 0 nor nothing.
     *
     * @var array<string, string|list<string>>
     */
    private const array USUAL = [
        'users.state' => 'valid', 'users.primary_group_id' => '2', 'users.timezone' => 'UTC', 'users.locale' => 'en', 'users.show_online' => '1', 'users.allow_conversations' => '1', 'users.profile_posts_from' => 'members',
        'user_groups.access' => 'internal', 'nodes.node_type' => 'forum', 'nodes.forum_mode' => 'discussions', 'nodes.default_sort' => 'last_post', 'nodes.allow_posting' => '1', 'nodes.count_messages' => '1',
        'threads.thread_type' => 'discussion', 'threads.state' => 'visible', 'threads.suggestion_status' => ['', 'open'], 'posts.state' => 'visible', 'polls.max_choices' => '1', 'polls.results' => 'always',
    ];

    /** @var array<string, int> table => how many rows it had, or the last id */
    private array $before = [];

    /**
     * @param array<string, true> $columns "table.column" of the board's own
     */
    public function __construct(private readonly Connection $db, private readonly string $source, private readonly array $columns)
    {
        foreach (array_unique(array_map(self::table(...), array_keys(self::CONTENT))) as $table) {
            $this->before[$table] = (int) $db->scalar($this->hasIds($table) ? "SELECT MAX(id) FROM {$table}" : "SELECT COUNT(*) FROM {$table}");
        }
    }

    /**
     * After an import: what it should have filled and did not, and what it
     * did although a reason says it cannot.
     *
     * @return array{missing: list<string>, unexpected: list<string>}
     */
    public function problems(): array
    {
        $problems = ['missing' => [], 'unexpected' => []];
        foreach (self::CONTENT as $what => $reasons) {
            $excused = isset($reasons[$this->source]) || in_array($what, self::LACKING[$this->source] ?? [], true);
            if ($this->filled($what) === $excused) {
                $problems[$excused ? 'unexpected' : 'missing'][] = $what;
            }
        }
        return $problems;
    }

    private function filled(string $what): bool
    {
        $table = self::table($what);
        $column = substr($what, strlen($table) + 1);
        $new = $this->hasIds($table) ? "id > {$this->before[$table]}" : '1 = 1';
        if ($column === '') {
            $rows = (int) $this->db->scalar("SELECT COUNT(*) FROM {$table} WHERE {$new}");
            return $this->hasIds($table) ? $rows > 0 : $rows > $this->before[$table];
        }
        $usual = (array) (self::USUAL[$what] ?? ['', '0']);
        return array_any(
            $this->db->column("SELECT DISTINCT {$column} FROM {$table} WHERE {$new}"),
            static fn (int|float|string|bool|null $value): bool => !in_array(is_bool($value) ? (string) (int) $value : (string) $value, $usual, true),
        );
    }

    private static function table(string $what): string
    {
        return explode('.', $what)[0];
    }

    private function hasIds(string $table): bool
    {
        return isset($this->columns["{$table}.id"]);
    }
}
