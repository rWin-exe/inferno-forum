<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\CurlTrust;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('curl')]
final class CurlTrustTest extends TestCase
{
    public function testAuthoritiesOfOnesOwnAreTheOnlyOnes(): void
    {
        self::assertSame([CURLOPT_CAINFO => '/etc/board/ca.pem'], CurlTrust::options('/etc/board/ca.pem'));
    }

    /** What php.ini names can only be set when PHP starts. */
    public function testWindowsKeepsTheListUnlessPhpIniNamesOne(): void
    {
        $windows = PHP_OS_FAMILY === 'Windows' ? [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA] : [];
        self::assertSame($windows, $this->optionsWith(''));
        self::assertSame([], $this->optionsWith('/etc/ca.pem'));
    }

    /** @return array<int, int|string> */
    private function optionsWith(string $file): array
    {
        // The extension may be on for this run only; its constants are all that is needed.
        $script = 'foreach (["CURLOPT_SSL_OPTIONS" => ' . CURLOPT_SSL_OPTIONS . ', "CURLSSLOPT_NATIVE_CA" => ' . CURLSSLOPT_NATIVE_CA . '] as $name => $value) { defined($name) || define($name, $value); }'
            . 'require $argv[1]; echo serialize(Inferno\Support\CurlTrust::options());';
        $process = proc_open(
            [PHP_BINARY, '-d', "openssl.cafile={$file}", '-r', $script, '--', dirname(__DIR__, 3) . '/src/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $options = unserialize((string) stream_get_contents($pipes[1]), ['allowed_classes' => false]);
        self::assertSame(0, proc_close($process));
        self::assertIsArray($options);
        return $options;
    }
}
