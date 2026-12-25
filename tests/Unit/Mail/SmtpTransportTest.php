<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Mail;

use Inferno\Mail\MailException;
use Inferno\Mail\Message;
use Inferno\Mail\RecipientRefused;
use Inferno\Mail\SmtpTransport;
use Inferno\Tests\Support\FakeSmtpServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the SMTP client against a scripted local server and checks the exact
 * conversation: authentication, envelope, MIME body, line endings and
 * dot-stuffing.
 */
final class SmtpTransportTest extends TestCase
{
    public function testDeliversAuthenticatedMessageWithCorrectFraming(): void
    {
        [$port, $finish] = FakeSmtpServer::start();
        $message = new Message(
            to: 'mira@example.test',
            subject: 'Grüße from the board',
            html: "<p>Hello <strong>Mira</strong></p>\n<p>.leading dot</p>",
            text: "Hello Mira\n.leading dot\nlast line",
            fromAddress: 'no-reply@board.test',
            fromName: 'Inferno Forum',
            toName: 'Mira',
        );

        new SmtpTransport('127.0.0.1', $port, 'none', 'mailer', 's3cret pass', 5)->send($message);
        $transcript = $finish();

        self::assertStringContainsString('AUTH PLAIN ' . base64_encode("\0mailer\0s3cret pass") . "\r\n", $transcript);
        self::assertStringContainsString("MAIL FROM:<no-reply@board.test>\r\n", $transcript);
        self::assertStringContainsString("RCPT TO:<mira@example.test>\r\n", $transcript);
        self::assertStringContainsString("\r\nQUIT\r\n", $transcript);

        $data = substr($transcript, (int) strpos($transcript, "DATA\r\n") + 6);
        $data = substr($data, 0, (int) strpos($data, "\r\n.\r\n"));
        self::assertDoesNotMatchRegularExpression("/(?<!\r)\n/", $data, 'every line ends with CRLF');
        self::assertDoesNotMatchRegularExpression('/^\.[^.]/m', $data, 'lines starting with "." are dot-stuffed');
        self::assertMatchesRegularExpression('/^Subject: =\?UTF-8\?/mi', $data, 'non-ASCII subject is MIME-encoded');
        self::assertMatchesRegularExpression('/^Content-Type: multipart\/alternative/mi', $data);
        self::assertStringContainsString('text/plain', $data);
        self::assertStringContainsString('text/html', $data);
    }

    public function testAnEmailComesBackToItsOwnAddressWithItsOwnMark(): void
    {
        [$port, $finish] = FakeSmtpServer::start();
        $token = str_repeat('0f', 16);
        new SmtpTransport('127.0.0.1', $port, 'none', timeout: 5)->send(
            new Message('mira@example.test', 'Hi', '<p>Hi</p>', 'Hi', 'no-reply@board.test', 'Board', token: $token, returnPath: "returned+{$token}@board.test"),
        );
        $transcript = $finish();
        self::assertStringContainsString("MAIL FROM:<returned+{$token}@board.test>\r\n", $transcript);
        self::assertStringContainsString("Message-ID: <{$token}@board.test>\r\n", $transcript);
        self::assertStringContainsString('From: Board <no-reply@board.test>', $transcript);
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function refusals(): iterable
    {
        yield 'no such address' => ['nobody@example.test', '5.1.1', true];
        yield 'the board may not send there' => ['relay@example.test', '5.7.1', false];
        yield 'not now' => ['later@example.test', null, false];
    }

    #[DataProvider('refusals')]
    public function testTellsARefusedRecipientFromOtherFailures(string $address, ?string $status, bool $isAddress): void
    {
        [$port, $finish] = FakeSmtpServer::start();
        try {
            new SmtpTransport('127.0.0.1', $port, 'none', timeout: 5)->send(new Message($address, 'Hi', '<p>Hi</p>', 'Hi', 'b@example.test', 'Board'));
            self::fail('The e-mail was sent.');
        } catch (MailException $e) {
            self::assertSame($status, $e instanceof RecipientRefused ? $e->status : null);
            self::assertSame($isAddress, $e instanceof RecipientRefused && $e->isAddress);
        }
        self::assertStringNotContainsString('DATA', $finish());
    }

    public function testRefusesToSendCredentialsWithoutStartTls(): void
    {
        [$port, $finish] = FakeSmtpServer::start();
        try {
            new SmtpTransport('127.0.0.1', $port, 'tls', 'mailer', 'secret', 5)->send(
                new Message('a@example.test', 'Hi', '<p>Hi</p>', 'Hi', 'b@example.test', 'Board'),
            );
            self::fail('Expected a MailException.');
        } catch (MailException $e) {
            self::assertStringContainsString('STARTTLS', $e->getMessage());
        }
        $transcript = $finish();
        self::assertStringNotContainsString('AUTH', $transcript);
        self::assertStringNotContainsString('secret', $transcript);
    }
}
