<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Laravel\Console\InstallCommand;
use CodeMode\Laravel\Facades\Runner;
use CodeMode\Laravel\Tests\Fixtures\NoTerminalInstallCommand;
use CodeMode\Laravel\Tests\Fixtures\StaticRunner;
use CodeMode\Laravel\Tests\Fixtures\ThirdPartyFactory;
use CodeMode\Laravel\Tests\Fixtures\ThrowingRunner;
use CodeMode\RunnerFault;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\AssertionFailedError;

/** The fake answers of the workerd setup script: --install, and --check --bwrap. */
function fakeWorkerdScript(int $install = 0, int $bwrap = 0): void
{
    Process::fake([
        '*codemode-workerd*--install*' => Process::result(
            output: $install === 0 ? "workerd 2026-12-09 at /cache/workerd: installed\n" : '',
            errorOutput: $install === 0 ? '' : "codemode-workerd: npm install workerd@1.20261209.1 failed: no network\n",
            exitCode: $install,
        ),
        '*codemode-workerd*--check*--bwrap*' => Process::result(
            output: $bwrap === 0 ? "workerd 2026-12-09 at /cache/workerd: ok in bwrap\n" : '',
            errorOutput: $bwrap === 0 ? '' : "codemode-workerd: bwrap cannot run workerd on this host: bwrap: No permissions to create new namespace.\n",
            exitCode: $bwrap,
        ),
    ]);
}

/** The value of one line of the env file. */
function envValue(string $dir, string $name): ?string
{
    return preg_match('/^'.$name.'=(.*)$/m', envText($dir), $m) === 1 ? $m[1] : null;
}

/**
 * Runs a command with the real console output. Returns the exit code and the full output.
 * Use it to check two texts on one output line: in Laravel 12, one line meets only one
 * expectsOutputToContain.
 */
function artisanOutput(string $command): array
{
    test()->withoutMockingConsoleOutput();
    $code = test()->artisan($command);

    return [$code, Artisan::output()];
}

// No real child process in this file: an unmatched command fails the test.
beforeEach(fn () => Process::preventStrayProcesses());

afterEach(function () {
    restorePath();
    removeSetupApps();
    removeOutsideEnv();
});

// The runner argument

it('gives a usage error with the list of runners when no runner is named and the terminal is not interactive', function () {
    withDrivers(['interpreter']);
    setupApp();

    $this->artisan('codemode:install --no-interaction')
        ->expectsOutputToContain('Name a runner: interpreter, process, workerd, cloudflare, sandbox.')
        ->assertExitCode(2);
});

it('asks for the runner in an interactive terminal', function () {
    withDrivers(['interpreter']);
    $dir = setupApp();

    $this->artisan('codemode:install')
        ->expectsChoice('Which runner do you want to install?', 'interpreter', ['interpreter', 'process', 'workerd', 'cloudflare', 'sandbox'])
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('interpreter');
});

it('gives a clear error with the list for an unknown runner', function () {
    withDrivers(['interpreter']);
    $dir = setupApp();

    $this->artisan('codemode:install firecracker --no-interaction')
        ->expectsOutputToContain('There is no runner "firecracker". Runners: interpreter, process, workerd, cloudflare, sandbox.')
        ->assertExitCode(2);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

// workerd

it('prints the composer line and exits 1 when the workerd package is not installed', function () {
    withDrivers(['interpreter']);
    Process::fake();
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('composer require codemode/runner-workerd')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('asks to run composer in an interactive terminal, and goes on in a new PHP process', function () {
    withDrivers(['interpreter']);
    Process::fake(['*' => Process::result('done')]);
    setupApp();

    $this->artisan('codemode:install workerd --force')
        ->expectsConfirmation('Install codemode/runner-workerd with Composer?', 'yes')
        ->assertExitCode(0);

    Process::assertRanTimes(fn (PendingProcess $p) => $p->command === ['composer', 'require', 'codemode/runner-workerd'], 1);
    // --no-interaction: the new process never runs Composer, so it cannot start a copy of itself.
    Process::assertRanTimes(fn (PendingProcess $p) => is_array($p->command)
        && $p->command[0] === PHP_BINARY
        && array_slice($p->command, 2) === ['codemode:install', 'workerd', '--no-interaction', '--force'], 1);
});

it('does not run composer when there is no terminal, also without --no-interaction', function () {
    withDrivers(['interpreter']);
    Process::fake();
    setupApp();
    app()->bind(InstallCommand::class, NoTerminalInstallCommand::class);

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('composer require codemode/runner-workerd')
        ->assertExitCode(1);

    Process::assertNothingRan();
});

it('goes on with the runner of the choice after composer', function () {
    withDrivers(['interpreter']);
    Process::fake(['*' => Process::result('done')]);
    setupApp();

    $this->artisan('codemode:install')
        ->expectsChoice('Which runner do you want to install?', 'process', ['interpreter', 'process', 'workerd', 'cloudflare', 'sandbox'])
        ->expectsConfirmation('Install codemode/runner-process with Composer?', 'yes')
        ->assertExitCode(0);

    Process::assertRanTimes(fn (PendingProcess $p) => is_array($p->command)
        && array_slice($p->command, 2) === ['codemode:install', 'process', '--no-interaction'], 1);
});

it('prints the composer line and exits 1 when the sandbox package is not installed, as for each other runner', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake();
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('The sandbox runner needs the package codemode/runner-sandbox.')
        ->expectsOutputToContain('composer require codemode/runner-sandbox')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('asks to run composer for the sandbox package in an interactive terminal', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result('done')]);
    setupApp();

    $this->artisan('codemode:install sandbox')
        ->expectsConfirmation('Install codemode/runner-sandbox with Composer?', 'yes')
        ->assertExitCode(0);

    Process::assertRanTimes(fn (PendingProcess $p) => $p->command === ['composer', 'require', 'codemode/runner-sandbox'], 1);
    Process::assertRanTimes(fn (PendingProcess $p) => is_array($p->command)
        && array_slice($p->command, 2) === ['codemode:install', 'sandbox', '--no-interaction'], 1);
});

it('does not run composer when the answer is no', function () {
    withDrivers(['interpreter']);
    Process::fake();
    setupApp();

    $this->artisan('codemode:install workerd')
        ->expectsConfirmation('Install codemode/runner-workerd with Composer?', 'no')
        ->expectsOutputToContain('composer require codemode/runner-workerd')
        ->assertExitCode(1);

    Process::assertNothingRan();
});

it('runs the install script of the workerd package, writes the runner line and a token, and names the next step', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("APP_NAME=Laravel\n# keep this comment\nAPP_KEY=base64:abc\n");

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('workerd 2026-12-09 at /cache/workerd: installed')
        ->expectsOutputToContain('php artisan codemode:start')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-workerd", '--install']);

    $token = envValue($dir, 'CODEMODE_WORKERD_TOKEN');
    expect($token)->toMatch('/^[0-9a-f]{64}$/')
        ->and(envText($dir))->toBe("APP_NAME=Laravel\n# keep this comment\nAPP_KEY=base64:abc\nCODEMODE_RUNNER=workerd\nCODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock\nCODEMODE_WORKERD_BWRAP=true\nCODEMODE_WORKERD_TOKEN={$token}\n");
});

it('never prints the token', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();

    $output = '';
    $this->withoutMockingConsoleOutput();
    $code = $this->artisan('codemode:install workerd --no-interaction');
    $output = Artisan::output();

    $token = (string) envValue($dir, 'CODEMODE_WORKERD_TOKEN');
    expect($code)->toBe(0)
        ->and(strlen($token))->toBe(64)
        ->and($output)->not->toContain($token)
        ->and($output)->toContain('CODEMODE_WORKERD_TOKEN');
});

it('keeps every other byte and the mode of the env file', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $before = "APP_NAME=\"My App\"\r\nCODEMODE_RUNNER=interpreter\r\n\r\nexport OTHER=1 # note\r\nCODEMODE_WORKERD_TOKEN=\r\nLAST=x";
    $dir = setupApp($before);
    chmod("{$dir}/.env", 0640);

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(0);

    $token = (string) envValue($dir, 'CODEMODE_WORKERD_TOKEN');
    $token = rtrim($token, "\r");
    expect(envText($dir))->toBe("APP_NAME=\"My App\"\r\nCODEMODE_RUNNER=workerd\r\n\r\nexport OTHER=1 # note\r\nCODEMODE_WORKERD_TOKEN={$token}\r\nLAST=x\r\nCODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock\r\nCODEMODE_WORKERD_BWRAP=true\r\n")
        ->and(strlen($token))->toBe(64)
        ->and(fileperms("{$dir}/.env") & 0777)->toBe(0640);
});

