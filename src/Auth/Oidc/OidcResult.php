<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/** Who the provider says signed in, after every check passed. */
final readonly class OidcResult
{
    public function __construct(
        public Provider $provider,
        public Profile $profile,
        public bool $remember,
        /** The member who is connecting the provider to their account, or 0 for a sign-in. */
        public int $linkUserId,
    ) {
    }
}
