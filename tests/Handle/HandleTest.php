<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Tests\Handle;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Serafim\Vulkan\Enum\VkDescriptorPoolCreateFlagBits;
use Serafim\Vulkan\Enum\VkDescriptorType;
use Serafim\Vulkan\Exception\HandleDestroyedException;
use Serafim\Vulkan\Handle\Handle;
use Serafim\Vulkan\Handle\VkDevice;
use Serafim\Vulkan\Handle\VkPhysicalDevice;
use Serafim\Vulkan\Handle\VkSurfaceKHR;
use Serafim\Vulkan\Struct\VkBufferCreateInfo;
use Serafim\Vulkan\Struct\VkCommandBufferAllocateInfo;
use Serafim\Vulkan\Struct\VkCommandPoolCreateInfo;
use Serafim\Vulkan\Struct\VkDescriptorPoolCreateInfo;
use Serafim\Vulkan\Struct\VkDescriptorPoolSize;
use Serafim\Vulkan\Struct\VkDescriptorSetAllocateInfo;
use Serafim\Vulkan\Struct\VkDescriptorSetLayoutBinding;
use Serafim\Vulkan\Struct\VkDescriptorSetLayoutCreateInfo;
use Serafim\Vulkan\Struct\VkDeviceCreateInfo;
use Serafim\Vulkan\Struct\VkDeviceQueueCreateInfo;
use Serafim\Vulkan\Struct\VkExtent2D;
use Serafim\Vulkan\Struct\VkFenceCreateInfo;
use Serafim\Vulkan\Struct\VkInstanceCreateInfo;
use Serafim\Vulkan\Struct\VkSemaphoreCreateInfo;
use Serafim\Vulkan\Struct\VkSwapchainCreateInfoKHR;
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

        $device = self::createDevice($vk, $physicalDevice);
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
        $device = self::createDevice($base, self::getPhysicalDevice($base));
        $order = [];

        $vk = self::spy($base, $device, 'vkDestroyFence', 'fence', $order);
        $vk = self::spy($vk, $device, 'vkDestroyDevice', 'device', $order);

        $fence = $vk->vkCreateFence($device, new VkFenceCreateInfo());

        $vk->vkDestroyDevice($device);

        self::assertSame(['fence', 'device'], $order);

        unset($fence, $device);

        self::assertSame(['fence', 'device'], $order);
    }

    public function testDeviceIsIdleBeforeTheObjectsCreatedFromItAreDestroyed(): void
    {
        $base = self::loadVulkan();
        $physicalDevice = self::getPhysicalDevice($base);
        $order = [];

        $vk = self::spy($base, $physicalDevice, 'vkDeviceWaitIdle', 'idle', $order);
        $device = self::createDevice($vk, $physicalDevice);
        $vk = self::spy($vk, $device, 'vkDestroyFence', 'fence', $order);
        $fence = $vk->vkCreateFence($device, new VkFenceCreateInfo());

        $vk->vkDestroyDevice($device);

        self::assertSame(['idle', 'fence'], $order);
        self::assertTrue($fence->isDestroyed());
    }

    public function testObjectDestroyedWithItsParentIsNotDestroyedByTheCommand(): void
    {
        $base = self::loadVulkan();
        $device = self::createDevice($base, self::getPhysicalDevice($base));
        $order = [];

        $vk = self::spy($base, $device, 'vkDestroyFence', 'fence', $order);
        $fence = $vk->vkCreateFence($device, new VkFenceCreateInfo());

        $vk->vkDestroyDevice($device);
        $vk->vkDestroyFence($device, $fence);
        $vk->vkDestroyDevice($device);

        self::assertSame(['fence'], $order);
    }

    public function testCommandCalledOnDestroyedHandleThrowsAnException(): void
    {
        $vk = self::loadVulkan();
        $device = self::createDevice($vk, self::getPhysicalDevice($vk));

        $vk->vkDestroyDevice($device);

        $this->expectException(HandleDestroyedException::class);

        $vk->vkDeviceWaitIdle($device);
    }

    /**
     * @return iterable<non-empty-string, array{bool}>
     */
    public static function cycleOrderDataProvider(): iterable
    {
        yield 'the referred handle is found first' => [true];
        yield 'the referring handle is found first' => [false];
    }

    #[DataProvider('cycleOrderDataProvider')]
    public function testHandleIsDestroyedAfterTheHandlesThatReferToItInACycle(bool $isReferredFirst): void
    {
        $base = self::loadVulkan();
        $device = self::createDevice($base, self::getPhysicalDevice($base));
        $order = [];

        $vk = self::spy($base, $device, 'vkDestroyFence', 'fence', $order);
        $vk = self::spy($vk, $device, 'vkDestroySemaphore', 'semaphore', $order);

        $fence = $vk->vkCreateFence($device, new VkFenceCreateInfo());
        $semaphore = $vk->vkCreateSemaphore($device, new VkSemaphoreCreateInfo());

        $semaphore->retain($fence);

        $cycle = new \ArrayObject();
        $cycle['self'] = $cycle;

        if ($isReferredFirst) {
            $cycle['first'] = $fence;
            $cycle['second'] = $semaphore;
        } else {
            $cycle['first'] = $semaphore;
            $cycle['second'] = $fence;
        }

        unset($fence, $semaphore, $cycle);
        \gc_collect_cycles();

        self::assertSame(['semaphore', 'fence'], $order);
    }

    public function testHandleKeepsTheHandlesOfItsStructureAliveWhenTheStructureIsChanged(): void
    {
        $vk = self::loadVulkan();
        $device = self::createDevice($vk, self::getPhysicalDevice($vk));

        $pool = $vk->vkCreateCommandPool($device, new VkCommandPoolCreateInfo());
        $reference = \WeakReference::create($pool);
        $info = new VkCommandBufferAllocateInfo($pool, commandBufferCount: 1);
        $buffers = $vk->vkAllocateCommandBuffers($device, $info);

        $info->commandPool = $vk->vkCreateCommandPool($device, new VkCommandPoolCreateInfo());
        unset($pool);

        self::assertNotNull($reference->get());
        self::assertCount(1, $buffers);
    }

    /**
     * @return iterable<non-empty-string, array{int, list<non-empty-string>}>
     */
    public static function descriptorPoolDataProvider(): iterable
    {
        yield 'the pool allows to free the sets' => [
            VkDescriptorPoolCreateFlagBits::VK_DESCRIPTOR_POOL_CREATE_FREE_DESCRIPTOR_SET_BIT,
            ['set'],
        ];

        yield 'the pool does not allow to free the sets' => [0, []];
    }

    /**
     * @param list<non-empty-string> $expected
     */
    #[DataProvider('descriptorPoolDataProvider')]
    public function testDescriptorSetIsFreedWithItsHandleWhenThePoolAllowsIt(int $flags, array $expected): void
    {
        $base = self::loadVulkan();
        $device = self::createDevice($base, self::getPhysicalDevice($base));
        $order = [];

        $vk = self::spy($base, $device, 'vkFreeDescriptorSets', 'set', $order);
        $type = VkDescriptorType::VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER;

        $layout = $vk->vkCreateDescriptorSetLayout($device, new VkDescriptorSetLayoutCreateInfo(
            bindings: [new VkDescriptorSetLayoutBinding(descriptorType: $type, descriptorCount: 1, stageFlags: 1)],
        ));
        $pool = $vk->vkCreateDescriptorPool($device, new VkDescriptorPoolCreateInfo(
            flags: $flags,
            maxSets: 2,
            poolSizes: [new VkDescriptorPoolSize($type, 2)],
        ));

        $sets = $vk->vkAllocateDescriptorSets($device, new VkDescriptorSetAllocateInfo($pool, setLayouts: [$layout]));

        self::assertSame($pool, $sets[0]->parent);

        unset($sets);

        self::assertSame($expected, $order);
    }

    public function testSetsOfTheDescriptorPoolThatIsResetAreDestroyed(): void
    {
        $base = self::loadVulkan();
        $device = self::createDevice($base, self::getPhysicalDevice($base));
        $order = [];

        $vk = self::spy($base, $device, 'vkFreeDescriptorSets', 'set', $order);
        $type = VkDescriptorType::VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER;

        $layout = $vk->vkCreateDescriptorSetLayout($device, new VkDescriptorSetLayoutCreateInfo(
            bindings: [new VkDescriptorSetLayoutBinding(descriptorType: $type, descriptorCount: 1, stageFlags: 1)],
        ));
        $pool = $vk->vkCreateDescriptorPool($device, new VkDescriptorPoolCreateInfo(
            flags: VkDescriptorPoolCreateFlagBits::VK_DESCRIPTOR_POOL_CREATE_FREE_DESCRIPTOR_SET_BIT,
            maxSets: 1,
            poolSizes: [new VkDescriptorPoolSize($type, 1)],
        ));

        $sets = $vk->vkAllocateDescriptorSets($device, new VkDescriptorSetAllocateInfo($pool, setLayouts: [$layout]));

        $vk->vkResetDescriptorPool($device, $pool);

        self::assertTrue($sets[0]->isDestroyed());
        self::assertFalse($pool->isDestroyed());

        $vk->vkFreeDescriptorSets($device, $pool, $sets);
        unset($sets);

        self::assertSame(['set'], $order);
    }

    public function testCommandBufferIsFreedWithItsHandle(): void
    {
        $base = self::loadVulkan();
        $device = self::createDevice($base, self::getPhysicalDevice($base));
        $order = [];

        $vk = self::spy($base, $device, 'vkFreeCommandBuffers', 'buffer', $order);
        $pool = $vk->vkCreateCommandPool($device, new VkCommandPoolCreateInfo());

        $buffers = $vk->vkAllocateCommandBuffers($device, new VkCommandBufferAllocateInfo(
            commandPool: $pool,
            commandBufferCount: 2,
        ));

        self::assertSame($pool, $buffers[0]->parent);

        $vk->vkFreeCommandBuffers($device, $pool, [$buffers[0]]);
        unset($buffers);

        self::assertSame(['buffer', 'buffer'], $order);
    }

    public function testSwapchainDoesNotKeepTheReplacedOneAlive(): void
    {
        $base = self::loadVulkan();
        $device = self::createDevice($base, self::getPhysicalDevice($base));

        $vk = $base
            ->withProcedure('vkCreateSwapchainKHR', static fn(): int => 0)
            ->withProcedure('vkDestroySwapchainKHR', static function (): void {});

        $surface = new VkSurfaceKHR($vk, $vk->ffi->new('VkSurfaceKHR'));
        $extent = new VkExtent2D(1, 1);

        $replaced = $vk->vkCreateSwapchainKHR($device, new VkSwapchainCreateInfoKHR($surface, $extent));
        $reference = \WeakReference::create($replaced);
        $info = new VkSwapchainCreateInfoKHR($surface, $extent, oldSwapchain: $replaced);
        $swapchain = $vk->vkCreateSwapchainKHR($device, $info);

        self::assertSame($replaced, $info->oldSwapchain);

        unset($replaced, $info);

        self::assertNull($reference->get());
        self::assertFalse($swapchain->isDestroyed());
    }

    /**
     * Returns the commands whose procedure of the handle writes its name to
     * the log before it is called.
     *
     * @param non-empty-string $command
     * @param non-empty-string $name
     * @param list<string> $log
     */
    private static function spy(Vulkan $vk, Handle $handle, string $command, string $name, array &$log): Vulkan
    {
        $procedure = $vk->vkGetInstanceProc($command, $handle);

        return $vk->withProcedure(
            $command,
            static function (mixed ...$arguments) use ($procedure, $name, &$log): mixed {
                $log[] = $name;

                return $procedure(...$arguments);
            },
        );
    }

    private static function createDevice(Vulkan $vk, VkPhysicalDevice $physicalDevice): VkDevice
    {
        return $vk->vkCreateDevice($physicalDevice, new VkDeviceCreateInfo(
            queueCreateInfos: [new VkDeviceQueueCreateInfo(queueFamilyIndex: 0, queuePriorities: [1.0])],
        ));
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
