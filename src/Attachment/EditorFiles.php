<?php

declare(strict_types=1);

namespace Inferno\Attachment;

use Inferno\Forum\Post;
use Inferno\Support\Value;
use Inferno\View\Runtime;

/**
 * Finds the files an editor starts with.
 *
 * Uploads wait under a key until their text is posted. A form that comes back
 * with an error and a draft that is continued keep that key, so nothing has to
 * be uploaded twice; a post being edited shows the files it has already.
 */
final readonly class EditorFiles
{
    public function __construct(private AttachmentService $attachments)
    {
    }

    /**
     * For a new text.
     *
     * @param string $place where the text goes, for the key ("r7-12": member 7's reply in thread 12)
     * @param bool $mayUpload whether the member may attach files there
     * @param string $draftKey what the uploads of a continued draft wait under, '' without any
     */
    public function forText(int $userId, string $place, bool $mayUpload, string $draftKey = ''): FileList
    {
        if ($userId === 0 || !$mayUpload) {
            return new FileList();
        }
        $key = self::returnedKey() ?? $draftKey;
        return $key !== ''
            ? new FileList($key, $this->attachments->pending($key, $userId))
            : new FileList(self::newKey($place));
    }

    /** For a post being edited: its files, and those just uploaded for it. */
    public function forPost(int $userId, Post $post, bool $mayUpload): FileList
    {
        $new = $this->forText($userId, 'e' . $userId . '-' . $post->id, $mayUpload);
        return new FileList(
            $new->key,
            $new->waiting,
            $post->attachCount > 0 ? $this->attachments->forContent('post', [$post->id])[$post->id] ?? [] : [],
            Value::ints(Runtime::oldInput('remove_files')),
        );
    }

    /** For a text that keeps its uploads under a key of its own, such as a scheduled thread. */
    public function under(string $key, int $userId): FileList
    {
        return $key !== '' ? new FileList($key, $this->attachments->pending($key, $userId)) : new FileList();
    }

    /** The key of a form that came back with an error. */
    private static function returnedKey(): ?string
    {
        $key = Runtime::oldInput('attachment_key');
        return is_string($key) && preg_match('/^[a-z0-9-]{1,64}$/', $key) === 1 ? $key : null;
    }

    private static function newKey(string $place): string
    {
        return $place . '-' . bin2hex(random_bytes(6));
    }
}
