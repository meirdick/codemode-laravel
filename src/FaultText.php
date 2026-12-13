<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\RunnerFault;

/**
 * The text that the model sees for a runner fault (SPEC.md rule 14.26).
 * It has no path, URL, token or trace. The runner's own message is for the
 * log only.
 */
final class FaultText
{
    public const TEXTS = [
        'not_installed' => 'The code runner is not installed on this server.',
        'misconfigured' => 'The code runner is not set up correctly on this server.',
        'unreachable' => 'The code runner cannot be reached.',
        'auth' => "The code runner refused this server's credentials.",
        'capacity' => 'The code runner is over capacity. Try again later.',
        'lost' => 'The code runner stopped during the program.',
    ];

    /** Added when execute_tools is listed beside execute_code. */
    public const EXECUTE_TOOLS = ' Use execute_tools.';

    private function __construct() {}

    public static function for(RunnerFault $reason, bool $executeToolsListed = false): string
    {
        return self::TEXTS[$reason->value].($executeToolsListed ? self::EXECUTE_TOOLS : '');
    }
}
