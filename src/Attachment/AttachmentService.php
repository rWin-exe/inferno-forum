<?php

declare(strict_types=1);

namespace Inferno\Attachment;

use Inferno\Database\Connection;
use Inferno\Http\UploadedFile;
use Inferno\Kernel\Clock;
use Inferno\Media\Raster;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Storage\FileRemover;
use Inferno\Storage\StorageException;
use Inferno\Storage\Stores;
use Inferno\Support\Ini;
use Inferno\Support\Logger;
use Inferno\Support\Str;

use function Inferno\View\bytes;

/**
 * Validates, stores and serves file attachments.
 *
 * - The type is detected from content (finfo) and must match the extension.
 * - JPEG, PNG and WebP (and AVIF where GD supports it) are decoded and
 *   re-encoded with GD: this strips EXIF/GPS metadata and destroys polyglot
 *   payloads hidden in image files. GIFs are rebuilt block by block
 *   (GifSanitizer) so animations survive while comments, metadata blocks
 *   and trailing data do not.
 * - Images are cleaned in temporary files; only the result is stored. New
 *   ones with a side longer than the board allows are scaled down; imported
 *   ones keep their size.
 * - Files live in the attachment store (storage/attachments, outside the web
 *   root, or a private S3 bucket) under random names; downloads go through
 *   a permission-checked controller.
 */
