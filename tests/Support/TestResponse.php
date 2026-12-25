<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Http\Response;
use Inferno\Kernel\Application;
use PHPUnit\Framework\Assert;

final readonly class TestResponse
{
    public function __construct(
        public Response $response,
        public Application $app,
    ) {
    }

    public function status(): int
    {
        return $this->response->status;
    }

    public function body(): string
    {
        return $this->response->body();
    }

    public function header(string $name): ?string
    {
        return $this->response->headers->get($name);
    }

    public function location(): string
    {
        return (string) $this->header('Location');
    }

    /**
     * @return array<string, mixed>
     */
    public function json(): array
    {
        $data = json_decode($this->body(), true);
        Assert::assertIsArray($data, 'Response is not JSON: ' . substr($this->body(), 0, 300));
        return $data;
    }

    public function assertStatus(int $expected): self
    {
        Assert::assertSame($expected, $this->status(), sprintf(
            "Expected HTTP %d, got %d. %s\n%s",
            $expected,
            $this->status(),
            $this->location() !== '' ? 'Location: ' . $this->location() : '',
            substr(strip_tags($this->body()), 0, 600),
        ));
        return $this;
    }

    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    public function assertRedirect(?string $to = null): self
    {
        Assert::assertTrue($this->response->isRedirect(), "Expected a redirect, got HTTP {$this->status()}: " . substr(strip_tags($this->body()), 0, 400));
        if ($to !== null) {
            Assert::assertStringStartsWith($to, $this->location());
        }
        return $this;
    }

    public function assertSee(string $text): self
    {
        Assert::assertStringContainsString(BoardDirectory::strip($text), $this->body());
        return $this;
    }

    public function assertDontSee(string $text): self
    {
        Assert::assertStringNotContainsString(BoardDirectory::strip($text), $this->body());
        return $this;
    }

    public function assertHeader(string $name, string $expected): self
    {
        Assert::assertSame($expected, $this->header($name), "The {$name} header");
        return $this;
    }
}
