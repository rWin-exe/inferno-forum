<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

/** Something members say in their profile in a forum of WoltLab's. */
final readonly class WoltlabField
{
    /**
     * @param string $name what WoltLab calls one it comes with; '' for one the administrators made
     * @param string $type as WoltLab names it: text, textarea, message, boolean, select, radioButton, multiSelect, checkboxes, date, URL …
     * @param array<array-key, string> $choices what is kept of an answer => what it says
     * @param 'everyone'|'members'|'staff' $audience who sees it, apart from the member
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $title,
        public string $description,
        public string $type,
        public array $choices,
        public string $audience,
        public bool $isRequired,
        /** The address an answer is a part of ("https://github.com/%s"). */
        public string $address = '',
    ) {
    }
}
