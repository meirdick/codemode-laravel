<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Laravel\Console\StartCommand;

/** codemode:start with a person at a terminal. The default of the tests (TestCase). */
final class TerminalStartCommand extends StartCommand
{
    protected function hasTerminal(): bool
    {
        return true;
    }
}