final class AttachmentService
{
    /** Extension => accepted detected MIME types. */
    private const array TYPES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'gif' => ['image/gif'],
        'webp' => ['image/webp'], 'avif' => ['image/avif'], 'pdf' => ['application/pdf'],
        'txt' => ['text/plain'], 'zip' => ['application/zip', 'application/x-zip-compressed'],
        'mp4' => ['video/mp4'], 'webm' => ['video/webm'], 'mp3' => ['audio/mpeg'],
    ];
    private const int MAX_PIXELS = 40_000_000;
    private const int THUMBNAIL_WIDTH = 480;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Settings $settings,
        private readonly Stores $stores,
        private readonly FileRemover $remover,
        private readonly Logger $logger,
    ) {
    }

    public function upload(int $userId, UploadedFile $file, string $tempKey): Attachment
    {
        // PHP may take less than the board: trying again would not help then.
        $maxBytes = min($this->settings->int(Setting::MaxAttachmentKilobytes) * 1024, Ini::largestUpload());
        if ($file->isTooLargeForPhp() || $file->size > $maxBytes || ($file->isValid() && (filesize($file->path) ?: 0) > $maxBytes)) {
            throw new AttachmentException('attachments.too_large', ['max' => intdiv($maxBytes, 1024)]);
        }
        if (!$file->isValid()) {
            throw new AttachmentException('attachments.upload_failed');
        }

        $filename = $this->sanitizeFilename($file->clientName);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $allowed = preg_split('/[\s,]+/', strtolower($this->settings->string(Setting::AttachmentExtensions)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($extension === '' || !in_array($extension, $allowed, true) || !isset(self::TYPES[$extension])) {
            throw new AttachmentException('attachments.type_not_allowed', ['extensions' => implode(', ', $allowed)]);
        }

        $mime = $file->detectedMimeType();
        if (!in_array($mime, self::TYPES[$extension], true)) {
            throw new AttachmentException('attachments.content_mismatch');
        }

        $pending = (int) $this->db->scalar('SELECT COUNT(*) FROM attachments WHERE temp_key = ? AND user_id = ?', [$tempKey, $userId]);
        if ($pending >= $this->settings->int(Setting::MaxAttachmentsPerPost)) {
            throw new AttachmentException('attachments.too_many');
        }

        $quota = $this->quota($userId);
        if ($quota > 0) {
            $used = $this->usage($userId)['bytes'];
            if ($used + max($file->size, filesize($file->path) ?: 0) > $quota) {
                throw self::quotaFull($used, $quota);
            }
        }

        $attachment = $this->store($file->path, $filename, $extension, $mime, $userId, $tempKey, $this->clock->timestamp(), $this->settings->int(Setting::MaxImageSide));
        // Count again with the file stored (cleaned images change size, and two
        // uploads at once both pass the check above): the space is never overrun.
        if ($quota > 0) {
            $used = $this->usage($userId)['bytes'];
            if ($used > $quota) {
                $this->delete($attachment);
                throw self::quotaFull($used - $attachment->fileSize, $quota);
            }
        }
        return $attachment;
    }

    /**
     * The upload space a member may fill, in bytes; 0 for no limit. The most
     * generous of their groups counts, and a group without a limit lifts it.
     */
    public function quota(int $userId): int
    {
        $limits = array_map(intval(...), $this->db->column(
            'SELECT g.upload_quota_mb FROM user_groups g
              WHERE g.id = (SELECT u.primary_group_id FROM users u WHERE u.id = ?)
                 OR g.id IN (SELECT m.group_id FROM user_group_members m WHERE m.user_id = ?)',
            [$userId, $userId],
        ));
        return $limits === [] || in_array(0, $limits, true) ? 0 : max($limits) * 1_048_576;
    }

    private static function quotaFull(int $used, int $quota): AttachmentException
    {
        return new AttachmentException('attachments.quota_full', ['used' => bytes(max(0, $used)), 'quota' => bytes($quota)]);
    }

    /**
     * Adds a file another forum kept (an import). It is copied and never
     * changed; images are cleaned like uploads. The board's size and type
     * settings do not apply: they are for new uploads.
     *
     * @throws AttachmentException when the board cannot serve the file's type, or the image is broken
     */
    public function import(string $path, string $filename, int $userId, string $tempKey, int $createdAt, int $downloads = 0): Attachment
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new AttachmentException('attachments.upload_failed');
        }
        $filename = $this->sanitizeFilename($filename);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!isset(self::TYPES[$extension]) || !in_array($mime, self::TYPES[$extension], true)) {
            throw new AttachmentException('attachments.content_mismatch');
        }
        $attachment = $this->store($path, $filename, $extension, $mime, $userId, $tempKey, $createdAt);
        if ($downloads > 0) {
            $this->db->update('attachments', ['view_count' => $downloads], ['id' => $attachment->id]);
        }
        return $attachment;
    }

    /**
     * Puts a checked file into storage and records it.
     *
     * @param int $longestSide pictures with a longer side are scaled down to it (0 for any size)
     */
    private function store(string $source, string $filename, string $extension, string $mime, int $userId, string $tempKey, int $createdAt, int $longestSide = 0): Attachment
    {
        $storageKey = gmdate('Y/m', $createdAt) . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
        // What is stored: a cleaned copy of an image, any other file as it came.
        $file = $source;
        $thumbnail = null;
        $temporary = [];
        $width = 0;
        $height = 0;
        $animated = false;
        try {
            if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)) {
                // AVIF is only accepted when GD can decode and re-encode it (metadata must not survive).
                if ($mime === 'image/avif' && !self::canReencodeAvif()) {
                    throw new AttachmentException('attachments.avif_unsupported');
                }
                $temporary[] = $file = $this->temporary();
                [$width, $height] = $this->reencode($source, $file, $mime, $longestSide);
                $temporary[] = $preview = $this->temporary();
                $thumbnail = $this->thumbnail($file, $preview) ? $preview : null;
            } elseif ($mime === 'image/gif') {
                // Re-encoding would flatten animations: rebuild the GIF block by block instead,
                // dropping comments, metadata blocks and trailing data.
                $info = @getimagesize($source);
                $sanitizer = new GifSanitizer();
                $clean = $info === false ? null : $sanitizer->sanitize((string) file_get_contents($source));
                if ($info === false || $clean === null || $info[0] * $info[1] > self::MAX_PIXELS) {
                    throw new AttachmentException('attachments.invalid_image');
                }
                [$width, $height] = [$info[0], $info[1]];
                $temporary[] = $file = $this->temporary();
                if (file_put_contents($file, $clean) === false) {
                    throw new AttachmentException('attachments.upload_failed');
                }
                // Animated GIFs always get a still (the first frame), so posts can show them paused.
                $animated = $sanitizer->frames > 1;
                $temporary[] = $preview = $this->temporary();
                $thumbnail = $this->thumbnail($file, $preview, still: $animated) ? $preview : null;
            }
            $size = filesize($file) ?: 0;
            $hash = hash_file('sha256', $file) ?: '';
            try {
                $this->stores->attachments->put($storageKey, $file, $mime);
                if ($thumbnail !== null) {
                    $this->stores->attachments->put($storageKey . '.thumb.webp', $thumbnail, 'image/webp');
                }
            } catch (StorageException $e) {
                $this->logger->error('An upload could not be stored.', ['error' => $e->getMessage()]);
                $this->remover->remove('attachments', ...self::keys($storageKey, $thumbnail !== null));
                throw new AttachmentException('attachments.upload_failed');
            }
        } finally {
            foreach ($temporary as $path) {
                @unlink($path);
            }
        }

        $values = [
            'user_id' => $userId,
            'content_type' => 'post',
            'content_id' => 0,
            'temp_key' => $tempKey,
            'filename' => $filename,
            'extension' => $extension,
            'mime' => $mime,
            'file_size' => $size,
            'width' => $width,
            'height' => $height,
            'file_hash' => $hash,
            'storage_key' => $storageKey,
            'has_thumbnail' => $thumbnail !== null,
            'animated' => $animated,
            'view_count' => 0,
            'created_at' => $createdAt,
        ];
        try {
            $id = $this->db->insert('attachments', $values);
        } catch (\Throwable $e) {
            $this->remover->remove('attachments', ...self::keys($storageKey, $thumbnail !== null));
            throw $e;
        }
        return Attachment::fromRow(['id' => $id, ...$values]);
    }

    /** A temporary file to clean an image in. */
    private function temporary(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inferno-upload-');
        if ($path === false) {
            throw new AttachmentException('attachments.upload_failed');
        }
        return $path;
    }

    /**
     * @return list<string> the keys an attachment's file and its thumbnail take up in the store
     */
    public static function keys(string $storageKey, bool $hasThumbnail): array
    {
        return $hasThumbnail ? [$storageKey, $storageKey . '.thumb.webp'] : [$storageKey];
    }

    public function find(int $id): ?Attachment
    {
        $row = $this->db->first('SELECT * FROM attachments WHERE id = ?', [$id]);
        return $row === null ? null : Attachment::fromRow($row);
    }

    /**
     * Pending uploads of a draft, so the editor can show them again.
     *
     * @return list<Attachment>
     */
    public function pending(string $tempKey, int $userId): array
    {
        return $tempKey === '' ? [] : array_map(Attachment::fromRow(...), $this->db->select(
            'SELECT * FROM attachments WHERE temp_key = ? AND user_id = ? AND content_id = 0 ORDER BY id',
            [$tempKey, $userId],
        ));
    }

    /** Puts the uploads waiting under one key to those waiting under another: two texts become one. */
    public function joinPending(string $from, string $to, int $userId): void
    {
        $this->db->execute('UPDATE attachments SET temp_key = ? WHERE temp_key = ? AND user_id = ? AND content_id = 0', [$to, $from, $userId]);
    }

    /** Removes the uploads waiting under a key, for content that will not be posted after all. */
    public function discardPending(string $tempKey, int $userId): int
    {
        if ($tempKey === '') {
            return 0;
        }
        $count = 0;
        foreach ($this->pending($tempKey, $userId) as $attachment) {
            $this->delete($attachment);
            $count++;
        }
        return $count;
    }

    /**
     * Binds the uploads of a draft to the saved content.
     *
     * @return list<int> associated attachment ids
     */
    public function associate(string $tempKey, int $userId, string $contentType, int $contentId): array
    {
        if ($tempKey === '') {
            return [];
        }
        $this->db->execute(
            "UPDATE attachments SET content_type = ?, content_id = ?, temp_key = '' WHERE temp_key = ? AND user_id = ? AND content_id = 0",
            [$contentType, $contentId, $tempKey, $userId],
        );
        return array_map(intval(...), $this->db->column('SELECT id FROM attachments WHERE content_type = ? AND content_id = ?', [$contentType, $contentId]));
    }

    /**
     * @param list<int> $contentIds
     * @return array<int, list<Attachment>> content id => attachments
     */
    public function forContent(string $contentType, array $contentIds): array
    {
        if ($contentIds === []) {
            return [];
        }
        $grouped = [];
        foreach ($this->db->select('SELECT * FROM attachments WHERE content_type = ? AND content_id IN (?) ORDER BY id', [$contentType, $contentIds]) as $row) {
            $grouped[(int) $row['content_id']][] = Attachment::fromRow($row);
        }
        return $grouped;
    }

    public function countFor(string $contentType, int $contentId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM attachments WHERE content_type = ? AND content_id = ?', [$contentType, $contentId]);
    }

    public function delete(Attachment $attachment): void
    {
        $this->forget([$attachment]);
        $this->discard([$attachment]);
    }

    /**
     * The first half of deleting files as part of a larger change: the board
     * no longer knows them. Once that change is saved, discard() removes
     * what they hold in storage, which could not be taken back.
     *
     * @param list<Attachment> $attachments
     */
    public function forget(array $attachments): void
    {
        if ($attachments !== []) {
            $this->db->execute('DELETE FROM attachments WHERE id IN (?)', [array_map(static fn (Attachment $a): int => $a->id, $attachments)]);
        }
    }

    /** @param list<Attachment> $attachments files the board has forgotten */
    public function discard(array $attachments): void
    {
        foreach ($attachments as $attachment) {
            $this->remover->remove('attachments', ...self::keys($attachment->storageKey, $attachment->hasThumbnail));
        }
    }

    /**
     * @param list<int> $contentIds
     */
    public function deleteForContent(string $contentType, array $contentIds): void
    {
        foreach ($this->forContent($contentType, $contentIds) as $attachments) {
            foreach ($attachments as $attachment) {
                $this->delete($attachment);
            }
        }
    }

    /**
     * A member's uploads, newest first, with the post and thread or the
     * conversation each is in (content_id 0: uploaded but not posted yet;
     * scheduled_id: waiting in a thread scheduled for later; draft_key:
     * waiting in a draft; participant_state: whether the member still takes
     * part in the conversation).
     *
     * @return list<array<string, scalar|null>>
     */
    public function forUser(int $userId, int $limit, int $offset): array
    {
        return $this->db->select(
            "SELECT a.*, p.id AS post_id, p.state AS post_state, p.user_id AS post_user_id,
                    t.id AS thread_id, t.title AS thread_title, t.state AS thread_state, t.user_id AS thread_user_id, t.node_id,
                    m.conversation_id, c.title AS conversation_title, cp.state AS participant_state,
                    (SELECT MIN(s.id) FROM scheduled_threads s
                     WHERE a.content_id = 0 AND s.attachment_key = a.temp_key AND s.attachment_key <> '' AND s.user_id = a.user_id) AS scheduled_id,
                    (SELECT MIN(d.draft_key) FROM drafts d
                     WHERE a.content_id = 0 AND d.user_id = a.user_id AND d.attachment_key = a.temp_key AND d.attachment_key <> '') AS draft_key
             FROM attachments a
             LEFT JOIN posts p ON a.content_type = 'post' AND p.id = a.content_id
             LEFT JOIN threads t ON t.id = p.thread_id
             LEFT JOIN conversation_messages m ON a.content_type = 'conversation_message' AND m.id = a.content_id
             LEFT JOIN conversations c ON c.id = m.conversation_id
             LEFT JOIN conversation_participants cp ON cp.conversation_id = m.conversation_id AND cp.user_id = a.user_id
             WHERE a.user_id = ? ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?",
            [$userId, $limit, $offset],
        );
    }

    /** @return array{count: int, bytes: int} how many files a member has uploaded, and their size */
    public function usage(int $userId): array
    {
        $row = $this->db->first('SELECT COUNT(*) AS files, COALESCE(SUM(file_size), 0) AS bytes FROM attachments WHERE user_id = ?', [$userId]) ?? [];
        return ['count' => (int) ($row['files'] ?? 0), 'bytes' => (int) ($row['bytes'] ?? 0)];
    }

    /**
     * Removes uploads never attached to content within a day; those of a
     * draft or a thread scheduled for later wait for it, those of a text
     * written while signed out for its author, and those of a running import
     * for their posts (the import removes what is left of them).
     */
    public function pruneOrphans(): int
    {
        $count = 0;
        $rows = $this->db->select(
            "SELECT a.* FROM attachments a WHERE a.content_id = 0 AND a.created_at < ? AND a.temp_key NOT LIKE 'import:%'
               AND NOT EXISTS (SELECT 1 FROM drafts d WHERE d.user_id = a.user_id AND d.attachment_key = a.temp_key AND d.attachment_key <> '')
               AND NOT EXISTS (SELECT 1 FROM scheduled_threads s WHERE s.attachment_key = a.temp_key AND s.attachment_key <> '' AND s.user_id = a.user_id)
               AND NOT EXISTS (SELECT 1 FROM early_posts e WHERE e.attachment_key = a.temp_key AND e.attachment_key <> '' AND e.user_id IN (0, a.user_id))",
            [$this->clock->timestamp() - 86400],
        );
        foreach ($rows as $row) {
            $this->delete(Attachment::fromRow($row));
            $count++;
        }
        return $count;
    }

    /**
     * The file, or its thumbnail, on this server's disk; null when
     * attachments are kept in a bucket.
     */
    public function localPath(Attachment $attachment, bool $thumbnail = false): ?string
    {
        return $this->stores->attachments->localPath($this->key($attachment, $thumbnail));
    }

    /**
     * Opens the file, or its thumbnail, for reading from byte $offset on.
     *
     * @return resource|null null when the file is missing
     * @throws StorageException when the store cannot be reached
     */
    public function open(Attachment $attachment, bool $thumbnail = false, int $offset = 0, ?int $length = null): mixed
    {
        return $this->stores->attachments->open($this->key($attachment, $thumbnail), $offset, $length);
    }

    /**
     * Copies the file to a path on this server (for a member's data export).
     *
     * @return bool false when the file is missing
     * @throws StorageException when the store cannot be reached
     */
    public function download(Attachment $attachment, string $target): bool
    {
        return $this->stores->attachments->download($attachment->storageKey, $target);
    }

    private function key(Attachment $attachment, bool $thumbnail): string
    {
        return $thumbnail && $attachment->hasThumbnail ? $attachment->storageKey . '.thumb.webp' : $attachment->storageKey;
    }

    public function recordView(int $id): void
    {
        $this->db->execute('UPDATE attachments SET view_count = view_count + 1 WHERE id = ?', [$id]);
    }

    private function sanitizeFilename(string $name): string
    {
        $name = Str::clean(basename(str_replace('\\', '/', $name)), multiline: false);
        $name = preg_replace('/[^\p{L}\p{N}._\- ()]+/u', '_', $name) ?? 'file';
        $name = mb_trim($name, " ._");
        return mb_substr($name === '' ? 'file' : $name, -120);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function reencode(string $source, string $target, string $mime, int $longestSide): array
    {
        $info = @getimagesize($source);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new AttachmentException('attachments.invalid_image');
        }
        $image = Raster::read($source) ?? throw new AttachmentException('attachments.invalid_image');
        if ($longestSide > 0) {
            $image = Raster::within($image, $longestSide);
        }

        if ($mime === 'image/png') {
            imagesavealpha($image, true);
        }
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($image, $target, 88),
            'image/png' => imagepng($image, $target, 7),
            'image/webp' => imagewebp($image, $target, 85),
            'image/avif' => imageavif($image, $target, 70),
            default => throw new AttachmentException('attachments.invalid_image'),
        };
        $size = [imagesx($image), imagesy($image)];
        if (!$ok) {
            throw new AttachmentException('attachments.upload_failed');
        }
        return $size;
    }

    private static function canReencodeAvif(): bool
    {
        return function_exists('imageavif') && (bool) (gd_info()['AVIF Support'] ?? false);
    }

    /**
     * A WebP preview THUMBNAIL_WIDTH wide for wider images; with $still, also
     * for narrower ones (at their own size), as the still of an animation.
     */
    private function thumbnail(string $source, string $target, bool $still = false): bool
    {
        $image = Raster::read($source);
        if ($image === null || (imagesx($image) <= self::THUMBNAIL_WIDTH && !$still)) {
            return false;
        }
        $width = min(imagesx($image), self::THUMBNAIL_WIDTH);
        return imagewebp(Raster::scaled($image, $width, (int) round(imagesy($image) * $width / imagesx($image))), $target, 80);
    }
}
