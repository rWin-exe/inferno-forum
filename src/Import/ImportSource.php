<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Database\Connection;
use SensitiveParameter;

/**
 * Where the forum to import lives: its database (and table prefix) and,
 * for attachments and avatars, its installation directory.
 */
final readonly class ImportSource
{
    /**
     * @param array<string, mixed> $database settings as Connection::fromConfig() takes them
     */
    public function __construct(
        #[SensitiveParameter] public array $database,
        public string $prefix,
        public string $path = '',
    ) {
    }

    public function connect(): Connection
    {
        try {
            return Connection::fromConfig($this->database);
        } catch (\Throwable $e) {
            throw new ImportException('The source database cannot be reached: ' . $e->getMessage(), 0, $e);
        }
    }

    /** A file of the old installation, or null when its directory was not given. */
    public function file(string $relative): ?string
    {
        return $this->path === '' ? null : rtrim($this->path, '/') . '/' . ltrim($relative, '/');
    }

    /**
     * The first of some places below its directory where there is a file.
     *
     * @param list<string> $places
     */
    public function existing(array $places): ?string
    {
        foreach ($places as $place) {
            $file = $this->file($place);
            if ($file !== null && is_file($file)) {
                return $file;
            }
        }
        return null;
    }
}
