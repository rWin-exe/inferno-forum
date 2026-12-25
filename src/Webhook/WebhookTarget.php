<?php

declare(strict_types=1);

namespace Inferno\Webhook;

use Inferno\Kernel\Attribute\FromConfig;
use Uri\Rfc3986\Uri;

/**
 * Where a webhook may point. Addresses are HTTPS URLs (without credentials);
 * when a delivery is made, the host is resolved, every address it resolves
 * to must be publicly routable, and the connection goes to the address that
 * was checked, so a name cannot be pointed somewhere else in between (DNS
 * rebinding). Boards that need to reach their own network can allow private
 * addresses in the configuration.
 */
final readonly class WebhookTarget
{
    public const int MAX_LENGTH = 2000;

    public function __construct(
        private HostResolver $resolver,
        #[FromConfig('webhooks.allow_private_addresses')] private bool $allowPrivate = false,
    ) {
    }

    /** Whether a URL is acceptable at all (checked when a webhook is saved). */
    public function isValidUrl(string $url): bool
    {
        if (strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return false;
        }
        $uri = Uri::parse($url);
        return $uri !== null && $uri->getScheme() === 'https' && $uri->getUserInfo() === null && (string) $uri->getHost() !== '';
    }

    /**
     * The address to connect to, or null when the host does not resolve or
     * resolves to a private or reserved address.
     *
     * @return array{host: string, port: int, ip: string}|null
     */
    public function resolve(string $url): ?array
    {
        if (!$this->isValidUrl($url)) {
            return null;
        }
        $uri = Uri::parse($url) ?? throw new \LogicException('Checked above.');
        $host = trim((string) $uri->getHost(), '[]');
        $addresses = $this->resolver->resolve($host);
        if ($addresses === [] || (!$this->allowPrivate && !array_all($addresses, AddressPolicy::isPublic(...)))) {
            return null;
        }
        return ['host' => $host, 'port' => $uri->getPort() ?? 443, 'ip' => $addresses[0]];
    }
}
