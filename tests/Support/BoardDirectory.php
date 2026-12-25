<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Dom\HTMLDocument;
use Inferno\Http\Cookie;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Mail\Message;
use Inferno\Mail\Transport;
use Override;
use Uri\Rfc3986\Uri;

/**
 * The integration tests on a board in a directory of a website instead of at
 * its top: INFERNO_TEST_DIRECTORY=/board-4711 (a name found nowhere else).
 *
 * The tests go on writing the addresses of a board at the top. The client
 * adds the directory to what it asks for, makes sure that every address in
 * the answer has it, and takes it away again for the assertions. So each test
 * also proves that nothing it touches leads out of the board.
 */
final readonly class BoardDirectory implements Transport
{
    private const string ORIGIN = 'http://localhost';
    /** Attributes that hold addresses, besides those that begin with "data-". */
    private const array ADDRESSES = ['href', 'src', 'srcset', 'action', 'formaction', 'poster', 'cite', 'content'];

    /** E-mails are checked on their way to where the tests look for them. */
    public function __construct(private Transport $mail)
    {
    }

    /** The directory, '' for a board at the top. */
    public static function path(): string
    {
        return getenv('INFERNO_TEST_DIRECTORY') ?: '';
    }

    /** The board's address, for its settings. */
    public static function url(): string
    {
        return self::ORIGIN . self::path();
    }

    /** The request a browser makes for the address a test names. */
    public static function ask(Request $request): Request
    {
        $directory = self::path();
        if ($directory === '') {
            return $request;
        }
        $uri = $request->uri;
        $path = $uri->getPath();
        if ($path !== $directory && !str_starts_with($path, $directory . '/')) {
            $uri = $uri->withPath($directory . ($path === '' ? '/' : $path));
        }
        $cookies = [];
        foreach ($request->cookies as $name => $value) {
            $cookies[$name . self::suffix()] = $value;
        }
        $headers = $request->headers;
        $referer = $headers->get('Referer');
        if ($referer !== null && str_starts_with($referer, self::ORIGIN . '/') && !str_starts_with($referer, self::url())) {
            $headers->set('Referer', self::url() . substr($referer, strlen(self::ORIGIN)));
        }
        // What forms carry along of the pages they were on: where to go back to, and links someone wrote.
        $query = self::withDirectory($request->query);
        $body = self::withDirectory($request->body);
        $server = [...$request->server, 'REQUEST_URI' => $uri->getPath() . ($uri->getQuery() !== null ? '?' . $uri->getQuery() : '')];
        return new Request($request->method, $uri, $headers, $query, $body, $cookies, $request->files, $server, $request->content() !== '' ? $request->content() : null);
    }

    /**
     * The answer as a board at the top would give it.
     *
     * @return list<string> the addresses that lead out of the directory
     */
    public static function answer(Response $response): array
    {
        if (self::path() === '') {
            return [];
        }
        $problems = [];
        foreach (['Location', 'Link'] as $header) {
            $value = $response->headers->get($header);
            if ($value !== null) {
                if (self::leadsOut($value)) {
                    $problems[] = "{$header}: {$value}";
                }
                // What another website is told, such as where to come back to, it is told in full.
                if (preg_match('~^(?:/|' . self::ORIGIN . ')~', $value) === 1) {
                    $response->headers->set($header, self::strip($value));
                }
            }
        }
        $type = (string) $response->headers->get('Content-Type');
        if (str_starts_with($type, 'text/html')) {
            $problems = [...$problems, ...self::problems($response->content)];
        } elseif (str_contains($type, 'json')) {
            $answer = json_decode($response->content, true);
            // The description of the API names paths below its own address.
            $problems = [...$problems, ...is_array($answer) && isset($answer['openapi']) ? [] : self::jsonProblems($answer)];
        } elseif (str_contains($type, 'xml') && preg_match_all('~["\'>](http://localhost[^"\'<\s]*)~', $response->content, $m) > 0) {
            $problems = [...$problems, ...array_filter($m[1], self::leadsOut(...))];
        }
        $response->content = self::strip($response->content);
        $cookies = [];
        foreach ($response->cookies as $cookie) {
            $name = str_ends_with($cookie->name, self::suffix()) ? substr($cookie->name, 0, -strlen(self::suffix())) : $cookie->name;
            $cookies[$name] = new Cookie($name, $cookie->value, $cookie->expires, $cookie->path, $cookie->domain, $cookie->secure, $cookie->httpOnly, $cookie->sameSite);
        }
        $response->cookies = $cookies;
        return array_values(array_unique($problems));
    }

    #[Override]
    public function send(Message $message): void
    {
        $problems = [];
        if (preg_match_all('~' . self::ORIGIN . '[^"\'<>\s]*~', $message->html . "\n" . $message->text . "\n" . implode("\n", $message->headers), $m) > 0) {
            $problems = array_filter($m[0], self::leadsOut(...));
        }
        if ($problems !== []) {
            throw new \PHPUnit\Framework\AssertionFailedError("Addresses outside of the board's directory in \"{$message->subject}\":\n- " . implode("\n- ", array_unique($problems)));
        }
        $this->mail->send(new Message(
            $message->to, $message->subject, self::strip($message->html), self::strip($message->text), $message->fromAddress, $message->fromName,
            $message->toName, array_map(self::strip(...), $message->headers), $message->token, $message->returnPath,
        ));
    }

    /** @return list<string> */
    private static function problems(string $html): array
    {
        if ($html === '') {
            return [];
        }
        $problems = [];
        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                if (in_array($attribute->name, self::ADDRESSES, true) || str_starts_with($attribute->name, 'data-')) {
                    foreach ($attribute->name === 'srcset' ? explode(',', $attribute->value) : [$attribute->value] as $value) {
                        if (self::leadsOut(trim($value))) {
                            $problems[] = "<{$element->localName} {$attribute->name}=\"{$value}\">";
                        }
                    }
                }
            }
            if ($element->localName === 'script' && str_contains((string) $element->getAttribute('type'), 'json') || $element->getAttribute('type') === 'importmap') {
                $problems = [...$problems, ...self::jsonProblems(json_decode($element->textContent, true))];
            }
        }
        return $problems;
    }

    /** @return list<string> */
    private static function jsonProblems(mixed $value, string $key = ''): array
    {
        if (is_array($value)) {
            $problems = [];
            foreach ($value as $name => $each) {
                $problems = [...$problems, ...self::leadsOut((string) $name) ? ["{$name}"] : [], ...self::jsonProblems($each, is_int($name) ? $key : $name)];
            }
            return $problems;
        }
        if (!is_string($value)) {
            return [];
        }
        // A piece of a page, or an address; the paths of the API's description are none.
        return str_contains($value, '</') || str_contains($value, '/>') ? self::problems($value) : (self::leadsOut($value) ? ["{$key}: {$value}"] : []);
    }

    /** Whether this is an address on the website, but beside the board. */
    private static function leadsOut(string $address): bool
    {
        if (str_starts_with($address, self::ORIGIN)) {
            $address = substr($address, strlen(self::ORIGIN));
        }
        return preg_match('~^/(?!/)~', $address) === 1 && preg_match('~^' . preg_quote(self::path(), '~') . '(?:[/?#]|$)~', $address) !== 1;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    private static function withDirectory(array $input): array
    {
        foreach ($input as $name => $value) {
            if (is_array($value)) {
                $input[$name] = self::withDirectory($value);
            } elseif (is_string($value)) {
                $value = self::add($value);
                $input[$name] = $name === 'return' && preg_match('~^/(?!/)~', $value) === 1 && !str_starts_with($value, self::path()) ? self::path() . $value : $value;
            }
        }
        return $input;
    }

    /** Text that names the board's address as if it were at the top of a website, with the one it has. */
    public static function add(string $text): string
    {
        if (self::path() === '') {
            return $text;
        }
        $text = preg_replace('~' . self::ORIGIN . '(?!' . preg_quote(self::path(), '~') . ')(?=[/\s)"\'<]|$)~', self::url(), $text) ?? $text;
        // The same in JSON, with escaped slashes.
        return str_replace(str_replace('/', '\/', self::ORIGIN . '/'), str_replace('/', '\/', self::url() . '/'), $text);
    }

    /** Text the board keeps or sends, as a board at the top of a website has it. */
    public static function strip(string $text): string
    {
        $directory = self::path();
        if ($directory === '') {
            return $text;
        }
        // "/board-4711" alone, before a query for example, is the front page.
        $text = preg_replace('~' . preg_quote($directory, '~') . '(?=["\'?#<\s]|$)~', $directory . '/', $text) ?? $text;
        // As a value in an address it is the page to come back to; in "redirect_uri=http%3A…" for another website it stays.
        $text = str_replace('=' . rawurlencode($directory), '=', $text);
        return str_replace([$directory, str_replace('/', '\/', $directory)], '', $text);
    }

    private static function suffix(): string
    {
        return '_' . hash('xxh32', self::path());
    }
}