it('changes nothing on a second run', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(0);
    $first = envText($dir);
    $mtime = filemtime("{$dir}/.env");

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('CODEMODE_WORKERD_TOKEN: set, kept. --force makes a new one.')
        ->assertExitCode(0);

    expect(envText($dir))->toBe($first);
});

it('keeps a token that the env file has, also a quoted one', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_TOKEN=\"0123456789abcdef0123456789abcdef\"\n");

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(0);

    expect(envText($dir))->toBe("CODEMODE_WORKERD_TOKEN=\"0123456789abcdef0123456789abcdef\"\nCODEMODE_RUNNER=workerd\nCODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock\nCODEMODE_WORKERD_BWRAP=true\n");
});

it('makes a new token when the token line has only a comment, as the env loader reads it as empty', function (string $line) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("A=1\n{$line}\n");

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('CODEMODE_WORKERD_TOKEN: a new token of 64 characters (written to .env)')
        ->assertExitCode(0);

    $parsed = Dotenv\Dotenv::parse(envText($dir));
    expect($parsed['CODEMODE_WORKERD_TOKEN'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(envText($dir))->toContain('#');
})->with([
    'a space and a comment' => 'CODEMODE_WORKERD_TOKEN= # written by codemode:install',
    'spaces and a comment' => 'CODEMODE_WORKERD_TOKEN=   #c',
    'only a comment' => 'CODEMODE_WORKERD_TOKEN=#c',
]);

it('keeps an inline comment and the spaces around = when it changes a value', function () {
    withDrivers(['interpreter']);
    Process::fake();
    $dir = setupApp("CODEMODE_RUNNER = workerd # pick one\nB=2\n");

    $this->artisan('codemode:install interpreter --no-interaction')->assertExitCode(0);

    expect(envText($dir))->toBe("CODEMODE_RUNNER = interpreter # pick one\nB=2\n");
});

it('changes no line inside a multi-line quoted value', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $key = "-----BEGIN\nCODEMODE_RUNNER=evil\nCODEMODE_WORKERD_TOKEN=0123456789abcdef0123456789abcdef\n-----END";
    $dir = setupApp("PRIVATE_KEY=\"{$key}\"\nA=1\n");

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('CODEMODE_WORKERD_TOKEN: a new token of 64 characters (written to .env)')
        ->assertExitCode(0);

    $parsed = Dotenv\Dotenv::parse(envText($dir));
    expect($parsed['PRIVATE_KEY'])->toBe($key)
        ->and($parsed['CODEMODE_RUNNER'])->toBe('workerd')
        ->and($parsed['CODEMODE_WORKERD_TOKEN'])->toMatch('/^[0-9a-f]{64}$/')
        ->and(envText($dir))->toStartWith("PRIVATE_KEY=\"{$key}\"\nA=1\n");
});

it('writes the env file as a whole: a new file in the same directory, then a rename, with the mode of the old file', function () {
    withDrivers(['interpreter']);
    Process::fake();
    $dir = setupApp("A=1\n");
    chmod("{$dir}/.env", 0640);
    $inode = fileinode("{$dir}/.env");

    $this->artisan('codemode:install interpreter --no-interaction')->assertExitCode(0);

    clearstatcache();
    expect(envText($dir))->toBe("A=1\nCODEMODE_RUNNER=interpreter\n")
        ->and(fileinode("{$dir}/.env"))->not->toBe($inode)
        ->and(fileperms("{$dir}/.env") & 0777)->toBe(0640)
        ->and(glob("{$dir}/.env?*") ?: [])->toBe([]);
});

it('writes the target of a symlinked env file and keeps the link', function () {
    withDrivers(['interpreter']);
    Process::fake();
    $dir = setupApp(null);
    mkdir("{$dir}/shared", 0700);
    file_put_contents("{$dir}/shared/.env", "A=1\n");
    chmod("{$dir}/shared/.env", 0600);
    symlink("{$dir}/shared/.env", "{$dir}/.env");

    $this->artisan('codemode:install interpreter --no-interaction')->assertExitCode(0);

    clearstatcache();
    expect(is_link("{$dir}/.env"))->toBeTrue()
        ->and(file_get_contents("{$dir}/shared/.env"))->toBe("A=1\nCODEMODE_RUNNER=interpreter\n")
        ->and(fileperms("{$dir}/shared/.env") & 0777)->toBe(0600);
});

it('exits 1 and changes no byte when the env file is read-only', function () {
    withDrivers(['interpreter']);
    Process::fake();
    $dir = setupApp("A=1\n");
    chmod("{$dir}/.env", 0400);

    $this->artisan('codemode:install interpreter --no-interaction')
        ->expectsOutputToContain('Cannot write')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("A=1\n");
});

it('makes a new token with --force', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $old = str_repeat('a', 64);
    $dir = setupApp("A=1\nCODEMODE_WORKERD_TOKEN={$old}\nCODEMODE_RUNNER=workerd\n");

    $this->artisan('codemode:install workerd --force --no-interaction')
        ->expectsOutputToContain('CODEMODE_WORKERD_TOKEN: a new token of 64 characters (written to .env)')
        ->assertExitCode(0);

    $token = (string) envValue($dir, 'CODEMODE_WORKERD_TOKEN');
    expect($token)->not->toBe($old)->toMatch('/^[0-9a-f]{64}$/')
        ->and(envText($dir))->toBe("A=1\nCODEMODE_WORKERD_TOKEN={$token}\nCODEMODE_RUNNER=workerd\nCODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock\nCODEMODE_WORKERD_BWRAP=true\n");
});

it('writes nothing without an env file and says what to set', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp(null);

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('No env file')
        ->expectsOutputToContain('CODEMODE_RUNNER=workerd')
        ->expectsOutputToContain('CODEMODE_WORKERD_TOKEN')
        ->assertExitCode(0);

    expect(file_exists("{$dir}/.env"))->toBeFalse();
});

it('writes a unix socket URL under storage with --socket', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();

    $this->artisan('codemode:install workerd --socket --no-interaction')
        ->expectsOutputToContain("CODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock (written to .env)")
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe("unix://{$dir}/storage/codemode/workerd.sock");
});

it('writes the real path of the storage directory with --socket, not the path of a link', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();
    mkdir("{$dir}/shared", 0700);
    rmdir("{$dir}/storage");
    symlink("{$dir}/shared", "{$dir}/storage");

    $this->artisan('codemode:install workerd --socket --no-interaction')->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe("unix://{$dir}/shared/codemode/workerd.sock");
});

it('says that --socket, --force and --no-bwrap do nothing for another runner', function () {
    withDrivers(['interpreter']);
    Process::fake();
    setupApp();

    $this->artisan('codemode:install interpreter --socket --force --no-bwrap --no-interaction')
        ->expectsOutputToContain('--socket, --force and --no-bwrap are for workerd only. They do nothing for the interpreter runner.')
        ->assertExitCode(0);
});

it('prints the warning about a cached config once, after the env lines', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp('CODEMODE_WORKERD_TOKEN='.str_repeat('a', 64)."\n");
    // As after php artisan config:cache: the binding (Laravel 13) and the file.
    app()->instance('config_loaded_from_cache', true);
    file_put_contents("{$dir}/config.php", "<?php return [];\n");
    $_SERVER['APP_CONFIG_CACHE'] = "{$dir}/config.php";

    try {
        $this->withoutMockingConsoleOutput();
        $code = $this->artisan('codemode:install workerd --force --no-interaction');
        $output = Artisan::output();
    } finally {
        unset($_SERVER['APP_CONFIG_CACHE']);
    }

    $warning = strpos($output, 'The config is cached.');
    expect($code)->toBe(0)
        ->and(substr_count($output, 'The config is cached.'))->toBe(1)
        ->and($warning)->toBeGreaterThan(strpos($output, 'CODEMODE_RUNNER=workerd'))
        ->and($warning)->toBeGreaterThan(strpos($output, 'CODEMODE_WORKERD_TOKEN: a new token'));
});

it('exits 1 and writes nothing when the install script fails', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(install: 2);
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('npm install workerd@1.20261209.1 failed')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

// bwrap (R1 to R8 of the bwrap default, 2026-12-13)

/** Did the install run the bwrap check of the workerd script? */
function bwrapCheckRan(): bool
{
    try {
        Process::assertRan(fn (PendingProcess $p) => is_array($p->command) && array_slice($p->command, -2) === ['--check', '--bwrap']);

        return true;
    } catch (AssertionFailedError) {
        return false;
    }
}

it('checks if bwrap can run workerd on this host', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-workerd", '--check', '--bwrap']);
});

