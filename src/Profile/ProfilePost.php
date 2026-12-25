<?php

declare(strict_types=1);

namespace Inferno\Profile;

use Inferno\User\UserSummary;
use Inferno\View\SafeHtml;

use function Inferno\View\message_html;

/** A short message on a member's profile. */
final readonly class ProfilePost
{
    public const string VISIBLE = 'visible';
    public const string DELETED = 'deleted';

    public function __construct(
        public int $id,
        public int $profileUserId,
        public int $userId,
        public string $username,
        public string $message,
        public string $messageHtml,
        public int $renderVersion,
        public string $state,
        public string $ip,
        public int $createdAt,
        public int $deletedAt,
        public int $deletedByUserId,
        /** The author with avatar and style, when loaded for display. */
        public ?UserSummary $author = null,
        /** The member whose profile it is on, when loaded for lists across profiles. */
        public ?UserSummary $profileOwner = null,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row profile_posts.* plus optional author_* and owner_* columns
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            profileUserId: (int) $row['profile_user_id'],
            userId: (int) $row['user_id'],
            username: (string) $row['username'],
            message: (string) $row['message'],
            messageHtml: (string) $row['message_html'],
            renderVersion: (int) $row['render_version'],
            state: (string) $row['state'],
            ip: (string) ($row['ip'] ?? ''),
            createdAt: (int) $row['created_at'],
            deletedAt: (int) ($row['deleted_at'] ?? 0),
            deletedByUserId: (int) ($row['deleted_by_user_id'] ?? 0),
            author: array_key_exists('author_avatar_version', $row)
                ? new UserSummary((int) $row['user_id'], (string) $row['username'], (int) ($row['author_avatar_version'] ?? 0), (string) ($row['author_style'] ?? ''))
                : null,
            profileOwner: array_key_exists('owner_username', $row) && $row['owner_username'] !== null
                ? new UserSummary((int) $row['profile_user_id'], (string) $row['owner_username'], (int) ($row['owner_avatar_version'] ?? 0), (string) ($row['owner_style'] ?? ''))
                : null,
        );
    }

    public function isVisible(): bool
    {
        return $this->state === self::VISIBLE;
    }

    public function html(): SafeHtml
    {
        return message_html($this->messageHtml);
    }

    public function withHtml(string $html, int $version): self
    {
        return new self(
            $this->id, $this->profileUserId, $this->userId, $this->username, $this->message, $html, $version, $this->state,
            $this->ip, $this->createdAt, $this->deletedAt, $this->deletedByUserId, $this->author, $this->profileOwner,
        );
    }
}
