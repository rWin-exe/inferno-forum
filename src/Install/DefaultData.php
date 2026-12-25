<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Forum\ForumMode;
use Inferno\Layout\BlockKind;
use Inferno\Layout\BlockPlace;
use Inferno\Layout\MenuPlace;
use Inferno\Layout\StandardLink;
use Inferno\Permission\Permission;
use Inferno\User\SystemGroup;

/**
 * The out-of-the-box configuration of a new board.
 */
final class DefaultData
{
    /**
     * What they are called is in the phrases "defaults.group_{name}" and
     * "defaults.group_{name}_title" (see DefaultNames).
     *
     * @return list<array{id: int, name: string, style: string, display_priority: int, is_staff: bool, ladder_titles: bool}>
     */
    public static function groups(): array
    {
        return [
            ['id' => SystemGroup::Guest->value, 'name' => 'guests', 'style' => '', 'display_priority' => 0, 'is_staff' => false, 'ladder_titles' => false],
            ['id' => SystemGroup::Registered->value, 'name' => 'registered', 'style' => '', 'display_priority' => 100, 'is_staff' => false, 'ladder_titles' => true],
            ['id' => SystemGroup::Administrator->value, 'name' => 'administrators', 'style' => 'admin', 'display_priority' => 1000, 'is_staff' => true, 'ladder_titles' => false],
            ['id' => SystemGroup::Moderator->value, 'name' => 'moderators', 'style' => 'moderator', 'display_priority' => 900, 'is_staff' => true, 'ladder_titles' => false],
        ];
    }

    /**
     * Global permission grants per group (node permissions given here act
     * as defaults for every forum).
     *
     * @return array<int, list<Permission>>
     */
    public static function grants(): array
    {
        $guest = [
            Permission::ViewBoard, Permission::ViewProfiles, Permission::ViewMemberList, Permission::ViewOnline, Permission::Search,
            Permission::ViewNode, Permission::ViewThreads, Permission::ViewOthersThreads, Permission::ViewAttachments,
        ];
        $registered = [
            ...$guest,
            Permission::EditProfile, Permission::ChangeUsername, Permission::UploadAvatar, Permission::UseSignature, Permission::Report, Permission::PostOnProfiles,
            Permission::StartConversations, Permission::ReplyConversations, Permission::AttachInConversations,
            Permission::PostThread, Permission::PostReply, Permission::React, Permission::VoteAnswers, Permission::VoteSuggestions, Permission::EditOwnPost, Permission::DeleteOwnPost,
            Permission::DeleteOwnThread, Permission::EditOwnThreadTitle, Permission::UploadAttachments,
            Permission::CreatePoll, Permission::VotePoll, Permission::TagThreads,
        ];
        $moderator = [
            ...$registered,
            Permission::BypassFloodCheck, Permission::UseClosedBoard, Permission::CustomTitle, Permission::BypassModeration, Permission::CreateApiKeys, Permission::InvitePeople,
            Permission::ModViewDeleted, Permission::ModViewModerated, Permission::ModApprove, Permission::ModLockThreads,
            Permission::ModStickThreads, Permission::ModFeatureThreads, Permission::ModSinkThreads, Permission::ModMoveThreads, Permission::ModEditAny, Permission::ModSuggestionStatus, Permission::ModDeleteAny,
            Permission::ModViewIps, Permission::ModTagAny, Permission::ModReplyBan, Permission::ScheduleThreads, Permission::ModHandleReports, Permission::ModViewLog, Permission::ModBanMembers, Permission::ModWarnMembers, Permission::ModProfilePosts, Permission::ModApproveRegistrations, Permission::ModEditProfiles,
        ];

        return [
            SystemGroup::Guest->value => $guest,
            SystemGroup::Registered->value => $registered,
            SystemGroup::Moderator->value => $moderator,
            SystemGroup::Administrator->value => Permission::cases(),
        ];
    }

