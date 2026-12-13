<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Drivers;

use CodeMode\Contracts\RunnerFactory;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use Illuminate\Foundation\PackageManifest;
use Throwable;

/**
 * Finds the RunnerFactory of a driver name (SPEC.md rules 14.9 to 14.11).
 *
 * The five drivers of this project come from FIXED and class_exists(), so
 * `dont-discover` cannot remove them. Other drivers come from
 * `extra.laravel.codemode-runners` of each package, read per package from
 * the public PackageManifest::$manifest after one providers() call.
 */
class DriverRegistry
{
    /**
     * Rule 15.1: driver => Composer package, factory class, setup script (rule 15.5).
     *
     * @var array<string, array{package: string, factory: string, script: ?string}>
     */
    public const FIXED = [
        'interpreter' => ['package' => 'codemode/interpreter', 'factory' => 'CodeMode\Interpreter\InterpreterRunnerFactory', 'script' => null],
        'process' => ['package' => 'codemode/runner-process', 'factory' => 'CodeMode\Process\ProcessRunnerFactory', 'script' => 'codemode-engine-install'],
        'workerd' => ['package' => 'codemode/runner-workerd', 'factory' => 'CodeMode\Workerd\WorkerdRunnerFactory', 'script' => 'codemode-workerd'],
        'cloudflare' => ['package' => 'codemode/runner-cloudflare', 'factory' => 'CodeMode\Cloudflare\CloudflareRunnerFactory', 'script' => 'codemode-cloudflare-deploy'],
        'sandbox' => ['package' => 'codemode/runner-sandbox', 'factory' => 'CodeMode\Sandbox\SandboxRunnerFactory', 'script' => 'codemode-sandbox-image'],
    ];

    /**
     * Drivers of FIXED whose package is not released yet (not on Packagist):
     * no command offers `composer require` for them.
     *
     * @var list<string>
     */
    public const UNRELEASED = ['sandbox'];

    /** The manifest key of a runner package. */
    public const MANIFEST_KEY = 'codemode-runners';

    /**
     * The manifest keys of the setup hooks of a runner package: driver name =>
     * a vendor/bin script of the same package. codemode:install runs the
     * install script; codemode:start runs the start script in the foreground.
     */
    public const INSTALL_KEY = 'codemode-install';

    public const START_KEY = 'codemode-start';

    /**
     * Driver name => package => factory class, from the manifest.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $declared = null;

    /**
     * Notes for the log: manifest entries that the registry ignores.
     *
     * @var list<string>
     */
    private array $notes = [];

    /**
     * @param  array<string, array{package: string, factory: string, script: ?string}>  $fixed  FIXED; a test may pass another map
     * @param  (\Closure(string): void)|null  $log  receives each note once, when the manifest is read
     */
    public function __construct(
        private readonly ?PackageManifest $manifest,
        private readonly array $fixed = self::FIXED,
        private readonly ?\Closure $log = null,
    ) {}

    /**
     * The driver of a name, installed or not. Null when nothing declares it.
     *
     * @throws RunnerUnavailable misconfigured when two packages declare the name
     */
    public function find(string $name): ?Driver
    {
        // Read the manifest first, so that its notes reach the log also for a fixed name.
        $declared = $this->declared();

        if (isset($this->fixed[$name])) {
            $fixed = $this->fixed[$name];

            return new Driver($name, $fixed['package'], $fixed['factory'], Driver::FIXED, class_exists($fixed['factory']), $fixed['script']);
        }

        $packages = $declared[$name] ?? [];

        if (count($packages) > 1) {
            throw new RunnerUnavailable($name, RunnerFault::Misconfigured, "the packages ".implode(' and ', array_keys($packages))." both declare the driver \"{$name}\" in extra.laravel.".self::MANIFEST_KEY.'. Remove one of them, or add one to dont-discover.');
        }

        if ($packages === []) {
            return null;
        }

        $package = (string) array_key_first($packages);
        $factory = $packages[$package];

        return new Driver($name, $package, is_string($factory) ? $factory : null, Driver::MANIFEST, is_string($factory) && class_exists($factory));
    }

