<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Console;

use CodeMode\BooleanSetting;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Drivers\Driver;
use CodeMode\Laravel\Drivers\RunnerSetup;
use CodeMode\Laravel\Inputs;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Settings;
use CodeMode\Laravel\Setup\CloudflareSetup;
use CodeMode\RunnerFault;
use Illuminate\Console\Command;
use Throwable;

/**
 * codemode:runners (SPEC.md rule 14.32). Lists the declared drivers and the
 * configured blocks, and runs `return 1` on the default runner and on every
 * block whose driver is installed.
 */
class RunnersCommand extends Command
{
    protected $signature = 'codemode:runners
        {--all : Run every block, and count a missing driver as a fault}';

    protected $description = 'List the code mode drivers and runner blocks, and run "return 1" on each installed runner';

    /** The program of the check. */
    public const PROGRAM = 'return 1';

    public function handle(RunnerManager $manager): int
    {
        try {
            $settings = $manager->settings();
        } catch (RunnerUnavailable $e) {
            $this->components->error('The codemode config is not valid: '.$this->cause($e));

            return self::FAILURE;
        }

        $this->drivers($manager);

        if (! $settings->enabled) {
            $this->components->warn('Code mode is off (codemode.enabled is false). No runner is built.');

            return self::SUCCESS;
        }

        $names = array_keys($settings->runners);

        if (! in_array($settings->default, $names, true)) {
            $names[] = $settings->default;
        }

        $this->newLine();
        $this->components->info("Runner blocks. Default: {$settings->default}.");

        $faults = 0;

        try {
            foreach ($names as $name) {
                $faults += $this->check($manager, $settings, $name) ? 0 : 1;
            }
        } finally {
            $manager->purge();
        }

        return $faults === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return bool false for a fault that counts
     */
    protected function check(RunnerManager $manager, Settings $settings, string $name): bool
    {
        $isDefault = $name === $settings->default;
        $label = $name.($isDefault ? ' (default)' : '');

        try {
            $driver = $manager->driver($name, $settings);
        } catch (RunnerUnavailable $e) {
            $this->fault($label, $e, null);

            return false;
        }

        if (($driver === null || ! $driver->installed) && ! $isDefault && ! $this->option('all')) {
            $this->components->twoColumnDetail($label, $this->notInstalled($driver, $settings, $name));

            return true;
        }

        $missing = $driver !== null && $driver->installed
            ? RunnerSetup::missing($driver->name, $name, $settings->runners[$name] ?? [])
            : null;

        // A block that nobody set up is not run: no connect, no fault
        // (rule 14.32). The default runner and --all run it.
        if ($missing !== null && ! $isDefault && ! $this->option('all')) {
            $this->components->twoColumnDetail($label, "not set up ({$missing})");
            $this->bwrapLineOf($driver, $settings, $name);

            return true;
        }

        $ok = $this->probe($manager, $settings, $name, $label, $driver, $missing);

        $this->bwrapLineOf($driver, $settings, $name);

        return $ok;
    }

    protected function bwrapLineOf(?Driver $driver, Settings $settings, string $name): void
    {
        if ($driver !== null && $driver->installed && $driver->name === 'workerd') {
            $this->bwrapLine($settings->runners[$name] ?? []);
        }
    }

    /**
     * The bwrap setting of a workerd block: codemode:start reads it. The line
     * shows the setting, not the state of a running sidecar: a start with
     * --bwrap or --no-bwrap, or a start at a terminal, can differ from it.
     *
     * @param  array<string, mixed>  $block
     */
    protected function bwrapLine(array $block): void
    {
        $text = ! array_key_exists('bwrap', $block)
            ? "not read (the block has no 'bwrap' key)"
            // A boolean setting (rule 14.6): 1, 0, "1", "0", "true" and "false" also count.
            : match ($block['bwrap'] === null ? 'not set' : BooleanSetting::tryFrom($block['bwrap'])) {
                true => 'on (codemode:start without --no-bwrap uses bwrap, or fails)',
                false => 'off (codemode:start without --bwrap does not use bwrap)',
                'not set' => 'not set (codemode:start tries bwrap)',
                default => null,
            };

        if ($text !== null) {
            $this->line("    bwrap setting: {$text}");
        }
    }

    /**
     * Runs `return 1` on the runner and prints the result.
     *
     * @return bool false for a fault that counts
     */
    protected function probe(RunnerManager $manager, Settings $settings, string $name, string $label, ?Driver $driver, ?string $missing = null): bool
    {
        $started = hrtime(true);

        try {
            $result = $manager->runner($name)->run(self::PROGRAM, new EmptyBridge, $settings->limits, Inputs::now());
        } catch (RunnerUnavailable $e) {
            $this->fault($label, $e, $driver, $missing, $settings->runners[$name] ?? []);

            return false;
        } catch (Throwable $e) {
            $this->components->twoColumnDetail($label, '<fg=red>fault</>');
            $this->line('    cause: '.$e::class.': '.$e->getMessage());

            return false;
        }

        $ms = (hrtime(true) - $started) / 1e6;

        if (! $result->ok || $result->json !== '1') {
            $this->components->twoColumnDetail($label, '<fg=red>fault</>');
            $this->line('    the program "'.self::PROGRAM.'" gave '.($result->ok ? "the value {$result->json}" : "{$result->error?->type->value}: {$result->error?->message}"));

            return false;
        }

        $this->components->twoColumnDetail($label, sprintf('<fg=green>ok</> (%.1f ms)', $ms));

        return true;
    }

    protected function drivers(RunnerManager $manager): void
    {
        $registry = $manager->drivers();

        $this->components->info('Drivers.');

        foreach ($registry->all() as $driver) {
            $this->components->twoColumnDetail(
                $driver->name,
                ($driver->package ?? 'app code').' '.($driver->installed ? '<fg=green>installed</>' : '<fg=yellow>not installed</>'),
            );
        }

        foreach ($registry->conflicts() as $name => $packages) {
            $this->components->twoColumnDetail($name, '<fg=red>declared by '.implode(' and ', $packages).'</>');
        }

        foreach ($registry->notes() as $note) {
            $this->components->warn($note);
        }
    }

    protected function notInstalled(?Driver $driver, Settings $settings, string $name): string
    {
        if ($driver !== null && $driver->source === Driver::FIXED) {
            return "not installed (composer require {$driver->package})";
        }

        $driverName = (string) ($settings->runners[$name]['driver'] ?? $name);

        return $driver === null
            ? "not installed (no installed package declares the driver {$driverName})"
            : "not installed (the factory {$driver->factory} of {$driver->package} does not exist)";
    }

    /**
     * @param  string|null  $missing  the next step when the block is not set up
     * @param  array<string, mixed>  $block
     */
    protected function fault(string $label, RunnerUnavailable $e, ?Driver $driver, ?string $missing = null, array $block = []): void
    {
        $this->components->twoColumnDetail($label, "<fg=red>{$e->reason->value}</>");
        $this->line('    cause: '.$this->cause($e));

        if ($driver !== null && $driver->source === Driver::FIXED && ! $driver->installed) {
            $this->line("    setup: composer require {$driver->package}");
        }

        if ($driver !== null && $driver->installed && $missing !== null) {
            $this->line("    setup: {$missing}");
        } elseif ($driver !== null && $driver->installed && $driver->name === 'cloudflare') {
            // Never the bare deploy script: run as it is, it deploys or
            // rotates the Worker codemode-runner (it can serve another app).
            foreach (CloudflareSetup::faultLines($e->reason, $block, $this->laravel->environmentFilePath(), $e->getMessage()) as $line) {
                $this->line("    {$line}");
            }
        } elseif ($driver !== null && $driver->source === Driver::FIXED && $driver->name === 'sandbox') {
            // The Laravel step: it installs the engine, builds the image and writes the env line.
            // The bare image script without --build exits 1.
            $this->line('    setup: php artisan codemode:install sandbox');
        } elseif ($driver !== null && $driver->installed && $driver->name === 'process') {
            // The Laravel step: it runs the script, checks the engine and writes the env lines.
            $this->line(str_contains($e->getMessage(), 'must be an absolute path')
                ? '    setup: set '.InstallCommand::PROCESS_BINARY_ENV.' to the absolute path of the engine, or remove it to use the engine in vendor'
                : '    setup: php artisan codemode:install process');
        } elseif ($driver?->setupScript !== null) {
            $this->line("    setup: vendor/bin/{$driver->setupScript}");
        }

        // The sidecar does not answer: in a Laravel app, the next step is codemode:start.
        if ($driver !== null && $driver->installed && $missing === null && $driver->name === 'workerd' && $e->reason === RunnerFault::Unreachable) {
            $this->line('    start: php artisan codemode:start');
        }
    }

    protected function cause(RunnerUnavailable $e): string
    {
        $cause = $e->getMessage();
        $previous = $e->getPrevious();

        if ($previous !== null && ! str_contains($cause, $previous->getMessage())) {
            $cause .= ' Cause: '.$previous->getMessage();
        }

        return $cause;
    }
}
