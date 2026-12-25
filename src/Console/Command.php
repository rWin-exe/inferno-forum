<?php

declare(strict_types=1);

namespace Inferno\Console;

abstract class Command
{
    public const int SUCCESS = 0;
    public const int FAILURE = 1;

    abstract public function run(Input $input, Output $output): int;
}
