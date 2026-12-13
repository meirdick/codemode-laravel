<?php

declare(strict_types=1);

namespace CodeMode\Laravel\Tests\Fixtures;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;

/**
 * A PackageManifest with a fixed manifest: Composer name => extra.laravel.
 * It applies dont-discover as PackageManifest::build() does.
 */
final class FakeManifest extends PackageManifest
{
    public int $providerCalls = 0;

    /**
     * @param  array<string, array<string, mixed>>  $packages
     * @param  list<string>  $dontDiscover
     */
    public function __construct(private array $packages, private array $dontDiscover = [])
    {
        parent::__construct(new Filesystem, sys_get_temp_dir(), sys_get_temp_dir().'/codemode-fake-manifest.php');
    }

    public function providers()
    {
        $this->providerCalls++;

        return parent::providers();
    }

    protected function getManifest()
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        $ignoreAll = in_array('*', $this->dontDiscover, true);

        return $this->manifest = array_filter(
            $this->packages,
            fn (array $extra, string $package): bool => ! $ignoreAll && ! in_array($package, $this->dontDiscover, true) && $extra !== [],
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
