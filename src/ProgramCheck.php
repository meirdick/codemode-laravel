<?php

declare(strict_types=1);

namespace CodeMode\Laravel;

use CodeMode\Interpreter\Parser\ProfileCheck;
use CodeMode\Interpreter\Parser\SourceParser;
use CodeMode\Interpreter\Runtime\Meter;
use CodeMode\Interpreter\Runtime\ProgramFault;
use CodeMode\Interpreter\Runtime\RegExpTranslator;
use CodeMode\Limits;
use CodeMode\Source\SourceNormalizer;
use Peast\Syntax\Node\CallExpression;
use Peast\Syntax\Node\Identifier;
use Peast\Syntax\Node\MemberExpression;
use Peast\Syntax\Node\Node;
use Peast\Traverser;

/**
 * The check of a program before it is saved. It does not call a tool.
 * A name built at run time (tools[name]()) is not on the list.
 */
final class ProgramCheck
{
    /**
     * @param  list<string>  $toolNames
     * @return list<string>
     */
    public static function faults(string $source, array $toolNames): array
    {
        $source = (new SourceNormalizer)->normalize($source)->source;
        $meter = new Meter(new Limits(timeoutMs: 10_000, maxToolCalls: 1, maxOutputBytes: 1_048_576, maxMemoryBytes: 67_108_864));

        try {
            $program = (new SourceParser)->parse($source, $meter);
            (new ProfileCheck(new RegExpTranslator))->check($program->function);
        } catch (ProgramFault $fault) {
            return [$fault->getMessage()];
        }

        $allowed = array_fill_keys($toolNames, true);
        $missing = [];
        $traverser = new Traverser;
        $traverser->addFunction(function (Node $node) use ($allowed, &$missing): void {
            if (! $node instanceof CallExpression) {
                return;
            }
            $callee = $node->getCallee();
            if (! $callee instanceof MemberExpression || $callee->getComputed()) {
                return;
            }
            $object = $callee->getObject();
            $property = $callee->getProperty();
            if (! $object instanceof Identifier || $object->getName() !== 'tools' || ! $property instanceof Identifier) {
                return;
            }
            $name = $property->getName();
            if (! isset($allowed[$name])) {
                $missing[$name] = true;
            }
        });
        $traverser->traverse($program->function);

        $faults = [];
        foreach (array_keys($missing) as $name) {
            $faults[] = "{$name} is not a tool of this bridge.";
        }

        return $faults;
    }
}
