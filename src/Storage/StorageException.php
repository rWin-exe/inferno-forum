<?php

declare(strict_types=1);

namespace Inferno\Storage;

use RuntimeException;

/**
 * A file could not be stored or read: the directory is not writable, or
 * the bucket could not be reached or refused the request. Messages name
 * the store and the reason, never credentials.
 */
final class StorageException extends RuntimeException
{
}
