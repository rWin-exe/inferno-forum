<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/**
 * What a provider publishes at /.well-known/openid-configuration and the
 * board relies on. The issuer it names must be the address the
 * administrator entered (a trailing slash aside): a document that names
 * someone else is refused, so tokens are only ever accepted from the
 * provider that was set up. For services with fixed addresses, see
 * ProviderKind::metadata().
 */
final readonly class ProviderMetadata
{
    /**
     * @param list<string> $authMethods how the board may prove itself at the token endpoint
     * @param bool $namesItself whether every answer says which provider it comes from (RFC 9207)
     */
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public string $jwksUri,
        public array $authMethods,
        public bool $namesItself = false,
    ) {
    }

    /**
     * @param array<mixed> $document
     * @throws OidcException
     */
    public static function fromDocument(array $document, string $configuredIssuer): self
    {
        $values = [];
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $value = $document[$key] ?? null;
            if (!is_string($value) || $value === '' || strlen($value) > 2000) {
                throw new OidcException("The provider's configuration has no {$key}.");
            }
            $values[$key] = $value;
        }
        if (rtrim($values['issuer'], '/') !== rtrim($configuredIssuer, '/')) {
            throw new OidcException("The configuration belongs to {$values['issuer']}, not to {$configuredIssuer}.");
        }
        $types = $document['response_types_supported'] ?? null;
        if (is_array($types) && !in_array('code', $types, true)) {
            throw new OidcException('The provider does not offer the authorization code flow.');
        }
        $methods = $document['token_endpoint_auth_methods_supported'] ?? null;
        $methods = is_array($methods)
            ? array_values(array_filter($methods, is_string(...)))
            : ['client_secret_basic']; // the default when a provider does not say
        return new self(
            $values['issuer'],
            $values['authorization_endpoint'],
            $values['token_endpoint'],
            $values['jwks_uri'],
            $methods,
            ($document['authorization_response_iss_parameter_supported'] ?? null) === true,
        );
    }

    /**
     * How the client secret goes to the token endpoint: in the Authorization
     * header if the provider takes it there, else in the form.
     *
     * @throws OidcException
     */
    public function authMethod(): string
    {
        foreach (['client_secret_basic', 'client_secret_post'] as $method) {
            if (in_array($method, $this->authMethods, true)) {
                return $method;
            }
        }
        throw new OidcException('The provider accepts no client secret at its token endpoint.');
    }
}
