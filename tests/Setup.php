<?php

declare(strict_types=1);

// Helpers of the tests of codemode:install and codemode:start.

use CodeMode\Laravel\Drivers\DriverRegistry;
use CodeMode\Laravel\RunnerManager;
use CodeMode\Laravel\Setup\Foreground;
use CodeMode\Laravel\Setup\Scripts;
use CodeMode\Laravel\Tests\Fixtures\FakeForeground;
use CodeMode\Laravel\Tests\Fixtures\FakeManifest;
use Illuminate\Filesystem\Filesystem;

/**
 * A new app directory for one test: vendor/bin with the setup scripts of the
 * runner packages, storage/, and an env file when $env is not null. The env
 * path, the storage path and the bin dir of the app point to it.
 *
 * @param  list<string>  $scripts  more vendor/bin scripts
 */
function setupApp(?string $env = "APP_NAME=Laravel\n", array $scripts = []): string
{
    $dir = setupBase().'/cm'.bin2hex(random_bytes(3));
    mkdir("{$dir}/vendor/bin", 0700, true);
    mkdir("{$dir}/storage", 0700, true);

    foreach (['codemode-workerd', 'codemode-engine-install', 'codemode-sandbox-image', ...$scripts] as $script) {
        file_put_contents("{$dir}/vendor/bin/{$script}", "#!/usr/bin/env php\n<?php\n");
        chmod("{$dir}/vendor/bin/{$script}", 0755);
    }
    file_put_contents("{$dir}/vendor/bin/codemode-cloudflare-deploy", "#!/usr/bin/env bash\n");
    chmod("{$dir}/vendor/bin/codemode-cloudflare-deploy", 0755);

    if ($env !== null) {
        file_put_contents("{$dir}/.env", $env);
    }

    app()->useEnvironmentPath($dir);
    app()->useStoragePath("{$dir}/storage");
    app()->instance(Scripts::class, new Scripts("{$dir}/vendor/bin"));

    $GLOBALS['codemodeSetupDirs'][] = $dir;

    return $dir;
}

/**
 * The parent of the app directories. The unix socket path under storage must
 * fit in 107 bytes (sun_path). When TMPDIR is too long for that, the apps go
 * to .cache of this package (git ignores it).
 */
function setupBase(): string
{
    $base = sys_get_temp_dir();

    if (strlen($base.'/cm000000/storage/codemode/workerd.sock') > 107) {
        $base = dirname(__DIR__).'/.cache';

        if (! is_dir($base)) {
            mkdir($base, 0700, true);
        }
    }

    return $base;
}

/**
 * A fake Cloudflare loader Worker on a free high port (never 8787): it
 * answers GET /health only (tests/Fixtures/fake-worker.php). No test calls
 * Cloudflare. removeSetupApps() stops it.
 *
 * @return array{url: string, requests: Closure(): list<string>}
 */
function fakeCloudflareWorker(string $token, int $cap = 1000, string $version = 'loader-5/harness-5', int $count = 3, int $status = 0, int $statusTimes = 0): array
{
    $dir = setupBase().'/cw'.bin2hex(random_bytes(3));
    mkdir($dir, 0700, true);
    $GLOBALS['codemodeSetupDirs'][] = $dir;

    do {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        $port = (int) substr($name, strrpos($name, ':') + 1);
    } while ($port === 8787 || $port < 1024);

    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/Fixtures/fake-worker.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['PATH' => (string) getenv('PATH'), 'FAKE_TOKEN' => $token, 'FAKE_CAP' => (string) $cap, 'FAKE_COUNT' => (string) $count, 'FAKE_VERSION' => $version, 'FAKE_DIR' => $dir, 'FAKE_STATUS' => (string) $status, 'FAKE_STATUS_TIMES' => (string) $statusTimes],
    );
    $GLOBALS['codemodeFakeWorkers'][] = $proc;

    $until = microtime(true) + 5;
    while (microtime(true) < $until) {
        $ch = curl_init("http://127.0.0.1:{$port}/ready");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
        if (curl_exec($ch) !== false) {
            break;
        }
        usleep(20_000);
    }
    // The probe above is not a request of the test: start the log empty.
    if (is_file("{$dir}/worker.log")) {
        unlink("{$dir}/worker.log");
    }

    return [
        'url' => "http://127.0.0.1:{$port}",
        'requests' => function () use ($dir): array {
            clearstatcache();

            return is_file("{$dir}/worker.log") ? array_values(array_filter(explode("\n", (string) file_get_contents("{$dir}/worker.log")))) : [];
        },
    ];
}

/** Removes the app directories of the test, and stops its fake Workers. */
function removeSetupApps(): void
{
    foreach ($GLOBALS['codemodeFakeWorkers'] ?? [] as $proc) {
        proc_terminate($proc, 9);
        proc_close($proc);
    }
    $GLOBALS['codemodeFakeWorkers'] = [];

    foreach ($GLOBALS['codemodeSetupDirs'] ?? [] as $dir) {
        (new Filesystem)->deleteDirectory($dir);
    }
    $GLOBALS['codemodeSetupDirs'] = [];
}

/**
 * The fixed map with only the listed drivers installed, and the given packages
 * in the manifest.
 *
 * @param  list<string>  $installed
 * @param  array<string, array<string, mixed>>  $packages
 */
function withDrivers(array $installed, array $packages = []): void
{
    $fixed = DriverRegistry::FIXED;

    foreach ($fixed as $name => $driver) {
        if (! in_array($name, $installed, true)) {
            $fixed[$name]['factory'] .= 'NotInstalled';
        }
    }

    app(RunnerManager::class)->useDrivers(new DriverRegistry(new FakeManifest($packages), $fixed));
}

/** A Foreground that records the command and gives the exit status. */
function fakeForeground(int $exitCode = 0): FakeForeground
{
    $fake = new FakeForeground($exitCode);
    app()->instance(Foreground::class, $fake);

    return $fake;
}

/** The env file of the app. */
function envText(string $dir): string
{
    clearstatcache();

    return (string) file_get_contents("{$dir}/.env");
}

/**
 * Sets an env value from outside the env file of the app, as a process env
 * var or a value of the host does. removeOutsideEnv() removes it.
 */
function outsideEnv(string $name, string $value): void
{
    $_SERVER[$name] = $value;
    $_ENV[$name] = $value;
    putenv("{$name}={$value}");
    $GLOBALS['codemodeOutsideEnv'][] = $name;
}

function removeOutsideEnv(): void
{
    foreach ($GLOBALS['codemodeOutsideEnv'] ?? [] as $name) {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
    }
    $GLOBALS['codemodeOutsideEnv'] = [];
}
