<?php

declare(strict_types=1);

namespace Inferno\Http;

/**
 * Case-insensitive header collection. Header injection (CR/LF) is rejected.
 */
final class Headers
{
    /** @var array<string, array{0: string, 1: list<string>}> lowercase => [original name, values] */
    private array $headers = [];

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(array $headers = [])
    {
        foreach ($headers as $name => $value) {
            $this->set($name, $value);
        }
    }

    /**
     * @param array<string, mixed> $server
     */
    public static function fromServer(array $server): self
    {
        $headers = new self();
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers->set(str_replace('_', '-', substr($key, 5)), $value);
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers->set(str_replace('_', '-', $key), $value);
            }
        }
        return $headers;
    }

    /**
     * @param string|list<string> $value
     */
    public function set(string $name, string|array $value): void
    {
        $values = is_array($value) ? $value : [$value];
        foreach ([$name, ...$values] as $part) {
            if (strpbrk($part, "\r\n\0") !== false) {
                throw new \InvalidArgumentException('Header names and values must not contain CR, LF or NUL.');
            }
        }
        $this->headers[strtolower($name)] = [$name, $values];
    }

    public function add(string $name, string $value): void
    {
        $key = strtolower($name);
        if (!isset($this->headers[$key])) {
            $this->set($name, $value);
            return;
        }
        if (strpbrk($value, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('Header values must not contain CR, LF or NUL.');
        }
        $this->headers[$key][1][] = $value;
    }

    public function get(string $name): ?string
    {
        $entry = $this->headers[strtolower($name)] ?? null;
        return $entry === null ? null : implode(', ', $entry[1]);
    }

    public function has(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    public function remove(string $name): void
    {
        unset($this->headers[strtolower($name)]);
    }

    /**
     * @return array<string, list<string>> original-case name => values
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->headers as [$name, $values]) {
            $all[$name] = $values;
        }
        return $all;
    }
}
