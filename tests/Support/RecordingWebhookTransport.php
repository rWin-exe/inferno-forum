<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Webhook\HostResolver;
use Inferno\Webhook\WebhookTransport;
use Override;

/**
 * Stands in for the network in webhook tests: resolves host names from a
 * table (a public example address by default) and records each request,
 * answering with the next queued status (200 when none is queued).
 */
final class RecordingWebhookTransport implements WebhookTransport, HostResolver
{
    /** @var list<array{url: string, target: array{host: string, port: int, ip: string}, headers: array<string, string>, body: string}> */
    public array $requests = [];
    /** @var array<string, list<string>> */
    public array $addresses = [];
    /** @var list<int|\Throwable> */
    private array $answers = [];

    public function answer(int|\Throwable ...$answers): void
    {
        array_push($this->answers, ...$answers);
    }

    #[Override]
    public function resolve(string $host): array
    {
        return $this->addresses[$host] ?? ['93.184.215.14'];
    }

    #[Override]
    public function post(string $url, array $target, array $headers, string $body): int
    {
        $this->requests[] = ['url' => $url, 'target' => $target, 'headers' => $headers, 'body' => $body];
        $answer = array_shift($this->answers) ?? 200;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }
}
