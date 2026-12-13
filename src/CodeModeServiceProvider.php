<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\Laravel\Console\InstallCommand;
use CodeMode\Laravel\Console\RunnersCommand;
use CodeMode\Laravel\Console\StartCommand;
use CodeMode\Laravel\Setup\Scripts;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the config `codemode`, the runner manager, the shared run path,
 * the command codemode:runners (SPEC.md rules 14.1, 14.2, 14.32) and the
 * setup commands codemode:install and codemode:start.
 */
class CodeModeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(Config::path(), Config::KEY);

        $this->app->singleton(RunnerManager::class);
        $this->app->singleton(Host::class);
        $this->app->singleton(Scripts::class, fn ($app) => new Scripts($app->basePath('vendor/bin')));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([Config::path() => $this->app->configPath('codemode.php')], Config::TAG);

            $this->commands([RunnersCommand::class, InstallCommand::class, StartCommand::class]);
        }
    }
}
