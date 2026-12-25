<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\User\UserState;
use SensitiveParameter;

/** What an administrator changes about an account; null leaves something as it is. */
final readonly class MemberChange
{
    /**
     * @param list<int>|null $secondaryGroups all of them, not only those to add
     */
    public function __construct(
        public ?string $username = null,
        public ?string $email = null,
        public ?UserState $state = null,
        public ?int $primaryGroup = null,
        public ?array $secondaryGroups = null,
        public ?string $customTitle = null,
        #[SensitiveParameter] public ?string $password = null,
    ) {
    }
}
