<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Tests\Handle;

use PHPUnit\Framework\Attributes\CoversClass;
use Serafim\Vulkan\Handle\Handle;
use Serafim\Vulkan\Handle\VkPhysicalDevice;
use Serafim\Vulkan\Struct\VkBufferCreateInfo;
use Serafim\Vulkan\Struct\VkDeviceCreateInfo;
use Serafim\Vulkan\Struct\VkDeviceQueueCreateInfo;
use Serafim\Vulkan\Struct\VkFenceCreateInfo;
use Serafim\Vulkan\Struct\VkInstanceCreateInfo;
use Serafim\Vulkan\Tests\TestCase;
use Serafim\Vulkan\Vulkan;

#[CoversClass(Handle::class)]
final class HandleTest extends TestCase
{
    public function testHandlesAliveAtTheEndOfTheProcessAreDestroyedWithTheChildrenFirst(): void
    {
        self::loadVulkan();

        $output = [];
        $code = 0;

        \exec(\escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg(__DIR__ . '/shutdown.php') . ' 2>&1', $output, $code);

        if ($code === 3) {
            self::markTestSkipped('There are no physical devices');
        }

        self::assertSame([], $output);
        self::assertSame(0, $code);
    }

    public function testObjectDestroyedByTheCommandIsNotDestroyedWithTheHandle(): void
    {
        $base = self::loadVulkan();
        $physicalDevice = self::getPhysicalDevice($base);
        $calls = 0;

        $vk = $base->withProcedure('vkDestroyBuffer', static function () use (&$calls): void {
            ++$calls;
        });

        $device = $vk->vkCreateDevice($physicalDevice, new VkDeviceCreateInfo(
            queueCreateInfos: [new VkDeviceQueueCreateInfo(queueFamilyIndex: 0, queuePriorities: [1.0])],
        ));
        $destroy = $base->vkGetInstanceProc('vkDestroyBuffer', $device);
        $buffer = $vk->vkCreateBuffer($device, new VkBufferCreateInfo(size: 64, usage: 1));
        $pointer = $buffer->pointer;

        $vk->vkDestroyBuffer($device, $buffer);
        unset($buffer);

        self::assertSame(1, $calls);

        $destroy($device->pointer, $pointer, null);
    }

    public function testObjectsCreatedFromTheDestroyedOneAreDestroyedBeforeIt(): void
    {
        $base = self::loadVulkan();
        $physicalDevice = self::getPhysicalDevice($base);
        $order = [];

        $device = $base->vkCreateDevice($physicalDevice, new VkDeviceCreateInfo(
            queueCreateInfos: [new VkDeviceQueueCreateInfo(queueFamilyIndex: 0, queuePriorities: [1.0])],
        ));
        $destroyFence = $base->vkGetInstanceProc('vkDestroyFence', $device);
        $destroyDevice = $base->vkGetInstanceProc('vkDestroyDevice', $device);

        $vk = $base->withProcedure(
            'vkDestroyFence',
            static function (mixed ...$arguments) use ($destroyFence, &$order): void {
                $order[] = 'fence';
                $destroyFence(...$arguments);
            },
        )->withProcedure(
            'vkDestroyDevice',
            static function (mixed ...$arguments) use ($destroyDevice, &$order): void {
                $order[] = 'device';
                $destroyDevice(...$arguments);
            },
        );

        $fence = $vk->vkCreateFence($device, new VkFenceCreateInfo());

        $vk->vkDestroyDevice($device);

        self::assertSame(['fence', 'device'], $order);

        unset($fence, $device);

        self::assertSame(['fence', 'device'], $order);
    }

    private static function getPhysicalDevice(Vulkan $vk): VkPhysicalDevice
    {
        $instance = $vk->vkCreateInstance(new VkInstanceCreateInfo());

        foreach ($vk->vkEnumeratePhysicalDevices($instance) as $device) {
            return $device;
        }

        self::markTestSkipped('There are no physical devices');
    }
}
