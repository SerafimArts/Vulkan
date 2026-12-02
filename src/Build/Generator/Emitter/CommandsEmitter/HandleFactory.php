<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Build\Generator\Emitter\CommandsEmitter;

use Nette\PhpGenerator\PhpNamespace;
use Serafim\Vulkan\Build\Generator\Analysis\CommandPlan;
use Serafim\Vulkan\Build\Generator\Analysis\ParameterPlan;
use Serafim\Vulkan\Build\Generator\Analysis\ParameterRole;
use Serafim\Vulkan\Build\Generator\Analysis\TypeKind;
use Serafim\Vulkan\Build\Generator\Emitter\Code;
use Serafim\Vulkan\Build\Generator\Emitter\Imports;
use Serafim\Vulkan\Build\Generator\Emitter\Locations;
use Serafim\Vulkan\Build\Generator\Exception\UnsupportedDeclarationException;
use Serafim\Vulkan\Build\Generator\Quirks;
use Serafim\Vulkan\Build\Generator\Registry\CommandDefinition;
use Serafim\Vulkan\Build\Generator\Registry\Registry;

/**
 * Creates the handle of a command that creates handles. The handle destroys
 * the native object, a handle that Vulkan owns is not destroyed. A handle
 * allocated from a pool belongs to the pool and is freed when the pool
 * allows it.
 *
 * @internal this is an internal library class, please do not use it in your code
 * @psalm-internal Serafim\Vulkan\Build
 */
