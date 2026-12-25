<?php

declare(strict_types=1);

namespace Inferno\Mail;

/**
 * Reads a returned e-mail: whether it says that one of the board's could
 * not be delivered, which one, and why.
 *
 * Only an e-mail that carries the mark of the one it is about counts. The
 * mark is random and known to the board and the recipient alone, so nobody
 * can make up that somebody else's address does not work. An answer or an
 * out-of-office note carries it as well, but says nothing of a failure.
 */
final class BounceReader
{
    /** More of an e-mail is not read; what matters is at the beginning. */
    public const int MAX_BYTES = 1_048_576;
    private const int MAX_PARTS = 50;

    public static function read(string $raw): ?Bounce
    {
        $parts = self::parts(str_replace("\r\n", "\n", substr($raw, 0, self::MAX_BYTES)));
        $headers = $parts[0]['headers'];
        $token = self::token($headers, $parts);
        if ($token === null) {
            return null;
        }
        $report = array_find($parts, static fn (array $part): bool => $part['type'] === 'message/delivery-status');
        if ($report !== null) {
            return self::fromReport($token, $report['body']);
        }
        // Older mail servers write a letter instead of a report.
        $sender = strtolower($headers['from'] ?? '');
        if (!str_contains($sender, 'mailer-daemon') && !str_contains($sender, 'postmaster') || str_contains(strtolower($headers['auto-submitted'] ?? ''), 'auto-replied')) {
            return null;
        }
        $text = implode("\n", array_column(array_filter($parts, static fn (array $part): bool => str_starts_with($part['type'], 'text/plain')), 'body'));
        // Of what it returns, only the letter itself: the board's own e-mail could have numbers like these in it.
        $letter = preg_split('/^(Message-ID|Received|Return-Path):/mi', $text, 2)[0] ?? '';
        if (preg_match('/^.*(?:\b[45]\.\d{1,3}\.\d{1,3}\b|\b5[0-9]{2}[ -]).*$/m', $letter, $line) !== 1) {
            return null;
        }
        return new Bounce($token, self::code('', $line[0]), self::brief($line[0]));
    }

    /** The report of RFC 3464: fields for the message, then for each recipient. */
    private static function fromReport(string $token, string $body): ?Bounce
    {
        foreach (preg_split('/\n[ \t]*\n/', trim($body)) ?: [] as $group) {
            $fields = self::headers($group);
            // "delayed" is still being tried, and "delivered" or "relayed" arrived.
            if (strtolower(trim($fields['action'] ?? '')) !== 'failed') {
                continue;
            }
            $said = preg_replace('/^[\w-]+\s*;\s*/', '', $fields['diagnostic-code'] ?? '') ?? '';
            return new Bounce($token, self::code($fields['status'] ?? '', $said), self::brief($said));
        }
        return null;
    }

    /** The most telling code: servers often report "5.0.0" and quote the real one. */
    private static function code(string $status, string $said): string
    {
        $status = preg_match('/^\s*([245]\.\d{1,3}\.\d{1,3})\b/', $status, $m) === 1 ? $m[1] : '';
        $quoted = preg_match('/\b([45]\.\d{1,3}\.\d{1,3})\b/', $said, $m) === 1 ? $m[1] : '';
        return $status === '' || preg_match('/^\d\.0\.0$/D', $status) === 1 ? ($quoted !== '' ? $quoted : $status) : $status;
    }

    /**
     * @param array<string, string> $headers of the returned e-mail
     * @param list<array{type: string, headers: array<string, string>, body: string}> $parts
     */
    private static function token(array $headers, array $parts): ?string
    {
        foreach (['to', 'delivered-to', 'x-original-to', 'envelope-to', 'x-envelope-to'] as $name) {
            if (preg_match('/\+([0-9a-f]{32})@/i', $headers[$name] ?? '', $m) === 1) {
                return strtolower($m[1]);
            }
        }
        // The headers of the e-mail that came back, which reports and letters return.
        foreach (array_slice($parts, 1) ?: $parts as $part) {
            if (preg_match('/^[ \t>]*Message-ID:\s*<([0-9a-f]{32})@/mi', $part['body'], $m) === 1) {
                return strtolower($m[1]);
            }
        }
        return null;
    }

    /**
     * The e-mail itself and the parts it is made of, their text decoded.
     *
     * @return non-empty-list<array{type: string, headers: array<string, string>, body: string}>
     */
    private static function parts(string $raw): array
    {
        $parts = [];
        $queue = [$raw];
        do {
            [$head, $body] = [...explode("\n\n", ltrim(array_shift($queue), "\n"), 2), ''];
            $headers = self::headers($head);
            $type = strtolower(trim(strtok($headers['content-type'] ?? 'text/plain', ';') ?: 'text/plain'));
            $body = match (strtolower(trim($headers['content-transfer-encoding'] ?? ''))) {
                'base64' => (string) base64_decode($body),
                'quoted-printable' => quoted_printable_decode($body),
                default => $body,
            };
            $parts[] = ['type' => $type, 'headers' => $headers, 'body' => str_replace("\r\n", "\n", $body)];
            if (str_starts_with($type, 'multipart/') && preg_match('/boundary\s*=\s*"?([^\s";]+)/i', $headers['content-type'] ?? '', $m) === 1) {
                $boundary = preg_quote($m[1], '/');
                // Before the first boundary is a note for old programs, after the last nothing.
                $inner = array_slice(preg_split("/^--{$boundary}(?:--)?[ \t]*\n?/m", $body) ?: [], 1);
                array_push($queue, ...array_filter($inner, static fn (string $part): bool => trim($part) !== ''));
            }
        } while ($queue !== [] && count($parts) < self::MAX_PARTS);
        return $parts;
    }

    /**
     * @return array<string, string> by lower-case name, the first of each
     */
    private static function headers(string $head): array
    {
        $headers = [];
        foreach (explode("\n", preg_replace('/\n[ \t]+/', ' ', $head) ?? '') as $line) {
            [$name, $value] = [...explode(':', $line, 2), ''];
            $headers[strtolower(trim($name))] ??= trim($value);
        }
        return $headers;
    }

    private static function brief(string $text): string
    {
        return mb_substr(trim(preg_replace('/\s+/', ' ', mb_scrub($text)) ?? ''), 0, 500);
    }
}
