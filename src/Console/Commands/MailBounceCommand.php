<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Mail\BounceCollector;
use Inferno\Mail\BounceReader;
use Override;

/**
 * Takes in one e-mail that came back, from the mail server through a pipe
 * or from a file. The mail server hears of no failure when it is something
 * else, or it would send that back as well.
 */
#[AsCommand(
    name: 'mail:bounce',
    description: 'Take in an e-mail that came back, from standard input (for a mail server that hands it to a program)',
    usage: 'mail:bounce [--file=FILE]',
)]
final class MailBounceCommand extends Command
{
    public function __construct(private readonly BounceCollector $returned)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $file = $input->option('file');
        $raw = @file_get_contents($file ?? 'php://stdin', length: BounceReader::MAX_BYTES);
        if ($raw === false) {
            $output->error(($file ?? 'Standard input') . ' cannot be read.');
            return self::FAILURE;
        }
        $known = $this->returned->take($raw);
        if ($file !== null) {
            $output->success($known ? 'One of the board’s e-mails came back; see the e-mail log.' : 'This is none of the board’s e-mails that came back, or it is no longer in the log.');
        }
        return self::SUCCESS;
    }
}
