<?php

declare(strict_types=1);

namespace Inferno\Warning;

/** A warning reason administrators prepare, with its points, expiry and message for the member. */
final readonly class WarningPreset
{
    public function __construct(
        public int $id,
        public string $title,
        public int $points,
        /** 0 = never expires. */
        public int $expiryDays,
        public string $memberMessage,
        public int $displayOrder,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            points: (int) $row['points'],
            expiryDays: (int) $row['expiry_days'],
            memberMessage: (string) ($row['member_message'] ?? ''),
            displayOrder: (int) $row['display_order'],
        );
    }
}
