<?php

declare(strict_types=1);

namespace Inferno\Attachment;

final class Attachment
{
    public function __construct(
        public readonly int $id,
        public readonly int $userId,
        public readonly string $contentType,
        public readonly int $contentId,
        public readonly string $tempKey,
        public readonly string $filename,
        public readonly string $extension,
        public readonly string $mime,
        public readonly int $fileSize,
        public readonly int $width,
        public readonly int $height,
        public readonly string $fileHash,
        public readonly string $storageKey,
        public readonly bool $hasThumbnail,
        public readonly int $viewCount,
        public readonly int $createdAt,
        /** Whether it is a GIF that moves. */
        public readonly bool $animated = false,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'], (int) $row['user_id'], (string) $row['content_type'], (int) $row['content_id'],
            (string) $row['temp_key'], (string) $row['filename'], (string) $row['extension'], (string) $row['mime'],
            (int) $row['file_size'], (int) $row['width'], (int) $row['height'], (string) $row['file_hash'],
            (string) $row['storage_key'], (bool) $row['has_thumbnail'], (int) $row['view_count'], (int) $row['created_at'],
            (bool) $row['animated'],
        );
    }

    public bool $isImage {
        get => str_starts_with($this->mime, 'image/');
    }
}
