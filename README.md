# codemode/laravel

The Laravel part of code mode that `codemode/laravel-mcp` and `codemode/laravel-ai` share: the config file, the runner manager, the `Runner` facade and its fake, the run path of execute_code, the bridge base class, the answer envelope, the hints, the execute_code description, the events, the check `codemode:runners` and the setup commands `codemode:install` and `codemode:start`.

Contract: `codemode/codemode` version 1 (`SPEC.md`, section 14). PHP 8.2 or later, Laravel 12 or 13. This package does not depend on laravel/mcp or laravel/ai.

Documentation: <https://codemode-laravel.meirdick.com/docs/>

## Install

You do not install this package yourself. `codemode/laravel-mcp` and `codemode/laravel-ai` require it. It requires `codemode/codemode` and `codemode/interpreter`, so the default runner works after one `composer require`.

```bash
composer require codemode/laravel-mcp     # or codemode/laravel-ai
php artisan vendor:publish --tag=codemode-config    # optional
php artisan codemode:runners
```

If a post-update hook of the app runs `vendor:publish --force`, it writes over published files on each update. Then add the package without scripts, and run the package discovery that the scripts would run:

```bash
composer require codemode/laravel-mcp --no-scripts
php artisan package:discover
```

## A program the app keeps

`Host::execute()` is the path of `execute_code`. It answers with the text for a model.

`Host::run($source, $bridge, $input)` runs a program the app kept. `$input` is the record. The program reads it as `input`. The method returns the `RunResult`. `Host::check($source, $bridge)` reports faults before the first run and does not call a tool.

A script a customer saved should use the process runner or the sandbox runner. The interpreter is for a program the model writes.

## Config

One file, `config/codemode.php`, config key `codemode`. Both host packages read it. Without the published file the package defaults apply.

| Key | Default | Meaning |
|---|---|---|
| `enabled` | `true` | `false` or `0` turns execute_code off. No runner is built. `Runner::enabled()` reads it as the manager does: blank (`CODEMODE_ENABLED=`) is `true`; `false`, `0`, `"0"` and `"false"` are off. Use it in app code, not `config('codemode.enabled')`. |
| `default` | `interpreter` | The runner for execute_code: a block name under `runners`, or a driver name. |
| `limits.timeout_ms` | 10000 | Program time, tool time included. Runner start is not included. See "Time and memory" below. |
| `limits.max_tool_calls` | 50 | Tool calls in one run. No other cap applies. |
| `limits.max_output_bytes` | 65536 | The result JSON plus the log lines. |
| `limits.max_memory_bytes` | 67108864 | Memory of the program in one run. Not the PHP of a tool. |
| `limits.max_source_bytes` | 65536 | A longer program gets `limit` before the runner is called. |
| `description_bytes` | not set | The size of the execute_code description, 4096 or more. When it is not set: 6144 in laravel/mcp (search_tools gives the input schemas of the tools that do not fit, but not their result types) and 16384 in laravel/ai (no search_tools). An app that published `config/codemode.php` before has `env('CODEMODE_DESCRIPTION_BYTES', 16384)`: change it to `env('CODEMODE_DESCRIPTION_BYTES')` to get the default of each host. |
| `hints` | `true` | Extra error texts for the model. They never change a value. |
| `fixes.null_as_absent` | `false` | The bridge drops a `null` for an optional field whose schema does not allow `null`. |
| `runners` | five blocks | One block per runner name: `driver`, `start_timeout_ms` and the runner's own keys. |

Env names. The file uses `env()` only for these:

| Env | Key |
|---|---|
| `CODEMODE_ENABLED` | `enabled` |
| `CODEMODE_RUNNER` | `default` |
| `CODEMODE_TIMEOUT_MS` | `limits.timeout_ms` |
| `CODEMODE_MAX_TOOL_CALLS` | `limits.max_tool_calls` |
| `CODEMODE_MAX_OUTPUT_BYTES` | `limits.max_output_bytes` |
| `CODEMODE_MAX_MEMORY_BYTES` | `limits.max_memory_bytes` |
| `CODEMODE_MAX_SOURCE_BYTES` | `limits.max_source_bytes` |
| `CODEMODE_DESCRIPTION_BYTES` | `description_bytes` |
| `CODEMODE_PROCESS_BINARY` | `runners.process.binary` |
| `CODEMODE_WORKERD_URL`, `CODEMODE_WORKERD_TOKEN`, `CODEMODE_WORKERD_BWRAP` | `runners.workerd.url`, `.token`, `.bwrap` |
| `CODEMODE_CLOUDFLARE_URL`, `CODEMODE_CLOUDFLARE_TOKEN`, `CODEMODE_CLOUDFLARE_WORKER` | `runners.cloudflare.url`, `.token`, `.worker` |
| `CODEMODE_SANDBOX_PROVIDER`, `CODEMODE_SANDBOX_IMAGE` | `runners.sandbox.provider`, `.image` |

Boolean settings (`enabled`, `hints`, `fixes.null_as_absent`, and `keep_connection` and `bwrap` of a runner block) take `true`, `false`, `1`, `0`, `"1"`, `"0"`, `"true"` and `"false"`. Laravel's `env()` gives the string `"0"` for the line `CODEMODE_ENABLED=0`, so that line turns code mode off. Each other value (`yes`, `on`, `2`) is `misconfigured`. For `bwrap`, `null` means not set.

A blank env value (`CODEMODE_RUNNER=`) counts as unset. Before the manager uses the config, it replaces each `''` with the value at the same key of `CodeMode\Laravel\Config::DEFAULTS` (the published file with each `env()` call replaced by its default). When `DEFAULTS` has no such key, the manager removes the key, so the factory's own default applies. A factory never receives `''`.

The manager checks `enabled`, `default`, `limits`, `description_bytes`, `hints`, `fixes`, and `driver` and `start_timeout_ms` of the block that it uses. An unknown key in these is also an error. The factory checks the rest of its block and throws `InvalidArgumentException` for a bad value or an unknown key. Either error is `RunnerUnavailable(misconfigured)`. The log line names the config key, the bad value and the env variable, for example:

```
The interpreter runner is unavailable (misconfigured): Config key codemode.enabled (value "off") must be true or false. The published file reads it from CODEMODE_ENABLED.
```

### Time and memory

- `limits.timeout_ms` does not stop a tool call. The runner checks the time while the program computes and between tool calls, but a tool runs to its end. A slow tool can push a run past the limit; the run then ends with `limit` when the tool returns. Give a slow tool its own timeout, for example `Http::timeout()`.
- `limits.max_memory_bytes` caps the memory of the program. The PHP of a tool runs in the app process, outside this cap; PHP `memory_limit` caps it. The workerd and Cloudflare runners cannot take this value: each run has 128 MB (V8 on local workerd, the platform cap on Cloudflare). With one of them as the default runner, the execute_code description says 128 MB.
- The interpreter runner also has a step limit, `max_steps` of its block. The execute_code description names it.

