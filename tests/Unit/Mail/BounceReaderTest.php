<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Mail;

use Inferno\Mail\BounceReader;
use Inferno\Mail\BounceReason;
use Inferno\Mail\RecipientRefused;
use Inferno\Tests\Support\Reports;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BounceReaderTest extends TestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef';

    public function testReadsTheReportOfAMailServer(): void
    {
        $bounce = BounceReader::read(Reports::report(self::TOKEN));
        self::assertNotNull($bounce);
        self::assertSame([self::TOKEN, '5.1.1', '550 5.1.1 <mira@example.test>: Recipient address rejected: User unknown'], [$bounce->token, $bounce->code, $bounce->detail]);
    }

    public function testPrefersTheCodeThatSaysMore(): void
    {
        self::assertSame('5.2.2', BounceReader::read(Reports::report(self::TOKEN, '5.0.0', '552 5.2.2 Over quota'))?->code);
        self::assertSame('5.1.1', BounceReader::read(Reports::report(self::TOKEN, '5.1.1', '554 5.0.0 Service unavailable'))?->code);
        self::assertSame('5.0.0', BounceReader::read(Reports::report(self::TOKEN, '5.0.0', '550 no such user'))?->code);
    }

    public function testReadsTheLetterOfAnOlderMailServer(): void
    {
        $bounce = BounceReader::read(Reports::letter(self::TOKEN));
        self::assertNotNull($bounce);
        self::assertSame([self::TOKEN, '5.2.2', 'Remote host said: 550 5.2.2 Mailbox full'], [$bounce->token, $bounce->code, $bounce->detail]);
    }

    public function testKnowsTheEmailByTheMarkInTheAddressAlone(): void
    {
        $raw = str_replace(['To: returned@board.test', 'Message-ID: <' . self::TOKEN], ['To: <returned+' . self::TOKEN . '@board.test>', 'Message-ID: <removed'], Reports::report(self::TOKEN));
        self::assertSame(self::TOKEN, BounceReader::read($raw)?->token);
    }

    public function testReadsEncodedParts(): void
    {
        $status = "Reporting-MTA: dns; mx.example.test\n\nFinal-Recipient: rfc822; mira@example.test\nAction: failed\nStatus: 5.1.10\n";
        $raw = "From: postmaster@example.test\nContent-Type: multipart/report; boundary=b1\n\n"
            . "--b1\nContent-Type: message/delivery-status\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode($status), 76, "\n")
            . "\n--b1\nContent-Type: message/rfc822\n\nMessage-ID: <" . self::TOKEN . "@board.test>\nSubject: Hello\n\nHello\n--b1--\n";
        self::assertSame('5.1.10', BounceReader::read($raw)?->code);
    }

    /** @return iterable<string, array{string}> */
    public static function noFailures(): iterable
    {
        yield 'still being tried' => [Reports::report(self::TOKEN, '4.4.1', 'connection timed out', 'delayed')];
        yield 'delivered' => [Reports::report(self::TOKEN, '2.0.0', '250 ok', 'delivered')];
        yield 'out of office' => [Reports::outOfOffice(self::TOKEN)];
        yield 'about an e-mail that is not named' => [str_replace(self::TOKEN, 'somebody-elses', Reports::report(self::TOKEN))];
        yield 'an answer that quotes the code' => ["From: Mira <mira@example.test>\nTo: returned+" . self::TOKEN . "@board.test\n\nWhat does 5.1.1 mean?"];
        yield 'an answer that quotes the headers' => ["From: Mira <mira@example.test>\n\n> Message-ID: <" . self::TOKEN . "@board.test>\n550 5.1.1 no"];
        yield 'nothing' => [''];
        yield 'garbage' => [random_bytes(2000)];
        yield 'an unending nest' => ["Content-Type: multipart/mixed; boundary=a\n\n" . str_repeat("--a\nContent-Type: multipart/mixed; boundary=a\n\n", 5000)];
    }

    #[DataProvider('noFailures')]
    public function testIgnoresWhatIsNoFailure(string $raw): void
    {
        self::assertNull(BounceReader::read($raw));
    }

    public function testTellsWhetherItIsTheAddress(): void
    {
        $reasons = [];
        foreach (['5.1.1', '5.1.10', '5.1.2', '5.2.1', '5.4.4', '5.2.2', '4.2.2', '5.1.8', '5.7.1', '4.4.1', ''] as $code) {
            $reasons[$code] = BounceReason::of($code)->value;
        }
        self::assertSame([
            '5.1.1' => 'unknown', '5.1.10' => 'unknown', '5.1.2' => 'unknown', '5.2.1' => 'unknown', '5.4.4' => 'unknown',
            '5.2.2' => 'full', '4.2.2' => 'full', '5.1.8' => 'refused', '5.7.1' => 'refused', '4.4.1' => 'refused', '' => 'refused',
        ], $reasons);
        self::assertTrue(new RecipientRefused('550 5.1.1 User unknown')->isAddress);
        self::assertFalse(new RecipientRefused('554 5.7.1 Relay access denied')->isAddress);
        self::assertFalse(new RecipientRefused('550 Requested action not taken')->isAddress);
    }
}