    /**
     * The reactions a board starts with. Their phrase shows each name in the
     * reader's language until an administrator renames the reaction.
     *
     * @return list<array{title: string, emoji: string, score: int, phrase: string}>
     */
    public static function reactions(): array
    {
        return [
            ['title' => 'Like', 'emoji' => '👍', 'score' => 1, 'phrase' => 'like'],
            ['title' => 'Love', 'emoji' => '❤️', 'score' => 1, 'phrase' => 'love'],
            ['title' => 'Fire', 'emoji' => '🔥', 'score' => 1, 'phrase' => 'fire'],
            ['title' => 'Haha', 'emoji' => '😂', 'score' => 1, 'phrase' => 'haha'],
            ['title' => 'Wow', 'emoji' => '😮', 'score' => 1, 'phrase' => 'wow'],
            ['title' => 'Sad', 'emoji' => '😢', 'score' => 0, 'phrase' => 'sad'],
        ];
    }

    /**
     * Categories with their forums. "staff_only_threads" forums only accept
     * new threads from staff (registered members may still reply). A forum
     * without a "mode" is for discussions. What they are called is in the
     * phrases "defaults.forum_{name}" and "defaults.forum_{name}_description"
     * (see DefaultNames).
     *
     * @return list<array{name: string, forums: list<array{name: string, icon: string, staff_only_threads?: bool, mode?: ForumMode}>}>
     */
    public static function nodes(): array
    {
        return [
            ['name' => 'welcome', 'forums' => [
                ['name' => 'announcements', 'icon' => 'megaphone', 'staff_only_threads' => true],
                ['name' => 'introductions', 'icon' => 'hand'],
            ]],
            ['name' => 'community', 'forums' => [
                ['name' => 'general', 'icon' => 'messages'],
                ['name' => 'showcase', 'icon' => 'sparkles'],
                ['name' => 'off_topic', 'icon' => 'coffee'],
            ]],
            ['name' => 'support', 'forums' => [
                ['name' => 'questions', 'icon' => 'life-buoy', 'mode' => ForumMode::Questions],
                ['name' => 'ideas', 'icon' => 'lightbulb', 'mode' => ForumMode::Suggestions],
            ]],
        ];
    }

    /**
     * What the main menu and the footer lead to. The board's pages count as 0
     * and up in the same order (see Menu), so what comes before them has a
     * negative one, and what comes after them a high one.
     *
     * @return list<array{place: MenuPlace, link: StandardLink, order: int}>
     */
    public static function menus(): array
    {
        return [
            ['place' => MenuPlace::Main, 'link' => StandardLink::Forums, 'order' => -30],
            ['place' => MenuPlace::Main, 'link' => StandardLink::WhatsNew, 'order' => -20],
            ['place' => MenuPlace::Main, 'link' => StandardLink::Members, 'order' => -10],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Forums, 'order' => -90],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::WhatsNew, 'order' => -80],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Members, 'order' => -70],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Online, 'order' => -60],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Team, 'order' => -50],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Groups, 'order' => -40],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Terms, 'order' => -30],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Privacy, 'order' => -20],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Contact, 'order' => 1010],
            ['place' => MenuPlace::Footer, 'link' => StandardLink::Formatting, 'order' => 1020],
        ];
    }

    /**
     * What stands around the forum list, in this order.
     *
     * @return list<array{place: BlockPlace, kind: BlockKind, items: int}> items: how many entries it shows, where it counts them
     */
    public static function blocks(): array
    {
        return [
            ['place' => BlockPlace::Top, 'kind' => BlockKind::Featured, 'items' => 0],
            ['place' => BlockPlace::Sidebar, 'kind' => BlockKind::Online, 'items' => 0],
            ['place' => BlockPlace::Sidebar, 'kind' => BlockKind::Birthdays, 'items' => 0],
            ['place' => BlockPlace::Sidebar, 'kind' => BlockKind::LatestPosts, 'items' => 6],
            ['place' => BlockPlace::Sidebar, 'kind' => BlockKind::Statistics, 'items' => 0],
        ];
    }
}
