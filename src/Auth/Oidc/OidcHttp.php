<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/** How the board talks to sign-in providers (discovery, keys, tokens, profiles). */
interface OidcHttp
{
    /**
     * Asks for JSON, unless the headers say otherwise.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws OidcException when the address may not be used or cannot be reached
     */
    public function get(string $url, array $headers = []): array;

    /**
     * Posts a form (application/x-www-form-urlencoded) and asks for JSON.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws OidcException when the address may not be used or cannot be reached
     */
    public function post(string $url, array $fields, array $headers = []): array;

    /** Whether the browser may be sent to this address (the provider's sign-in page). */
    public function isUsableAddress(string $url): bool;
}