it('turns bwrap on when it can run: it picks the unix socket and writes the setting, and says so in one line', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('bwrap is on: codemode:start runs workerd in bwrap (Linux namespaces, no network).')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('true')
        ->and(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe("unix://{$dir}/storage/codemode/workerd.sock");
});

it('fills a blank URL line with the unix socket when bwrap can run', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_URL=\nCODEMODE_WORKERD_BWRAP=\n");

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(0);

    expect(envText($dir))->toStartWith("CODEMODE_WORKERD_URL=unix://{$dir}/storage/codemode/workerd.sock\nCODEMODE_WORKERD_BWRAP=true\n");
});

it('keeps a unix socket URL that the env file has, and turns bwrap on', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_URL=unix:///run/codemode/w.sock\n");

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe('unix:///run/codemode/w.sock')
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('true');
});

it('at a terminal, finishes with bwrap off when bwrap cannot run, writes the setting as off and gives the reason', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    $dir = setupApp();

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('bwrap is off: bwrap cannot run workerd on this host (bwrap: No permissions to create new namespace).')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false')
        ->and(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBeNull()
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('workerd')
        ->and(envValue($dir, 'CODEMODE_WORKERD_TOKEN'))->toMatch('/^[0-9a-f]{64}$/');
});

it('with --no-interaction, fails when bwrap cannot run, gives the reason, names --no-bwrap and writes nothing', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('bwrap cannot be on: bwrap cannot run workerd on this host (bwrap: No permissions to create new namespace).')
        ->expectsOutputToContain('php artisan codemode:install workerd --no-bwrap')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('with no terminal, fails when bwrap cannot run, also without --no-interaction', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    $dir = setupApp();
    app()->bind(InstallCommand::class, NoTerminalInstallCommand::class);

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('--no-bwrap')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('with no terminal, blanks a setting that says on when bwrap cannot run', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    $dir = setupApp("CODEMODE_WORKERD_BWRAP=true\nA=1\n");

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(1);

    expect(envText($dir))->toBe("CODEMODE_WORKERD_BWRAP=\nA=1\n");
});

it('with --no-bwrap, runs no bwrap check, writes the setting as off and says so in one line', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-bwrap --no-interaction')
        ->expectsOutputToContain('bwrap is off (--no-bwrap): workerd runs with no outer sandbox.')
        ->assertExitCode(0);

    expect(bwrapCheckRan())->toBeFalse()
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false')
        ->and(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBeNull();
});

it('with --no-bwrap, writes the setting as off also when bwrap can run', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_BWRAP=true\n");

    $this->artisan('codemode:install workerd --no-bwrap --no-interaction')->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('with --socket and --no-bwrap, writes the socket URL and bwrap off', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();

    $this->artisan('codemode:install workerd --socket --no-bwrap --no-interaction')->assertExitCode(0);

    expect(bwrapCheckRan())->toBeFalse()
        ->and(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe("unix://{$dir}/storage/codemode/workerd.sock")
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('keeps a TCP URL of the env file: with --no-interaction it fails, and names --socket and --no-bwrap', function (string $flags) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_URL=http://127.0.0.1:48791\n");

    $this->artisan("codemode:install workerd {$flags} --no-interaction")
        ->expectsOutputToContain('bwrap cannot be on: CODEMODE_WORKERD_URL is a TCP URL (http://127.0.0.1:48791), and bwrap needs a unix socket.')
        ->expectsOutputToContain('--socket')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("CODEMODE_WORKERD_URL=http://127.0.0.1:48791\n");
})->with(['no flag' => '', '--force' => '--force']);

it('keeps a TCP URL of the env file: at a terminal it finishes with bwrap off', function (string $flags) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_URL=http://127.0.0.1:48791\n");

    $this->artisan("codemode:install workerd {$flags}")
        ->expectsOutputToContain('bwrap is off: CODEMODE_WORKERD_URL is a TCP URL (http://127.0.0.1:48791), and bwrap needs a unix socket.')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe('http://127.0.0.1:48791')
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
})->with(['no flag' => '', '--force' => '--force']);

it('keeps bwrap off for a unix socket of the env file that is directly in /tmp', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_URL=unix:///tmp/w.sock\n");

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('bwrap is off: the socket of CODEMODE_WORKERD_URL is directly in /tmp, and bwrap needs the socket in a directory of its own.')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('replaces a TCP URL of the env file with --socket, and turns bwrap on', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp("CODEMODE_WORKERD_URL=http://127.0.0.1:48791\n");

    $this->artisan('codemode:install workerd --socket --no-interaction')->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBe("unix://{$dir}/storage/codemode/workerd.sock")
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('true');
});

it('counts a TCP URL that the config has from outside the env file as set', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    config()->set('codemode.runners.workerd.url', 'http://workerd.internal:8080');
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('CODEMODE_WORKERD_URL is a TCP URL (http://workerd.internal:8080)')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('gives the reason of a host that is not Linux', function () {
    withDrivers(['interpreter', 'workerd']);
    Process::fake([
        '*codemode-workerd*--install*' => Process::result("workerd 2026-12-09 at /cache/workerd: installed\n"),
        '*codemode-workerd*--check*--bwrap*' => Process::result(errorOutput: "codemode-workerd: bwrap cannot run workerd on this host: bwrap runs only on Linux, and this host runs Darwin.\n", exitCode: 2),
    ]);
    $dir = setupApp();

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('bwrap is off: bwrap cannot run workerd on this host (bwrap runs only on Linux, and this host runs Darwin).')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('with --no-interaction, fails when the socket path under storage is too long for bwrap', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();
    $storage = "{$dir}/".str_repeat('s', 100);
    mkdir($storage, 0700);
    app()->useStoragePath($storage);

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('bytes, longer than 107 bytes')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('writes the bwrap setting in the list of lines when there is no env file', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    setupApp(null);

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('CODEMODE_WORKERD_BWRAP=true')
        ->assertExitCode(0);
});

it('passes --no-bwrap to the new PHP process after composer', function () {
    withDrivers(['interpreter']);
    Process::fake(['*' => Process::result('done')]);
    setupApp();

    $this->artisan('codemode:install workerd --no-bwrap')
        ->expectsConfirmation('Install codemode/runner-workerd with Composer?', 'yes')
        ->assertExitCode(0);

    Process::assertRanTimes(fn (PendingProcess $p) => is_array($p->command)
        && array_slice($p->command, 2) === ['codemode:install', 'workerd', '--no-interaction', '--no-bwrap'], 1);
});

it('warns when the published config has no bwrap key in the workerd block', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $block = config('codemode.runners.workerd');
    unset($block['bwrap']);
    config()->set('codemode.runners.workerd', $block);
    setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain("The workerd block of config/codemode.php has no 'bwrap' key")
        ->assertExitCode(0);
});

// Review findings of the bwrap default (2026-12-13)

it('counts a URL from outside the env file as set, also when it is the default URL', function (string $flags, int $exit) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_URL', 'http://127.0.0.1:8787');
    config()->set('codemode.runners.workerd.url', 'http://127.0.0.1:8787');
    $dir = setupApp();

    $this->artisan("codemode:install workerd {$flags}")
        ->expectsOutputToContain('CODEMODE_WORKERD_URL is set outside the env file to a TCP URL (http://127.0.0.1:8787), and bwrap needs a unix socket')
        ->doesntExpectOutputToContain('bwrap is on')
        ->assertExitCode($exit);

    expect(envValue($dir, 'CODEMODE_WORKERD_URL'))->toBeNull()
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe($exit === 0 ? 'false' : null);
})->with(['terminal' => ['', 0], '--no-interaction' => ['--no-interaction', 1]]);

it('does not name --socket when the TCP URL is set outside the env file, as the env line would not win', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_URL', 'http://127.0.0.1:8787');
    setupApp();

    [$code, $output] = artisanOutput('codemode:install workerd --no-interaction');

    expect($code)->toBe(1, $output)
        ->and($output)->not->toContain('codemode:install workerd --socket')
        ->and($output)->toContain('set CODEMODE_WORKERD_URL to a unix:// path where it is set')
        ->and($output)->toContain('php artisan codemode:install workerd --no-bwrap');
});

it('with --socket, warns that a URL from outside the env file wins, and keeps bwrap off', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_URL', 'http://127.0.0.1:8787');
    $dir = setupApp();

    $this->artisan('codemode:install workerd --socket')
        ->expectsOutputToContain('CODEMODE_WORKERD_URL is set outside the env file')
        ->doesntExpectOutputToContain('bwrap is on')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('obeys a bwrap setting of false from outside the env file: no check, bwrap off', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_BWRAP', 'false');
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('bwrap is off (CODEMODE_WORKERD_BWRAP=false is set outside the env file)')
        ->doesntExpectOutputToContain('bwrap is on')
        ->assertExitCode(0);

    expect(bwrapCheckRan())->toBeFalse()
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('fails also at a terminal when bwrap cannot run and the setting true is set outside the env file', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    outsideEnv('CODEMODE_WORKERD_BWRAP', 'true');
    $dir = setupApp();

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('bwrap cannot be on: bwrap cannot run workerd on this host')
        ->expectsOutputToContain('CODEMODE_WORKERD_BWRAP=true is set outside the env file')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('refuses a bwrap setting from outside the env file that is not true or false', function (string $value) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_BWRAP', $value);
    $dir = setupApp();

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain("CODEMODE_WORKERD_BWRAP must be true or false. It is '{$value}' (set outside the env file).")
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
})->with(['yes', 'on', '2']);

it('obeys a bwrap setting of 0 from outside the env file: no check, bwrap off (rule 14.6)', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_BWRAP', '0');
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('bwrap is off (CODEMODE_WORKERD_BWRAP=0 is set outside the env file)')
        ->doesntExpectOutputToContain('wins over the line')
        ->assertExitCode(0);

    expect(bwrapCheckRan())->toBeFalse()
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('false');
});

it('takes a bwrap setting of 1 from outside the env file as on, with no warning that it differs from the line true', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    outsideEnv('CODEMODE_WORKERD_BWRAP', '1');
    $dir = setupApp();

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('bwrap is on: codemode:start runs workerd in bwrap')
        ->doesntExpectOutputToContain('wins over the line')
        ->assertExitCode(0);

    expect(bwrapCheckRan())->toBeTrue()
        ->and(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBe('true');
});

it('names the bwrap value from outside the env file when bwrap cannot run and the value is 1', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    outsideEnv('CODEMODE_WORKERD_BWRAP', '1');
    $dir = setupApp();

    $this->artisan('codemode:install workerd')
        ->expectsOutputToContain('CODEMODE_WORKERD_BWRAP=1 is set outside the env file, so the install cannot turn bwrap off.')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('with no terminal, keeps a setting that says 0 (off) when bwrap cannot run, and blanks a setting of 1', function (string $line, string $after) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript(bwrap: 2);
    $dir = setupApp("CODEMODE_WORKERD_BWRAP={$line}\nA=1\n");

    $this->artisan('codemode:install workerd --no-interaction')->assertExitCode(1);

    expect(envText($dir))->toBe("CODEMODE_WORKERD_BWRAP={$after}\nA=1\n");
})->with([
    '0' => ['0', '0'],
    'false' => ['false', 'false'],
    '1' => ['1', ''],
]);

it('shows the full socket path when it is too long for bwrap', function (string $flags, int $exit) {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    $dir = setupApp();
    $storage = "{$dir}/".str_repeat('s', 100);
    mkdir($storage, 0700);
    app()->useStoragePath($storage);
    $path = "{$storage}/codemode/workerd.sock";

    $this->artisan("codemode:install workerd {$flags}")
        ->expectsOutputToContain('the socket path under storage is '.strlen($path).' bytes, longer than 107 bytes')
        ->expectsOutputToContain("  Path: {$path}")
        ->assertExitCode($exit);
})->with(['terminal' => ['', 0], '--no-interaction' => ['--no-interaction', 1]]);

it('names --socket when the socket of the env file is directly in /tmp, with no terminal', function () {
    withDrivers(['interpreter', 'workerd']);
    fakeWorkerdScript();
    setupApp("CODEMODE_WORKERD_URL=unix:///tmp/w.sock\n");

    $this->artisan('codemode:install workerd --no-interaction')
        ->expectsOutputToContain('php artisan codemode:install workerd --socket')
        ->assertExitCode(1);
});

it('fails on a fault of workerd in the bwrap check, also at a terminal, and does not write bwrap off', function (string $flags) {
    withDrivers(['interpreter', 'workerd']);
    Process::fake([
        '*codemode-workerd*--install*' => Process::result("workerd 2026-12-09 at /cache/workerd: installed\n"),
        '*codemode-workerd*--check*--bwrap*' => Process::result(errorOutput: "codemode-workerd: /opt/old/workerd is workerd 2020-01-01. The minimum is workerd 2026-11-24.\n", exitCode: 2),
    ]);
    $dir = setupApp("CODEMODE_WORKERD_BWRAP=true\n");

    $this->artisan("codemode:install workerd {$flags}")
        ->expectsOutputToContain('The bwrap check did not run, because workerd does not run: /opt/old/workerd is workerd 2020-01-01')
        ->doesntExpectOutputToContain('bwrap is off')
        ->doesntExpectOutputToContain('bwrap cannot run workerd on this host')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("CODEMODE_WORKERD_BWRAP=true\n");
})->with(['terminal' => '', '--no-interaction' => '--no-interaction']);

it('runs no bwrap check for the cloudflare runner', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $worker = fakeCloudflareWorker(str_repeat('b', 64));
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    $dir = setupApp();

    $this->artisan('codemode:install cloudflare --no-interaction')->assertExitCode(0);

    Process::assertNothingRan();
    expect(envValue($dir, 'CODEMODE_WORKERD_BWRAP'))->toBeNull();
});

// The other runners

it('only sets the runner line for the interpreter', function () {
    withDrivers(['interpreter']);
    Process::fake();
    $dir = setupApp("CODEMODE_RUNNER=workerd\n");

    $this->artisan('codemode:install interpreter --no-interaction')
        ->expectsOutputToContain('php artisan codemode:runners')
        ->assertExitCode(0);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("CODEMODE_RUNNER=interpreter\n");
});

// process (the fresh-app check of 2026-12-13)

/** A process runner for the check after the script: it works only with the engine at $binary (null: the engine of the package). */
function processCheck(?string $binary = null, string $fault = 'no engine at the path'): void
{
    Runner::extend('process', fn (array $block) => ($block['binary'] ?? null) === $binary
        ? new StaticRunner
        : new ThrowingRunner(new RunnerUnavailable('process', RunnerFault::NotInstalled, $fault)));
}

it('runs the engine script also when the process runner works, so that an upgrade replaces an older engine', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result("codemode-engine 0.1.0 is already installed. Nothing to download.\n")]);
    processCheck();
    $dir = setupApp();

    $this->artisan('codemode:install process --no-interaction')
        ->expectsOutputToContain('Nothing to download')
        ->doesntExpectOutputToContain('The process runner works. The engine is installed.')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-engine-install"]);
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('process')
        ->and(envValue($dir, 'CODEMODE_PROCESS_BINARY'))->toBeNull();
});

