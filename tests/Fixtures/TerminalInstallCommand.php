<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Laravel\Console\InstallCommand;

/** codemode:install with a person at a terminal. The default of the tests (TestCase). */
final class TerminalInstallCommand extends InstallCommand
{
    protected function hasTerminal(): bool
    {
        return true;
    }

    /** No wait between two checks of the Worker. */
    protected function pause(): void {}
}
