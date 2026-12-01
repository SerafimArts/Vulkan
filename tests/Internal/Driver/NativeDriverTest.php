<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Tests\Internal\Driver;

use PHPUnit\Framework\Attributes\CoversClass;
use Serafim\Vulkan\Enum\VkTimeDomainKHR;
use Serafim\Vulkan\Exception\CommandNotAvailableException;
use Serafim\Vulkan\Handle\VkDevice;
use Serafim\Vulkan\Handle\VkPhysicalDevice;
use Serafim\Vulkan\Internal\Driver\NativeDriver;
use Serafim\Vulkan\Struct\VkCalibratedTimestampInfoKHR;
use Serafim\Vulkan\Struct\VkDeviceCreateInfo;
use Serafim\Vulkan\Struct\VkDeviceQueueCreateInfo;
use Serafim\Vulkan\Struct\VkInstanceCreateInfo;
use Serafim\Vulkan\Tests\TestCase;
use Serafim\Vulkan\Vulkan;

use const Serafim\Vulkan\VK_ARM_DATA_GRAPH_EXTENSION_NAME;
use const Serafim\Vulkan\VK_EXT_DEBUG_UTILS_EXTENSION_NAME;

#[CoversClass(NativeDriver::class)]
final class NativeDriverTest extends TestCase
{
    public function testCommandOfTheDeviceExtensionThatIsNotEnabledIsNotAvailable(): void
    {
        $vk = self::loadVulkan();

        $device = $vk->vkCreateDevice(self::getPhysicalDevice($vk), new VkDeviceCreateInfo(
            queueCreateInfos: [new VkDeviceQueueCreateInfo(queueFamilyIndex: 0, queuePriorities: [1.0])],
        ));

        $this->expectException(CommandNotAvailableException::class);

        $vk->vkGetCalibratedTimestampsKHR($device, [
            new VkCalibratedTimestampInfoKHR(timeDomain: VkTimeDomainKHR::VK_TIME_DOMAIN_DEVICE_KHR),
        ]);
    }

    public function testCommandOfTheExtensionThePhysicalDeviceDoesNotSupportIsNotAvailable(): void
    {
        $vk = self::loadVulkan();
        $physicalDevice = self::getPhysicalDevice($vk);

        foreach ($vk->vkEnumerateDeviceExtensionProperties($physicalDevice) as $extension) {
            if ($extension->extensionName === VK_ARM_DATA_GRAPH_EXTENSION_NAME) {
                self::markTestSkipped('The physical device supports the extension');
            }
        }

        $this->expectException(CommandNotAvailableException::class);

        $vk->vkGetPhysicalDeviceQueueFamilyDataGraphPropertiesARM($physicalDevice, 0);
    }

    public function testCommandOfTheInstanceExtensionThatIsNotEnabledIsNotAvailable(): void
    {
        $vk = self::loadVulkan();

        $enabled = $vk->vkCreateInstance(new VkInstanceCreateInfo(
            enabledExtensionNames: [VK_EXT_DEBUG_UTILS_EXTENSION_NAME],
        ));
        $disabled = $vk->vkCreateInstance(new VkInstanceCreateInfo());

        $vk->vkGetInstanceProc('vkCreateDebugUtilsMessengerEXT', $enabled);

        $this->expectException(CommandNotAvailableException::class);

        $vk->vkGetInstanceProc('vkCreateDebugUtilsMessengerEXT', $disabled);
    }

    public function testProcedureOfTheDeviceIsFoundOnceForTheObjectsCreatedFromIt(): void
    {
        $vk = self::loadVulkan();

        $device = $vk->vkCreateDevice(self::getPhysicalDevice($vk), new VkDeviceCreateInfo(
            queueCreateInfos: [new VkDeviceQueueCreateInfo(queueFamilyIndex: 0, queuePriorities: [1.0])],
        ));

        self::assertSame(
            $vk->vkGetInstanceProc('vkQueueWaitIdle', $device),
            $vk->vkGetInstanceProc('vkQueueWaitIdle', $vk->vkGetDeviceQueue($device, 0, 0)),
        );
    }

    public function testCommandOfTheDeviceWithoutTheInstanceIsNotAvailable(): void
    {
        $vk = self::loadVulkan();

        $this->expectException(CommandNotAvailableException::class);

        $vk->vkGetInstanceProc('vkDeviceWaitIdle', new VkDevice($vk, $vk->ffi->new('VkDevice')));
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
