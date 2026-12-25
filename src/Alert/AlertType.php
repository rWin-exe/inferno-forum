<?php

declare(strict_types=1);

namespace Inferno\Alert;

enum AlertType: string
{
    case Reply = 'reply';
    case Mention = 'mention';
    /** A group the member belongs to was mentioned. */
    case GroupMention = 'group_mention';
    case Quote = 'quote';
    case Reaction = 'reaction';
    case ThreadMoved = 'thread_moved';
    /** The team featured the member's thread. */
    case ThreadFeatured = 'thread_featured';
    /** The team said what becomes of a suggestion the member made, supports or watches. */
    case SuggestionStatus = 'suggestion_status';
    case ContentApproved = 'approved';
    /** A moderator deleted something the member wrote, and chose to say so. */
    case ContentDeleted = 'deleted';
    /** A moderator did not approve something the member wrote, and chose to say so. */
    case ContentRejected = 'rejected';
    case Solution = 'solution';
    case ForumThread = 'forum_thread';
    case Warning = 'warning';
    case TagThread = 'tag_thread';
    case Trophy = 'trophy';
    case ReplyBan = 'reply_ban';
    case ReportAssigned = 'report_assigned';
    case Follow = 'follow';
    case FollowedThread = 'followed_thread';
    case ProfilePost = 'profile_post';
    case Expert = 'expert';
    /** A thread the member scheduled could not be published. */
    case ScheduledFailed = 'scheduled_failed';
    /** What the member wrote before signing in could not be posted. */
    case EarlyPostFailed = 'early_post_failed';
    /** A moderator removed part of the member's profile. */
    case ProfileCleaned = 'profile_cleaned';
    /** A moderator took back a warning the member had received. */
    case WarningWithdrawn = 'warning_withdrawn';
    /** Someone asks to join a group the member leads. */
    case GroupRequest = 'group_request';
    /** A group's leader invites the member. */
    case GroupInvite = 'group_invite';
    /** What became of the member's request, or a leader took them out of a group. */
    case GroupAccepted = 'group_accepted';
    case GroupDeclined = 'group_declined';
    case GroupRemoved = 'group_removed';
    /** An administrator made the member a leader of a group. */
    case GroupLeader = 'group_leader';
    /** Someone the member invited to the board is now a member. */
    case Invited = 'invited';

    /** Whether members may turn this alert off; moderation outcomes always reach them. */
    public function isOptional(): bool
    {
        return !in_array($this, [
            self::Warning, self::ContentDeleted, self::ContentRejected, self::ReplyBan, self::ReportAssigned, self::ScheduledFailed, self::EarlyPostFailed, self::ProfileCleaned, self::WarningWithdrawn,
            self::GroupAccepted, self::GroupDeclined, self::GroupRemoved, self::GroupLeader,
        ], true);
    }

    /** Sent by the board or in the team's name rather than by a member: shown with the alert's icon instead of an avatar. */
    public function isFromBoard(): bool
    {
        return in_array($this, [
            self::Trophy, self::Expert, self::ScheduledFailed, self::EarlyPostFailed, self::ContentDeleted, self::ContentRejected,
            self::SuggestionStatus, self::GroupAccepted, self::GroupDeclined, self::GroupRemoved, self::GroupLeader,
        ], true);
    }

    /**
     * @return list<self>
     */
    public static function optional(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => $type->isOptional()));
    }

    public function icon(): string
    {
        return match ($this) {
            self::Reply => 'message',
            self::Mention => 'at-sign',
            self::GroupMention => 'users',
            self::Quote => 'quote',
            self::Reaction => 'heart',
            self::ThreadMoved => 'move',
            self::ThreadFeatured => 'star',
            self::SuggestionStatus => 'lightbulb',
            self::ContentApproved => 'check',
            self::ContentDeleted => 'trash',
            self::ContentRejected => 'x',
            self::Solution => 'check-circle',
            self::ForumThread => 'message-plus',
            self::Warning => 'gavel',
            self::TagThread => 'tag',
            self::Trophy => 'trophy',
            self::ReplyBan => 'user-x',
            self::ReportAssigned => 'flag',
            self::Follow => 'user-plus',
            self::FollowedThread => 'message-plus',
            self::ProfilePost => 'message',
            self::Expert => 'award',
            self::ScheduledFailed => 'calendar-clock',
            self::EarlyPostFailed => 'send',
            self::ProfileCleaned => 'edit',
            self::WarningWithdrawn => 'check-circle',
            self::GroupRequest => 'user-plus',
            self::GroupInvite => 'mail',
            self::GroupAccepted => 'user-check',
            self::GroupDeclined, self::GroupRemoved => 'user-x',
            self::GroupLeader => 'award',
            self::Invited => 'user-plus',
        };
    }
}
