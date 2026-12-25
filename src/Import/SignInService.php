<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Auth\Oidc\ProviderKind;

/**
 * Services people signed in to other forums with, and can sign in to the
 * board with too. Each gives a person the same permanent number whichever
 * site asks, so an account connected in the old forum is recognised here.
 */
enum SignInService: string
{
    case GitHub = 'GitHub';
    case Discord = 'Discord';
    case Google = 'Google';

    /** The service an old forum calls by this name ("google_oauth2" is Discourse's name for Google). */
    public static function named(string $name): ?self
    {
        return match (strtolower($name)) {
            'github' => self::GitHub,
            'discord' => self::Discord,
            'google', 'google_oauth2' => self::Google,
            default => null,
        };
    }

    public function kind(): ProviderKind
    {
        return match ($this) {
            self::GitHub => ProviderKind::GitHub,
            self::Discord => ProviderKind::Discord,
            self::Google => ProviderKind::OpenId,
        };
    }

    /** Where an OpenID Connect provider publishes its configuration; the other services have fixed addresses. */
    public function issuer(): string
    {
        return $this === self::Google ? 'https://accounts.google.com' : '';
    }
}
