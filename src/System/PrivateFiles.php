<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Http\Request;
use Inferno\Kernel\Paths;
use Inferno\Support\Value;

/**
 * Whether the web server hands out what is nobody's business: the settings,
 * the database, the logs.
 *
 * Only public/ is meant to be a website. On many hosting packages the whole
 * board lies in the directory of the website all the same. There the .htaccess
 * files keep everything else to themselves, but they are lost easily (many FTP
 * programs do not show files whose names begin with a dot), and not every web
 * server reads them. So the board puts a secret into a file and asks its own
 * web server for it, the one that sent this request on, and nobody else.
 */
final readonly class PrivateFiles
{
    private const float TIMEOUT = 3.0;
    private const int MAX_BYTES = 65_536;

    public function __construct(private Paths $paths)
    {
    }

    /**
     * The address a private file has if nothing protects it, or null where
     * it has none: the web server then knows no more of the board than public/.
     */
    public function address(Request $request, string $file): ?string
    {
        $path = $this->path($request, $file);
        return $path === null ? null : ($request->isSecure() ? 'https' : 'http') . '://' . ($request->header('host') ?? 'localhost') . $path;
    }

    public function check(Request $request): Reach
    {
        $file = 'storage/cache/reach-' . bin2hex(random_bytes(8)) . '.txt';
        $path = $this->path($request, $file);
        if ($path === null) {
            return Reach::Hidden;
        }
        $secret = bin2hex(random_bytes(16));
        if (@file_put_contents($this->paths->base($file), $secret) === false) {
            return Reach::Unknown;
        }
        try {
            $answer = $this->ask($request, $path);
        } finally {
            @unlink($this->paths->base($file));
        }
        return match (true) {
            $answer === null => Reach::Unknown,
            str_contains($answer, $secret) => Reach::Exposed,
            default => Reach::Hidden,
        };
    }

    /** The front controller is public/index.php: with "public" in its address, everything beside it has one, too. */
    private function path(Request $request, string $file): ?string
    {
        $script = Value::string($request->server['SCRIPT_NAME'] ?? null);
        return str_ends_with($script, '/public/index.php') ? substr($script, 0, -strlen('public/index.php')) . $file : null;
    }

    /** What the web server answers, or null when it cannot be asked. */
    private function ask(Request $request, string $path): ?string
    {
        $server = $request->server;
        $ip = Value::string($server['SERVER_ADDR'] ?? null);
        $port = Value::int($server['SERVER_PORT'] ?? null);
        $host = $request->header('host') ?? '';
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $port < 1 || preg_match('/^[A-Za-z0-9.:\[\]-]{1,255}$/D', $host) !== 1 || !function_exists('stream_socket_client')) {
            return null;
        }
        // Whether this web server itself speaks TLS; a proxy in front of it may do that for it.
        $tls = in_array(strtolower(Value::string($server['HTTPS'] ?? null)), ['on', '1'], true) || $port === 443;
        $name = preg_replace('/:\d+$/', '', $host) ?? $host;
        $socket = @stream_socket_client(
            ($tls ? 'tls' : 'tcp') . '://' . (str_contains($ip, ':') ? "[{$ip}]" : $ip) . ":{$port}",
            timeout: self::TIMEOUT,
            context: stream_context_create(['ssl' => ['peer_name' => trim($name, '[]')]]),
        );
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, (int) self::TIMEOUT);
        $answer = @fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: {$host}\r\nUser-Agent: InfernoForum-SelfCheck\r\nConnection: close\r\n\r\n") === false
            ? false
            : stream_get_contents($socket, self::MAX_BYTES);
        fclose($socket);
        return is_string($answer) && str_starts_with($answer, 'HTTP/') ? $answer : null;
    }
}
