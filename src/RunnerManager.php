<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use Closure;
use CodeMode\BooleanSetting;
use CodeMode\Contracts\Closeable;
use CodeMode\Contracts\CodeRunner;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Drivers\Driver;
use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\Testing\FakeRunner;
use CodeMode\RunnerFault;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\PackageManifest;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Builds and keeps the runners of config('codemode') (SPEC.md rules 14.4,
 * 14.6, 14.9 to 14.12). The facade CodeMode\Laravel\Facades\Runner is over
 * this class.
 */
class RunnerManager
{
    /**
     * One runner object per name per process (rule 14.12).
     *
     * @var array<string, CodeRunner>
     */
    protected array $runners = [];

    /**
     * @var array<string, Closure(array<string, mixed>, Container): CodeRunner>
     */
    protected array $extensions = [];

    protected ?FakeRunner $fake = null;

    protected ?DriverRegistry $registry = null;

    public function __construct(protected Container $container) {}

    /**
     * config('codemode') with blank values restored (rule 14.4) and the
     * shared keys checked (rule 14.6).
     *
     * @throws RunnerUnavailable misconfigured, for a bad shared key
     */
    public function settings(): Settings
    {
        $raw = $this->container->make('config')->get(Config::KEY);

        try {
            if (! is_array($raw)) {
                throw new InvalidConfig('', $raw, 'must be an array. Publish the file: php artisan vendor:publish --tag='.Config::TAG);
            }

            return Settings::from(Config::withoutBlanks($raw));
        } catch (InvalidConfig $e) {
            $name = is_array($raw) && is_string($raw['default'] ?? null) && $raw['default'] !== '' ? $raw['default'] : Config::DEFAULTS['default'];

            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, $e->getMessage(), previous: $e);
        }
    }

    /**
     * The name of the default runner, as config('codemode.default') gives it.
     * It does not check the config.
     */
    public function defaultName(): string
    {
        $default = $this->container->make('config')->get(Config::KEY.'.default');

        return is_string($default) && $default !== '' ? $default : Config::DEFAULTS['default'];
    }

    /**
     * False when config('codemode.enabled') is false, 0, "0" or "false"
     * (rule 14.8). True for each other value: a value that is not a boolean
     * setting counts as on, so that the run gives misconfigured and the log
     * names the key (rule 14.6).
     */
    public function enabled(): bool
    {
        return BooleanSetting::tryFrom($this->container->make('config')->get(Config::KEY.'.enabled', true)) !== false;
    }

    /**
     * The runner of a name (a block under `runners`, or a driver name), built
     * once per process and kept.
     *
     * @throws RunnerUnavailable not_installed or misconfigured, when it cannot be built; any Throwable of the build is misconfigured
     */
    public function runner(?string $name = null): CodeRunner
    {
        $settings = $this->settings();
        $name ??= $settings->default;

        if ($this->fake !== null) {
            return $this->fake;
        }

        if (isset($this->runners[$name])) {
            return $this->runners[$name];
        }

        try {
            return $this->runners[$name] = $this->build($name, $settings);
        } catch (RunnerUnavailable $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, "the runner {$name} cannot be built: ".$e::class.': '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * The driver of a name, from its block. Null when nothing declares the
     * driver.
     *
     * @throws RunnerUnavailable misconfigured
     */
    public function driver(string $name, ?Settings $settings = null): ?Driver
    {
        $settings ??= $this->settings();

        try {
            $driver = (string) $settings->block($name)['driver'];
        } catch (InvalidConfig $e) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, $e->getMessage(), previous: $e);
        }

        if (isset($this->extensions[$driver])) {
            return new Driver($driver, null, null, Driver::EXTENDED, true);
        }

        return $this->drivers()->find($driver);
    }

    /**
     * Register a driver in app code. The closure gets the block and the
     * container, and returns a CodeRunner. It wins over a package driver of
     * the same name.
     *
     * @param  Closure(array<string, mixed>, Container): CodeRunner  $factory
     */
    public function extend(string $name, Closure $factory): static
    {
        $this->extensions[$name] = $factory;

        return $this;
    }

    /**
     * Drop the kept runner of a name, or of every name, and call close() on
     * each that is Closeable (rule 14.12).
     */
    public function purge(?string $name = null): void
    {
        $names = $name === null ? array_keys($this->runners) : [$name];

        foreach ($names as $key) {
            $runner = $this->runners[$key] ?? null;
            unset($this->runners[$key]);

            if ($runner instanceof Closeable) {
                $runner->close();
            }
        }
    }

    /**
     * Replace every runner with a fake (rule 14.14).
     *
     * @param  mixed  $result  a value, a RunResult, or fn (string $source, ToolBridge $bridge)
     */
    public function fake(mixed $result = null): FakeRunner
    {
        return $this->fake = new FakeRunner($result);
    }

    /**
     * The names of the runners that this process keeps.
     *
     * @return list<string>
     */
    public function kept(): array
    {
        return array_keys($this->runners);
    }

    public function drivers(): DriverRegistry
    {
        return $this->registry ??= new DriverRegistry(
            $this->container->bound(PackageManifest::class) ? $this->container->make(PackageManifest::class) : null,
            DriverRegistry::FIXED,
            function (string $note): void {
                if ($this->container->bound('log')) {
                    $this->container->make(LoggerInterface::class)->warning('codemode: '.$note);
                }
            },
        );
    }

    /**
     * Use another driver registry (tests: a fake PackageManifest or fixed map).
     */
    public function useDrivers(DriverRegistry $registry): static
    {
        $this->registry = $registry;

        return $this;
    }

    /**
     * @throws RunnerUnavailable
     */
    protected function build(string $name, Settings $settings): CodeRunner
    {
        try {
            $block = $settings->block($name);
        } catch (InvalidConfig $e) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, $e->getMessage(), previous: $e);
        }

        $driverName = (string) $block['driver'];

        if (isset($this->extensions[$driverName])) {
            return $this->make($name, $block, fn (array $config): mixed => ($this->extensions[$driverName])($config, $this->container), "the closure of Runner::extend('{$driverName}')");
        }

        $driver = $this->drivers()->find($driverName);

        if ($driver === null) {
            throw DriverRegistry::notInstalled($driverName);
        }

        $factory = $this->drivers()->factory($driver);

        return $this->make($name, $block, fn (array $config): mixed => $factory->make($config), 'the factory '.$factory::class);
    }

    /**
     * Rule 14.6: an InvalidArgumentException from the factory is
     * RunnerUnavailable(misconfigured). Any other Throwable from the factory
     * or the extend closure, and a result that is not a CodeRunner, is
     * misconfigured too. The cause goes to the log, never to the model.
     *
     * @param  array<string, mixed>  $block
     * @param  Closure(array<string, mixed>): mixed  $make
     */
    protected function make(string $name, array $block, Closure $make, string $source): CodeRunner
    {
        try {
            $runner = $make($block);
        } catch (RunnerUnavailable $e) {
            throw $e;
        } catch (InvalidArgumentException $e) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, "the block runners.{$name} is not valid: {$e->getMessage()}".$this->envNote($name, $block), previous: $e);
        } catch (Throwable $e) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, "{$source} threw ".$e::class." for the block runners.{$name}: {$e->getMessage()}".$this->envNote($name, $block), previous: $e);
        }

        if (! $runner instanceof CodeRunner) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, "{$source} returned ".get_debug_type($runner).', not a '.CodeRunner::class.'.');
        }

        return $runner;
    }

    /**
     * The env variables that the published file reads for this block.
     *
     * @param  array<string, mixed>  $block
     */
    private function envNote(string $name, array $block): string
    {
        $env = [];

        foreach (array_keys($block) as $key) {
            if (($variable = Config::envFor("runners.{$name}.{$key}")) !== null) {
                $env[] = "runners.{$name}.{$key} from {$variable}";
            }
        }

        return $env === [] ? '' : ' (env: '.implode(', ', $env).')';
    }
}