it('says that each deploy must run the install after composer install', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result("Installed codemode-engine\n")]);
    processCheck();
    setupApp();

    [$code, $output] = artisanOutput('codemode:install process --no-interaction');

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('after composer install')
        ->and($output)->toContain('php artisan codemode:install process --no-interaction');
});

it('runs the engine script of the process package with the arguments after --', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result("Installed codemode-engine\n")]);
    processCheck();
    $dir = setupApp();

    $this->artisan('codemode:install', ['runner' => 'process', 'args' => ['--from=/tmp/engine'], '--no-interaction' => true])
        ->expectsOutputToContain('Installed codemode-engine')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-engine-install", '--from=/tmp/engine']);
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('process');
});

it('with --to, writes CODEMODE_PROCESS_BINARY with the absolute path, says so, and checks the engine there', function (string $to) {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result("Installed codemode-engine\n")]);
    $dir = setupApp();
    app()->setBasePath($dir);
    $target = str_starts_with($to, '/') ? $to : "{$dir}/{$to}";
    processCheck($target);

    $this->artisan('codemode:install', ['runner' => 'process', 'args' => ["--to={$to}"], '--no-interaction' => true])
        ->expectsOutputToContain("CODEMODE_PROCESS_BINARY={$target} (written to .env)")
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-engine-install", "--to={$target}"]);
    expect(envValue($dir, 'CODEMODE_PROCESS_BINARY'))->toBe($target)
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('process');
})->with(['an absolute path' => '/opt/codemode/codemode-engine', 'a relative path' => 'bin/codemode-engine']);

it('exits 1 and writes no runner line when the engine does not run after the script', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result("Installed codemode-engine\n")]);
    processCheck('/elsewhere', 'the engine refuses to start: no seccomp');
    $dir = setupApp();

    $this->artisan('codemode:install process --no-interaction')
        ->expectsOutputToContain('the engine refuses to start: no seccomp')
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('with CODEMODE_PROCESS_BINARY set and no --to, checks that engine, does not run the script and does not change the file', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake();
    config()->set('codemode.runners.process.binary', '/opt/own/codemode-engine');
    processCheck('/opt/own/codemode-engine');
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_PROCESS_BINARY=/opt/own/codemode-engine\n");

    [$code, $output] = artisanOutput('codemode:install process --no-interaction');

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('/opt/own/codemode-engine')
        ->and($output)->toContain('-- --to=/opt/own/codemode-engine');

    Process::assertNothingRan();
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('process');
});

