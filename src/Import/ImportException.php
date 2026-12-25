<?php

declare(strict_types=1);

namespace Inferno\Import;

/** Why an import cannot start or go on: a source that cannot be read, a board that is not empty. */
final class ImportException extends \RuntimeException
{
}
