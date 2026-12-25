<?php

declare(strict_types=1);

namespace Inferno\Mail;

/** The mail server takes no e-mail for this recipient, and will not later either. */
final class RecipientRefused extends MailException
{
    /** The status by RFC 3463, such as "5.1.1"; '' if the server gave none. */
    public readonly string $status;

    public function __construct(public readonly string $answer)
    {
        parent::__construct('The mail server refused the recipient: ' . $answer);
        $this->status = preg_match('/^\d{3}[ -](5\.\d{1,3}\.\d{1,3})\b/', $answer, $m) === 1 ? $m[1] : '';
    }

    /**
     * Whether it is the address that does not work. Without a status, or with
     * one about rules (5.7.1), the board's own setup may be the reason.
     */
    public bool $isAddress {
        get => BounceReason::of($this->status) !== BounceReason::Refused;
    }
}
