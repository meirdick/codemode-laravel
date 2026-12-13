<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\RunnerFault;
use CodeMode\RunResult;

/**
 * The JSON that the model gets from execute_code (SPEC.md rule 14.25). Both
 * host packages send the same text: laravel/mcp as text with isError on
 * failure, laravel/ai as the tool result text.
 *
 * `result` is RunResult::$json inserted as it is. It is never decoded and
 * encoded again, because PHP would change `/`, non-ASCII text, 1.0 and big
 * integers.
 */
final class Envelope
{
    /** The note of a run that returned no value. Part of the envelope, not a hint. */
    public const NO_VALUE_NOTE = 'The program returned no value. End it with return <answer>.';

    public const ABORTED_MESSAGE = 'The run was stopped.';

    /** The host fault message when the bridge cannot list its tools. */
    public const HOST_TOOLS_MESSAGE = 'The server failed while it listed the tools.';

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private function __construct() {}

    /**
     * {"ok":true,"result":…,"logs":[…],"toolCalls":n}, plus "note" when the
     * program returned no value or when a hint applies.
     *
     * @param  string|null  $hint  the hints of rule 14.27: after the note of a run with no value, else the note itself
     * @param  bool  $replaceNote  the hint takes the place of the note of a run with no value (the "null result" hint after a top-level return)
     */
    public static function success(RunResult $result, ?string $hint = null, bool $replaceNote = false): string
    {
        $text = '{"ok":true,"result":'.$result->json
            .',"logs":'.self::encode($result->logs)
            .',"toolCalls":'.$result->toolCalls;

        if ($result->noValue && ! ($replaceNote && $hint !== null)) {
            $text .= ',"note":'.self::encode(self::NO_VALUE_NOTE.($hint === null ? '' : ' '.$hint));
        } elseif ($hint !== null) {
            $text .= ',"note":'.self::encode($hint);
        }

        return $text.'}';
    }

    /**
     * {"ok":false,"error":{"type","message","line"},"logs":[…],"toolCalls":n}
     *
     * @param  list<string>  $logs
     */
    public static function programError(string $type, string $message, ?int $line, array $logs, int $toolCalls): string
    {
        return '{"ok":false,"error":'.self::encode(['type' => $type, 'message' => $message, 'line' => $line])
            .',"logs":'.self::encode($logs)
            .',"toolCalls":'.$toolCalls.'}';
    }

    /**
     * {"ok":false,"error":{"type":"unavailable","reason","message"},"toolCalls":n}
     */
    public static function unavailable(RunnerFault $reason, bool $executeToolsListed, int $toolCalls): string
    {
        return '{"ok":false,"error":'.self::encode([
            'type' => 'unavailable',
            'reason' => $reason->value,
            'message' => FaultText::for($reason, $executeToolsListed),
        ]).',"toolCalls":'.$toolCalls.'}';
    }

    /**
     * {"ok":false,"error":{"type":"host","message":"The server failed while it ran tools.<name>."},"toolCalls":n}
     *
     * With no tool (the bridge's tools() threw before a call), the message
     * is HOST_TOOLS_MESSAGE.
     */
    public static function host(?string $tool, int $toolCalls): string
    {
        return '{"ok":false,"error":'.self::encode([
            'type' => 'host',
            'message' => $tool === null ? self::HOST_TOOLS_MESSAGE : "The server failed while it ran tools.{$tool}.",
        ]).',"toolCalls":'.$toolCalls.'}';
    }

    /**
     * {"ok":false,"error":{"type":"aborted","message":"The run was stopped."},"toolCalls":n}
     */
    public static function aborted(int $toolCalls): string
    {
        return '{"ok":false,"error":'.self::encode([
            'type' => 'aborted',
            'message' => self::ABORTED_MESSAGE,
        ]).',"toolCalls":'.$toolCalls.'}';
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS);
    }
}