There is no clock and no seed in the config. Each run gets `Carbon::now()` in milliseconds. In a test with `$this->freezeTime()` or `$this->travelTo()`, `Date.now()` in the program is that time and `Math.random()` uses seed 1.

## Runners

Set the runner with one env line, or let `php artisan codemode:install <runner>` set it. A runner fault never moves the run to another runner.

### interpreter (default)

Pure PHP, in the app process. No install step. Use it for a program the model writes. For a script a customer saved, use the process runner or the sandbox runner. Those keep the program out of the app process.

```php
'interpreter' => [
    'driver' => 'interpreter',
    'max_steps' => 1000000,
],
```

### process

The engine binary in a child process with no permissions. Linux x86_64.

```bash
composer require codemode/runner-process
php artisan codemode:install process
```

`codemode:install process` runs `vendor/bin/codemode-engine-install` of the package, also when an engine is there: the script hashes the engine in place and downloads nothing when it is the engine of this version, so an upgrade replaces an older engine. Then it runs `return 1` on the process runner, and writes `CODEMODE_RUNNER=process` only when that works. Arguments after `--` go to the script, for example `php artisan codemode:install process -- --from=<path>` for an engine file. After a failure it gives that form only when you gave no arguments and the script names `--from`.

- `-- --to=<path>`: the script writes the engine there, and the install writes `CODEMODE_PROCESS_BINARY=<absolute path>` to the env file and says so. A relative path is taken from the app root.
- With `CODEMODE_PROCESS_BINARY` set, no `--to` and no other argument, the install runs no script and does not change that file (it can be a build of your own). It runs `return 1` on it and names `-- --to=<path>` to install the engine of this version there.
- With `CODEMODE_PROCESS_BINARY` set and other arguments (`-- --from=<path>`, `-- --url=<base url>`), the install runs the script with them and `--to=<that path>`, so the new engine goes where the runner looks.
- `CODEMODE_PROCESS_BINARY` must be an absolute path. A relative path makes the runner `misconfigured`: it would name another file in each working directory (artisan runs in the app root, a web request in `public/`).

**Run the install in each deploy.** The engine is a file in `vendor/codemode/runner-process/bin/`. A `composer install` in a new folder, a package upgrade or a deploy with a new `vendor/` removes it or keeps the engine of the old version, and `CODEMODE_RUNNER=process` stays. Each `execute_code` then answers "The code runner is not installed on this server.", and the log names the install command. In each deploy, run `php artisan codemode:install process --no-interaction` after `composer install`.

By hand: `vendor/bin/codemode-engine-install`, then `CODEMODE_RUNNER=process` in `.env`.

```php
'process' => [
    'driver' => 'process',
    'binary' => env('CODEMODE_PROCESS_BINARY'), // blank: the installed engine
    'start_timeout_ms' => 2000,
],
```

The published config sets `start_timeout_ms` 2000. The factory default of 5000 applies only to a block with no such key.

### workerd

A V8 isolate in a local workerd sidecar. Three commands:

```bash
composer require codemode/runner-workerd
php artisan codemode:install workerd    # installs workerd; writes CODEMODE_RUNNER=workerd, a new token and the bwrap setting to .env
php artisan codemode:start              # runs the sidecar in the foreground: "ready <url> workerd <date>"
```

Then `php artisan codemode:runners` runs `return 1` on it. In production, a process supervisor runs `codemode:start`, as it runs `queue:work` (see "Run the sidecar under a supervisor" below).

**workerd is not a hardened sandbox.** A V8 escape reaches the workerd process. Without bwrap, workerd has no outer sandbox: it has the network and the files of the user that runs it. With bwrap, workerd runs in Linux namespaces with no network and no capabilities. It sees only: `/usr`, the binary, and `/lib`, `/lib64`, `/bin` and `/sbin` (read-only; a symlink when the host has merged `/usr`); `/etc/ld.so.cache`, `/etc/ssl`, `/etc/ca-certificates` and `/etc/pki` (read-only, when they exist); a new `/proc`, a new `/dev` and an empty `/tmp`; its state dir and the directory of the socket (read-write). For hostile code, use a virtual machine.

**Give the socket a directory of its own.** workerd in bwrap can read and write every file in the directory of the socket. The socket of `codemode:install workerd` (`storage/codemode/workerd.sock`) has one: that directory holds only the socket and its lock file. Do not put the socket in the app root or in `storage/`: then workerd sees `.env` (`APP_KEY`, the token) or the files of the app. Without bwrap, workerd sees all files of its user.

bwrap is on when it can run. `codemode:install workerd` checks it and writes the setting `CODEMODE_WORKERD_BWRAP` (`codemode.runners.workerd.bwrap`):

| Case | `codemode:install workerd` | Exit status |
|---|---|---|
| bwrap can run | Writes `CODEMODE_WORKERD_BWRAP=true` and a unix socket URL (bwrap needs it, because in bwrap workerd has no network). One line: bwrap is on. | 0 |
| bwrap cannot run, a person at a terminal | Writes `CODEMODE_WORKERD_BWRAP=false`. One line: bwrap is off, and the reason. | 0 |
| bwrap cannot run, no terminal or `--no-interaction` (CI, a deploy script) | Writes no env line. Gives the reason and names `--no-bwrap`. A setting that says `true` becomes blank. | 1 |
| `--no-bwrap` | No check. Writes `CODEMODE_WORKERD_BWRAP=false`. One line: bwrap is off. | 0 |

Many containers and hosted platforms do not allow user namespaces, and bwrap runs only on Linux. There, run `php artisan codemode:install workerd --no-bwrap`.

The URL: with no URL set, the install picks the unix socket `storage/codemode/workerd.sock` when bwrap can run, and keeps the default TCP URL when it cannot. A URL that is set (a line of the env file, or a value from outside the env file) stays. A unix URL that is set works with bwrap. A TCP URL that is set keeps bwrap off: at a terminal the install says so and goes on; with no terminal it fails. `--force` does not change the URL. `--socket` writes the unix socket URL, also over a TCP URL.

A value from outside the env file (a process env var, or a value of the host) wins over a line of the env file, so the install obeys it and does not write a line that has no effect. A URL from outside is a URL that is set, also when it is the default URL; `--socket` cannot replace it. `CODEMODE_WORKERD_BWRAP=false` from outside: no check, bwrap off. `CODEMODE_WORKERD_BWRAP=true` from outside: when bwrap cannot run, the install fails, also at a terminal. When a line that the install writes differs from the value from outside, it says so.

