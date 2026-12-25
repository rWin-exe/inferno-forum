<?php

declare(strict_types=1);

namespace Inferno\Formatter;

use Inferno\User\UserSummary;

/**
 * Resolves "@name" mentions to members, in one batch per message.
 */
interface MentionResolver
{
    /**
     * @param list<string> $names raw names as written (without "@")
     * @return array<string, UserSummary> keyed by mb_strtolower(name)
     */
    public function resolve(array $names): array;
}
