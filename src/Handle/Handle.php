<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Handle;

use FFI\CData;
use Serafim\Vulkan\Internal\HandleLifetime;
use Serafim\Vulkan\VulkanBase;

/**
 * Object of Vulkan that is identified by a handle. Vulkan owns it, the
 * wrapper destroys it together with itself and keeps the parent it was
 * created from alive until then. The handles it refers to (the surface of a
 * swapchain, the image of a view) are alive as long as it is.
 */
abstract readonly class Handle
{
    private HandleLifetime $lifetime;

    /**
     * @param list<mixed> $references the objects that the native object refers
     *        to (the structures the command was given, the views of a
     *        framebuffer): they live as long as the handle does
     */
    public function __construct(
        /** @phpstan-ignore-next-line phpstan false positive, required to keep the dependency in memory */
        private VulkanBase $vk,
        /**
         * Pointer to the native object
         */
        public CData $pointer,
        /**
         * The handle this one was created from
         */
        public ?self $parent = null,
        /**
         * Destroys the native object, {@see null} if Vulkan owns it through
         * the parent
         *
         * @var (\Closure(self): void)|null
         */
        private ?\Closure $release = null,
        array $references = [],
        /**
         * Waits until Vulkan does not use the objects created from the
         * handle, {@see null} if there is nothing to wait for
         *
         * @var (\Closure(self): void)|null
         */
        private ?\Closure $settle = null,
    ) {
        $this->lifetime = new HandleLifetime();

        foreach ($references as $reference) {
            $this->retain($reference);
        }

        if ($parent !== null) {
            $parent->lifetime->children[$this] = true;
        }
    }

    /**
     * Keeps the object alive as long as the handle is: the native object
     * refers to it (the memory a buffer is bound to). The handles of a
     * structure or of an array are kept alive too, whatever happens to the
     * structure later.
     *
     * @api
     */
    final public function retain(mixed $reference): void
    {
        $this->lifetime->references[] = $reference;

        foreach (HandleLifetime::findHandles($reference) as $handle) {
            if ($handle->isCreatedFrom($this)) {
                continue;
            }

            $this->lifetime->references[] = $handle;
            $handle->lifetime->followers[$this] = true;
        }
    }

    /**
     * Whether the native object is destroyed: by a command, by the handle or
     * together with the handle it was created from.
     *
     * @api
     */
    final public function isDestroyed(): bool
    {
        return $this->lifetime->isReleased;
    }

    /**
     * Returns the object of the class that the handle was created with (the
     * structure the command was given).
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     *
     * @internal this is an internal library method, please do not use it in your code
     * @psalm-internal Serafim\Vulkan
     */
    final public function findReference(string $class): ?object
    {
        foreach ($this->lifetime->references as $reference) {
            if ($reference instanceof $class) {
                return $reference;
            }
        }

        return null;
    }

    public function __destruct()
    {
        if ($this->lifetime->isReleasing) {
            return;
        }

        $this->lifetime->isReleasing = true;

        self::destroyAll($this->lifetime->followers);

        if ($this->lifetime->isReleased) {
            return;
        }

        $this->markChildrenDestroyed();

        if ($this->release !== null) {
            ($this->release)($this);
        }

        $this->lifetime->isReleased = true;
    }

    /**
     * Tells the handle that a command destroys the native object: the objects
     * created from it are destroyed and the handle does not destroy the
     * native object once more.
     *
     * @internal this is an internal library method, please do not use it in your code
     * @psalm-internal Serafim\Vulkan
     */
    final public function markDestroyed(): void
    {
        if ($this->lifetime->isReleased) {
            return;
        }

        $this->markChildrenDestroyed();

        $this->lifetime->isReleased = true;
    }

    /**
     * Tells the handle that a command destroys the native objects created
     * from it (the sets of a descriptor pool that is reset): their handles
     * do not destroy them once more.
     *
     * @internal this is an internal library method, please do not use it in your code
     * @psalm-internal Serafim\Vulkan
     */
    final public function markChildrenDestroyed(): void
    {
        if ($this->settle !== null) {
            ($this->settle)($this);
        }

        self::destroyAll($this->lifetime->children);
    }

    /**
     * Destroys the handles, the last one is the first.
     *
     * @param \WeakMap<self, true> $handles
     */
    private static function destroyAll(\WeakMap $handles): void
    {
        $ordered = [];

        foreach ($handles as $handle => $_) {
            $ordered[] = $handle;
        }

        foreach (\array_reverse($ordered) as $handle) {
            $handle->__destruct();
        }
    }

    /**
     * Whether the handle is the given one or was created from it, directly
     * or not.
     */
    private function isCreatedFrom(self $ancestor): bool
    {
        for ($handle = $this; $handle !== null; $handle = $handle->parent) {
            if ($handle === $ancestor) {
                return true;
            }
        }

        return false;
    }
}
