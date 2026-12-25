<?php

declare(strict_types=1);

namespace Inferno\Conversation;

enum ParticipantState: string
{
    case Active = 'active';
    /** Left, but a new message brings the conversation back. */
    case Left = 'left';
    /** Left and ignores future messages. */
    case LeftPermanently = 'left_permanently';
}
