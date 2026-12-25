<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

/** Marks a string as a CBOR byte string (rather than text) for SoftwareAuthenticator::cbor(). */
final readonly class CborBytes
{
    public function __construct(public string $bytes)
    {
    }
}
