<?php

declare(strict_types=1);

namespace Inferno\Mail;

use Inferno\Support\Logger;
use Inferno\View\Engine;
use Throwable;

final readonly class Mailer
{
    public function __construct(
        private Transport $transport,
        private Engine $view,
        private string $fromAddress,
        private string $fromName,
        private MailLog $log,
        private Logger $logger,
        /** Where e-mails come back to that cannot be delivered; '' for the sender's address. */
        private string $returnAddress = '',
        /** Whether that address takes a mark behind a plus: returned+0f3c…@example.org. */
        private bool $plusTags = false,
    ) {
    }

    /**
     * Renders emails/{template}.html (layout + content) and derives the
     * plain-text alternative from it.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $headers further headers, e.g. List-Unsubscribe
     * @param string $token the e-mail's own mark (32 hexadecimal digits), when it is tried again
     * @throws MailException
     */
    public function send(string $to, string $subject, string $template, array $data = [], string $toName = '', array $headers = [], string $token = ''): void
    {
        $token = $token !== '' ? $token : self::token();
        $html = $this->view->render('emails/' . $template, [...$data, 'subject' => $subject]);
        try {
            $this->transport->send(new Message($to, $subject, $html, self::toText($html), $this->fromAddress, $this->fromName, $toName, $headers, $token, $this->returnPath($token)));
        } catch (RecipientRefused $e) {
            // Without a hint that it is the address, the board's own setup may be the reason.
            $this->record($token, $to, $template, $e->isAddress ? MailStatus::Bounced : MailStatus::Failed, $e->status, $e->answer);
            throw $e;
        } catch (Throwable $e) {
            $this->record($token, $to, $template, MailStatus::Failed, detail: $e->getMessage());
            throw $e;
        }
        $this->record($token, $to, $template, $this->transport instanceof LogTransport ? MailStatus::Filed : MailStatus::Sent);
    }

    /** A new mark for an e-mail. */
    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function returnPath(string $token): string
    {
        $at = strrpos($this->returnAddress, '@');
        return $this->plusTags && $at !== false
            ? substr($this->returnAddress, 0, $at) . '+' . $token . substr($this->returnAddress, $at)
            : $this->returnAddress;
    }

    private function record(string $token, string $to, string $template, MailStatus $status, string $code = '', string $detail = ''): void
    {
        try {
            $this->log->record($token, $to, $template, $status, $code, $detail);
        } catch (Throwable $e) {
            // An e-mail that went out must not go out again because of its entry in the log.
            $this->logger->error('An e-mail could not be entered in the log: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    public static function toText(string $html): string
    {
        $html = preg_replace('~<(script|style|head)\b.*?</\1>~is', '', $html) ?? $html;
        $html = preg_replace_callback(
            '~<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>~is',
            static fn (array $m): string => trim(strip_tags($m[2])) . ' (' . html_entity_decode($m[1]) . ')',
            $html,
        ) ?? $html;
        $html = preg_replace('~<(br|/p|/div|/h[1-6]|/li|/tr)\b[^>]*>~i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text) ?? $text;
        return trim(preg_replace("/\n\s*\n\s*\n+/", "\n\n", $text) ?? $text);
    }
}
