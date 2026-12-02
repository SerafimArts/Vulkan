<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Internal\Driver;

use FFI\CData;
use Serafim\Vulkan\Enum\VkResult;
use Serafim\Vulkan\Exception\CommandNotAvailableException;
use Serafim\Vulkan\Exception\HandleDestroyedException;
use Serafim\Vulkan\Handle\Handle;
use Serafim\Vulkan\Handle\VkDevice;
use Serafim\Vulkan\Handle\VkInstance;
use Serafim\Vulkan\Handle\VkPhysicalDevice;
use Serafim\Vulkan\Internal\Driver\NativeDriver\CommandTable;

/**
 * The procedures of the library. A command of a device is found by
 * `vkGetDeviceProcAddr()` of the device, any other one by
 * `vkGetInstanceProcAddr()` of the instance the handle belongs to. A command
 * that the instance, the physical device or the device does not support is
 * not available.
 *
 * @internal this is an internal library class, please do not use it in your code
 * @psalm-internal Serafim\Vulkan
 */
final class NativeDriver implements DriverInterface
{
    /**
     * The procedures of the commands that are called without a handle.
     *
     * @var array<non-empty-string, callable>
     */
    private array $globals = [];

    /**
     * The procedures by the device, the physical device or the instance they
     * are found for.
     *
     * @var \WeakMap<Handle, array<non-empty-string, callable>>
     */
    private \WeakMap $procedures;

    /**
     * The names of the extensions a physical device supports.
     *
     * @var \WeakMap<Handle, array<string, true>>
     */
    private \WeakMap $extensions;

    public function __construct(
        /**
         * @var object{
         *     vkGetInstanceProcAddr: CData&(callable(CData|null, string): CData),
         *     ...
         * }|\FFI
         */
        private readonly \FFI $ffi,
    ) {
        $this->procedures = new \WeakMap();
        $this->extensions = new \WeakMap();
    }

    public function getProcedure(string $command, ?Handle $handle = null): callable
    {
        if ($handle === null) {
            return $this->globals[$command] ??= $this->getNativeProcedure($command, null);
        }

        if ($handle->isDestroyed()) {
            throw HandleDestroyedException::becauseHandleDestroyed($command, $handle::class);
        }

        $scope = $handle;

        while (!$scope instanceof VkDevice && !$scope instanceof VkPhysicalDevice && $scope->parent !== null) {
            $scope = $scope->parent;
        }

        $procedures = $this->procedures[$scope] ?? [];

        if (!isset($procedures[$command])) {
            $procedures[$command] = $this->getNativeProcedure($command, $scope);
            $this->procedures[$scope] = $procedures;
        }

        return $procedures[$command];
    }

    /**
     * Returns the procedure of the command or of the first of its other names
     * that is available.
     *
     * @param non-empty-string $command
     * @param Handle|null $scope the device, the physical device or the
     *        instance of the command
     *
     * @throws CommandNotAvailableException in case of the command is not
     *         supported
     */
    private function getNativeProcedure(string $command, ?Handle $scope): callable
    {
        foreach ([$command, ...(CommandTable::ALIASES[$command] ?? [])] as $name) {
            $pointer = $this->findPointer($name, $scope);

            if ($pointer !== null && !\FFI::isNull($pointer)) {
                // @phpstan-ignore-next-line a pointer to a function is callable
                return $this->ffi->cast('PFN_' . $command, $pointer);
            }
        }

        throw CommandNotAvailableException::becauseCommandNotAvailable($command);
    }

    /**
     * Returns the pointer to the function of the command, {@see null} if the
     * command is not supported.
     *
     * @param non-empty-string $name
     */
    private function findPointer(string $name, ?Handle $scope): ?CData
    {
        if ($scope instanceof VkDevice) {
            try {
                $procedure = $this->getProcedure('vkGetDeviceProcAddr', $this->findInstance($scope));
            } catch (CommandNotAvailableException) {
                return null;
            }

            $pointer = $procedure($scope->pointer, $name);

            \assert($pointer === null || $pointer instanceof CData);

            return $pointer;
        }

        if ($scope instanceof VkPhysicalDevice && !$this->isSupported($name, $scope)) {
            return null;
        }

        $instance = null;

        if ($scope !== null) {
            $instance = $this->findInstance($scope);
        }

        // @phpstan-ignore-next-line the function is declared by the headers of the library
        $pointer = $this->ffi->vkGetInstanceProcAddr($instance?->pointer, $name);

        \assert($pointer === null || $pointer instanceof CData);

        return $pointer;
    }

    /**
     * Returns the instance the handle was created from, {@see null} if it is
     * not known.
     */
    private function findInstance(Handle $handle): ?VkInstance
    {
        while ($handle->parent !== null) {
            $handle = $handle->parent;
        }

        if ($handle instanceof VkInstance) {
            return $handle;
        }

        return null;
    }

    /**
     * Whether the physical device supports the command: the loader gives the
     * procedure of a command of a device extension to any physical device.
     *
     * @param non-empty-string $name
     */
    private function isSupported(string $name, VkPhysicalDevice $physicalDevice): bool
    {
        $required = CommandTable::DEVICE_EXTENSIONS[$name] ?? [];

        if ($required === []) {
            return true;
        }

        $supported = $this->extensions[$physicalDevice] ??= $this->getExtensions($physicalDevice);

        foreach ($required as $extension) {
            if (isset($supported[$extension])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the names of the extensions the physical device supports, none
     * if it cannot tell them.
     *
     * @return array<string, true>
     */
    private function getExtensions(VkPhysicalDevice $physicalDevice): array
    {
        try {
            $enumerate = $this->getProcedure('vkEnumerateDeviceExtensionProperties', $physicalDevice);
        } catch (CommandNotAvailableException) {
            return [];
        }

        $count = $this->ffi->new('uint32_t');
        $extensions = [];

        do {
            $result = $enumerate($physicalDevice->pointer, null, \FFI::addr($count), null);

            /** @var int<0, max> $length */
            $length = $count->cdata;

            if ($result !== VkResult::VK_SUCCESS->value || $length === 0) {
                return [];
            }

            $items = $this->ffi->new('VkExtensionProperties[' . $length . ']');
            $result = $enumerate($physicalDevice->pointer, null, \FFI::addr($count), $items);
        } while ($result === VkResult::VK_INCOMPLETE->value);

        if ($result !== VkResult::VK_SUCCESS->value) {
            return [];
        }

        /** @var int<0, max> $length */
        $length = $count->cdata;

        for ($i = 0; $i < $length; ++$i) {
            /** @var CData&object{extensionName: CData} $item */
            $item = $items[$i];

            $extensions[\FFI::string($item->extensionName)] = true;
        }

        return $extensions;
    }
}
