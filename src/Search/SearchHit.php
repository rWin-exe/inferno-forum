<?php

declare(strict_types=1);

namespace Inferno\Search;

use Inferno\User\UserSummary;

final readonly class SearchHit
{
    public function __construct(
        public int $postId,
        public int $threadId,
        public int $nodeId,
        public string $threadTitle,
        public string $body,
        public int $createdAt,
        public UserSummary $author,
        public bool $isFirstPost,
    ) {
    }
}
