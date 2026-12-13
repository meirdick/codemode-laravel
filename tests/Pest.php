<?php

declare(strict_types=1);

use CodeMode\Laravel\Tests\TestCase;

// No test child may leave a core: a core can hold tool results (packages/codemode/README.md).
CodeMode\NoCoreDump::apply();

pest()->extend(TestCase::class)->in('Unit', 'Feature');

require __DIR__.'/Setup.php';