The check runs `workerd --version` in bwrap. When workerd itself does not run (not found, or too old; for example a `WORKERD_BIN` of another release), that is a fault of workerd, not of bwrap: `codemode:install` and `codemode:start` fail with exit status 1 and the text of the fault, also at a terminal, and the bwrap setting does not change.

`codemode:start` obeys the setting:

- `true`: it runs `vendor/bin/codemode-workerd --check --bwrap` and then starts workerd in bwrap. When bwrap cannot run now, it fails with the reason. It never starts workerd without bwrap in silence.
- `false`: it starts workerd without bwrap and says so in one line.
- Not set (no install ran, or the env lines are set by hand): the rule of the install. It tries bwrap. At a terminal, when bwrap cannot run, it says why and starts without it. With no terminal or with `--no-interaction` (a process supervisor), it fails unless `--no-bwrap` is given.
- `--bwrap` and `--no-bwrap` override the setting for one start.

`--socket` uses the real path of the storage directory. When storage is a link (a shared storage of zero-downtime deploys), the env line names the shared directory, not one release. The socket path must fit in 107 bytes. For a longer path, set `CODEMODE_WORKERD_URL` to a shorter `unix://` path.

What `codemode:install workerd` does:

- It checks that `codemode/runner-workerd` is installed. If not, it prints the `composer require` line and exits 1. When stdin is a terminal and `--no-interaction` is not given, it asks first. On yes, it runs Composer and goes on in a new PHP process, with `--no-interaction`. Without a terminal, it does not ask and does not run Composer.
- It runs `vendor/bin/codemode-workerd --install` (an npm install of the tested workerd into `~/.cache/codemode/workerd` of the user that runs it, or the binary that is there) and shows its output.
- It runs `vendor/bin/codemode-workerd --check --bwrap` (not with `--no-bwrap`, and not when a TCP URL is set) and writes the bwrap setting, as the table above says.
- It writes `CODEMODE_RUNNER=workerd` and, when the env file has no token, a new `CODEMODE_WORKERD_TOKEN` (64 hex characters). It never prints the token. It reads the env file as Laravel's env loader does: a line with only a comment after `=` has no token, and a line inside a multi-line quoted value is not a line of its own. It changes only the values: every other byte, a comment on the line and the mode of the file stay. A second run changes nothing. `--force` makes a new token. With no env file it writes nothing and prints the lines to set.

What `codemode:start` does:

- It reads the config (`codemode.runners.workerd.url`, `.token`, `.bwrap`, `codemode.limits.timeout_ms`), not `env()`, so it works after `config:cache`. Run `config:cache` again after you change an env line.
- It runs `vendor/bin/codemode-workerd` with `--url` and `--timeout-ms` (from `limits.timeout_ms`, so the sidecar's time cap is never below the app's limit). The token goes to the sidecar in its environment, never in its arguments. `--bwrap` goes to the sidecar when bwrap is on. `--heap-mb` and `--max-rss-mb` pass through.
- The sidecar takes the place of the artisan process (same pid, with ext-pcntl). The supervisor's SIGTERM or SIGINT stops workerd, and the exit status of the sidecar is the exit status of the command. A SIGKILL leaves no sidecar and no workerd: the watchdog of the sidecar stops workerd. Without ext-pcntl, the sidecar runs as a child, and a small shell stops it when the artisan process dies.
- The sidecar gets the environment of the artisan process without the names that the app's env file sets (Laravel puts those values in the process environment: `APP_KEY`, `DB_PASSWORD` and so on) and without the `CODEMODE_` names, plus the token. These names always stay, also when the env file sets them: `PATH`, `HOME`, `USER`, `LOGNAME`, `LANG`, `LANGUAGE`, `TZ`, `TMPDIR`, `XDG_CACHE_HOME`, `XDG_RUNTIME_DIR`, `WORKERD_BIN`, `LD_LIBRARY_PATH`, `PHPRC`, `PHP_INI_SCAN_DIR`. workerd itself gets only `TZ`, `LANG` and `PATH`, and no file that the artisan process had open.
- It refuses to start when something already listens on the URL, when another `codemode:start` runs for the same URL (a lock file next to the socket, or under `storage/codemode` for TCP), and when a TCP URL has no token. The URL must be `http://<host>:<port>` or `unix://<absolute path>`. A unix socket with no token starts with `--no-token`; then each process that can open the socket can run programs. It makes the socket's directory (mode 700) when it is missing.
- `--runner=<name>` starts another block. For a runner with no long-lived process it prints one line and exits 0. A name with no block and no driver is an error with the list of blocks (exit status 1).

By hand, the long form:

```bash
composer require codemode/runner-workerd
vendor/bin/codemode-workerd --install
openssl rand -hex 32                           # the token
# .env: CODEMODE_RUNNER=workerd, CODEMODE_WORKERD_TOKEN=<the token>, CODEMODE_WORKERD_URL (optional)
CODEMODE_WORKERD_TOKEN=<the token> vendor/bin/codemode-workerd --url http://127.0.0.1:8787 --timeout-ms 10000
```

```php
'workerd' => [
    'driver' => 'workerd',
    'url' => env('CODEMODE_WORKERD_URL', 'http://127.0.0.1:8787'),
    'token' => env('CODEMODE_WORKERD_TOKEN'),
    'bridge' => 'websocket',   // websocket | replay
    'keep_connection' => true,
    'start_timeout_ms' => 2000,
    'bwrap' => env('CODEMODE_WORKERD_BWRAP'), // true | false; not set: codemode:start tries bwrap
],
```

The runner does not read `bwrap`; `codemode:start` does. A config file that was published before this key does not read `CODEMODE_WORKERD_BWRAP`: `codemode:install workerd` warns, `codemode:start` names the missing key, and you add the line.

`CODEMODE_WORKERD_BWRAP` takes `true` or `false`, or a blank value (not set). Another value (`1`, `0`, `yes`, `on`) is a config fault of the whole block (SPEC rule 14.6): the workerd runner is `misconfigured` and runs no program, `codemode:runners` shows the cause, and `codemode:start` fails.

Local workerd has no CPU limit per isolate. A busy program blocks every run of a shared sidecar until the sidecar restarts workerd.

#### Run the sidecar under a supervisor

Supervisor:

```ini
[program:codemode-workerd]
command=php /var/www/app/artisan codemode:start
directory=/var/www/app
user=www-data
autostart=true
autorestart=true
stopsignal=TERM
stopwaitsecs=10
redirect_stderr=true
stdout_logfile=/var/www/app/storage/logs/codemode-workerd.log
```

