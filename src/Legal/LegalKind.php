<?php

declare(strict_types=1);

namespace Inferno\Legal;

/** The documents a board can publish and ask members to accept. */
enum LegalKind: string
{
    case Terms = 'terms';
    case Privacy = 'privacy';

    /** The users column holding the version a member accepted. */
    public function userColumn(): string
    {
        return $this->value . '_version';
    }

    public function route(): string
    {
        return 'legal.' . $this->value;
    }
}
