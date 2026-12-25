<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Emoji\EmojiPalette;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;

/** What the editor offers when somebody looks for an emoji; asked for once a page needs it. */
final class EmojiController extends Controller
{
    public function __construct(private readonly EmojiPalette $palette)
    {
    }

    #[Get('/emoji', name: 'emoji')]
    public function index(Request $request): Response
    {
        $response = $this->json(['groups' => $this->palette->groups()]);
        // Changes with the board's emoji and the visitor's language; the browser asks whether its copy still holds.
        $etag = '"' . hash('xxh128', $response->content) . '"';
        if ($request->header('if-none-match') === $etag) {
            return new Response('', 304, ['ETag' => $etag, 'Cache-Control' => 'private, no-cache']);
        }
        $response->headers->set('ETag', $etag);
        $response->headers->set('Cache-Control', 'private, no-cache');
        return $response;
    }
}
