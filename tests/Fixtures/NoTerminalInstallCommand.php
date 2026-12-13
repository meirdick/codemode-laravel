<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Laravel\Console\InstallCommand;

/** codemode:install with stdin that is not a terminal, as with < /dev/null. */
final class NoTerminalInstallCommand extends InstallCommand
{
    protected function hasTerminal(): bool
    {
        return false;
    }
}
