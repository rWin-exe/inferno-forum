<?php

declare(strict_types=1);

namespace Inferno\Poll;

/**
 * Who may see a poll's results, and when. The rule applies to everyone,
 * staff included, so "after closing" really keeps the results hidden.
 */
enum PollResults: string
{
    case Always = 'always';
    case AfterVote = 'after_vote';
    case AfterClose = 'after_close';
}
