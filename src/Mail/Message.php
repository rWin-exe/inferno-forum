<?php

declare(strict_types=1);

namespace Inferno\Mail;

final readonly class Message
{
    public function __construct(
        public string $to,
        public string $subject,
        public string $html,
        public string $text,
        public string $fromAddress,
        public string $fromName,
        public string $toName = '',
        /** @var array<string, string> further headers, e.g. List-Unsubscribe */
        public array $headers = [],
        /** The e-mail's own mark, in its Message-ID; by it the board recognises the e-mail when it comes back. */
        public string $token = '',
        /** Where it comes back to if it cannot be delivered; '' for the sender's address. */
        public string $returnPath = '',
    ) {
        foreach ([$to, $subject, $fromAddress, $fromName, $toName, $token, $returnPath, ...array_values($headers)] as $header) {
            if (strpbrk($header, "\r\n\0") !== false) {
                throw new \InvalidArgumentException('Mail headers must not contain line breaks.');
            }
        }
        foreach (array_keys($headers) as $name) {
            if (preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $name) !== 1) {
                throw new \InvalidArgumentException('Invalid mail header name.');
            }
        }
    }

    /** RFC 5322 message with a multipart/alternative body. */
    public function toMime(string $messageIdDomain): string
    {
        $boundary = '=_inferno_' . bin2hex(random_bytes(12));
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'Message-ID: <' . ($this->token !== '' ? $this->token : bin2hex(random_bytes(16))) . '@' . $messageIdDomain . '>',
            'From: ' . self::address($this->fromAddress, $this->fromName),
            'To: ' . self::address($this->to, $this->toName),
            'Subject: ' . mb_encode_mimeheader($this->subject, 'UTF-8', 'Q', "\r\n"),
            'MIME-Version: 1.0',
            'Auto-Submitted: auto-generated',
            ...array_map(static fn (string $name, string $value): string => $name . ': ' . $value, array_keys($this->headers), $this->headers),
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $part = static fn (string $type, string $body): string => "--{$boundary}\r\n"
            . "Content-Type: {$type}; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n"
            . quoted_printable_encode(str_replace(["\r\n", "\r"], "\n", $body)) . "\r\n";

        return implode("\r\n", $headers) . "\r\n\r\n"
            . $part('text/plain', $this->text)
            . $part('text/html', $this->html)
            . "--{$boundary}--\r\n";
    }

    private static function address(string $email, string $name): string
    {
        return $name === '' ? "<{$email}>" : mb_encode_mimeheader($name, 'UTF-8', 'Q') . " <{$email}>";
    }
}