it('with CODEMODE_PROCESS_BINARY set, runs the script with the given arguments and installs to that path', function (array $args) {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result("Installed codemode-engine\n")]);
    config()->set('codemode.runners.process.binary', '/opt/own/codemode-engine');
    processCheck('/opt/own/codemode-engine');
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_PROCESS_BINARY=/opt/own/codemode-engine\n");

    $this->artisan('codemode:install', ['runner' => 'process', 'args' => $args, '--no-interaction' => true])
        ->expectsOutputToContain('The script installs the engine to /opt/own/codemode-engine (CODEMODE_PROCESS_BINARY)')
        ->doesntExpectOutputToContain('The install does not run the engine script')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-engine-install", ...$args, '--to=/opt/own/codemode-engine']);
    expect(envValue($dir, 'CODEMODE_PROCESS_BINARY'))->toBe('/opt/own/codemode-engine')
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('process');
})->with([
    '--from' => [['--from=/tmp/engine']],
    '--url' => [['--url=https://mirror.example/engine-v0.1.0']],
]);

it('with CODEMODE_PROCESS_BINARY set, exits 1 when the script fails on the given arguments', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result(errorOutput: "codemode-engine-install: cannot read /nonexistent/x.\n", exitCode: 1)]);
    config()->set('codemode.runners.process.binary', '/opt/own/codemode-engine');
    processCheck('/opt/own/codemode-engine');
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_PROCESS_BINARY=/opt/own/codemode-engine\n");

    $this->artisan('codemode:install', ['runner' => 'process', 'args' => ['--from=/nonexistent/x'], '--no-interaction' => true])
        ->assertExitCode(1);

    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBeNull();
});

it('with a relative CODEMODE_PROCESS_BINARY, refuses also when arguments are given, and runs no script', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake();
    config()->set('codemode.runners.process.binary', 'bin/codemode-engine');
    $dir = setupApp();

    $this->artisan('codemode:install', ['runner' => 'process', 'args' => ['--from=/tmp/engine'], '--no-interaction' => true])
        ->expectsOutputToContain('must be an absolute path')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('refuses a CODEMODE_PROCESS_BINARY that is not an absolute path', function () {
    withDrivers(['interpreter', 'process']);
    Process::fake();
    config()->set('codemode.runners.process.binary', 'bin/codemode-engine');
    $dir = setupApp();

    $this->artisan('codemode:install process --no-interaction')
        ->expectsOutputToContain('must be an absolute path')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('gives the form of the arguments after a failure only when no arguments were given and the script names --from', function (array $args, string $error, bool $hint) {
    withDrivers(['interpreter', 'process']);
    Process::fake(['*' => Process::result(errorOutput: $error, exitCode: 1)]);
    processCheck();
    $dir = setupApp();

    $command = $this->artisan('codemode:install', ['runner' => 'process', 'args' => $args, '--no-interaction' => true]);
    $hint
        ? $command->expectsOutputToContain('php artisan codemode:install process -- --from=<path>')
        : $command->doesntExpectOutputToContain('Give the script its arguments after --');
    $command->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
})->with([
    'no arguments, a 404' => [[], "codemode-engine-install: no release asset (HTTP 404). Run codemode-engine-install --from=<file>.\n", true],
    'no arguments, no build for the platform' => [[], "codemode-engine-install: codemode-engine 0.1.0 has no build for macOS aarch64.\n", false],
    'arguments' => [['--from=/tmp/engine'], "codemode-engine-install: cannot read /tmp/engine. Run codemode-engine-install --from=<file>.\n", false],
]);

// sandbox. No test runs docker or podman: PATH holds fake commands, and the runner is a fake.

/**
 * PATH with only fake commands of these names, so that the docker and podman
 * checks find what the test wants. restorePath() puts the old PATH back.
 *
 * @param  list<string>  $names
 */
function fakePath(array $names): void
{
    $dir = setupBase().'/fp'.bin2hex(random_bytes(3));
    mkdir($dir, 0700, true);
    $GLOBALS['codemodeSetupDirs'][] = $dir;

    foreach ($names as $name) {
        file_put_contents("{$dir}/{$name}", "#!/bin/sh\nexit 9\n");
        chmod("{$dir}/{$name}", 0755);
    }

    if (! array_key_exists('codemodeOldPath', $GLOBALS)) {
        $GLOBALS['codemodeOldPath'] = getenv('PATH');
    }
    putenv("PATH={$dir}");
}

function restorePath(): void
{
    if (array_key_exists('codemodeOldPath', $GLOBALS)) {
        $old = $GLOBALS['codemodeOldPath'];
        putenv($old === false ? 'PATH' : "PATH={$old}");
        unset($GLOBALS['codemodeOldPath']);
    }
}

/** A sandbox runner that has no image before the build and works after it. */
function sandboxAfterBuild(): void
{
    $builds = 0;
    Runner::extend('sandbox', function () use (&$builds) {
        return $builds++ === 0
            ? new ThrowingRunner(new RunnerUnavailable('sandbox', RunnerFault::NotInstalled, 'no image'))
            : new StaticRunner;
    });
}

/**
 * Fake answers of the engine script and the image script. Returns the script
 * names in the order in which they ran.
 *
 * @return ArrayObject<int, string>
 */
function fakeSandboxScripts(int $engine = 0, string $engineError = '', int $image = 0): ArrayObject
{
    $ran = new ArrayObject;

    Process::fake(['*' => function (PendingProcess $p) use ($ran, $engine, $engineError, $image) {
        $script = is_array($p->command) ? basename((string) ($p->command[1] ?? '')) : '';
        $ran[] = $script;

        return match ($script) {
            'codemode-engine-install' => Process::result(
                output: $engine === 0 ? "codemode-engine 0.1.0 is already installed. Nothing to download.\n" : '',
                errorOutput: $engineError,
                exitCode: $engine,
            ),
            'codemode-sandbox-image' => Process::result(output: $image === 0 ? "Built codemode-sandbox:0.2\n" : '', errorOutput: $image === 0 ? '' : "codemode-sandbox-image: podman build failed (exit 125).\n", exitCode: $image),
            default => Process::result(exitCode: 99),
        };
    }]);

    return $ran;
}

it('installs the engine first, then builds the sandbox image with the provider of the config', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    config()->set('codemode.runners.sandbox.provider', 'podman');
    fakePath(['podman']);
    $ran = fakeSandboxScripts();
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('The sandbox image needs the static musl engine of codemode/runner-process.')
        ->expectsOutputToContain('Built codemode-sandbox:0.2')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-engine-install"]);
    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-sandbox-image", '--build', '--provider=podman']);
    expect($ran->getArrayCopy())->toBe(['codemode-engine-install', 'codemode-sandbox-image'])
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('sandbox');
});

it('only writes the runner line when the sandbox runner works already', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath([]);
    Process::fake();
    Runner::extend('sandbox', fn () => new StaticRunner);
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('The sandbox runner works. The image is installed.')
        ->assertExitCode(0);

    Process::assertNothingRan();
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('sandbox');
});

it('exits 1, runs no script and writes nothing when neither docker nor podman is in PATH', function (string $flags) {
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath([]);
    Process::fake();
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan("codemode:install sandbox {$flags}")
        ->expectsOutputToContain('The sandbox runner needs docker or podman, and neither is in PATH.')
        ->expectsOutputToContain('Install docker or podman, then run this command again.')
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
})->with(['terminal' => '', '--no-interaction' => '--no-interaction']);

it('names the other provider when only it is in PATH', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath(['podman']);
    Process::fake();
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('The sandbox runner uses docker, and docker is not in PATH.')
        ->expectsOutputToContain('set CODEMODE_SANDBOX_PROVIDER=podman')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('exits 1, does not build the image and writes nothing when the engine script fails', function (string $flags, string $error, string $next) {
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath(['docker']);
    $ran = fakeSandboxScripts(engine: 1, engineError: $error);
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan("codemode:install sandbox {$flags}")
        ->expectsOutputToContain('vendor/bin/codemode-engine-install failed (exit status 1).')
        ->expectsOutputToContain($next)
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    expect($ran->getArrayCopy())->toBe(['codemode-engine-install'])
        ->and(envText($dir))->toBe("APP_NAME=Laravel\n");
})->with([
    'no network, terminal' => ['', "codemode-engine-install: no release asset (HTTP 404). Run codemode-engine-install --from=<file>.\n", 'php artisan codemode:install process -- --from=<path>, then run php artisan codemode:install sandbox again.'],
    'no build for the platform, --no-interaction' => ['--no-interaction', "codemode-engine-install: codemode-engine 0.1.0 has no build for macOS aarch64.\n", 'Install the engine with php artisan codemode:install process, then run php artisan codemode:install sandbox again.'],
]);

it('runs no engine script when the arguments name an engine for the image', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath(['docker']);
    $ran = fakeSandboxScripts();
    // With arguments, the install does not check the runner before the build.
    Runner::extend('sandbox', fn () => new StaticRunner);
    $dir = setupApp();

    $this->artisan('codemode:install', ['runner' => 'sandbox', 'args' => ['--build', '--engine=/opt/codemode-engine-musl'], '--no-interaction' => true])
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-sandbox-image", '--build', '--engine=/opt/codemode-engine-musl', '--provider=docker']);
    expect($ran->getArrayCopy())->toBe(['codemode-sandbox-image'])
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('sandbox');
});

it('gives the image script the provider of the config when the arguments have no --provider', function () {
    // The script builds with docker when it gets no --provider. The runner uses the provider of
    // the block, so an image of the other program does not help it.
    withDrivers(['interpreter', 'process', 'sandbox']);
    config()->set('codemode.runners.sandbox.provider', 'podman');
    fakePath(['podman']);
    fakeSandboxScripts();
    // With arguments, the install does not check the runner before the build.
    Runner::extend('sandbox', fn () => new StaticRunner);
    $dir = setupApp();

    $this->artisan('codemode:install', ['runner' => 'sandbox', 'args' => ['--build'], '--no-interaction' => true])
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-sandbox-image", '--build', '--provider=podman']);
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('sandbox');
});

it('passes a --provider argument that is the provider of the config as it is', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    config()->set('codemode.runners.sandbox.provider', 'podman');
    fakePath(['podman']);
    fakeSandboxScripts();
    // With arguments, the install does not check the runner before the build.
    Runner::extend('sandbox', fn () => new StaticRunner);
    $dir = setupApp();

    $this->artisan('codemode:install', ['runner' => 'sandbox', 'args' => ['--provider=podman', '--build'], '--no-interaction' => true])
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/codemode-sandbox-image", '--provider=podman', '--build']);
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('sandbox');
});