final readonly class HandleFactory
{
    public function __construct(
        private Registry $registry,
        private Calls $calls,
    ) {}

    /**
     * Returns the lines that prepare the closures of a handle and the
     * expression that creates the handle.
     *
     * @param string $native the expression of the native handle
     * @param non-empty-string|null $type C type of the handle when it is not
     *        the type of the output
     *
     * @return array{list<string>, string}
     * @throws UnsupportedDeclarationException in case of the destroyed handle
     *         needs an argument the command does not have
     */
    public function create(
        PhpNamespace $namespace,
        CommandPlan $plan,
        ParameterPlan $output,
        string $class,
        ?ParameterPlan $parent,
        string $native,
        ?string $type = null,
    ): array {
        $type ??= $output->field->type;
        $pool = $this->findPool($plan, $type);
        $destroy = $this->registry->findReleaseCommand($type);
        $owner = $this->calls->createParentExpression($parent);

        if ($pool !== null) {
            $destroy = $this->registry->findFreeCommand($type);
            $owner = $pool[1];
        }

        [$lines, $references] = $this->createReferences($plan);
        $release = null;

        if ($destroy !== null) {
            [$prepare, $release] = $this->createRelease($namespace, $plan, $parent, $destroy, $type, $pool);

            $lines = [...$lines, ...$prepare];
        }

        [$prepare, $settle] = $this->createSettle($type, $parent);
        $lines = [...$lines, ...$prepare];

        if ($lines !== [] && $lines[\array_key_last($lines)] !== '') {
            $lines[] = '';
        }

        $arguments = ['$this', $native, $owner, $release ?? 'null', $references ?? '[]', $settle ?? 'null'];

        // The last arguments that are the defaults of the constructor are left out.
        $arguments = \preg_replace('/(, (null|\[\]))+$/', '', \implode(', ', $arguments));

        return [$lines, 'new ' . $class . '(' . $arguments . ')'];
    }

    /**
     * Returns the lines that prepare the closure that destroys the native
     * object and the expression of the closure.
     *
     * @param non-empty-string $type C type of the handle
     * @param array{string, string}|null $pool the name and the
     *        expression of the pool of the handle
     *
     * @return array{list<string>, string}
     * @throws UnsupportedDeclarationException in case of the destroyed handle
     *         needs an argument the command does not have
     */
    private function createRelease(
        PhpNamespace $namespace,
        CommandPlan $plan,
        ?ParameterPlan $parent,
        CommandDefinition $destroy,
        string $type,
        ?array $pool,
    ): array {
        $lines = [];
        $uses = [];
        $arguments = [];
        $body = [];
        $length = null;

        if ($parent !== null) {
            $lines[] = '$destroy = $this->vkGetInstanceProc(' . \var_export($destroy->name, true) . ', $'
                . $parent->name . ');';
            $uses[] = '$destroy';
        } else {
            $body[] = '$destroy = $this->vkGetInstanceProc(' . \var_export($destroy->name, true) . ', $handle);';
        }

        foreach ($destroy->parameters as $parameter) {
            if ($parameter->type === $type) {
                $length = $parameter->length;
            }
        }

        foreach ($destroy->parameters as $parameter) {
            if ($parameter->type === $type && $parameter->length === null && $parameter->pointerDepth === 0) {
                $arguments[] = '$handle->pointer';

                continue;
            }

            if ($parameter->type === $type) {
                $arguments[] = '\FFI::addr($handle->pointer)';

                continue;
            }

            if ($parameter->name === $length) {
                $arguments[] = '1';

                continue;
            }

            if ($parameter->type === Quirks::ALLOCATOR_TYPE) {
                $arguments[] = 'null';

                continue;
            }

            $owner = $this->findOwner($plan, $parameter->type);

            if ($owner === null) {
                throw UnsupportedDeclarationException::becauseDeclarationIsNotSupported(
                    $destroy->name,
                    'the parameter ' . $parameter->name . ' is not available to the destroyed handle',
                );
            }

            $lines[] = '$' . $owner[0] . 'Pointer = ' . $owner[1] . '->pointer;';
            $uses[] = '$' . $owner[0] . 'Pointer';
            $arguments[] = '$' . $owner[0] . 'Pointer';
        }

        $use = '';

        if ($uses !== []) {
            $use = ' use (' . \implode(', ', $uses) . ')';
        }

        $body[] = '$destroy(' . \implode(', ', $arguments) . ');';
        $closure = Code::block('function (Handle $handle)' . $use . ': void {', $body);
        $condition = Quirks::findFreeCondition($type);

        if ($condition === null || $pool === null) {
            return [$lines, \implode("\n", $closure)];
        }

        $closure[0] = '$release = ' . $closure[0];
        $closure[\count($closure) - 1] .= ';';

        $struct = Imports::import($namespace, Locations::STRUCT_NAMESPACE, $condition[0]);
        $bits = Imports::import($namespace, Locations::ENUM_NAMESPACE, $condition[2]);
        $flags = '(' . $pool[1] . '->findReference(' . $struct . '::class)->' . $condition[1] . ' ?? 0)';

        return [
            [
                ...$lines,
                '',
                '$release = null;',
                '',
                ...Code::block('if ((' . $flags . ' & ' . $bits . '::' . $condition[3] . ') !== 0) {', $closure),
            ],
            '$release',
        ];
    }

    /**
     * Returns the lines that prepare the closure that waits until Vulkan
     * does not use the objects created from the handle and the expression of
     * the closure, {@see null} if there is nothing to wait for.
     *
     * @return array{list<string>, string|null}
     * @throws UnsupportedDeclarationException in case of the command that
     *         waits cannot be found
     */
    private function createSettle(string $type, ?ParameterPlan $parent): array
    {
        $command = Quirks::findSettling($type);

        if ($command === null) {
            return [[], null];
        }

        if ($parent === null) {
            throw UnsupportedDeclarationException::becauseDeclarationIsNotSupported(
                $command,
                'the handle ' . $type . ' is created from no handle',
            );
        }

        return [
            ['$settle = $this->vkGetInstanceProc(' . \var_export($command, true) . ', $' . $parent->name . ');'],
            \implode("\n", Code::block('function (Handle $handle) use ($settle): void {', [
                '$settle($handle->pointer);',
            ])),
        ];
    }

    /**
     * Returns the name and the expression of the pool the handle is allocated
     * from, {@see null} if the handle is not allocated from a pool.
     *
     * @return array{non-empty-string, string}|null
     */
    private function findPool(CommandPlan $plan, string $type): ?array
    {
        $isPooled = $this->registry->findReleaseCommand($type) === null
            && $this->registry->findFreeCommand($type) !== null;

        $pool = $this->registry->findHandle($type)?->parent;

        if (!$isPooled || $pool === null) {
            return null;
        }

        return $this->findMember($plan, $pool);
    }

    /**
     * Returns the name and the expression of the handle of the type that the
     * command is given: an argument or a member of a structure.
     *
     * @return array{string, string}|null
     */
    private function findOwner(CommandPlan $plan, string $type): ?array
    {
        $parameter = $this->calls->findHandleParameter($plan, $type);

        if ($parameter !== null) {
            return [$parameter->name, '$' . $parameter->name];
        }

        return $this->findMember($plan, $type);
    }

    /**
     * Returns the name and the expression of the member with the handle of
     * the type in a structure the command is given.
     *
     * @return array{non-empty-string, string}|null
     */
    private function findMember(CommandPlan $plan, string $type): ?array
    {
        foreach ($plan->parameters as $parameter) {
            if ($parameter->role !== ParameterRole::INPUT_STRUCTURE || $parameter->field->isOptional) {
                continue;
            }

            foreach ($this->registry->findStruct($parameter->field->type)->members ?? [] as $member) {
                if ($member->type === $type && $member->pointerDepth === 0 && !$member->isOptional) {
                    return [$member->name, '$' . $parameter->name . '->' . $member->name];
                }
            }
        }

        return null;
    }

    /**
     * Returns the lines that prepare the objects the created handle refers to
     * and the list of them: the structures and the arrays the user has given
     * to the command, without the members the native object does not refer
     * to.
     *
     * @return array{list<string>, string|null}
     * @throws UnsupportedDeclarationException in case of the structure may be
     *         omitted
     */
    private function createReferences(CommandPlan $plan): array
    {
        $lines = [];
        $variables = [];

        foreach ($plan->parameters as $parameter) {
            $isArray = $parameter->role === ParameterRole::INPUT_ARRAY && $parameter->kind === TypeKind::STRUCTURE;

            if ($parameter->role !== ParameterRole::INPUT_STRUCTURE && !$isArray) {
                continue;
            }

            $members = Quirks::getUnretainedMembers($parameter->field->type);

            if ($members === []) {
                $variables[] = '$' . $parameter->name;

                continue;
            }

            if ($parameter->field->isOptional) {
                throw UnsupportedDeclarationException::becauseDeclarationIsNotSupported(
                    $plan->command->name,
                    'the parameter ' . $parameter->name . ' with the members that are not retained is optional',
                );
            }

            $source = '$' . $parameter->name;
            $retained = '$retained' . \ucfirst($parameter->name);
            $variables[] = $retained;

            if (!$isArray) {
                $lines = [...$lines, ...$this->createCopyLines($source, $retained, $members), ''];

                continue;
            }

            $lines = [...$lines, $retained . ' = [];', '', ...Code::block('foreach (' . $source . ' as $structure) {', [
                ...$this->createCopyLines('$structure', '$copy', $members),
                '',
                $retained . '[] = $copy;',
            ]), ''];
        }

        if ($variables === []) {
            return [$lines, null];
        }

        return [$lines, '[' . \implode(', ', $variables) . ']'];
    }

    /**
     * Returns the lines that copy a structure without the members the native
     * object does not refer to.
     *
     * @param list<non-empty-string> $members
     *
     * @return list<string>
     */
    private function createCopyLines(string $source, string $copy, array $members): array
    {
        $lines = [$copy . ' = clone ' . $source . ';'];

        foreach ($members as $member) {
            $lines[] = $copy . '->' . $member . ' = null;';
        }

        return $lines;
    }
}
