<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;
use Inferno\Trophy\TrophyService;

/** The trophies members can earn, and what they take. */
final class TrophyController extends Controller
{
    public function __construct(private readonly TrophyService $trophies)
    {
    }

    #[Get('/trophies', name: 'trophies')]
    #[CacheForGuests]
    public function index(Visitor $visitor): Response
    {
        return $this->render('trophies/index', [
            'trophies' => $this->trophies->all(activeOnly: true),
            'holders' => $this->trophies->holderCounts(),
            'earned' => $visitor->isGuest ? [] : array_map(static fn (array $e): int => $e['trophy']->id, $this->trophies->forUser($visitor->id)),
        ]);
    }
}
