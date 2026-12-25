<?php

declare(strict_types=1);

namespace Inferno\Formatter;

use Inferno\User\GroupMention;

/**
 * Resolves "@name" mentions to groups, for the names that are no member's,
 * where a message can mention groups.
 */
interface GroupMentionResolver
{
    /**
     * @param list<string> $names raw names as written (without "@")
     * @return array<string, GroupMention> keyed by mb_strtolower(name)
     */
    public function resolveGroups(array $names): array;
}
