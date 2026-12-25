<?php

declare(strict_types=1);

namespace Inferno\Mail;

/** What became of an e-mail, as far as the board knows. */
enum MailStatus: string
{
    /** The mail server took it. Whether it arrived shows only when it comes back. */
    case Sent = 'sent';
    /** Written to a file, as nothing is sent in development. */
    case Filed = 'filed';
    /** The mail server could not be reached or did not take it. */
    case Failed = 'failed';
    /** The recipient's mail server refused it. */
    case Bounced = 'bounced';
}
