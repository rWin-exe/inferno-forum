<?php

declare(strict_types=1);

namespace Inferno\Appearance;

use Inferno\Storage\FileRemover;
use Inferno\Storage\StorageException;
use Inferno\Storage\Stores;
use Inferno\View\Runtime;

/**
 * The files of the board's look: stylesheets, logos, the site icon and the
 * board's own emoji. They are kept in the appearance store under names that
 * change with their content, so browsers can keep them forever.
 *
 * With a bucket, each server keeps copies for its web server to send. Other
 * servers make theirs the first time a file is asked for
 * (StoredFileController); a copy that cannot be written only costs that detour.
 */
final readonly class LookFiles
{
    public function __construct(
        private Stores $stores,
        private FileRemover $remover,
    ) {
    }

    /** The address of a file by its name. */
    public static function url(string $name): string
    {
        return Runtime::address()->url() . '/data/appearance/' . rawurlencode($name);
    }

    /** The Content-Type a file of the board's look is sent with. */
    public static function type(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'css' => 'text/css; charset=utf-8',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/png',
        };
    }

    /**
     * Stores a copy of the local file $source.
     *
     * @throws StorageException when the store cannot be reached
     */
    public function keep(string $name, string $source): void
    {
        $this->stores->appearance->put($name, $source, self::type($name));
        $contents = $this->stores->appearanceCopies !== null ? file_get_contents($source) : false;
        if ($contents !== false) {
            $this->copyHere($name, $contents);
        }
    }

    /** @throws StorageException when the store cannot be reached */
    public function keepContents(string $name, string $contents): void
    {
        if (!$this->stores->appearance->exists($name)) {
            $this->stores->appearance->putContents($name, $contents, self::type($name));
        }
        $this->copyHere($name, $contents);
    }

    public function remove(string ...$names): void
    {
        $this->remover->remove('appearance', ...$names);
        foreach ($names as $name) {
            try {
                $this->stores->appearanceCopies?->delete($name);
            } catch (StorageException) {
            }
        }
    }

    /** @throws StorageException */
    public static function temporary(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inferno-look-');
        if ($path === false) {
            throw new StorageException('No temporary file could be made.');
        }
        return $path;
    }

    private function copyHere(string $name, string $contents): void
    {
        try {
            $this->stores->appearanceCopies?->putContents($name, $contents, self::type($name));
        } catch (StorageException) {
        }
    }
}