    /**
     * Build the factory of a driver with `new` and no argument (rule 14.9).
     *
     * @throws RunnerUnavailable not_installed or misconfigured
     */
    public function factory(Driver $driver): RunnerFactory
    {
        if (! $driver->installed) {
            throw self::notInstalled($driver->name, $driver);
        }

        $class = (string) $driver->factory;

        if (! is_subclass_of($class, RunnerFactory::class)) {
            throw new RunnerUnavailable($driver->name, RunnerFault::Misconfigured, "the package {$driver->package} declares the factory {$class}, which does not implement ".RunnerFactory::class.'.');
        }

        try {
            return new $class;
        } catch (Throwable $e) {
            throw new RunnerUnavailable($driver->name, RunnerFault::Misconfigured, "the factory {$class} cannot be built with new and no argument: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * The RunnerUnavailable(not_installed) of a name (rule 14.11).
     */
    public static function notInstalled(string $name, ?Driver $driver = null): RunnerUnavailable
    {
        $detail = match (true) {
            $driver !== null && $driver->source === Driver::FIXED && self::unreleased($driver) => "the driver \"{$name}\" needs the package {$driver->package}, which is not released yet. The released runners: ".implode(', ', self::released()).'.',
            $driver !== null && $driver->source === Driver::FIXED => "the driver \"{$name}\" needs the package {$driver->package}. Run: composer require {$driver->package}",
            $driver !== null => "the package {$driver->package} declares the driver \"{$name}\", but its factory class ".($driver->factory ?? '(none)').' does not exist.',
            default => "no installed package declares the driver \"{$name}\" in extra.laravel.".self::MANIFEST_KEY.', and no code registers it with Runner::extend().',
        };

        return new RunnerUnavailable($name, RunnerFault::NotInstalled, $detail);
    }

    /** Is the package of a fixed driver not released yet? */
    public static function unreleased(Driver $driver): bool
    {
        return $driver->source === Driver::FIXED && in_array($driver->name, self::UNRELEASED, true);
    }

    /**
     * The drivers of FIXED whose package is released.
     *
     * @return list<string>
     */
    public static function released(): array
    {
        return array_values(array_diff(array_keys(self::FIXED), self::UNRELEASED));
    }

    /**
     * The vendor/bin script that the package of a manifest driver declares
     * under extra.laravel.<$key> (INSTALL_KEY or START_KEY). Null for a fixed
     * driver, for a name with no such script, and for a value that is not a
     * script name. Only the package that declares the driver counts.
     */
    public function hook(string $name, string $key): ?string
    {
        if (isset($this->fixed[$name]) || $this->manifest === null) {
            return null;
        }

        $packages = $this->declared()[$name] ?? [];

        if (count($packages) !== 1) {
            return null;
        }

        $package = (string) array_key_first($packages);
        $extra = ((array) $this->manifest->manifest)[$package] ?? null;
        $script = is_array($extra) && is_array($extra[$key] ?? null) ? ($extra[$key][$name] ?? null) : null;

        if ($script === null) {
            return null;
        }

        if (! is_string($script) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $script) !== 1) {
            $this->note("The package {$package} declares extra.laravel.{$key}.{$name}, which is not a script name of vendor/bin. It is ignored.");

            return null;
        }

        return $script;
    }

    /**
     * Every driver that the fixed map or the manifest declares, by name.
     * A name that two packages declare is left out; see conflicts().
     *
     * @return array<string, Driver>
     */
    public function all(): array
    {
        $drivers = [];

        foreach (array_keys($this->fixed) as $name) {
            $drivers[$name] = $this->find($name);
        }

        foreach ($this->declared() as $name => $packages) {
            if (count($packages) === 1) {
                $drivers[$name] = $this->find($name);
            }
        }

        return array_filter($drivers);
    }

    /**
     * Driver names that more than one package declares, with the packages.
     *
     * @return array<string, list<string>>
     */
    public function conflicts(): array
    {
        $conflicts = [];

        foreach ($this->declared() as $name => $packages) {
            if (count($packages) > 1) {
                $conflicts[$name] = array_keys($packages);
            }
        }

        return $conflicts;
    }

    /**
     * Manifest entries that the registry ignores, for the log.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        $this->declared();

        return $this->notes;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function declared(): array
    {
        if ($this->declared !== null) {
            return $this->declared;
        }

        $this->declared = [];

        if ($this->manifest === null) {
            return $this->declared;
        }

        // Rule 14.9: providers() loads the manifest; $manifest holds it per package.
        $this->manifest->providers();

        foreach ((array) $this->manifest->manifest as $package => $extra) {
            $runners = is_array($extra) ? ($extra[self::MANIFEST_KEY] ?? null) : null;

            if ($runners === null) {
                continue;
            }

            if (! is_array($runners)) {
                $this->note("The package {$package} has extra.laravel.".self::MANIFEST_KEY.' that is not an object. It declares no driver.');

                continue;
            }

            foreach ($runners as $name => $factory) {
                $name = (string) $name;

                if (isset($this->fixed[$name])) {
                    if ($package !== $this->fixed[$name]['package']) {
                        $this->note("The package {$package} declares the driver \"{$name}\", a name of the package {$this->fixed[$name]['package']}. The declaration is ignored.");
                    }

                    continue;
                }

                $this->declared[$name][(string) $package] = $factory;
            }
        }

        foreach ($this->conflicts() as $name => $packages) {
            $this->note('The packages '.implode(' and ', $packages)." both declare the driver \"{$name}\". The driver gives misconfigured.");
        }

        return $this->declared;
    }

    private function note(string $note): void
    {
        $this->notes[] = $note;

        if ($this->log !== null) {
            ($this->log)($note);
        }
    }
}
