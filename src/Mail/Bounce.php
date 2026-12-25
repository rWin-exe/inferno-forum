<?php

declare(strict_types=1);

namespace Inferno\Mail;

/** An e-mail of the board's that came back. */
final readonly class Bounce
{
    /**
     * @param string $token the mark of the e-mail that came back
     * @param string $code the status by RFC 3463, such as "5.1.1", or '' if none was given
     * @param string $detail what the recipient's mail server said
     */
    public function __construct(
        public string $token,
        public string $code,
        public string $detail,
    ) {
    }
}
