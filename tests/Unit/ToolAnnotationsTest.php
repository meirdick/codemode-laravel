<?php

declare(strict_types=1);

use CodeMode\Laravel\ToolAnnotations;

/*
 * Q7: the MCP annotations of execute_code from the annotations of the tools
 * in scope (SPEC.md rule 14.36a). An absent hint has its MCP default:
 * readOnlyHint false, destructiveHint true, idempotentHint false,
 * openWorldHint true.
 */

it('is read-only when every tool in scope is read-only', function () {
    expect(ToolAnnotations::forProgram([['readOnlyHint' => true], ['readOnlyHint' => true, 'openWorldHint' => false]]))
        ->toBe(['readOnlyHint' => true, 'openWorldHint' => true]);
});

it('is closed-world only when every tool in scope says openWorldHint false', function () {
    expect(ToolAnnotations::forProgram([['readOnlyHint' => true, 'openWorldHint' => false]]))
        ->toBe(['readOnlyHint' => true, 'openWorldHint' => false])
        ->and(ToolAnnotations::forProgram([['openWorldHint' => false], []]))
        ->toBe(['openWorldHint' => true]);
});

it('is not destructive only when every tool that can change data says destructiveHint false', function () {
    expect(ToolAnnotations::forProgram([['readOnlyHint' => true], ['readOnlyHint' => false, 'destructiveHint' => false]]))
        ->toBe(['destructiveHint' => false, 'openWorldHint' => true])
        ->and(ToolAnnotations::forProgram([['readOnlyHint' => true], ['destructiveHint' => false], []]))
        ->toBe(['openWorldHint' => true]);
});

it('never claims idempotent: a program may call a tool many times with other arguments', function () {
    expect(ToolAnnotations::forProgram([['idempotentHint' => true, 'destructiveHint' => false]]))
        ->toBe(['destructiveHint' => false, 'openWorldHint' => true]);
});

it('treats an empty scope as read-only and closed-world', function () {
    expect(ToolAnnotations::forProgram([]))->toBe(['readOnlyHint' => true, 'openWorldHint' => false]);
});
