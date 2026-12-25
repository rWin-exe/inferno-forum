<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Kernel\Application;

use function Inferno\View\absolute_route;

/**
 * How the board talks to a sign-in provider. OpenID Connect providers
 * publish their addresses and hand out ID tokens. GitHub and Discord have
 * fixed addresses and say who signed in through their own API (see
 * ProfileApi).
 */
enum ProviderKind: string
{
    case OpenId = 'oidc';
    case GitHub = 'github';
    case Discord = 'discord';

    /** The name a new provider starts with; empty where the administrator has to choose one. */
    public function defaultName(): string
    {
        return match ($this) {
            self::OpenId => '',
            self::GitHub => 'GitHub',
            self::Discord => 'Discord',
        };
    }

    /** What the board needs to know about a service with fixed addresses; null for OpenID Connect. */
    public function metadata(): ?ProviderMetadata
    {
        return match ($this) {
            self::OpenId => null,
            // GitHub does not say in its answers who they come from; Discord does (RFC 9207).
            self::GitHub => new ProviderMetadata(
                'https://github.com',
                'https://github.com/login/oauth/authorize',
                'https://github.com/login/oauth/access_token',
                '',
                ['client_secret_post'],
            ),
            self::Discord => new ProviderMetadata(
                'https://discord.com',
                'https://discord.com/oauth2/authorize',
                'https://discord.com/api/oauth2/token',
                '',
                ['client_secret_basic'],
                namesItself: true,
            ),
        };
    }

    /** The least that shows who signed in, and their confirmed address. */
    public function scopes(): string
    {
        return match ($this) {
            self::OpenId => Providers::DEFAULT_SCOPES,
            self::GitHub => 'user:email',
            self::Discord => 'identify email',
        };
    }

    /** Whether this can be the permanent identifier of a person there; GitHub and Discord number them. */
    public function isSubject(string $subject): bool
    {
        return preg_match($this === self::OpenId ? '/^[\x20-\x7e]{1,255}$/D' : '/^[1-9][0-9]{0,19}$/D', $subject) === 1;
    }

    /**
     * Headers every request to the service carries.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return match ($this) {
            // The form Discord asks for, with the board's own address; it may turn others away.
            self::Discord => ['User-Agent' => 'DiscordBot (' . absolute_route('home') . ', ' . Application::VERSION . ')'],
            default => [],
        };
    }
}
