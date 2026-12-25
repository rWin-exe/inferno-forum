<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\FeaturedThreads;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * The board's address: the forum list, the latest threads or the featured
 * ones, as the administrators chose. With featured threads chosen, a reader
 * who may read none of them gets the forum list.
 */
final class HomeController extends Controller
{
    public function __construct(
        private readonly Settings $settings,
        private readonly FeaturedThreads $featured,
        private readonly ForumController $forums,
        private readonly WhatsNewController $whatsNew,
        private readonly FeaturedController $featuredPage,
    ) {
    }

    #[Get('/', name: 'home')]
    #[CacheForGuests]
    public function home(Request $request, Visitor $visitor): Response
    {
        return match ($this->settings->string(Setting::StartPage)) {
            'latest' => $this->whatsNew->index($request, $visitor),
            'featured' => $this->featured->countFor($visitor) > 0 ? $this->featuredPage->index($request, $visitor) : $this->forums->index($visitor),
            default => $this->forums->index($visitor),
        };
    }
}