systemd (`/etc/systemd/system/codemode-workerd.service`):

```ini
[Unit]
Description=Code mode workerd sidecar
After=network.target

[Service]
User=www-data
WorkingDirectory=/var/www/app
ExecStart=/usr/bin/php /var/www/app/artisan codemode:start
Restart=always
KillSignal=SIGTERM
TimeoutStopSec=10

[Install]
WantedBy=multi-user.target
```

Run `codemode:install workerd` as the user of the program (here `sudo -u www-data php artisan codemode:install workerd`): `--install` puts workerd in the cache of the user that runs it (`$XDG_CACHE_HOME/codemode/workerd` or `~/.cache/codemode/workerd`). Or set `WORKERD_BIN` to the binary in the environment of the program (`environment=WORKERD_BIN="..."` for Supervisor, `Environment=WORKERD_BIN=...` for systemd). If the sidecar finds no workerd, it exits 2 with the path that it searched, and the supervisor starts it again and again.

The program runs with no terminal. Run `codemode:install workerd` first, so that the setting is written: with no setting and no bwrap, `codemode:start` fails.

**Upgrade of a deploy from before the bwrap default.** A program that ran `codemode:start` with no `CODEMODE_WORKERD_BWRAP` line now fails and restarts again and again when bwrap cannot be on: on a TCP URL (the old default), in a container that blocks user namespaces, or on a host with no bwrap. Before you deploy the update, do one of these as the user of the program, and then restart the program:

- `php artisan codemode:install workerd --socket`: a unix socket, and bwrap on when it can run. With no terminal, the install fails when bwrap cannot run; then use the next line.
- `php artisan codemode:install workerd --no-bwrap`: bwrap off (`CODEMODE_WORKERD_BWRAP=false`), and the URL stays.
- Or add `--no-bwrap` to the command of the program. Restart the program after a deploy that changes the env lines or updates `codemode/runner-workerd`: the sidecar copies the loader files when it starts. After a SIGKILL of the sidecar, a unix socket file can stay; the next start removes it. After a SIGKILL of supervisord itself, the old sidecar keeps running and the new supervisord cannot start the program ("already served"). Stop the old sidecar first (`kill -TERM <pid>`).

### cloudflare

A V8 isolate in a Cloudflare Dynamic Worker, a new one for each run. Needs the Workers Paid plan and wrangler 4.156 or later (logged in).

```bash
composer require codemode/runner-cloudflare
php artisan codemode:install cloudflare   # at a terminal: offers the deploy, then checks the Worker and writes CODEMODE_RUNNER=cloudflare
```

`codemode:install cloudflare`:

- **A URL and a token are set** (`CODEMODE_CLOUDFLARE_URL`, `CODEMODE_CLOUDFLARE_TOKEN`): one `GET /health` with the token. It answers: the command gives the loader version and the day's count and cap, and writes `CODEMODE_RUNNER=cloudflare`. The Worker refuses the token (401), runs another loader version, has no token secret (503) or does not answer: the command exits 1 with the reason and the next step, and does not write `CODEMODE_RUNNER`.
- **No URL and no token, at a terminal:** it offers the deploy. It finds wrangler (`WRANGLER`, then `PATH`, then `node_modules/.bin/wrangler` of the app) and checks that it is 4.156 or later. It reads the account: `CLOUDFLARE_ACCOUNT_ID` when it is set, else `wrangler whoami` (one account: that one; more: a choice by name; not logged in: it says `wrangler login` and stops). It asks the Worker name (default `codemode-runner`, or the name in the env file; it must start with `codemode-`) and the daily cap (default 1000). Each default is a placeholder: an empty answer takes it, and the text that you type is the whole value. Before the confirm it asks wrangler whether a Worker of that name is on the account. If one is, it says so and asks for another name: that Worker can serve another app. It says what the deploy does: a public Worker on the account (shown by the first 6 characters of its ID, not by its name, which on a personal account is the login email), the Workers Paid plan, a cost for each run, the URL and the token in the env file. It deploys only after a yes (the default is no), with `vendor/bin/codemode-cloudflare-deploy`, and then checks the Worker as above.
- **No URL and no token, with no terminal or with `--no-interaction`:** it never deploys. It says that the Worker is not deployed, prints the full command (`wrangler whoami` for the account ID, `--name`, `--env-file`) and the next step, and exits 1: a deploy script must not take "not deployed" for "installed". Deploy first, then run the install again.
- **A cached config:** when the env file has another URL or token than the cached config (for example after a deploy that made a new token), the command checks the lines of the env file and says that the app reads them only after `php artisan config:cache`. With a cached config that has no URL and no token, an env file with both is checked; no deploy is offered.
- The Worker has no token secret (503): the next step is a deploy that makes a new token (`--name` and `--env-file`), not `--keep-token`. `codemode:runners` gives the same step.
- **A new token takes some seconds to work.** After its own deploy the command checks the Worker again for up to 30 seconds, also when the Worker refuses the token or says that it has none. When the token still does not work, the command says to run it again, names no second deploy and does not write `CODEMODE_RUNNER`. With no deploy in the same run, the text for a refused or missing token first says to run the command again if the deploy was in the last minute.
- When the count of the day is at the daily cap, the command warns that the Worker refuses each run until 00:00 UTC, and gives the command that raises the cap.
- `codemode:runners` and this command give a deploy command only for a fault that a deploy fixes: another loader version (`--keep-token`), the daily cap (`--keep-token --daily-cap N`), no token secret, a refused token. `max_memory_bytes` above 128 MiB names `CODEMODE_MAX_MEMORY_BYTES`, a block that is not valid names the env lines, and a refusal of the platform says to try again later. The Worker name in a command is the name in the URL, else the `CODEMODE_CLOUDFLARE_WORKER` line of the env file, else `NAME` (a word to replace). The log line of a runner fault takes the name from the key `worker` of the block (`CODEMODE_CLOUDFLARE_WORKER`) when the URL names none.
- When the deploy script fails, the command says that the output of the script tells what changed (the script says so when it has put a new token that it could not write).
- It never prints the account ID, the URL or the token. The account ID goes to the deploy script in its environment.

By hand: `CLOUDFLARE_ACCOUNT_ID=<account ID> vendor/bin/codemode-cloudflare-deploy --name codemode-<app> --env-file .env`, then `php artisan codemode:install cloudflare`. The README of `codemode/runner-cloudflare` has the options of the script. Give each app its own Worker name: the script refuses to write over a Worker of the name that the env file does not hold, unless you give `--replace`.

