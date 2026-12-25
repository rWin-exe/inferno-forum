<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Visitor;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Member\ActivityRecorder;
use Inferno\Routing\RouteMatch;
use Inferno\Support\Value;
use Override;

/**
 * Records "who's online" activity for successful page views, at most once
 * per 30 s per visitor (see ActivityRecorder): members are throttled through
 * their session, guests through the recorder. A member who opens another
 * thread or forum, or leaves one, is recorded at once.
 */
final readonly class TrackActivity implements Middleware
{
    /** Requests browsers make on their own, which say nothing about what a visitor is doing. */
    private const array UNTRACKED = ['manifest', 'service-worker', 'offline', 'embed.comments', 'embed.start', 'embed.script'];

    public function __construct(
        private Visitor $visitor,
        private ActivityRecorder $recorder,
        private Clock $clock,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $response = $next->handle($request);

        $route = $request->routeName();
        if ($request->method !== 'GET' || $response->status !== 200 || $request->wantsJson() || $request->wantsFragment()
            || in_array($route, self::UNTRACKED, true) || str_starts_with($route, 'asset.')) {
            return $response;
        }

        $match = $request->attribute('_route_match');
        $params = $match instanceof RouteMatch ? array_filter($match->parameters, is_int(...)) : [];
        if ($this->visitor->isGuest) {
            $this->recorder->guest($request, $route, $params);
            return $response;
        }

        $now = $this->clock->timestamp();
        $session = $this->visitor->session;
        $place = ActivityRecorder::place($route, $params);
        if (Value::int($session->get('activity_at')) > $now - ActivityRecorder::INTERVAL && $session->get('activity_place', '') === $place) {
            return $response;
        }
        $this->recorder->member($this->visitor->id, $request, $route, $params);
        $session->set('activity_at', $now);
        $session->set('activity_place', $place);
        return $response;
    }
}
