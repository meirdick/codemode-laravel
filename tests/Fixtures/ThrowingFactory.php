<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\RunnerFactory;
use RuntimeException;

/**
 * A factory whose make() throws an exception that is not InvalidArgumentException.
 */
final class ThrowingFactory implements RunnerFactory
{
    public function make(array $config): CodeRunner
    {
        throw new RuntimeException('cannot open /home/app/.secrets token=sk-live-123');
    }
}
