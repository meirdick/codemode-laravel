<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests;

use CodeMode\Laravel\CodeModeServiceProvider;
use CodeMode\Laravel\Console\InstallCommand;
use CodeMode\Laravel\Console\StartCommand;
use CodeMode\Laravel\Tests\Fixtures\TerminalInstallCommand;
use CodeMode\Laravel\Tests\Fixtures\TerminalStartCommand;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [CodeModeServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The commands test only stdin for a terminal. In the tests, a person
        // is at a terminal, unless a test binds a NoTerminal fixture.
        $this->app->bind(InstallCommand::class, TerminalInstallCommand::class);
        $this->app->bind(StartCommand::class, TerminalStartCommand::class);
    }
}
