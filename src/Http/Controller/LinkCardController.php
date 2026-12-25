<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Link\LinkCards;
use Inferno\Routing\Attribute\Get;

/**
 * Cards of links that a page showed before the board had read what they
 * lead to. A page names them by keys the board signed.
 */
final class LinkCardController extends Controller
{
    public function __construct(private readonly LinkCards $cards)
    {
    }

    #[Get('/link-cards', name: 'link-cards')]
    public function ready(Request $request): Response
    {
        return $this->json(['cards' => (object) $this->cards->ready(explode(',', $request->string('keys')))]);
    }
}
