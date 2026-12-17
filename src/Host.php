<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunAborted;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Laravel\Bridge\HostBridge;
use CodeMode\Laravel\Events\ProgramExecuted;
use CodeMode\Laravel\Events\RunnerFailed;
use CodeMode\RunError;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Source\SourceNormalizer;
use CodeMode\ToolDefinition;
use Illuminate\Contracts\Events\Dispatcher;
use LogicException;
use Throwable;
use WeakMap;

/**
 * The shared run path of execute_code (SPEC.md rules 14.8, 14.13 to 14.17,
 * 14.25 to 14.27, 14.31). A host package calls execute() with the code and
 * its bridge, and sends Answer::$text to the model.
 */
class Host
{
    /** The message for a code argument that is missing or is not a string (rule 14.25). */
    public const MISSING_CODE = 'The argument code is missing or is not a string. Put the JavaScript program in code.';

    /**
     * The tool-list faults that description() passed to report(), so that a
     * run on the same bridge does not report them a second time.
     *
     * @var WeakMap<Throwable, true>
     */
    private WeakMap $reported;

    public function __construct(
        protected RunnerManager $manager,
        protected Dispatcher $events,
    ) {
        $this->reported = new WeakMap;
    }

    /**
     * False when config('codemode.enabled') is false, 0, "0" or "false"
     * (rule 14.8).
     */
    public function enabled(): bool
    {
        return $this->manager->enabled();
    }

    /**
     * The execute_code description for the tools of the bridge (rules 14.28
     * to 14.30). With code mode off it is Description::OFF. Pass the bridge
     * of the run, so that the description and the run have the same tools.
     *
     * A Throwable from the tool list of the bridge does not leave this
     * method: it goes to report(), and the description lists no tools. The
     * bridge keeps the host fault, so a run on it gives the host row (rule
     * 14.25).
     *
     * @param  HostBridge|list<ToolDefinition>  $tools
     */
    public function description(HostBridge|array $tools, HostOptions $options = new HostOptions): string
    {
        if (! $this->enabled()) {
            return Description::OFF;
        }

        if ($tools instanceof HostBridge) {
            try {
                $tools = $tools->definitions();
            } catch (Throwable $e) {
                if (! isset($this->reported[$e])) {
                    $this->reported[$e] = true;
                    report($e);
                }
                $tools = [];
            }
        }

        try {
            $settings = $this->manager->settings();
        } catch (RunnerUnavailable) {
            // A bad config gives misconfigured at the run; the text uses the defaults.
            $settings = Settings::from(Config::DEFAULTS);
        }

        return (new Description($settings->limits, $settings->maxSourceBytes, $settings->descriptionBytes, $options, $this->maxSteps($settings), $this->memoryCap($settings)))->render($tools);
    }

    /**
     * Driver => the memory cap of each run that the runner enforces, when it
     * is fixed: V8 with --max-old-space-size=128 (local workerd) and the
     * platform cap of Cloudflare (rule 12.12).
     *
     * @var array<string, int>
     */
    public const FIXED_MEMORY_CAP = ['workerd' => 134_217_728, 'cloudflare' => 134_217_728];

    /**
     * The fixed memory cap of the runner in use, for the description (rules
     * 8.6, 14.28): the workerd and Cloudflare runners run each program with
     * 128 MB and cannot take another max_memory_bytes. Null for any other
     * driver: it enforces max_memory_bytes.
     */
    protected function memoryCap(Settings $settings): ?int
    {
        try {
            $block = $settings->block($settings->default);
        } catch (InvalidConfig) {
            return null;
        }

        return self::FIXED_MEMORY_CAP[$block['driver']] ?? null;
    }

    /**
     * The step limit of the runner in use, for the description (rule 14.28).
     * Only the interpreter runner has one: `max_steps` of its block, else
     * the default of the runner. Null for any other driver and for a block
     * that is not valid (the run gives misconfigured).
     */
    protected function maxSteps(Settings $settings): ?int
    {
        try {
            $block = $settings->block($settings->default);
        } catch (InvalidConfig) {
            return null;
        }

        if ($block['driver'] !== 'interpreter') {
            return null;
        }

        $steps = $block['max_steps'] ?? null;

        if ($steps === null) {
            return class_exists(Meter::class) ? Meter::DEFAULT_MAX_STEPS : null;
        }

        return is_int($steps) || (is_string($steps) && ctype_digit($steps)) ? (int) $steps : null;
    }

