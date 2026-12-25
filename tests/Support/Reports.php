<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

/** Returned e-mails as mail servers write them, about an e-mail with the given mark. */
final class Reports
{
    /** A report by RFC 3464, as Postfix sends it. */
    public static function report(string $token, string $status = '5.1.1', string $said = '550 5.1.1 <mira@example.test>: Recipient address rejected: User unknown', string $action = 'failed'): string
    {
        return str_replace("\n", "\r\n", <<<MAIL
            Return-Path: <>
            Date: Wed, 23 Dec 2026 10:00:00 +0000 (UTC)
            From: MAILER-DAEMON@mx.example.test (Mail Delivery System)
            Subject: Undelivered Mail Returned to Sender
            To: returned@board.test
            Auto-Submitted: auto-replied
            MIME-Version: 1.0
            Content-Type: multipart/report; report-type=delivery-status;
            	boundary="4F2A1.1766/mx.example.test"

            This is a MIME-encapsulated message.

            --4F2A1.1766/mx.example.test
            Content-Description: Notification
            Content-Type: text/plain; charset=us-ascii

            This is the mail system at host mx.example.test.

            --4F2A1.1766/mx.example.test
            Content-Description: Delivery report
            Content-Type: message/delivery-status

            Reporting-MTA: dns; mx.example.test
            Arrival-Date: Wed, 23 Dec 2026 09:59:58 +0000 (UTC)

            Final-Recipient: rfc822; mira@example.test
            Action: {$action}
            Status: {$status}
            Remote-MTA: dns; mail.example.test
            Diagnostic-Code: smtp; {$said}

            --4F2A1.1766/mx.example.test
            Content-Description: Undelivered Message Headers
            Content-Type: text/rfc822-headers

            Received: from board.test
            Message-ID: <{$token}@board.test>
            From: "Board" <no-reply@board.test>
            To: <mira@example.test>
            Subject: 5.1.1 reasons to come back

            --4F2A1.1766/mx.example.test--

            MAIL);
    }

    /** The letter older mail servers write. */
    public static function letter(string $token): string
    {
        return <<<MAIL
            Return-Path: <>
            From: MAILER-DAEMON@old.example.test
            To: returned@board.test
            Subject: failure notice

            Hi. This is the qmail-send program at old.example.test.
            I'm afraid I wasn't able to deliver your message to the following addresses.

            <mira@example.test>:
            Remote host said: 550 5.2.2 Mailbox full
            Giving up.

            --- Below this line is a copy of the message.

            Return-Path: <no-reply@board.test>
            Message-ID: <{$token}@board.test>
            Subject: Hello

            MAIL;
    }

    /** What somebody's holidays send back: about the same e-mail, but it arrived. */
    public static function outOfOffice(string $token): string
    {
        return <<<MAIL
            Return-Path: <>
            From: Mira <mira@example.test>
            To: returned+{$token}@board.test
            Subject: Out of office
            In-Reply-To: <{$token}@board.test>
            Auto-Submitted: auto-replied

            I am back on 5.1.2027. Call 555 1234 in urgent cases.
            MAIL;
    }
}
