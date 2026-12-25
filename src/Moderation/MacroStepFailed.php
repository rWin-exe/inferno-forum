<?php

declare(strict_types=1);

namespace Inferno\Moderation;

/** A step of a moderation macro was refused or failed; its message says which step and why, for people. */
final class MacroStepFailed extends \RuntimeException
{
}
