<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

/** A post of vBulletin's, by its own numbers. */
final readonly class VbulletinPost
{
    /**
     * @param 'off'|'on'|'on_nl2br' $html as VbulletinMarkup takes it
     * @param 'visible'|'moderated'|'deleted' $state
     * @param array{int, int, string}|null $deletion by whom, when and why
     * @param array{int, int}|null $edit by whom and when it was last edited
     */
    public function __construct(
        public int $id,
        public int $thread,
        public int $user,
        public string $username,
        public int $createdAt,
        public string $text,
        public string $state,
        public string $ip = '',
        public bool $hasSmilies = true,
        public string $html = 'off',
        public ?array $deletion = null,
        public ?array $edit = null,
    ) {
    }
}
