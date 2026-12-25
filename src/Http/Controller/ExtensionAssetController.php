<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Extension\ExtensionAssets;
use Inferno\Extension\Manifest;
use Inferno\Http\Controller;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;

/**
 * The files in the public/ directory of extensions that run. Their URLs
 * (extension_asset()) carry a fingerprint of the file, so browsers keep them
 * until the file changes. Like the board's own files, they are open to
 * everyone, also on a board only members can read.
 */
final class ExtensionAssetController extends Controller
{
    public function __construct(private readonly ExtensionAssets $assets)
    {
    }

    #[Get('/extensions/{vendor}/{name}/{path:any}', name: 'asset.extension')]
    public function show(Request $request, string $vendor, string $name, string $path): Response
    {
        $id = $vendor . '/' . $name;
        $file = Manifest::isValidId($id) ? $this->assets->file($id, $path) : null;
        if ($file === null) {
            throw new NotFoundException();
        }
        $fingerprint = $this->assets->fingerprint($file);
        $headers = [
            'Content-Type' => ExtensionAssets::type($file),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $request->string('v') === $fingerprint ? 'public, max-age=31536000, immutable' : 'public, max-age=300',
            'ETag' => '"' . $fingerprint . '"',
        ];
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'svg') {
            // Opened on its own, an SVG file is a document: no scripts in it.
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        }
        if ($request->header('If-None-Match') === $headers['ETag']) {
            return new Response('', 304, $headers);
        }
        return new Response((string) file_get_contents($file), 200, [...$headers, 'Content-Length' => (string) filesize($file)]);
    }
}
