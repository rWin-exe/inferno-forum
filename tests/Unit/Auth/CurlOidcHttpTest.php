<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Auth;

use Inferno\Auth\Oidc\CurlOidcHttp;
use Inferno\Auth\Oidc\OidcException;
use Inferno\Webhook\HostResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The client that talks to sign-in providers, against a real HTTP server on
 * this machine. Only that server's address is trusted; everything private,
 * unencrypted, redirected or too large is refused.
 */
#[RequiresPhpExtension('curl')]
final class CurlOidcHttpTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        self::$port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__, 2) . '/Support/oidc-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$server = $process;
        $deadline = microtime(true) + 5;
        while (@fsockopen('127.0.0.1', self::$port) === false) {
            if (microtime(true) > $deadline) {
                self::fail('The test server did not start.');
            }
            usleep(20_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    public function testFetchesJsonFromATrustedServer(): void
    {
        $response = $this->client()->get($this->url('/.well-known/openid-configuration'));
        self::assertSame(200, $response['status']);
        $document = json_decode($response['body'], true);
        self::assertIsArray($document);
        self::assertSame(['application/json', 'InfernoForum-SignIn'], [$document['accept'], $document['agent']]);
    }

    public function testPostsAFormWithTheGivenHeaders(): void
    {
        $response = $this->client()->post($this->url('/echo'), ['code' => 'a b', 'verifier' => 'ü&=+'], ['Authorization' => 'Basic abc']);
        $echo = json_decode($response['body'], true);
        self::assertIsArray($echo);
        self::assertSame('POST', $echo['method']);
        self::assertSame('application/x-www-form-urlencoded', $echo['type']);
        self::assertSame('Basic abc', $echo['authorization']);
        self::assertSame('code=a%20b&verifier=%C3%BC%26%3D%2B', $echo['body']);
    }

    public function testGivenHeadersTakeThePlaceOfTheUsualOnes(): void
    {
        $response = $this->client()->get($this->url('/echo'), ['Authorization' => 'Bearer abc', 'Accept' => 'application/vnd.example+json', 'User-Agent' => 'ExampleBot (https://example.test, 1.0)']);
        $echo = json_decode($response['body'], true);
        self::assertIsArray($echo);
        self::assertSame(['GET', 'Bearer abc', 'application/vnd.example+json', 'ExampleBot (https://example.test, 1.0)'], [$echo['method'], $echo['authorization'], $echo['accept'], $echo['agent']]);
        $echo = json_decode($this->client()->post($this->url('/echo'), ['a' => 'b'])['body'], true);
        self::assertIsArray($echo);
        self::assertSame(['application/json', 'InfernoForum-SignIn'], [$echo['accept'], $echo['agent']]);
    }

    public function testDoesNotFollowRedirects(): void
    {
        $response = $this->client()->get($this->url('/redirect'));
        self::assertSame(302, $response['status']);
        self::assertSame('', $response['body']);
    }

    public function testRefusesAnswersLargerThanOneMegabyte(): void
    {
        $this->expectExceptionMessageMatches('/larger than 1 MB/');
        $this->client()->get($this->url('/huge'));
    }

    public function testRefusesPrivateAndUnencryptedAddresses(): void
    {
        $untrusted = new CurlOidcHttp($this->resolver(['id.example.test' => ['93.184.215.14'], 'inside.example.test' => ['10.0.0.5'], 'mixed.example.test' => ['93.184.215.14', '127.0.0.1']]));
        foreach ([
            $this->url('/.well-known/openid-configuration') => '/not on the public internet/',
            'https://localhost/x' => '/not a name on the public internet/',
            'https://intranet/x' => '/not a name on the public internet/',
            'https://inside.example.test/x' => '/not on the public internet/',
            'https://mixed.example.test/x' => '/not on the public internet/',
            'http://id.example.test/x' => '/HTTPS only/',
            'https://unknown.example.test/x' => '/does not resolve/',
            'ftp://id.example.test/x' => '/cannot be used/',
            'https://user:pass@id.example.test/x' => '/cannot be used/',
        ] as $url => $reason) {
            try {
                $untrusted->get($url);
                self::fail("Fetched {$url}");
            } catch (OidcException $e) {
                self::assertMatchesRegularExpression($reason, $e->getMessage(), $url);
            }
        }
    }

    public function testSaysWhichAddressesAreUsable(): void
    {
        $client = new CurlOidcHttp($this->resolver());
        self::assertTrue($client->isUsableAddress('https://id.example.test/authorize'));
        self::assertFalse($client->isUsableAddress('http://id.example.test/authorize'));
        self::assertFalse($client->isUsableAddress('https://user@id.example.test/authorize'));
        self::assertFalse($client->isUsableAddress('javascript:alert(1)'));
        self::assertTrue($this->client()->isUsableAddress($this->url('/authorize')), 'a trusted address may use plain HTTP');
        self::assertTrue((new CurlOidcHttp($this->resolver(), allowPrivate: true))->isUsableAddress('http://keycloak.lan/realms/x'));
    }

    private function client(): CurlOidcHttp
    {
        return new CurlOidcHttp($this->resolver(), trustedAddresses: ['127.0.0.1']);
    }

    /**
     * @param array<string, list<string>> $names
     */
    private function resolver(array $names = []): HostResolver
    {
        return new class ($names) implements HostResolver {
            /** @param array<string, list<string>> $names */
            public function __construct(private readonly array $names)
            {
            }

            public function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->names[$host] ?? []);
            }
        };
    }

    private function url(string $path): string
    {
        return 'http://127.0.0.1:' . self::$port . $path;
    }
}