it('exits 1, runs no script and names CODEMODE_SANDBOX_PROVIDER when --provider is not the provider of the config', function (array $path) {
    // The runner uses the provider of the block. A build with the other program and a check with
    // the provider of the block gave a wrong cause, or wrote CODEMODE_RUNNER=sandbox for a runner
    // that uses another image than the one that was built.
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath($path);
    $ran = fakeSandboxScripts();
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan('codemode:install', ['runner' => 'sandbox', 'args' => ['--build', '--provider=podman'], '--no-interaction' => true])
        ->expectsOutputToContain('The sandbox runner uses docker (the provider of the sandbox block), and the arguments name --provider=podman.')
        ->expectsOutputToContain('set CODEMODE_SANDBOX_PROVIDER=podman, then run php artisan codemode:install sandbox again.')
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    expect($ran->getArrayCopy())->toBe([])
        ->and(envText($dir))->toBe("APP_NAME=Laravel\n");
})->with([
    'both programs in PATH' => [['docker', 'podman']],
    'only podman in PATH' => [['podman']],
    'only docker in PATH' => [['docker']],
]);

it('gives the composer line of the process package when it is not installed', function () {
    withDrivers(['interpreter', 'sandbox']);
    fakePath(['docker']);
    Process::fake();
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('composer require codemode/runner-process')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('exits 1 and writes no runner line when the image script fails', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    fakePath(['podman']);
    config()->set('codemode.runners.sandbox.provider', 'podman');
    fakeSandboxScripts(image: 1);
    sandboxAfterBuild();
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('vendor/bin/codemode-sandbox-image failed (exit status 1).')
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('exits 1 and writes no runner line when the sandbox runner does not run after the build (an image of another tag)', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    config()->set('codemode.runners.sandbox.image', 'codemode-sandbox:1.0');
    fakePath(['docker']);
    fakeSandboxScripts();
    Runner::extend('sandbox', fn () => new ThrowingRunner(new RunnerUnavailable('sandbox', RunnerFault::NotInstalled, 'no image codemode-sandbox:1.0')));
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('The image is built, but "return 1" does not run on the sandbox runner.')
        ->expectsOutputToContain('no image codemode-sandbox:1.0')
        ->expectsOutputToContain('The sandbox block names the image codemode-sandbox:1.0 (CODEMODE_SANDBOX_IMAGE).')
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBeNull();
});

it('does not name CODEMODE_SANDBOX_IMAGE when the block names the image that the script builds', function () {
    withDrivers(['interpreter', 'process', 'sandbox']);
    config()->set('codemode.runners.sandbox.image', CodeMode\Sandbox\Image::TAG);
    fakePath(['docker']);
    fakeSandboxScripts();
    Runner::extend('sandbox', fn () => new ThrowingRunner(new RunnerUnavailable('sandbox', RunnerFault::Unreachable, 'cannot run docker: it is not found in PATH')));
    $dir = setupApp();

    $this->artisan('codemode:install sandbox --no-interaction')
        ->expectsOutputToContain('The image is built, but "return 1" does not run on the sandbox runner.')
        ->expectsOutputToContain('cannot run docker: it is not found in PATH')
        ->doesntExpectOutputToContain('Make them the same')
        ->expectsOutputToContain('CODEMODE_RUNNER is not written')
        ->assertExitCode(1);

    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBeNull();
});

// cloudflare: a fake wrangler (Process::fake) and a fake Worker on a free
// high port. No test calls Cloudflare.

/** A wrangler file for WRANGLER: the command only has to exist; Process::fake answers. */
function fakeWranglerPath(string $dir): string
{
    file_put_contents("{$dir}/wrangler", "#!/bin/sh\nexit 9\n");
    chmod("{$dir}/wrangler", 0755);
    outsideEnv('WRANGLER', "{$dir}/wrangler");

    return "{$dir}/wrangler";
}

/**
 * The fake answers of wrangler and of the deploy script. The deploy writes
 * the lines of the fake Worker to the env file, as the script does.
 *
 * @param  array<string, mixed>  $calls  gets the environment of the deploy
 */
function fakeCloudflareTools(string $dir, string $workerUrl, string $token, string $whoami = '', string $version = '4.156.0', int $deploy = 0, ?array &$calls = null, array $exists = []): void
{
    $whoami = $whoami !== '' ? $whoami : '{"loggedIn":true,"authType":"OAuth Token","email":"x@example.com","accounts":[{"id":"0123456789abcdef0123456789abcdef","name":"Acme"}]}';
    $calls = [];
    Process::fake([
        '*wrangler*--version*' => Process::result("{$version}\n"),
        // Is a Worker of this name on the account? As wrangler 4 answers it.
        '*wrangler*deployments*list*' => function (PendingProcess $p) use ($exists) {
            $name = $p->command[array_search('--name', $p->command, true) + 1];

            return in_array($name, $exists, true)
                ? Process::result("Created: 2026-12-13T10:00:00Z\n")
                : Process::result("X [ERROR] This Worker does not exist on your account. [code: 10007]\n", exitCode: 1);
        },
        '*wrangler*whoami*--json*' => $whoami === 'out' ? Process::result('{"loggedIn":false}', exitCode: 1) : Process::result($whoami),
        '*codemode-cloudflare-deploy*' => function (PendingProcess $p) use ($dir, $workerUrl, $token, $deploy, &$calls) {
            $calls[] = ['command' => $p->command, 'env' => $p->environment];
            if ($deploy !== 0) {
                return Process::result(errorOutput: "codemode-cloudflare-deploy: wrangler deploy of codemode-shop failed.\n", exitCode: $deploy);
            }
            $name = $p->command[array_search('--name', $p->command, true) + 1];
            file_put_contents("{$dir}/.env", "CODEMODE_CLOUDFLARE_URL={$workerUrl}\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER={$name}\n", FILE_APPEND);

            return Process::result("deployed {$name} with a new token\n");
        },
    ]);
}

// a. A URL and a token are set: one GET /health with the token

it('checks the Worker with one GET /health, reports the loader and the cap, and sets the runner line', function (string $flags) {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $token = str_repeat('b', 64);
    $worker = fakeCloudflareWorker($token, cap: 400, count: 12);
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', $token);
    $dir = setupApp();

    [$code, $output] = artisanOutput("codemode:install cloudflare {$flags}");

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('loader-5/harness-5')
        ->and($output)->toContain('12 of 400')
        ->and($output)->not->toContain($worker['url'])
        ->and($output)->not->toContain($token);

    Process::assertNothingRan();
    expect(($worker['requests'])())->toBe(['GET /health'])
        ->and(envText($dir))->toBe("APP_NAME=Laravel\nCODEMODE_RUNNER=cloudflare\n");
})->with(['terminal' => '', '--no-interaction' => '--no-interaction']);

it('exits 1 with the reason and the next step when the Worker refuses the token, and writes no runner line', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $worker = fakeCloudflareWorker(str_repeat('e', 64));
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    $dir = setupApp();

    $this->artisan('codemode:install cloudflare --no-interaction')
        ->expectsOutputToContain('The Worker refuses the token (HTTP 401)')
        ->expectsOutputToContain('vendor/bin/codemode-cloudflare-deploy --name')
        ->assertExitCode(1);

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('exits 1 with the reason and the next step when the Worker runs another loader version', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $worker = fakeCloudflareWorker(str_repeat('b', 64), version: 'loader-3/harness-3');
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    $dir = setupApp();

    $this->artisan('codemode:install cloudflare --no-interaction')
        ->expectsOutputToContain('The Worker runs the loader loader-3/harness-3, and this runner needs loader-5/harness-5.')
        ->doesntExpectOutputToContain('needs another version')
        ->expectsOutputToContain('--keep-token')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('exits 1 with the reason and the next step when the Worker does not answer', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $worker = fakeCloudflareWorker(str_repeat('b', 64));
    removeSetupApps(); // stops the fake Worker: nothing answers on its port
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    $dir = setupApp();

    $this->artisan('codemode:install cloudflare --no-interaction')
        ->expectsOutputToContain('The Worker does not answer')
        ->expectsOutputToContain('CODEMODE_CLOUDFLARE_URL')
        ->doesntExpectOutputToContain($worker['url'])
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('names a deploy with a new token, not --keep-token, when the Worker has no RUNNER_TOKEN (HTTP 503)', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $worker = fakeCloudflareWorker(str_repeat('b', 64), status: 503);
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    $dir = setupApp();

    $this->artisan('codemode:install cloudflare --no-interaction')
        ->expectsOutputToContain('The Worker has no RUNNER_TOKEN secret')
        ->expectsOutputToContain("vendor/bin/codemode-cloudflare-deploy --name NAME --env-file {$dir}/.env")
        ->doesntExpectOutputToContain('--keep-token')
        ->assertExitCode(1);

    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('names the Worker of the env file in the fault lines when the URL names no Worker', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $worker = fakeCloudflareWorker(str_repeat('b', 64), status: 503);
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('b', 64));
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_CLOUDFLARE_WORKER=codemode-blog\n");

    $this->artisan('codemode:install cloudflare --no-interaction')
        ->expectsOutputToContain("vendor/bin/codemode-cloudflare-deploy --name codemode-blog --env-file {$dir}/.env")
        ->doesntExpectOutputToContain('--name NAME')
        ->assertExitCode(1);
});

// A cached config: the env file can hold other lines than the config.

/** Runs codemode:install cloudflare as after php artisan config:cache. */
function installWithCachedConfig(string $dir): array
{
    app()->instance('config_loaded_from_cache', true);
    file_put_contents("{$dir}/config.php", "<?php return [];\n");
    $_SERVER['APP_CONFIG_CACHE'] = "{$dir}/config.php";

    try {
        test()->withoutMockingConsoleOutput();
        $code = test()->artisan('codemode:install cloudflare --no-interaction');

        return [$code, Artisan::output()];
    } finally {
        unset($_SERVER['APP_CONFIG_CACHE']);
    }
}

it('checks the token of the env file when the cached config has an old token, and names config:cache', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $token = str_repeat('b', 64);
    $worker = fakeCloudflareWorker($token);
    // The cached config has the token of before a new deploy.
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', str_repeat('a', 64));
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_CLOUDFLARE_URL={$worker['url']}\nCODEMODE_CLOUDFLARE_TOKEN={$token}\n");

    [$code, $output] = installWithCachedConfig($dir);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('loader-5/harness-5')
        ->and($output)->toContain('php artisan config:cache')
        ->and($output)->not->toContain('refuses the token')
        ->and($output)->not->toContain('new token')
        ->and($output)->not->toContain($token)
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('cloudflare');
});

it('checks the Worker of the env file when the cached config has no URL and no token, and offers no deploy', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $token = str_repeat('b', 64);
    $worker = fakeCloudflareWorker($token);
    config()->set('codemode.runners.cloudflare.url', null);
    config()->set('codemode.runners.cloudflare.token', null);
    $dir = setupApp("APP_NAME=Laravel\nCODEMODE_CLOUDFLARE_URL={$worker['url']}\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-app2\n");

    [$code, $output] = installWithCachedConfig($dir);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('loader-5/harness-5')
        ->and($output)->toContain('php artisan config:cache')
        ->and($output)->not->toContain('does not deploy')
        ->and($output)->not->toContain('codemode-cloudflare-deploy');
    Process::assertNothingRan();
});

// b. No URL and no token

it('never deploys with no terminal or with --no-interaction: it prints the full command and the next step, and exits 1', function (string $flags, bool $terminal) {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $dir = setupApp();
    if (! $terminal) {
        app()->bind(InstallCommand::class, NoTerminalInstallCommand::class);
    }

    [$code, $output] = artisanOutput("codemode:install cloudflare {$flags}");

    expect($code)->toBe(1, $output)
        ->and($output)->toContain('The Worker is not deployed')
        ->and($output)->toContain('does not deploy')
        ->and($output)->toContain('wrangler whoami')
        ->and($output)->toContain("CLOUDFLARE_ACCOUNT_ID=ACCOUNT_ID vendor/bin/codemode-cloudflare-deploy --name codemode-runner --env-file {$dir}/.env")
        ->and($output)->toContain('Next step: php artisan codemode:install cloudflare');

    Process::assertNothingRan();
    expect(envText($dir))->toBe("APP_NAME=Laravel\n");
})->with([
    '--no-interaction' => ['--no-interaction', true],
    'no terminal' => ['', false],
]);

it('at a terminal, finds wrangler, asks, deploys after a yes, then checks the Worker and sets the runner line', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token);
    $wrangler = fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '300')
        // One expectation: in Laravel 12, one output line meets only one expectsOutputToContain.
        ->expectsOutputToContain('a public Worker named codemode-shop on the Cloudflare account with the ID 012345... The account needs the Workers Paid plan.')
        ->doesntExpectOutputToContain('Acme')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->expectsOutputToContain('loader-5/harness-5')
        ->doesntExpectOutputToContain('0123456789abcdef0123456789abcdef')
        ->doesntExpectOutputToContain($worker['url'])
        ->doesntExpectOutputToContain($token)
        ->assertExitCode(0);

    expect($calls)->toHaveCount(1)
        ->and(array_slice($calls[0]['command'], -6))->toBe(['--name', 'codemode-shop', '--daily-cap', '300', '--env-file', "{$dir}/.env"])
        ->and($calls[0]['env']['CLOUDFLARE_ACCOUNT_ID'])->toBe('0123456789abcdef0123456789abcdef')
        ->and($calls[0]['env']['WRANGLER'])->toBe($wrangler)
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('cloudflare')
        ->and(($worker['requests'])())->toBe(['GET /health']);
});

