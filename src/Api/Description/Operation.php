<?php

declare(strict_types=1);

namespace Inferno\Api\Description;

use Inferno\Api\ApiScope;

/**
 * One call of the REST API as the OpenAPI description lists it.
 *
 * @phpstan-import-type JsonSchema from Schema
 */
final readonly class Operation
{
    /**
     * @param string $path below /api/v1, with parameters as {id}
     * @param string $id a name for generated clients
     * @param list<ApiScope> $scopes one of these is enough; none for a call without a key
     * @param array<string, JsonSchema> $query parameters of the query
     * @param array<string, JsonSchema> $body what a JSON or form body may hold; a name ending in "!" is required
     * @param JsonSchema|null $data what the answer has as "data"; null for an answer without a body
     * @param JsonSchema|null $meta what it has as "meta"
     * @param bool $conflicts whether it answers 409 when the state does not allow it
     * @param bool $threadFields whether the body also takes answers to thread fields (field_3)
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $id,
        public string $tag,
        public array $scopes,
        public string $summary,
        public string $description = '',
        public array $query = [],
        public array $body = [],
        public int $status = 200,
        public ?array $data = null,
        public ?array $meta = null,
        public bool $conflicts = false,
        public bool $threadFields = false,
    ) {
    }

    /** @return list<string> the names in the path */
    public function pathParameters(): array
    {
        preg_match_all('/\{(\w+)\}/', $this->path, $m);
        return $m[1];
    }

    /** Whether the request can be refused for what it says. */
    public function canBeInvalid(): bool
    {
        return $this->query !== [] || $this->body !== [];
    }
}
