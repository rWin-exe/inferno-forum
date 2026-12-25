<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Appearance\AppearanceService;
use Inferno\Appearance\LookFiles;
use Inferno\Http\Controller;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Http\StreamResponse;
use Inferno\Routing\Attribute\Get;
use Inferno\Storage\StorageException;
use Inferno\Storage\Stores;
use Inferno\Support\Logger;
use Inferno\User\AvatarService;
use Inferno\User\UserRepository;

/**
 * Avatars and the files of the board's look, when a bucket keeps them.
 *
 * On a board that keeps them on its own disk, the web server sends these
 * files without asking the board. With a bucket (config/storage.php), it
 * finds nothing on disk and passes the request on to these routes:
 *
 * - An avatar is sent from the bucket and not kept on this server, so a
 *   member who removes theirs takes it away from every server at once.
 *   Browsers keep it for good: its address names the avatar's version.
 * - A file of the board's look is fetched once and copied to
 *   public/data/appearance, where the web server finds it from then on.
 *   Only files the current settings name are fetched, so no request for a
 *   made-up name reaches the bucket.
 */
final class StoredFileController extends Controller
{
    private const string FOREVER = 'public, max-age=31536000, immutable';

    public function __construct(
        private readonly Stores $stores,
        private readonly UserRepository $users,
        private readonly AppearanceService $appearance,
        private readonly Logger $logger,
    ) {
    }

    #[Get('/data/avatars/{bucket:int}/{file}', name: 'asset.avatar')]
    public function avatar(Request $request, int $bucket, string $file): Response
    {
        if (preg_match('/^([0-9]{1,18})-(sm|lg)\.webp$/D', $file, $m) !== 1 || intdiv((int) $m[1], 1000) !== $bucket) {
            return self::missing();
        }
        $user = $this->users->find((int) $m[1]);
        if ($user === null || $user->avatarVersion === 0) {
            return self::missing();
        }
        $etag = '"' . $user->avatarVersion . '-' . $m[2] . '"';
        $headers = [
            'Content-Type' => 'image/webp',
            // An address with an old version (a page made before the change) gets today's picture, briefly.
            'Cache-Control' => $request->int('v') === $user->avatarVersion ? self::FOREVER : 'public, max-age=300',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($request->header('if-none-match') === $etag) {
            return new Response('', 304, $headers);
        }
        try {
            $stream = $this->stores->avatars->open(AvatarService::key($user->id, $m[2]));
        } catch (StorageException $e) {
            return $this->unavailable('An avatar', $e);
        }
        if ($stream === null) {
            return self::missing();
        }
        $length = StreamResponse::remaining($stream);
        return new StreamResponse($stream, $length, 200, [...$headers, 'Content-Length' => (string) $length]);
    }

    #[Get('/data/appearance/{file}', name: 'asset.appearance')]
    public function appearance(string $file): Response
    {
        if (!$this->appearance->isCurrentFile($file)) {
            return self::missing();
        }
        try {
            $contents = $this->stores->appearance->get($file);
        } catch (StorageException $e) {
            return $this->unavailable('A file of the board\'s look', $e);
        }
        if ($contents === null) {
            return self::missing();
        }
        $type = LookFiles::type($file);
        try {
            $this->stores->appearanceCopies?->putContents($file, $contents, $type);
        } catch (StorageException $e) {
            // The next request asks the bucket again; nothing else is lost.
            $this->logger->warning('A file of the board\'s look could not be copied to this server.', ['file' => $file, 'error' => $e->getMessage()]);
        }
        return new Response($contents, 200, [
            'Content-Type' => $type,
            'Content-Length' => (string) strlen($contents),
            'Cache-Control' => self::FOREVER,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** No such file: a short answer, kept for a minute, instead of a whole error page. */
    private static function missing(): Response
    {
        return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=60']);
    }

    private function unavailable(string $what, StorageException $e): Response
    {
        $this->logger->error($what . ' could not be read from storage.', ['error' => $e->getMessage()]);
        return new Response('', 503, ['Retry-After' => '30', 'Cache-Control' => 'no-store']);
    }
}
