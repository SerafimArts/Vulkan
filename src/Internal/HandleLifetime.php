<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Internal;

use Serafim\Vulkan\Handle\Handle;
use Serafim\Vulkan\Struct\InputStructureInterface;

/**
 * What a handle shares with the objects created from it and with the handles
 * that refer to it: they are destroyed together, the handle is the last.
 *
 * @internal this is an internal library class, please do not use it in your code
 * @psalm-internal Serafim\Vulkan
 */
final class HandleLifetime
{
    /**
     * Whether the native object is destroyed already.
     */
    public bool $isReleased = false;

    /**
     * Whether the handle is being destroyed.
     */
    public bool $isReleasing = false;

    /**
     * The handles created from the handle that are alive, in the order of
     * the creation.
     *
     * @var \WeakMap<Handle, true>
     */
    public \WeakMap $children;

    /**
     * The handles that refer to the handle and are alive.
     *
     * @var \WeakMap<Handle, true>
     */
    public \WeakMap $followers;

    /**
     * What the native object refers to: it has to be alive as long as the
     * native object is.
     *
     * @var list<mixed>
     */
    public array $references = [];

    public function __construct()
    {
        $this->children = new \WeakMap();
        $this->followers = new \WeakMap();
    }

    /**
     * Returns the handles of the value: the value itself, the members of a
     * structure and the elements of an array, at any depth.
     *
     * @return list<Handle>
     */
    public static function findHandles(mixed $value): array
    {
        if ($value instanceof Handle) {
            return [$value];
        }

        if ($value instanceof InputStructureInterface) {
            $value = \get_object_vars($value);
        }

        if (!\is_array($value)) {
            return [];
        }

        return \array_merge(...\array_values(\array_map(self::findHandles(...), $value)));
    }
}
