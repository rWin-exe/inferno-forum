<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Override;

/**
 * Hands e-mails to PHP's mail(), which gives them to the server's own mail
 * program: the way without an account to set up, as most hosting packages
 * offer it. Whether an address exists is not known at that point; what cannot
 * be delivered comes back to the sender.
 */
final readonly class PhpMailTransport implements Transport
{
    /** Hosting packages may switch the function off. */
    public static function isAvailable(): bool
    {
        return function_exists('mail');
    }

    #[Override]
    public function send(Message $message): void
    {
        if (!self::isAvailable()) {
            throw new MailException('PHP\'s mail() is switched off on this server.');
        }
        [$to, $subject, $headers, $body] = self::parts($message);
        // The address in the envelope, where undeliverable e-mails go. mail() puts this on a command line,
        // so only what no shell and no option parser can take for anything else gets there.
        $sender = $message->returnPath !== '' ? $message->returnPath : $message->fromAddress;
        $envelope = preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*@[A-Za-z0-9][A-Za-z0-9.-]*$/D', $sender) === 1 ? '-f' . $sender : '';
        error_clear_last();
        if (!@mail($to, $subject, $body, $headers, $envelope)) {
            $reason = error_get_last()['message'] ?? '';
            throw new MailException('PHP\'s mail() did not take the e-mail.' . ($reason !== '' ? " {$reason}" : ''));
        }
    }

    /**
     * The e-mail as mail() wants it: recipient and subject on their own, the
     * other headers in one text.
     *
     * @return array{string, string, string, string}
     */
    public static function parts(Message $message): array
    {
        $domain = substr((string) strrchr($message->fromAddress, '@'), 1) ?: 'localhost';
        [$head, $body] = explode("\r\n\r\n", $message->toMime($domain), 2) + [1 => ''];
        $taken = ['To' => '', 'Subject' => ''];
        $rest = [];
        // A header with its folded lines, if it has any.
        foreach (preg_split('/\r\n(?![ \t])/', $head) ?: [] as $header) {
            [$name, $value] = explode(': ', $header, 2) + [1 => ''];
            if (isset($taken[$name])) {
                $taken[$name] = $value;
            } else {
                $rest[] = $header;
            }
        }
        return [$taken['To'], $taken['Subject'], implode("\r\n", $rest), $body];
    }
}
