<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Drivers;

/**
 * One runner driver: its name, the Composer package that declares it and
 * its RunnerFactory class.
 */
final readonly class Driver
{
    public const FIXED = 'fixed';

    public const MANIFEST = 'manifest';

    public const EXTENDED = 'extend';

    /**
     * @param  string  $source  fixed (rule 14.10), manifest (rule 14.9) or extend (Runner::extend())
     * @param  string|null  $setupScript  the vendor/bin script of the runner package (rule 15.5)
     */
    public function __construct(
        public string $name,
        public ?string $package,
        public ?string $factory,
        public string $source,
        public bool $installed,
        public ?string $setupScript = null,
    ) {}
}