```php
'cloudflare' => [
    'driver' => 'cloudflare',
    'url' => env('CODEMODE_CLOUDFLARE_URL'),
    'token' => env('CODEMODE_CLOUDFLARE_TOKEN'),
    'bridge' => 'websocket',    // websocket | replay
    'keep_connection' => false, // it is not measured whether an idle kept WebSocket is billed
    'start_timeout_ms' => 5000,
    'worker' => env('CODEMODE_CLOUDFLARE_WORKER'), // the Worker name, for the deploy command of a fault text
],
```

### sandbox

The engine of `codemode/runner-process` (its static musl build) in a new docker or podman container for each run. Linux x86_64 only.

```bash
composer require codemode/runner-sandbox
php artisan codemode:install sandbox
```

`codemode:install sandbox`:

1. It runs `return 1` on the sandbox runner. When that works and no arguments are given, it writes `CODEMODE_RUNNER=sandbox` and stops.
2. It checks that the provider (`docker` or `podman`: the `provider` of the block, `CODEMODE_SANDBOX_PROVIDER`) is in `PATH`. When it is not, it exits 1, runs no script and writes nothing. It names the other provider when that one is in `PATH`. The runner uses only the provider of the block. A `--provider=` after `--` with another value stops the command before this step: it exits 1, names `CODEMODE_SANDBOX_PROVIDER` and writes nothing. To use podman, set `CODEMODE_SANDBOX_PROVIDER=podman` in `.env`, then run `php artisan codemode:install sandbox`.
3. It runs `vendor/bin/codemode-engine-install` of `codemode/runner-process` with no arguments, as `codemode:install process` does. The script installs the static musl engine, or downloads nothing when the engine of this version is in place. It does not write `CODEMODE_RUNNER=process`. When the script fails, the command exits 1 and names `php artisan codemode:install process` (with `-- --from=<path>` when the script names `--from`). With `--engine=<path>` after `--`, it skips this step.
4. It runs `vendor/bin/codemode-sandbox-image --build --provider=<provider>`, with the provider of the block. Arguments after `--` take the place of `--build`. When they have no `--provider=`, the command adds the provider of the block. No image is published: the script builds `codemode-sandbox:0.2` on this host.
5. It runs `return 1` again. It writes `CODEMODE_RUNNER=sandbox` only when that works; else it exits 1 and gives the cause. When the block names another image than the image that the script builds (`codemode-sandbox:0.2`), it also names `CODEMODE_SANDBOX_IMAGE`.

The command never asks a question on this path, so `--no-interaction` changes nothing here.

By hand: `vendor/bin/codemode-engine-install`, `vendor/bin/codemode-sandbox-image --build`, then `CODEMODE_RUNNER=sandbox` in `.env`.

```php
'sandbox' => [
    'driver' => 'sandbox',
    'provider' => env('CODEMODE_SANDBOX_PROVIDER', 'docker'), // docker | podman
    'image' => env('CODEMODE_SANDBOX_IMAGE', 'codemode-sandbox:0.2'),
    'start_timeout_ms' => 5000,
],
```

### Drivers and blocks

- `default` names a block under `runners`. A block names its `driver`. A name with no block gets `['driver' => <name>]`.
- The five drivers above come from a fixed map in this package (`CodeMode\Laravel\Drivers\DriverRegistry::FIXED`). The manager finds each with `class_exists()` of its factory class, so `dont-discover: ["*"]` keeps them.
- A driver that no package declares gives `RunnerUnavailable(not_installed)`. For one of the five, the log names the package to require.
- The manager keeps one runner object per name per process. `Runner::purge()` drops it and calls `close()` when the runner is `Closeable`.

## A third-party runner package

A runner package declares its drivers in its `composer.json`. It needs no Laravel dependency.

```json
{
    "name": "acme/codemode-runner-firecracker",
    "require": { "php": "^8.2", "codemode/codemode": "^0.1" },
    "extra": {
        "laravel": {
            "codemode-runners": { "firecracker": "Acme\\Firecracker\\FirecrackerRunnerFactory" }
        }
    }
}
```

- The factory implements `CodeMode\Contracts\RunnerFactory`. The manager builds it with `new` and no argument, never through the container.
- `make(array $config)` gets the block. It throws `InvalidArgumentException` for a bad value or an unknown key. Any other Throwable from `make()`, and a result that is not a `CodeRunner`, is `misconfigured` too.
- The manager reads `extra.laravel` per package from the package manifest. A package in `dont-discover` gives no driver.
- A package that declares one of the five names is ignored, and the log names it. When two packages declare one name, the name gives `misconfigured`, and the log names both.

The user runs `composer require acme/codemode-runner-firecracker` and sets `CODEMODE_RUNNER=firecracker`, or runs `php artisan codemode:install firecracker`. A block is optional:

```php
'firecracker' => ['driver' => 'firecracker', 'socket' => '/run/firecracker.sock'],
```

A runner package can take part in `codemode:install` and `codemode:start`. It declares a `vendor/bin` script of its own package next to its driver. Both keys are optional:

```json
"extra": {
    "laravel": {
        "codemode-runners": { "firecracker": "Acme\\Firecracker\\FirecrackerRunnerFactory" },
        "codemode-install": { "firecracker": "firecracker-setup" },
        "codemode-start": { "firecracker": "firecracker-serve" }
    }
}
```

- `codemode:install firecracker` runs `vendor/bin/firecracker-setup` (arguments after `--` go to it), then writes `CODEMODE_RUNNER=firecracker`.
- `codemode:start` runs `vendor/bin/firecracker-serve` in the foreground, in the place of the artisan process. It gets the block name in `CODEMODE_RUNNER_NAME` and the block as JSON in `CODEMODE_RUNNER_CONFIG`, so it does not need `env()` after `config:cache`.
- A value is a script name only: no path. Only the package that declares the driver counts. A PHP script runs with the PHP binary of the command.

App code can register a driver by hand. It wins over a package driver of the same name:

```php
use CodeMode\Laravel\Facades\Runner;

Runner::extend('custom', fn (array $config, $app) => new MyRunner($config));
```

## Testing: Runner::fake()

```php
use CodeMode\Contracts\ToolBridge;
use CodeMode\Laravel\Facades\Runner;

$runner = Runner::fake(['total' => 3]);          // a value, a RunResult, or a closure

// ... call execute_code ...

$runner->assertRan('return 1;');                 // the source after the fence is removed
$runner->assertRan(fn (string $source, ToolBridge $bridge) => str_contains($source, 'get_order'));
$runner->assertRanTimes(1);
$runner->assertNothingRan();

// A closure can call tools and can throw a runner fault.
Runner::fake(fn (string $source, ToolBridge $bridge) => $bridge->call('get_order', ['id' => 7]));
```

