<?php

declare(strict_types=1);

namespace Inferno\Session;

use Inferno\Support\Token;
use Inferno\Support\Value;

/**
 * Request-scoped session state.
 *
 * The client holds an opaque random token; the server stores only its
 * SHA-256 digest, so a leaked sessions table cannot be replayed. Unknown
 * tokens are never adopted (no session fixation), and the token is rotated
 * whenever privileges change.
 */
final class Session
{
    public private(set) bool $dirty = false;
    public private(set) bool $regenerated = false;
    /** Token of the previous identity after regenerate(), so the store can delete it. */
    public private(set) ?string $previousToken = null;

    /** @var array<string, mixed> flash values from the previous request */
    private array $incomingFlash;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public private(set) string $token,
        private array $data = [],
        public readonly bool $isNew = true,
        public readonly int $lastActivityAt = 0,
    ) {
        $this->incomingFlash = Value::map($this->data['_flash'] ?? null);
        if (array_key_exists('_flash', $this->data)) {
            unset($this->data['_flash']);
            $this->dirty = true;
        }
    }

    public static function start(): self
    {
        return new self(Token::generate());
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function set(string $key, mixed $value): void
    {
        if (!array_key_exists($key, $this->data) || $this->data[$key] !== $value) {
            $this->data[$key] = $value;
            $this->dirty = true;
        }
    }

    public function remove(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->remove($key);
        return $value;
    }

    /** Stores a value for the next request only. */
    public function flash(string $key, mixed $value): void
    {
        $flash = Value::map($this->data['_flash'] ?? null);
        $flash[$key] = $value;
        $this->data['_flash'] = $flash;
        $this->dirty = true;
    }

    /** Reads a value flashed by the previous request. */
    public function flashed(string $key, mixed $default = null): mixed
    {
        return $this->incomingFlash[$key] ?? $default;
    }

    /**
     * Passes what the previous request flashed on to the next one, for a
     * request that shows none of it. What this request flashed itself stays.
     */
    public function reflash(): void
    {
        foreach (array_diff_key($this->incomingFlash, Value::map($this->data['_flash'] ?? null)) as $key => $value) {
            $this->flash($key, $value);
        }
    }

    public function userId(): int
    {
        return Value::int($this->data['user_id'] ?? null);
    }

    /**
     * Issues a new token for the same data. Required on login, logout and
     * any privilege change to defeat fixation.
     */
    public function regenerate(): void
    {
        $this->previousToken ??= $this->token;
        $this->token = Token::generate();
        $this->regenerated = true;
        $this->dirty = true;
    }

    /** Clears all data and rotates the token. */
    public function invalidate(): void
    {
        $this->data = [];
        $this->incomingFlash = [];
        $this->regenerate();
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }

    public function isEmpty(): bool
    {
        return $this->data === [];
    }
}
