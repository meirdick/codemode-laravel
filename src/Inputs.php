<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\RunInputs;
use Illuminate\Support\Carbon;

/**
 * The program clock and seed of one run (SPEC.md rule 14.13).
 */
final class Inputs
{
    /** The seed while the Carbon clock is frozen or moved in a test. */
    public const TEST_SEED = 1;

    private function __construct() {}

    /**
     * RunInputs(nowMs: Carbon::now() in milliseconds, seed: null). When
     * Carbon::hasTestNow() is true (freezeTime, travelTo), the seed is 1.
     */
    public static function now(): RunInputs
    {
        return new RunInputs(
            nowMs: Carbon::now()->getTimestampMs(),
            seed: Carbon::hasTestNow() ? self::TEST_SEED : null,
        );
    }
}