The fake serves every runner name. The shared config checks still apply. A `ToolCallFailed` that the closure does not catch is a `tool` error, as on a real runner.

## Events

| Event | When |
|---|---|
| `CodeMode\Laravel\Events\ProgramExecuted(string $runner, string $source, RunResult $result, array $toolNames, array $droppedNulls = [], ?string $invocationId = null, ?string $toolInvocationId = null)` | After each run, also after the source-size `limit`. `$source` is the program after the fence is removed. `$toolNames` are the program names of every call that reached the bridge, in call order, refused calls included. `$droppedNulls` lists `<tool>.<key>` for each key that `null_as_absent` dropped. laravel/ai fills the two ids. |
| `CodeMode\Laravel\Events\RunnerFailed(string $runner, RunnerFault $reason)` | On a runner fault. The host also calls `report()` with the `RunnerUnavailable`. |

`$runner` is the runner name of `codemode.default`. No `ProgramExecuted` fires for a runner fault, a host fault or a stop (`RunAborted`): `run()` gives no `RunResult` then. A Throwable from a listener of either event goes to `report()`; the answer does not change.

## Commands

```bash
php artisan codemode:install [<runner>] [--force] [--socket] [--no-bwrap] [-- <script arguments>]
php artisan codemode:start [--runner=<name>] [--bwrap | --no-bwrap] [--heap-mb=N] [--max-rss-mb=N]
php artisan codemode:runners [--all]
```

`codemode:install <runner>` sets up one runner. The runners: `interpreter`, `process`, `workerd`, `sandbox`, `cloudflare`, and each driver of an installed runner package.

- It runs the setup script of the runner package as a child process and shows its output. It does not copy what the script does.
- `interpreter` needs no install step. `process` always runs its script, then runs `return 1`: see "process" above. `sandbox` runs `return 1` first; when that fails, it checks for docker or podman, runs the engine script of `codemode/runner-process`, then its own script: see "sandbox" above. `workerd`: see "workerd" above. `cloudflare`: see "cloudflare" above; it deploys only at a terminal, after a yes.
- It writes `CODEMODE_RUNNER` and the runner's own lines to the env file of the app (`environmentFilePath()`). It keeps every other byte and the mode of the file. It writes a new file in the same directory and renames it over the old one, so a crash or a full disk leaves the old file whole. When a rename cannot keep the owner, or cannot replace the file (for example a file that a container mounts on its own), it writes the file in place. A symlinked env file stays a link. With no env file, it writes nothing and prints the lines to set. When the config is cached, it says once, after the env lines, to run `config:cache` again.
- It ends with the next step: `php artisan codemode:start` for workerd, else `php artisan codemode:runners`.
- `--socket`, `--force` and `--no-bwrap` are for workerd only. For another runner, it says that they do nothing.
- No runner named: a choice in an interactive terminal; with `--no-interaction`, exit status 2 and the list. An unknown name: exit status 2 and the list. A missing package: the `composer require` line and exit status 1. A script that fails: exit status 1, and the env file does not change.

`codemode:start` runs the long-lived process of the default runner, or of `--runner=<name>`, in the foreground. Today only workerd has one. See "workerd" above. `--bwrap` and `--no-bwrap` are for workerd only: for another runner, it says that they do nothing.

`codemode:runners`:

- It lists the declared drivers and the configured blocks.
- It runs `return 1` on the default runner and on every block whose driver is installed and that is set up.
- For a block whose driver is not installed, it prints `not installed (composer require <package>)` and does not count a fault. A new install with the five published blocks passes.
- For a block that is not the default runner and is not set up, it prints `not set up (php artisan codemode:install <driver>)`. It does not connect to it and does not count a fault. Set up means: workerd, a token, or a URL other than the default `http://127.0.0.1:8787`, in the block or from the env file or the process env (`CODEMODE_WORKERD_URL`, `CODEMODE_WORKERD_TOKEN`); cloudflare, a URL or a token; process, a `binary` or the engine of `codemode-engine-install`. The interpreter, sandbox and third-party drivers are always set up. So an app with only the Cloudflare runner passes: `codemode/runner-cloudflare` installs `codemode/runner-workerd`, but the workerd block is not set up, and the command does not connect to port 8787 (the default port of `wrangler dev` too).
- For a fault it prints the reason, the cause and the setup step. For a block that is not set up (the default runner), the step is `php artisan codemode:install <driver>`. When the workerd sidecar does not answer, it also prints `start: php artisan codemode:start`. For the cloudflare runner it never prints the bare deploy script (run as it is, it can deploy or rotate the token of another Worker): after `auth` it names the token of the app server that deployed the Worker, or a new token with `--name <the Worker of the URL> --env-file <the env file>`; after `misconfigured`, the same with `--keep-token`; after `capacity`, `--keep-token --daily-cap N`.
- For a workerd block, it prints the bwrap setting: `bwrap setting: on`, `off`, `not set`, or `not read` (the block has no `bwrap` key). This is the setting that `codemode:start` reads, not the state of a running sidecar: a start with `--bwrap` or `--no-bwrap`, or a start at a terminal with no setting, can differ from it.
- It exits 1 when the default runner or an installed runner that is set up has a fault, or when the config is not valid. It exits 0 when the default runner works and each runner that is set up works.
- `--all` runs every block, set up or not, and counts a missing driver as a fault.
- With `enabled` false it builds no runner and exits 0.
- It closes the runners that it built.

## For a host package author

A host package gives the tool list and one method that runs a host tool. It gets back the envelope text and an error flag.

```php
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\Laravel\Bridge\HostTools;
use CodeMode\Laravel\Host;
use CodeMode\Laravel\HostOptions;

final class MyBridge extends HostBridge
{
    private HostTools $tools;

    public function __construct(iterable $catalog, iterable $visible)
    {
        // Every host name of the catalog, also tools that this user may not see,
        // so that a program name does not change with the user.
        $this->tools = new HostTools(array_map(fn ($tool) => $tool->name(), [...$catalog]));

        foreach ($visible as $tool) {
            $this->tools->add($tool->name(), $tool, $tool->description(), $tool->inputSchema());
        }
    }

    protected function tools(): array
    {
        return $this->tools->definitions();   // list<CodeMode\ToolDefinition>, program names
    }

    protected function invoke(string $name, array $arguments): mixed
    {
        $tool = $this->tools->tool($name);    // the host tool of the program name

        // Run the tool as a direct call does. Throw ToolCallFailed for a failure of the tool.
        // Any other Throwable is a host fault.
    }

    protected function needsApproval(string $name, array $arguments): bool
    {
        return false;                         // true: the call fails, a program cannot pause
    }
}

$host = app(Host::class);

$bridge = new MyBridge($catalog, $visible);   // a new bridge object for each run
$description = $host->description($bridge, HostOptions::mcp());
$answer = $host->execute($code, $bridge, HostOptions::mcp());

$answer->text;     // the JSON envelope (or "Code mode is off on this server.")
$answer->isError;  // laravel/mcp: isError
```

