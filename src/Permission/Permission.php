<?php

declare(strict_types=1);

namespace Inferno\Permission;

/**
 * Every permission in the system. The value prefix determines the scope:
 * "forum." and "forum_mod." permissions are node scoped, all others global.
 *
 * Compiled permission sets store one bit per permission (per scope), so
 * checks are a single bitwise AND. Never reorder cases without bumping
 * nothing else: the compiled cache embeds a definition hash and rebuilds.
 */
enum Permission: string
{
    // General
    case ViewBoard = 'general.view';
    case ViewProfiles = 'general.view_profiles';
    case ViewMemberList = 'general.view_member_list';
    case ViewOnline = 'general.view_online';
    case Search = 'general.search';
    case EditProfile = 'general.edit_profile';
    case UploadAvatar = 'general.upload_avatar';
    case CustomTitle = 'general.custom_title';
    case UseSignature = 'general.signature';
    case Report = 'general.report';
    case BypassFloodCheck = 'general.bypass_flood';
    case UseClosedBoard = 'general.use_closed_board';
    case ChangeUsername = 'general.change_username';
    case PostOnProfiles = 'general.profile_post';
    case CreateApiKeys = 'general.api_keys';
    case InvitePeople = 'general.invite';

    // Conversations
    case StartConversations = 'conversation.start';
    case ReplyConversations = 'conversation.reply';
    case AttachInConversations = 'conversation.attach';

    // Forum content (node scope)
    case ViewNode = 'forum.view';
    case ViewThreads = 'forum.view_threads';
    /** Without it, only the threads one started can be read (forums for applications or support). */
    case ViewOthersThreads = 'forum.view_others_threads';
    case PostThread = 'forum.post_thread';
    case PostReply = 'forum.post_reply';
    case React = 'forum.react';
    case VoteAnswers = 'forum.vote_answers';
    case VoteSuggestions = 'forum.vote_suggestions';
    case EditOwnPost = 'forum.edit_own_post';
    case DeleteOwnPost = 'forum.delete_own_post';
    case DeleteOwnThread = 'forum.delete_own_thread';
    case EditOwnThreadTitle = 'forum.edit_own_thread_title';
    case UploadAttachments = 'forum.upload_attachments';
    case ViewAttachments = 'forum.view_attachments';
    case BypassModeration = 'forum.bypass_moderation';
    case CreatePoll = 'forum.poll_create';
    case VotePoll = 'forum.poll_vote';
    case TagThreads = 'forum.tag_threads';
    case ScheduleThreads = 'forum.schedule_threads';

    // Forum moderation (node scope)
    case ModViewDeleted = 'forum_mod.view_deleted';
    case ModViewModerated = 'forum_mod.view_moderated';
    case ModApprove = 'forum_mod.approve';
    case ModLockThreads = 'forum_mod.lock';
    case ModStickThreads = 'forum_mod.stick';
    case ModFeatureThreads = 'forum_mod.feature';
    case ModSinkThreads = 'forum_mod.sink';
    case ModMoveThreads = 'forum_mod.move';
    case ModEditAny = 'forum_mod.edit_any';
    case ModSuggestionStatus = 'forum_mod.suggestion_status';
    case ModDeleteAny = 'forum_mod.delete_any';
    case ModHardDelete = 'forum_mod.hard_delete';
    case ModViewIps = 'forum_mod.view_ips';
    case ModTagAny = 'forum_mod.tag_any';
    case ModReplyBan = 'forum_mod.reply_ban';

    // Board moderation
    case ModHandleReports = 'moderation.reports';
    case ModBanMembers = 'moderation.ban';
    case ModWarnMembers = 'moderation.warn';
    case ModViewLog = 'moderation.view_log';
    case ModProfilePosts = 'moderation.profile_posts';
    case ModApproveRegistrations = 'moderation.approve_registrations';
    case ModEditProfiles = 'moderation.edit_profiles';
    case ModHandleContact = 'moderation.contact';

    // Administration
    case AdminAccess = 'admin.access';
    case AdminNodes = 'admin.nodes';
    case AdminMembers = 'admin.members';
    case AdminGroups = 'admin.groups';
    case AdminSettings = 'admin.settings';
    case AdminLogs = 'admin.logs';
    case AdminTools = 'admin.tools';

    public function scope(): Scope
    {
        return str_starts_with($this->value, 'forum') ? Scope::Node : Scope::Global;
    }

    /** Category used to group permissions in the Admin CP. */
    public function category(): string
    {
        return strstr($this->value, '.', true) ?: 'general';
    }

    /** Bit mask of this permission within its scope. */
    public function mask(): int
    {
        return 1 << PermissionBits::of($this);
    }

    /**
     * @return list<self>
     */
    public static function inScope(Scope $scope): array
    {
        return array_values(array_filter(self::cases(), static fn (self $p): bool => $p->scope() === $scope));
    }

    /** Fingerprint of the definitions; compiled sets are rebuilt when it changes. */
    public static function definitionHash(): string
    {
        return substr(hash('xxh128', implode(',', array_column(self::cases(), 'value'))), 0, 16);
    }

}