    /**
     * Run one program and give the answer for the model.
     *
     * This method maps every fault to a row of rule 14.25 and does not throw
     * it: a runner fault, a host fault (from tools(), invoke(),
     * needsApproval() or a value that is not JSON data), a RunAborted, a
     * Throwable from a factory or an extend closure (misconfigured), and any
     * other Throwable from run() (lost). A Throwable that the bridge threw
     * is a host fault, whatever its class. A Throwable from a ProgramExecuted
     * or RunnerFailed listener goes to report(); the answer stays.
     *
     * One bridge object serves one run. A bridge that has served a run is
     * refused with LogicException, the only exception of this method.
     *
     * A $code that is not a string (the model left out the argument or sent
     * another type) is the program error row of type syntax with line null.
     * No runner is called and no ProgramExecuted fires.
     *
     * @param  mixed  $code  the code argument of the execute_code call, as the model sent it
     * @param  string|null  $invocationId  laravel/ai: the agent invocation id
     * @param  string|null  $toolInvocationId  laravel/ai: the tool invocation id of execute_code
     *
     * @throws LogicException when the bridge has served a run
     */
    public function execute(mixed $code, HostBridge $bridge, HostOptions $options = new HostOptions, ?string $invocationId = null, ?string $toolInvocationId = null): Answer
    {
        if (! $this->enabled()) {
            return new Answer(Description::OFF, true, Answer::OFF);
        }

        $bridge->begin();

        if (! is_string($code)) {
            $result = RunResult::failure(new RunError(ErrorType::Syntax, self::MISSING_CODE), Inputs::now()->resolve());

            return new Answer(Envelope::programError(ErrorType::Syntax->value, self::MISSING_CODE, null, [], 0), true, Answer::PROGRAM_ERROR, $result);
        }

        $runner = $this->manager->defaultName();

        try {
            $settings = $this->manager->settings();
            $runner = $settings->default;
        } catch (RunnerUnavailable $e) {
            return $this->unavailable($runner, $e, $options, 0);
        }

        try {
            $bridge->definitions();
        } catch (Throwable) {
            return $this->hostFault($bridge);
        }

        $normalized = (new SourceNormalizer)->normalize($code);
        $source = $normalized->source;
        $inputs = Inputs::now();

        if (strlen($source) > $settings->maxSourceBytes) {
            $result = RunResult::failure(
                new RunError(ErrorType::Limit, 'Source limit exceeded: the program has '.strlen($source)." bytes; a program can have at most {$settings->maxSourceBytes} bytes."),
                $inputs->resolve(),
            );

            return $this->finish($runner, $source, $result, $bridge, $settings, $options, $invocationId, $toolInvocationId);
        }

        try {
            $codeRunner = $this->manager->runner($runner);
        } catch (RunnerUnavailable $e) {
            return $this->unavailable($runner, $e, $options, 0);
        }

        $bridge->useNullAsAbsent($settings->nullAsAbsent);

        try {
            $result = $codeRunner->run($source, $bridge, $settings->limits, $inputs);
        } catch (Throwable $e) {
            // The bridge record wins: a Throwable that the bridge threw is a host fault, whatever its class.
            if ($bridge->fault() !== null) {
                return $this->hostFault($bridge);
            }

            if ($e instanceof RunAborted) {
                return $this->aborted($e, $bridge);
            }

            if (! $e instanceof RunnerUnavailable) {
                $e = new RunnerUnavailable($runner, RunnerFault::Lost, 'run() threw '.$e::class.', which is not a fault of rule 4.8: '.$e->getMessage(), count($bridge->calls()), $e);
            }

            return $this->unavailable($runner, $e, $options, $e->toolCalls);
        }

        // A runner must throw these from run() (rule 4.8). If it returned a result, the bridge record wins.
        if ($bridge->fault() !== null) {
            return $this->hostFault($bridge);
        }

        if ($bridge->aborted() !== null) {
            return $this->aborted($bridge->aborted(), $bridge);
        }

        if ($result->error !== null && $normalized->lineOffset !== 0 && $result->error->line !== null) {
            $result = new RunResult(false, null, $result->error->withLineOffset($normalized->lineOffset), $result->inputs, false, $result->logs, $result->toolCalls, $result->durationMs, $result->stats);
        }

        return $this->finish($runner, $source, $result, $bridge, $settings, $options, $invocationId, $toolInvocationId);
    }

    /**
     * Run a program the app kept. $input is the record the program reads as
     * `input`. The return is the RunResult: no envelope and no hint.
     *
     * A value that is not JSON data throws InvalidArgumentException.
     * A runner fault throws RunnerUnavailable. A program error is a failed RunResult.
     *
     * @throws LogicException when code mode is off, or the bridge has served a run
     */
    public function run(string $source, HostBridge $bridge, mixed $input = null, ?\CodeMode\Limits $limits = null): RunResult
    {
        if (! $this->enabled()) {
            throw new LogicException('Code mode is off.');
        }

        $bridge->begin();
        $normalized = (new SourceNormalizer)->normalize($source);
        $source = $normalized->source;
        $settings = $this->manager->settings();
        $runner = $settings->default;
        $inputs = Inputs::now();

        if (strlen($source) > $settings->maxSourceBytes) {
            return RunResult::failure(
                new RunError(ErrorType::Limit, 'Source limit exceeded: the program has '.strlen($source)." bytes; a program can have at most {$settings->maxSourceBytes} bytes."),
                $inputs->resolve(),
            );
        }

        $codeRunner = $this->manager->runner($runner);
        $bridge->useNullAsAbsent($settings->nullAsAbsent);
        $result = $codeRunner->run($source, $bridge, $limits ?? $settings->limits, $inputs, $input);

        if ($bridge->fault() !== null) {
            throw $bridge->fault();
        }
        if ($bridge->aborted() !== null) {
            throw $bridge->aborted();
        }

        $this->fire(new ProgramExecuted($runner, $source, $result, $bridge->toolNames(), $bridge->droppedNulls(), null, null));

        return $result;
    }

