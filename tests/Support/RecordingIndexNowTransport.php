<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Discovery\IndexNowTransport;
use Override;

/**
 * Stands in for the IndexNow service: records each submission and answers
 * with the next queued status (200 OK when none is queued).
 */
final class RecordingIndexNowTransport implements IndexNowTransport
{
    /** @var list<array{url: string, body: array<string, mixed>}> */
    public array $requests = [];
    /** @var list<int|\Throwable> */
    private array $answers = [];

    public function answer(int|\Throwable ...$answers): void
    {
        array_push($this->answers, ...$answers);
    }

    #[Override]
    public function post(string $url, string $json): int
    {
        $body = json_decode(BoardDirectory::strip($json), true, flags: JSON_THROW_ON_ERROR);
        $this->requests[] = ['url' => $url, 'body' => is_array($body) ? $body : []];
        $answer = array_shift($this->answers) ?? 200;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }
        return $answer;
    }

    /**
     * The addresses of the last submission.
     *
     * @return list<string>
     */
    public function lastUrls(): array
    {
        $last = $this->requests[array_key_last($this->requests) ?? -1]['body']['urlList'] ?? [];
        return is_array($last) ? array_values(array_map(strval(...), $last)) : [];
    }
}
