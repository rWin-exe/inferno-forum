<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Push\PushTransport;
use Override;

/**
 * Stands in for push services: records each request and answers with the
 * next queued status (201 Created when none is queued).
 */
final class RecordingPushTransport implements PushTransport
{
    /** @var list<array{url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];
    /** @var list<int|\Throwable> */
    private array $answers = [];

    public function answer(int|\Throwable ...$answers): void
    {
        array_push($this->answers, ...$answers);
    }

    #[Override]
    public function post(string $url, array $headers, string $body): int
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
        $answer = array_shift($this->answers) ?? 201;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }
}