    /**
     * Faults of a program before it is saved. An empty list means the source
     * parses, the profile accepts it, and every written tools.<name> is on
     * the bridge. This does not call a tool and does not run the program.
     *
     * @return list<string>
     */
    public function check(string $source, HostBridge $bridge): array
    {
        return ProgramCheck::faults($source, array_map(fn (ToolDefinition $tool): string => $tool->name, $bridge->definitions()));
    }

    protected function finish(string $runner, string $source, RunResult $result, HostBridge $bridge, Settings $settings, HostOptions $options, ?string $invocationId, ?string $toolInvocationId): Answer
    {
        $this->fire(new ProgramExecuted($runner, $source, $result, $bridge->toolNames(), $bridge->droppedNulls(), $invocationId, $toolInvocationId));

        if ($result->ok) {
            [$hint, $replaceNote] = $settings->hints ? $this->successNote($source, $result, $bridge) : [null, false];

            return new Answer(Envelope::success($result, $hint, $replaceNote), false, Answer::OK, $result);
        }

        /** @var RunError $error */
        $error = $result->error;
        $message = $error->message;

        if ($settings->hints) {
            $names = array_map(fn (ToolDefinition $tool): string => $tool->name, $bridge->definitions());

            // Rule 14.27: the message is cut as in rule 7.8, a sentence ends
            // before the first hint, and a hint that does not fit in full is
            // left out.
            $message = Hints::join($message, Hints::forError($error, $source, $names, $bridge->calls(), $options->executeToolsListed ? $this->otherTools($bridge) : [], $bridge->changesData()));
        }

        return new Answer(
            Envelope::programError($error->type->value, $message, $error->line, $result->logs, $result->toolCalls),
            true,
            Answer::PROGRAM_ERROR,
            $result,
        );
    }

    /**
     * The hints of a run that succeeded, as one text for the note (rule
     * 14.27): the "never called" or "result not returned" hint of a run
     * with no value, then Hints::forSuccess() with the result (the
     * null-result and whole-result hints). The note stays within 4096
     * bytes; a hint that does not fit in full is left out. The text is null
     * when no hint applies. The flag is true when the hints take the place
     * of the note of a run with no value: the program has a top-level
     * return that gave undefined, and the null-result hint, which then
     * starts with Hints::RETURNED_UNDEFINED, fits.
     *
     * @return array{?string, bool}
     */
    protected function successNote(string $source, RunResult $result, HostBridge $bridge): array
    {
        $hints = [];

        if ($result->noValue && ($hint = Hints::forNoValue($source)) !== null) {
            $hints[] = $hint;
        }

        array_push($hints, ...Hints::forSuccess($source, $bridge->calls(), $result));

        // On a run with no value the null-result hint is the last hint.
        $last = $hints === [] ? '' : $hints[count($hints) - 1];

        if ($result->noValue && str_starts_with($last, Hints::RETURNED_UNDEFINED)) {
            $note = ltrim(Hints::join('', $hints));

            if (str_ends_with($note, $last)) {
                return [$note, true];
            }
        }

        $base = $result->noValue ? Envelope::NO_VALUE_NOTE : '';
        $note = Hints::join($base, $hints);

        return [$note === $base ? null : ltrim(substr($note, strlen($base))), false];
    }

    /**
     * The tools of the server outside the scope (HostBridge::otherTools()).
     * A Throwable goes to report(), and the hint uses no such tool.
     *
     * @return array<string, string>
     */
    protected function otherTools(HostBridge $bridge): array
    {
        try {
            return $bridge->otherTools();
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    protected function unavailable(string $runner, RunnerUnavailable $e, HostOptions $options, int $toolCalls): Answer
    {
        report($e);

        $this->fire(new RunnerFailed($runner, $e->reason));

        return new Answer(Envelope::unavailable($e->reason, $options->executeToolsListed, $toolCalls), true, Answer::UNAVAILABLE, fault: $e->reason, exception: $e);
    }

    protected function hostFault(HostBridge $bridge): Answer
    {
        $fault = $bridge->fault();

        // description() already reported a fault of the tool list of this bridge.
        if (! isset($this->reported[$fault])) {
            $this->reported[$fault] = true;
            report($fault);
        }

        return new Answer(Envelope::host($bridge->faultTool(), count($bridge->calls())), true, Answer::HOST, exception: $fault);
    }

    /**
     * Fire an event. A Throwable from a listener goes to report() and does
     * not change the answer.
     */
    protected function fire(object $event): void
    {
        try {
            $this->events->dispatch($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function aborted(RunAborted $e, HostBridge $bridge): Answer
    {
        return new Answer(Envelope::aborted(count($bridge->calls())), true, Answer::ABORTED, exception: $e);
    }
}
