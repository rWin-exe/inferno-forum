<?php

declare(strict_types=1);

namespace Inferno\Mail;

/**
 * Why an address does not take e-mails, from the status codes of RFC 3463
 * ("5.1.1").
 */
enum BounceReason: string
{
    /** There is no such mailbox (any more). */
    case Unknown = 'unknown';
    case Full = 'full';
    /** Anything else, such as a server that takes the board for a sender of spam. */
    case Refused = 'refused';

    public static function of(string $code): self
    {
        return match (true) {
            // 5.1.7 and 5.1.8 are about the sender, 4.x.x may pass.
            preg_match('/^5\.(1\.([0-6]|10)|2\.1|4\.4)$/D', $code) === 1 => self::Unknown,
            preg_match('/^[45]\.2\.[23]$/D', $code) === 1 => self::Full,
            default => self::Refused,
        };
    }
}
