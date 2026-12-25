<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use InvalidArgumentException;

/**
 * The board's settings cannot be used: a settings file or an INFERNO_*
 * variable is wrong. The message names which and why, never a value, so it
 * can go to the log and the console as it is.
 */
final class ConfigurationException extends InvalidArgumentException
{
}