`HostOptions::mcp()` sets both host rules: runner fault texts end with " Use execute_tools.", and the description holds the program-name rule and the scope sentence, with a name list that ends with `and N more: use search_tools.` (or `More tools, with no signature here: a, b. Use search_tools to read their schemas.` when every name fits). `HostOptions::ai()` sets neither: a tool that does not fit is listed by name and the first line of its description. `HostOptions::mcp($directTools)` and `new HostOptions(directTools: [...])` take the names of the scope tools that are also direct tools; the description names them ("You cannot call them directly, except a and b."). The description also names the step limit when the default runner is the interpreter runner.

Two more bridge methods feed the hints. Both are optional:

- `otherTools(): array` gives the tools of the server that execute_tools can run but a program cannot: program name => host name. With `HostOptions::mcp()`, a program that calls one gets `tools.<x> is not in code mode. Run <host name> with execute_tools, not in a program.`
- `annotations(): array` gives the MCP annotations of each tool of the run, by program name (`['get_order' => ['readOnlyHint' => true]]`). When every tool is read-only, the calls-that-ran hint drops "Do not repeat calls that change data." `CodeMode\Laravel\ToolAnnotations::forProgram()` gives the annotations of execute_code from the same data (SPEC.md rule 14.36a). `execute()` takes `$invocationId` and `$toolInvocationId` for the event. `Host::enabled()` is false when `codemode.enabled` is false.

`HostTools` maps host names to program names with `CodeMode\Tools\ToolNames` of the core (`get-order` is `tools.get_order`). A host name that is already a valid program name keeps it. When another name maps to a program name in use, it gets `_2`, `_3` and so on (`get-order` beside `get_order` is `tools.get_order_2`), and the description shows that name. `description()` takes the bridge or a list of `ToolDefinition`. Pass the bridge of the run, so that the description and the run have the same tools. A Throwable from `tools()` does not leave `description()`: it goes to `report()` and the description lists no tools, so laravel/mcp `tools/list` keeps working. The bridge keeps that host fault, so a run on it gives the `host` row.

One bridge object serves one run. The bridge reads `tools()` once and keeps the list for the run. `execute()` throws `LogicException` for a bridge that has served a run. It throws nothing else: it maps every fault to a row of the envelope, so a host package needs no catch-all. Pass the `code` argument as the model sent it: a value that is missing (`null`) or is not a string gives the program error row with type `syntax`, the message `Host::MISSING_CODE` and `line` null. Nothing runs and no `ProgramExecuted` fires.

| Fault | Row | `report()` | Event |
|---|---|---|---|
| A bad shared key, a factory or `Runner::extend()` closure that throws, or a closure that returns no `CodeRunner` | `unavailable`, `misconfigured` | the `RunnerUnavailable`, the cause as previous | `RunnerFailed` |
| `RunnerUnavailable` from `run()` | `unavailable`, its reason | the `RunnerUnavailable` | `RunnerFailed` |
| Any other Throwable from `run()` that the bridge did not throw | `unavailable`, `lost` | a `RunnerUnavailable(lost)`, the Throwable as previous | `RunnerFailed` |
| A Throwable from `tools()`, `invoke()`, `needsApproval()`, or a value that is not JSON data | `host` | the Throwable | none |
| `RunAborted` | `aborted` | none | none |

A Throwable that the bridge threw is a host fault, whatever its class: a `RunnerUnavailable` from a tool that runs another code mode run gives the `host` row, not a runner fault of this run. A Throwable from a `ProgramExecuted` or `RunnerFailed` listener goes to `report()`; the answer does not change.

The bridge base does these checks for each call, in this order: the name is in the tool list; `null_as_absent` when it is on (a top-level argument only); the arguments against the input schema with JSON types (at most 5 fields named); `needsApproval()` with the real arguments; each `stdClass` to an array; `invoke()`; the value must be JSON data.

The schema check reads the boolean schemas `true` and `false`, `type`, `nullable`, `enum`, `const`, a `$ref` to a part of the same schema (`#`, `#/$defs/...`, `#/definitions/...`), `allOf`, `anyOf`, `oneOf`, `not`, `if`/`then`/`else`, `properties`, `patternProperties`, `additionalProperties`, `unevaluatedProperties`, `required`, `minProperties`, `maxProperties`, `propertyNames`, `dependentRequired`, `dependentSchemas`, `dependencies`, `items` (a schema or a list), `prefixItems`, `additionalItems`, `contains`, `minContains`, `maxContains`, `minItems`, `maxItems`, `uniqueItems`, `minimum`, `maximum`, `exclusiveMinimum`, `exclusiveMaximum`, `multipleOf`, `minLength`, `maxLength` and `pattern` (ECMA-262 text run by PCRE). Annotations such as `format`, `title` and `default` are not checked. For a keyword that constrains a value and that the check cannot do (`unevaluatedItems`, `$dynamicRef`, `$recursiveRef`, a `$ref` to another document, a `$ref` cycle, a pattern that PCRE cannot compile), the bridge calls `report()` with `CodeMode\Laravel\Bridge\SchemaNotChecked` once per tool and run, and the call goes on: the tool validates that part itself.

`Host::execute()` does the run path: `enabled`, the shared config, the tool list, the Markdown fence (the line offset goes into the error line), the source size, the runner, `RunInputs` from Carbon, the run, the events, `report()`, the hints and the envelope.

### Envelope

| Case | JSON |
|---|---|
| Success | `{"ok":true,"result":…,"logs":[…],"toolCalls":n}`, plus `"note":"The program returned no value. End it with return <answer>."` when the program returned no value (with hints on, the null-result hint takes its place when the program has a top-level `return`); with a value, plus `"note":"<hints>"` when a hint applies (a promise read without `await`, an argument key that the schema does not list, a null that no tool gave, a whole tool result) |
| Program error | `{"ok":false,"error":{"type","message","line"},"logs":[…],"toolCalls":n}`; `line` is null when the runner has none |
| Runner fault | `{"ok":false,"error":{"type":"unavailable","reason","message"},"toolCalls":n}` |
| Host fault | `{"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.<name>."},"toolCalls":n}`; when `tools()` throws before a call, the message is "The server failed while it listed the tools." |
| Stop (`RunAborted`) | `{"ok":false,"error":{"type":"aborted","message":"The run was stopped."},"toolCalls":n}` |

