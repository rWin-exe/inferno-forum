<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Mail;

use Inferno\Mail\Message;
use Inferno\Mail\PhpMailTransport;
use PHPUnit\Framework\TestCase;

/**
 * E-mails handed to PHP's mail(). Which program that gives them to can only
 * be said when PHP starts, so each test runs a PHP of its own with a stand-in
 * that keeps what it was given.
 */
final class PhpMailTransportTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-test-mail-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/sendmail', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '{$this->directory}/arguments'\ncat > '{$this->directory}/message'\nexit \${INFERNO_TEST_EXIT:-0}\n");
        chmod($this->directory . '/sendmail', 0o700);
    }

    protected function tearDown(): void
    {
        foreach (['sendmail', 'arguments', 'message'] as $file) {
            if ($this->directory !== '' && is_file($this->directory . '/' . $file)) {
                unlink($this->directory . '/' . $file);
            }
        }
        if ($this->directory !== '') {
            rmdir($this->directory);
        }
    }

    public function testTheServersMailProgramGetsTheWholeMessageOnce(): void
    {
        self::assertSame('sent', $this->send(['to' => 'mira@example.test', 'subject' => 'Grüße aus dem Forum, dessen Name so lang ist, dass die Betreffzeile umbrochen wird', 'toName' => 'Mira Müller', 'headers' => ['List-Unsubscribe' => '<https://forum.example/off>'], 'token' => str_repeat('0f', 16)]));
        $sent = (string) file_get_contents($this->directory . '/message');
        [$head, $body] = explode("\r\n\r\n", $sent, 2);
        $headers = iconv_mime_decode_headers($head, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        self::assertIsArray($headers);
        self::assertSame('Mira Müller <mira@example.test>', $headers['To']);
        self::assertSame('Grüße aus dem Forum, dessen Name so lang ist, dass die Betreffzeile umbrochen wird', $headers['Subject']);
        self::assertSame('Testforum <noreply@forum.example>', $headers['From']);
        self::assertSame('<https://forum.example/off>', $headers['List-Unsubscribe']);
        self::assertSame('<' . str_repeat('0f', 16) . '@forum.example>', $headers['Message-ID']);
        self::assertStringStartsWith('multipart/alternative; boundary="', (string) $headers['Content-Type']);
        foreach (['To', 'Subject', 'From', 'Date', 'Message-ID', 'MIME-Version'] as $name) {
            self::assertSame(1, preg_match_all('/^' . $name . ':/mi', $head), "{$name} once");
        }
        self::assertStringContainsString('Hallo Mira', quoted_printable_decode($body));
        self::assertStringContainsString('<p>Hallo <strong>Mira</strong></p>', quoted_printable_decode($body));
        self::assertDoesNotMatchRegularExpression("/(?<!\r)\n/", rtrim($sent, "\r\n"));
        // What cannot be delivered goes back to the sender, not to the web server's user.
        self::assertStringContainsString("-fnoreply@forum.example\n", (string) file_get_contents($this->directory . '/arguments'));
    }

    public function testItComesBackToTheAddressMeantForThat(): void
    {
        self::assertSame('sent', $this->send(['to' => 'mira@example.test', 'subject' => 'Hi', 'returnPath' => 'returned+0f0f@forum.example']));
        self::assertStringContainsString("-freturned+0f0f@forum.example\n", (string) file_get_contents($this->directory . '/arguments'));
    }

    /** Addresses may hold characters that mean something to a shell or an option parser; those stay off the command line. */
    public function testNothingUnusualGetsOnTheCommandLine(): void
    {
        foreach (['"a b"@forum.example', '-oQ/tmp@forum.example', "o'neil@forum.example", 'a$(id)@forum.example'] as $address) {
            self::assertSame('sent', $this->send(['to' => 'mira@example.test', 'subject' => 'Hi', 'fromAddress' => $address]));
            self::assertStringNotContainsString('-f', (string) file_get_contents($this->directory . '/arguments'), $address);
        }
    }

    public function testAnEmailTheProgramRefusesHasFailed(): void
    {
        self::assertStringStartsWith("MailException: PHP's mail() did not take the e-mail.", $this->send(['to' => 'mira@example.test', 'subject' => 'Hi'], exit: 1));
    }

    public function testWithoutTheFunctionItSaysSo(): void
    {
        self::assertSame("MailException: PHP's mail() is switched off on this server.", $this->send(['to' => 'mira@example.test', 'subject' => 'Hi'], ['-d', 'disable_functions=mail']));
    }

    public function testThePartsAreThoseOfTheMessage(): void
    {
        [$to, $subject, $headers, $body] = PhpMailTransport::parts(new Message('mira@example.test', 'Hi', '<p>Hi</p>', 'Hi', 'noreply@forum.example', 'Board'));
        self::assertSame(['mira@example.test', 'Hi'], [trim($to, '<>'), $subject]);
        self::assertStringNotContainsString("\r\n\r\n", $headers);
        self::assertStringStartsWith('--=_inferno_', $body);
    }

    /**
     * @param array<string, mixed> $message
     * @param list<string> $options
     */
    private function send(array $message, array $options = [], int $exit = 0): string
    {
        $script = 'require $argv[1]; $m = json_decode($argv[2], true); try { new Inferno\Mail\PhpMailTransport()->send(new Inferno\Mail\Message(...$m)); echo "sent"; } catch (Inferno\Mail\MailException $e) { echo "MailException: ", $e->getMessage(); }';
        $process = proc_open(
            [PHP_BINARY, '-d', "sendmail_path={$this->directory}/sendmail -t -i", '-d', 'mail.log=', ...$options, '-r', $script, '--', dirname(__DIR__, 3) . '/src/autoload.php', json_encode([
                'html' => '<p>Hallo <strong>Mira</strong></p>', 'text' => 'Hallo Mira', 'fromAddress' => 'noreply@forum.example', 'fromName' => 'Testforum', ...$message,
            ], JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: [...getenv(), 'INFERNO_TEST_EXIT' => (string) $exit],
        );
        self::assertIsResource($process);
        $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);
        return $said;
    }
}
