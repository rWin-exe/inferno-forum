<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Security\IpAddress;
use Inferno\Support\Value;
use Override;

/**
 * Determines the real client IP and scheme when running behind configured
 * reverse proxies / load balancers. Forwarded headers from untrusted peers
 * are ignored, so they cannot be used to spoof an IP.
 */
final readonly class TrustedProxies implements Middleware
{
    /**
     * @param list<string> $proxies IPs or CIDR ranges
     */
    public function __construct(#[FromConfig('app.trusted_proxies')] private array $proxies = [])
    {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $remote = Value::string($request->server['REMOTE_ADDR'] ?? null);
        if ($this->proxies === [] || !IpAddress::inAnyRange($remote, $this->proxies)) {
            return $next->handle($request);
        }

        $client = $remote;
        $chain = array_reverse(array_map(trim(...), explode(',', $request->header('x-forwarded-for') ?? '')));
        foreach ($chain as $hop) {
            if (!IpAddress::isValid($hop)) {
                break;
            }
            $client = $hop;
            if (!IpAddress::inAnyRange($hop, $this->proxies)) {
                break;
            }
        }

        if (strtolower($request->header('x-forwarded-proto') ?? '') === 'https' && !$request->isSecure()) {
            $request = $request->withUri($request->uri->withScheme('https')->withPort(null));
        }

        return $next->handle($request->withAttribute('client_ip', $client));
    }
}
