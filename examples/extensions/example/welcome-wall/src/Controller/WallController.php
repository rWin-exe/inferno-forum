<?php

declare(strict_types=1);

namespace Example\WelcomeWall\Controller;

use Example\WelcomeWall\Wall;
use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;

/** The wall: everyone who joined in the last three months. */
final class WallController extends Controller
{
    public function __construct(private readonly Wall $wall)
    {
    }

    #[Get('/welcome', name: 'welcome-wall')]
    #[CacheForGuests]
    public function index(): Response
    {
        return $this->render('example/welcome-wall::wall', ['entries' => $this->wall->latest(100)]);
    }
}
