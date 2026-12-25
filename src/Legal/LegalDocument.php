<?php

declare(strict_types=1);

namespace Inferno\Legal;

use Inferno\View\SafeHtml;

use function Inferno\View\message_html;

final readonly class LegalDocument
{
    public function __construct(
        public int $id,
        public LegalKind $kind,
        public int $version,
        public string $body,
        public string $bodyHtml,
        public bool $requiresAcceptance,
        public int $publishedAt,
        /** What changed from the version before, in the administrator's words ('' for none). */
        public string $changeNote = '',
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            LegalKind::from((string) $row['kind']),
            (int) $row['version'],
            (string) $row['body'],
            (string) $row['body_html'],
            (bool) $row['requires_acceptance'],
            (int) $row['published_at'],
            (string) ($row['change_note'] ?? ''),
        );
    }

    /** Rendered by the formatter when published; administrators write it. */
    public function html(): SafeHtml
    {
        return message_html($this->bodyHtml);
    }
}
