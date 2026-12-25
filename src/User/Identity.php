<?php

declare(strict_types=1);

namespace Inferno\User;

/**
 * Minimal public identity of a member, as needed to render names and
 * avatars. Uses PHP 8.4 interface properties: full entities and slim read
 * models (post authors, online lists) satisfy it with plain properties.
 */
interface Identity
{
    public int $id { get; }

    public string $username { get; }

    /** 0 when the member has no uploaded avatar. */
    public int $avatarVersion { get; }

    /** CSS modifier for group styling (e.g. "admin"), or '' for none. */
    public string $styleClass { get; }
}
