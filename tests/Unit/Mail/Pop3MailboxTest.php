<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Mail;

use Inferno\Mail\MailException;
use Inferno\Mail\Pop3Mailbox;
use PHPUnit\Framework\TestCase;

final class Pop3MailboxTest extends TestCase
{
    private string $directory = '';
    /** @var resource|null */
    private $process = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-test-pop3-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
        // Only this test's own directory under the system's temporary directory.
        if (str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-test-pop3-') && is_dir($this->directory)) {
            array_map(unlink(...), glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    public function testReadsAndDeletesMessages(): void
    {
        file_put_contents($this->directory . '/a1.eml', "Subject: One\r\n\r\n.starts with a dot\r\nlast");
        file_put_contents($this->directory . '/b2.eml', "Subject: Two\r\n\r\nstays");
        file_put_contents($this->directory . '/large3.eml', "Subject: Three\n\n" . str_repeat("line\n", 1000));
        $mailbox = $this->mailbox('s3cret');

        self::assertSame(['a1', 'b2', 'large3'], array_keys($mailbox->messages()));
        self::assertSame("Subject: One\r\n\r\n.starts with a dot\r\nlast", $mailbox->read('a1'));
        self::assertSame("Subject: Two\r\n\r\nstays", $mailbox->read('b2'));
        self::assertSame(400, substr_count((string) $mailbox->read('large3'), "\r\n") + 1, 'Only the beginning of a large one.');
        self::assertNull($mailbox->read('unknown'));
        $mailbox->delete('a1');
        self::assertFileExists($this->directory . '/a1.eml', 'Gone only once the visit ends.');
        $mailbox->close();

        $transcript = $this->transcript();
        self::assertStringContainsString("USER board\r\nPASS s3cret\r\n", $transcript);
        self::assertStringContainsString("TOP 3 400\r\n", $transcript);
        self::assertFileDoesNotExist($this->directory . '/a1.eml');
        self::assertFileExists($this->directory . '/b2.eml');
    }

    public function testAWrongPasswordIsReportedWithoutIt(): void
    {
        try {
            $this->mailbox('wrong-password')->messages();
            self::fail('Signed in with a wrong password.');
        } catch (MailException $e) {
            self::assertStringContainsString('answered PASS with: -ERR [AUTH]', $e->getMessage());
            self::assertStringNotContainsString('wrong-password', $e->getMessage());
        }
    }

    public function testSendsNoPasswordWithoutEncryptionWhereItIsAskedFor(): void
    {
        try {
            $this->mailbox('s3cret', 'tls')->messages();
            self::fail('Went on without encryption.');
        } catch (MailException $e) {
            self::assertStringContainsString('answered STLS', $e->getMessage());
        }
        self::assertStringNotContainsString('PASS', $this->transcript());
    }

    private function mailbox(string $password, string $encryption = 'none'): Pop3Mailbox
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/fake-pop3-server.php', $this->directory, $this->directory . '/transcript'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->process = $process;
        return new Pop3Mailbox('127.0.0.1', (int) trim((string) fgets($pipes[1])), $encryption, 'board', $password, 5);
    }

    private function transcript(): string
    {
        $deadline = microtime(true) + 5;
        while (!is_file($this->directory . '/transcript') && microtime(true) < $deadline) {
            usleep(10_000);
        }
        return (string) file_get_contents($this->directory . '/transcript');
    }
}
