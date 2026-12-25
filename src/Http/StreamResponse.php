<?php

declare(strict_types=1);

namespace Inferno\Http;

use Override;

/**
 * A response whose body is copied from an open stream when it is sent, so
 * a large file never has to fit in memory. The stream is read from where
 * it stands, for $length bytes.
 */
final class StreamResponse extends Response
{
    private bool $read = false;

    /**
     * @param resource $stream
     * @param array<string, string> $headers
     */
    public function __construct(
        private mixed $stream,
        private readonly int $length,
        int $status = 200,
        array $headers = [],
    ) {
        parent::__construct('', $status, $headers);
    }

    /**
     * The bytes left in $stream from where it stands.
     *
     * @param resource $stream
     */
    public static function remaining(mixed $stream): int
    {
        return max(0, (int) (fstat($stream)['size'] ?? 0) - (int) ftell($stream));
    }

    #[Override]
    public function send(bool $includeBody = true): void
    {
        parent::send(false);
        if (!$includeBody) {
            $this->close();
            return;
        }
        if ($this->read) {
            echo $this->content;
            return;
        }
        if (is_resource($this->stream)) {
            $output = fopen('php://output', 'wb');
            if ($output !== false) {
                stream_copy_to_stream($this->stream, $output, $this->length);
                fclose($output);
            }
        }
        $this->close();
    }

    /** The body as one string; it is read from the stream once. */
    #[Override]
    public function body(): string
    {
        if (!$this->read) {
            $this->content = is_resource($this->stream) && $this->length > 0 ? (string) stream_get_contents($this->stream, $this->length) : '';
            $this->read = true;
            $this->close();
        }
        return $this->content;
    }

    #[Override]
    public function clearBody(): void
    {
        parent::clearBody();
        $this->read = true;
        $this->close();
    }

    private function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
