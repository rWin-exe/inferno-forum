<?php

declare(strict_types=1);

namespace Inferno\Group;

use Inferno\Support\Str;

/** A user group as members see it on its page. */
final readonly class Group
{
    public function __construct(
        public int $id,
        public string $title,
        public string $style,
        public GroupAccess $access,
        public string $description,
        public string $descriptionHtml,
        public int $renderVersion,
        public string $mentionName,
        public bool $isStaff,
        /** Its title as the administrators wrote it, for what is not in one reader's language alone. */
        public string $originalTitle,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row user_groups columns
     * @param string|null $originalTitle where the row has a translation
     */
    public static function fromRow(array $row, ?string $originalTitle = null): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            style: (string) $row['style'],
            access: GroupAccess::tryFrom((string) $row['access']) ?? GroupAccess::Internal,
            description: (string) ($row['description'] ?? ''),
            descriptionHtml: (string) ($row['description_html'] ?? ''),
            renderVersion: (int) $row['render_version'],
            mentionName: (string) $row['mention_name'],
            isStaff: (bool) $row['is_staff'],
            originalTitle: $originalTitle ?? (string) $row['title'],
        );
    }

    /** The same in every language, as addresses are shared. */
    public function slug(): string
    {
        return Str::slug($this->originalTitle);
    }
}
