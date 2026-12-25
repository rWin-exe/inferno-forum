<?php

declare(strict_types=1);

namespace Inferno\Conversation;

use Inferno\User\UserSummary;

final readonly class Participant
{
    public function __construct(
        public UserSummary $user,
        public ParticipantState $state,
    ) {
    }
}
