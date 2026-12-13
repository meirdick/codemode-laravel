<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\RunnerFactory;
use InvalidArgumentException;

/**
 * A third-party factory, as a runner package declares it in extra.laravel.codemode-runners.
 */
final class ThirdPartyFactory implements RunnerFactory
{
    /** @var list<array<string, mixed>> */
    public static array $configs = [];

    public function make(array $config): CodeRunner
    {
        self::$configs[] = $config;

        $unknown = array_diff(array_keys($config), ['driver', 'start_timeout_ms', 'socket']);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown key: '.implode(', ', $unknown));
        }

        return new StaticRunner('"third party"');
    }
}
