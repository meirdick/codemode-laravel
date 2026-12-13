<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use CodeMode\Laravel\Setup\Foreground;

/**
 * A Foreground that runs nothing. It keeps the command and the environment
 * of the last call and gives a fixed exit status.
 */
final class FakeForeground extends Foreground
{
    public int $calls = 0;

    /** @var list<string>|null */
    public ?array $command = null;

    /** @var array<string, string>|null */
    public ?array $env = null;

    public function __construct(private int $exitCode = 0)
    {
        parent::__construct(replace: false);
    }

    public function run(array $command, array $env): int
    {
        $this->calls++;
        $this->command = $command;
        $this->env = $env;

        return $this->exitCode;
    }
}
