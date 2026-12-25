<?php

declare(strict_types=1);

namespace Inferno\Attachment;

/** The files an editor shows below its text (EditorFiles). */
final readonly class FileList
{
    /**
     * @param string $key what new uploads wait under until the text is posted; '' where none can be added
     * @param list<Attachment> $waiting uploaded for the text, not in a post yet
     * @param list<Attachment> $attached in the post being edited
     * @param list<int> $removed those of the post that were ticked for removal when its form came back
     */
    public function __construct(
        public string $key = '',
        public array $waiting = [],
        public array $attached = [],
        public array $removed = [],
    ) {
    }

    public function isRemoved(Attachment $file): bool
    {
        return in_array($file->id, $this->removed, true);
    }
}