`result` is `RunResult::$json` as it is, never decoded and encoded again. The runner fault texts are in `CodeMode\Laravel\FaultText`. They have no path, URL, token or trace; the cause goes to `report()`.

### Hints

With `hints` true, hints follow the runner's message of a program error, each after one space. When the message does not end with `.`, `!` or `?`, a `.` ends it first. In this order:

- Unknown tool: `tools.<x> is not a tool. Similar tools: a, b, c.` with up to 3 names of this run. For a tool of the server outside the scope, when execute_tools is listed: `tools.<x> is not in code mode. Run <MCP name> with execute_tools, not in a program.`
- Unknown keys: `tools.<name> has no argument <k>. Its arguments are a, b, c.` JSON Schema allows keys that `properties` does not list, so the call ran, and the tool may have ignored the key. When the tool refused the call and its message names each unknown key, this hint is left out.
- Pending promise: `The program reads the result of tools.<x>() without await. Write await tools.<x>(...).`
- Shape: `The last tool result (tools.<name>) was an object with keys a, b.`, or for a nested read `In the last tool result (tools.get_order), customer was an object with keys id, name, email.`
- "Leave out an optional argument instead of passing null."
- "Write plain JavaScript, not TypeScript."
- On an unhandled rejection: the "result not returned" hint (below), or else "Await each tool call or add .catch() to it."
- Calls that ran: `These tool calls ran: a (1), b (3). Do not repeat calls that change data.` The second sentence comes only when a tool of the run is not read-only (`HostBridge::annotations()`, MCP `readOnlyHint`).

A run with no value gets one of two hints after the note. A source that defines one top-level function and never calls it gets "The program defines <name> but never calls it. End it with return await <name>();". A source that calls its own async function and drops the result gets "The program calls <name>() but does not return its result. Replace the last statement with return await <name>();" (for an async function expression that it calls at once: "The program calls an async function but does not return its result. Start the last statement with return."). The host does not call the function. A run that succeeded gets the pending-promise, unknown-key, null-result and whole-result hints in its note, in this order, after the note of a run with no value:

- Null result: `The result is null, but no tool result was null. Make sure that each field that the program reads exists. The last result of tools.<name> was an object with keys a, b.` It needs at least one call that ran. It comes when the result is null; when the result is an array or an object with null as an item or a value of its first level and no tool result holds null at any depth (first sentence: `The result holds null, but no tool result holds null.`); or when the program has `return` at bracket depth 0 and returned no value (first sentence: `The program returned undefined.`; this hint takes the place of the note). For a null result and for no value, there is no hint when a call returned null, or when a tool result holds null as an array item or under a key that the source names (`u.manager`, `u["manager"]`, `const { manager } = u`). It names the last result of each of the last 3 tools that ran. It does not come with the pending-promise hint. A program that returns null on purpose after a call also gets it.
- Whole result: `The result is the whole result of tools.<name> (<N> bytes). Return only the fields and numbers that the answer needs. Calculate counts and sums in the program.` (`The result holds ...` for an item or a value of the first level; `(2 results, <N> bytes)` for two copies from one tool). It comes when that value is equal to the value of a call that ran and its JSON has more than 2048 bytes (`Hints::WHOLE_RESULT_BYTES`). The result does not change.
 The unavailable, host and aborted rows get no hints. The message is cut to 4096 bytes on a UTF-8 character boundary, and a hint that does not fit in full is left out.

The hints come from a scan of the source, not a parser. The scan skips comments, strings, template literal text and regular expression literals, and it knows the bracket depth of each character:

- Never called: only a function at bracket depth 0 at the start of a statement counts. A function inside a call, an object or a block does not.
- Result not returned: the last statement is `<name>()`, `await <name>()` or `<name>()` with `.then`, `.catch` or `.finally` after it, at bracket depth 0; or `(async () => { ... })()`, also with `await`. The call of `<name>` has no arguments, and the statement is not the body of `if`, `else`, `while`, `for`, `with` or `do`. The source has no `return` at bracket depth 0. `<name>` is a top-level async function that occurs only in its declaration and in that call, and its own body returns a value that is not `undefined`, `void ...` or `console.<x>(...)`. Else there is no hint. On an unhandled rejection, the hint takes the place of the old hint only when each `tools.` and each `Promise`, at any depth, comes directly after `await`, and the source has no other `async` keyword. Else another promise can be the one that rejected, so the old hint stays.
- Unknown tool: only `tools.<name>` in code counts. A source that declares its own binding named `tools` gets no such hint.
- Unknown keys: only top-level keys, and only for a schema that lists its properties and has none of `additionalProperties`, `unevaluatedProperties`, `patternProperties`, `allOf`, `anyOf`, `oneOf`, `$ref`, `if`, `dependentSchemas` and `dependencies` (`SchemaCheck::unknownKeys()`).
- Pending promise: `const|let|var <name> = tools.<x>(` with no `await`, and then a read of `<name>` (`<name>.key`, `<name>[`, `of <name>`, `...<name>`, a value in an array or object literal that the program returns, or a key or item of a binding that holds such a literal). No hint when `<name>` is awaited, chained with `.then`, assigned again, declared twice, or passed to `Promise.all`, `allSettled`, `race` or `any`. A destructuring of the call always gets the hint. On an error it takes the place of the shape hint.
- Shape: only the last call before the error counts, and only when it returned a value. The key path comes from the message (`o.customer.map is not a function`) or from a chain in the source that ends with the key of `reading '<key>'`. The path is looked up in the result, also inside an object or the first item of an array, at most 3 levels down. When the first key is not there, the hint names the top-level keys. It names at most 20 keys, each cut to 40 bytes with `...`, and describes nested arrays to 3 levels. A `TypeError: tools.<name> is not a function` gets no shape hint.
- TypeScript: a `name: Type` counts only in the parameter list of a function, so object literals and ternaries do not count.

## Tests

```bash
composer install
vendor/bin/pest
```

The suite uses the real factory classes of the five runner packages (by path in `require-dev`). Real runs use the interpreter runner and the process runner; the process runner needs `bin/codemode-engine` of `codemode/runner-process`. No test starts workerd or a container, and no test calls Cloudflare: the tests of `codemode:install cloudflare` use a fake wrangler (`Process::fake()`) and a fake Worker (`tests/Fixtures/fake-worker.php`, a local HTTP server on a free high port). No test connects to port 8787.
