<?php

declare(strict_types=1);

// The tests read the package config with its defaults. A CODEMODE_* value from the shell
// (for example after `source runner.env`) must not reach them.
foreach (array_keys($_SERVER + $_ENV + getenv()) as $name) {
    if (is_string($name) && str_starts_with($name, 'CODEMODE_')) {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
}

require __DIR__.'/../vendor/autoload.php';
