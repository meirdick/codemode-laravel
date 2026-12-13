<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

final class NotAFactory
{
    public function make(array $config): object
    {
        return new \stdClass;
    }
}
