<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Inferno\Kernel\BoardAddress;

/**
 * The files in an extension's public/ directory, served at
 * /extensions/<vendor>/<name>/<path>. URLs carry a fingerprint of the file,
 * so browsers may keep them until the file changes.
 */
final class ExtensionAssets
{
    /** What can be served, by file extension; nothing else is. */
    public const array TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'txt' => 'text/plain; charset=utf-8',
    ];

    /** @var array<string, string> file => fingerprint, for this request */
    private array $fingerprints = [];

    public function __construct(private readonly ExtensionRegistry $extensions, private readonly BoardAddress $address)
    {
    }

    /** The URL of a file in a running extension's public/ directory, with its fingerprint. */
    public function url(string $id, string $path): string
    {
        $path = ltrim($path, '/');
        $file = $this->file($id, $path);
        return $this->address->path . '/extensions/' . $id . '/' . $path . ($file !== null ? '?v=' . $this->fingerprint($file) : '');
    }

    /**
     * The file a request names, if a running extension has it in public/ and
     * it is of a type that can be served.
     */
    public function file(string $id, string $path): ?string
    {
        $manifest = $this->extensions->loaded()[$id] ?? null;
        if ($manifest === null || !self::isSafePath($path) || !isset(self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))])) {
            return null;
        }
        $root = realpath($manifest->path('public'));
        $file = realpath($manifest->path('public/' . $path));
        return $root !== false && $file !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
    }

    public function fingerprint(string $file): string
    {
        return $this->fingerprints[$file] ??= substr(hash_file('xxh128', $file) ?: '0', 0, 12);
    }

    public static function type(string $file): string
    {
        return self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    /** Letters, digits, "_", "-", "." and "/" between names that do not start with a dot. */
    private static function isSafePath(string $path): bool
    {
        return preg_match('~^[A-Za-z0-9_-][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*$~', $path) === 1
            && !str_contains($path, '..');
    }
}
