<?php

declare(strict_types=1);

namespace Inferno\Http;

use Inferno\Support\Value;

/**
 * A file received through a multipart upload. The client supplied name and
 * MIME type are untrusted and only kept for display; the real type must be
 * detected from content.
 */
final readonly class UploadedFile
{
    public function __construct(
        public string $path,
        public string $clientName,
        public int $size,
        public int $error,
    ) {
    }

    public function isValid(): bool
    {
        return $this->error === UPLOAD_ERR_OK && $this->path !== '' && is_file($this->path);
    }

    /** Whether PHP turned the file down for its size (upload_max_filesize). */
    public function isTooLargeForPhp(): bool
    {
        return $this->error === UPLOAD_ERR_INI_SIZE || $this->error === UPLOAD_ERR_FORM_SIZE;
    }

    /** Detected MIME type based on file content (never the client header). */
    public function detectedMimeType(): string
    {
        return new \finfo(FILEINFO_MIME_TYPE)->file($this->path) ?: 'application/octet-stream';
    }

    /**
     * Normalises PHP's $_FILES structure (including nested "name[]" arrays).
     *
     * @param array<array-key, mixed> $files
     * @return array<string, UploadedFile|list<UploadedFile>>
     */
    public static function normalize(array $files): array
    {
        $normalized = [];
        foreach ($files as $field => $spec) {
            if (!is_string($field) || !is_array($spec) || !isset($spec['error'])) {
                continue;
            }
            if (is_array($spec['error'])) {
                $paths = Value::array($spec['tmp_name'] ?? null);
                $names = Value::array($spec['name'] ?? null);
                $sizes = Value::array($spec['size'] ?? null);
                $list = [];
                foreach ($spec['error'] as $i => $error) {
                    if (is_int($error)) {
                        $list[] = new self(Value::string($paths[$i] ?? null), Value::string($names[$i] ?? null), Value::int($sizes[$i] ?? null), $error);
                    }
                }
                $normalized[$field] = $list;
            } else {
                $normalized[$field] = new self(
                    Value::string($spec['tmp_name'] ?? null),
                    Value::string($spec['name'] ?? null),
                    Value::int($spec['size'] ?? null),
                    Value::int($spec['error'], UPLOAD_ERR_NO_FILE),
                );
            }
        }
        return $normalized;
    }
}
