<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/**
 * The browser came back with a sign-in this session never started, already
 * finished, or started more than ten minutes ago.
 */
final class OidcFlowExpired extends OidcException
{
}
