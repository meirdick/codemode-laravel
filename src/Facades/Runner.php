<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Facades;

use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Testing\FakeRunner;
use Illuminate\Support\Facades\Facade;

/**
 * The runner manager (SPEC.md rule 14.14).
 *
 * @method static \CodeMode\Contracts\CodeRunner runner(?string $name = null)
 * @method static \CodeMode\Laravel\RunnerManager extend(string $name, \Closure $factory)
 * @method static void purge(?string $name = null)
 * @method static \CodeMode\Laravel\Settings settings()
 * @method static bool enabled()
 * @method static string defaultName()
 * @method static list<string> kept()
 * @method static \CodeMode\Laravel\Drivers\DriverRegistry drivers()
 *
 * @see RunnerManager
 */
class Runner extends Facade
{
    /**
     * Replace every runner with a fake that records each program.
     *
     * @param  mixed  $result  a value, a RunResult, or fn (string $source, ToolBridge $bridge)
     */
    public static function fake(mixed $result = null): FakeRunner
    {
        return static::getFacadeRoot()->fake($result);
    }

    protected static function getFacadeAccessor(): string
    {
        return RunnerManager::class;
    }
}
