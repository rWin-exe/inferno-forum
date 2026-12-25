<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

/** A WebAuthn response that cannot be accepted; the message is for logs, not visitors. */
final class WebAuthnException extends \RuntimeException
{
}
