<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Laravel\Console\StartCommand;

/** codemode:start with stdin that is not a terminal, as under a process supervisor. */
final class NoTerminalStartCommand extends StartCommand
{
    protected function hasTerminal(): bool
    {
        return false;
    }
}
