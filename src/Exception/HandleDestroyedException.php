<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Exception;

/**
 * A command is called on a handle whose native object is destroyed already:
 * by a command, by the handle or together with the handle it was created from.
 */
final class HandleDestroyedException extends VulkanException
{
    public static function becauseHandleDestroyed(string $command, string $handle, ?\Throwable $prev = null): self
    {
        return new self(\sprintf(<<<'MESSAGE'
            The command %s cannot be called: the object of %s is destroyed already
            MESSAGE, $command, $handle), previous: $prev);
    }
}