it('takes the default Worker name and cap for an empty answer: the default is a placeholder, not text to delete', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token);
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', '')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->assertExitCode(0);

    expect(array_slice($calls[0]['command'], -6))->toBe(['--name', 'codemode-runner', '--daily-cap', '1000', '--env-file', "{$dir}/.env"]);
});

it('checks the Worker name before the confirm, says in plain words that a Worker of this name exists, and asks again', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token);
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, calls: $calls, exists: ['codemode-runner']);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', '')
        ->expectsOutputToContain('A Worker named codemode-runner is on the account already')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->doesntExpectOutputToContain('--replace')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => in_array('deployments', (array) $p->command, true)
        && in_array('codemode-runner', (array) $p->command, true)
        && ($p->environment['CLOUDFLARE_ACCOUNT_ID'] ?? null) === '0123456789abcdef0123456789abcdef');
    expect(array_slice($calls[0]['command'], -6))->toBe(['--name', 'codemode-shop', '--daily-cap', '1000', '--env-file', "{$dir}/.env"]);
});

it('deploys nothing when the answer is no, and prints the command', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, 'http://127.0.0.1:9', str_repeat('f', 64), calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '1000')
        ->expectsConfirmation('Deploy the Worker now?', 'no')
        ->expectsOutputToContain('vendor/bin/codemode-cloudflare-deploy --name codemode-shop --env-file')
        ->assertExitCode(0);

    expect($calls)->toBe([])
        ->and(envText($dir))->toBe("APP_NAME=Laravel\n");
});

