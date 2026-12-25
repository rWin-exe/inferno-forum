<?php

declare(strict_types=1);

namespace Inferno\Webhook;

/**
 * What webhooks can be told about. Only content guests may see is sent, so
 * nothing from a private forum ever leaves the board this way.
 */
enum WebhookEvent: string
{
    case ThreadCreated = 'thread.created';
    case PostCreated = 'post.created';
    /** Something about a thread changed that its readers see, or it can be read again. */
    case ThreadUpdated = 'thread.updated';
    /** Guests can no longer read a thread: deleted, moved out of sight or held back. */
    case ThreadDeleted = 'thread.deleted';
    case PostUpdated = 'post.updated';
    case PostDeleted = 'post.deleted';
    /** A new account became active (after confirmation and approval, where required). */
    case MemberJoined = 'member.joined';
    case MemberDeleted = 'member.deleted';
    /** Sent by the "Send test" button. */
    case Ping = 'ping';

    /**
     * @return list<self> the events a webhook can subscribe to
     */
    public static function subscribable(): array
    {
        return [
            self::ThreadCreated, self::ThreadUpdated, self::ThreadDeleted,
            self::PostCreated, self::PostUpdated, self::PostDeleted,
            self::MemberJoined, self::MemberDeleted,
        ];
    }
}