it('uses CLOUDFLARE_ACCOUNT_ID when it is set, and runs no whoami', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token);
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, calls: $calls);
    outsideEnv('CLOUDFLARE_ACCOUNT_ID', 'fedcba9876543210fedcba9876543210');

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '1000')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->doesntExpectOutputToContain('fedcba9876543210fedcba9876543210')
        ->assertExitCode(0);

    Process::assertDidntRun(fn (PendingProcess $p) => in_array('whoami', (array) $p->command, true));
    expect($calls[0]['env']['CLOUDFLARE_ACCOUNT_ID'])->toBe('fedcba9876543210fedcba9876543210');
});

it('asks for the account when wrangler lists more than one, and shows only the names', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token);
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, whoami: '{"loggedIn":true,"accounts":[{"id":"11111111111111111111111111111111","name":"Acme"},{"id":"22222222222222222222222222222222","name":"Shop"}]}', calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsChoice('Which Cloudflare account?', 'Shop', ['Acme', 'Shop'])
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '1000')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->assertExitCode(0);

    expect($calls[0]['env']['CLOUDFLARE_ACCOUNT_ID'])->toBe('22222222222222222222222222222222');
});

it('stops and names wrangler login when wrangler is not logged in', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, 'http://127.0.0.1:9', str_repeat('f', 64), whoami: 'out', calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsOutputToContain('wrangler login')
        ->assertExitCode(1);

    expect($calls)->toBe([]);
});

it('stops when wrangler is older than 4.156', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, 'http://127.0.0.1:9', str_repeat('f', 64), version: '4.42.0', calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsOutputToContain('wrangler 4.42.0 is too old')
        ->assertExitCode(1);

    expect($calls)->toBe([]);
});

it('finds wrangler in node_modules/.bin of the app when WRANGLER is not set and PATH has none', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    mkdir("{$dir}/node_modules/.bin", 0700, true);
    file_put_contents("{$dir}/node_modules/.bin/wrangler", "#!/bin/sh\nexit 9\n");
    chmod("{$dir}/node_modules/.bin/wrangler", 0755);
    app()->setBasePath($dir);
    outsideEnv('PATH', '/nonexistent');
    fakeCloudflareTools($dir, 'http://127.0.0.1:9', str_repeat('f', 64), version: '4.1.0', calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsOutputToContain('wrangler 4.1.0 is too old')
        ->assertExitCode(1);

    Process::assertRan(fn (PendingProcess $p) => $p->command === ["{$dir}/node_modules/.bin/wrangler", '--version']);
});

it('stops when it finds no wrangler, and names the install', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    app()->setBasePath($dir);
    outsideEnv('PATH', '/nonexistent');
    Process::fake();

    $this->artisan('codemode:install cloudflare')
        ->expectsOutputToContain('wrangler is not found')
        ->expectsOutputToContain('npm install --save-dev wrangler')
        ->assertExitCode(1);

    Process::assertNothingRan();
});

it('refuses a Worker name that does not start with codemode-', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, 'http://127.0.0.1:9', str_repeat('f', 64), calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'runner')
        ->expectsOutputToContain('must start with codemode-')
        ->assertExitCode(1);

    expect($calls)->toBe([]);
});

it('exits 1 when the deploy script fails, and writes no runner line', function () {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, 'http://127.0.0.1:9', str_repeat('f', 64), deploy: 1, calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '1000')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->expectsOutputToContain('wrangler deploy of codemode-shop failed')
        ->expectsOutputToContain('Its output above says what changed on the account')
        ->doesntExpectOutputToContain('Nothing was written to the env file')
        ->assertExitCode(1);

    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBeNull();
});

it('runs the install script that a third-party runner package declares', function () {
    withDrivers(['interpreter'], ['acme/codemode-runner-firecracker' => [
        'codemode-runners' => ['firecracker' => ThirdPartyFactory::class],
        'codemode-install' => ['firecracker' => 'firecracker-setup'],
        'codemode-start' => ['firecracker' => 'firecracker-serve'],
    ]]);
    Process::fake(['*' => Process::result("firecracker ready\n")]);
    $dir = setupApp(scripts: ['firecracker-setup']);

    $this->artisan('codemode:install firecracker --no-interaction')
        ->expectsOutputToContain('firecracker ready')
        ->expectsOutputToContain('php artisan codemode:start')
        ->assertExitCode(0);

    Process::assertRan(fn (PendingProcess $p) => $p->command === [PHP_BINARY, "{$dir}/vendor/bin/firecracker-setup"]);
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('firecracker');
});

it('sets the runner line of a third-party runner with no install script', function () {
    withDrivers(['interpreter'], ['acme/codemode-runner-firecracker' => [
        'codemode-runners' => ['firecracker' => ThirdPartyFactory::class],
    ]]);
    Process::fake();
    $dir = setupApp();

    $this->artisan('codemode:install firecracker --no-interaction')
        ->expectsOutputToContain('php artisan codemode:runners')
        ->assertExitCode(0);

    Process::assertNothingRan();
    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('firecracker');
});

it('tests only stdin for a terminal, also in the tests of an app', function () {
    $command = new class extends InstallCommand
    {
        public function terminal(): bool
        {
            return $this->hasTerminal();
        }
    };
    $command->setLaravel(app());

    expect(app()->runningUnitTests())->toBeTrue()
        ->and($command->terminal())->toBe(stream_isatty(STDIN));
});

// e. Found by the deploy on a real account (2026-12-13): the token secret of a
// new deploy takes some seconds to work.

it('after a deploy, checks the Worker again while its new token is not live yet', function (int $status, int $times) {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token, status: $status, statusTimes: $times);
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '300')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->expectsOutputToContain('loader-5/harness-5')
        ->doesntExpectOutputToContain('RUNNER_TOKEN')
        ->doesntExpectOutputToContain('refuses the token')
        ->assertExitCode(0);

    expect(($worker['requests'])())->toBe(array_fill(0, $times + 1, 'GET /health'))
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBe('cloudflare');
})->with([
    'no token secret yet (503), two times' => [503, 2],
    'the token is refused (401), one time' => [401, 1],
]);

it('after a deploy, when the new token does not work after all tries, says to run the command again and names no second deploy', function (int $status) {
    withDrivers(['interpreter', 'cloudflare']);
    $dir = setupApp();
    $token = str_repeat('f', 64);
    $worker = fakeCloudflareWorker($token, status: $status);
    fakeWranglerPath($dir);
    fakeCloudflareTools($dir, $worker['url'], $token, calls: $calls);

    $this->artisan('codemode:install cloudflare')
        ->expectsQuestion('Worker name (it must start with codemode-)', 'codemode-shop')
        ->expectsQuestion('Daily cap: Dynamic Worker starts in one UTC day', '300')
        ->expectsConfirmation('Deploy the Worker now?', 'yes')
        ->expectsOutputToContain('The Worker is deployed, but it does not take the new token yet')
        ->expectsOutputToContain('php artisan codemode:install cloudflare')
        ->doesntExpectOutputToContain('new token (each app server then needs')
        ->assertExitCode(1);

    expect(($worker['requests'])())->toHaveCount(InstallCommand::CHECK_TRIES_AFTER_DEPLOY)
        ->and($calls)->toHaveCount(1)
        ->and(envValue($dir, 'CODEMODE_RUNNER'))->toBeNull();
})->with(['503' => 503, '401' => 401]);

it('with no deploy in this run, says that a token of a new deploy takes some seconds before it names a new deploy', function (int $status) {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $token = str_repeat('b', 64);
    $worker = fakeCloudflareWorker($token, status: $status);
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', $token);
    setupApp();

    $this->artisan('codemode:install cloudflare')
        ->expectsOutputToContain('If the Worker was deployed in the last minute, run this command again first')
        ->assertExitCode(1);

    expect(($worker['requests'])())->toBe(['GET /health']);
})->with(['503' => 503, '401' => 401]);

it('says that every run is refused when the daily cap of the Worker is reached', function () {
    withDrivers(['interpreter', 'cloudflare']);
    Process::fake();
    $token = str_repeat('b', 64);
    $worker = fakeCloudflareWorker($token, cap: 2, count: 4);
    config()->set('codemode.runners.cloudflare.url', $worker['url']);
    config()->set('codemode.runners.cloudflare.token', $token);
    $dir = setupApp();

    $this->artisan('codemode:install cloudflare')
        ->expectsOutputToContain('4 of 2')
        ->expectsOutputToContain('The daily cap is reached: the Worker refuses every run until 00:00 UTC')
        ->expectsOutputToContain('--keep-token --daily-cap N')
        ->assertExitCode(0);

    expect(envValue($dir, 'CODEMODE_RUNNER'))->toBe('cloudflare');
});
