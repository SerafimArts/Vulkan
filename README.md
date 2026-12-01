![Vulkan logo](resources/logo.svg)

# PHP Vulkan Bindings

PHP bindings of the Vulkan API on top of `ext-ffi` for Linux (Xlib, XCB,
Wayland), Windows and macOS (MoltenVK).

## Requirements

- PHP ^8.4
- ext-ffi
- GPU and drivers supporting Vulkan API

## Installation

- `composer require serafim/vulkan`

## Usage

Creates an instance and prints the names of the GPUs.

```php
use Serafim\Vulkan\Struct\VkApplicationInfo;
use Serafim\Vulkan\Struct\VkInstanceCreateInfo;
use Serafim\Vulkan\Vulkan;

$vk = Vulkan::load();

$instance = $vk->vkCreateInstance(new VkInstanceCreateInfo(
    applicationInfo: new VkApplicationInfo(
        applicationName: 'Example',
    ),
));

foreach ($vk->vkEnumeratePhysicalDevices($instance) as $device) {
    $properties = $vk->vkGetPhysicalDeviceProperties($device);

    echo $properties->deviceName . "\n";
}
```

### Instance version and extensions

The highest API version and the instance extensions the installed Vulkan
supports. Needs no instance. Lists of unknown length are lazy collections.

```php
echo $vk->vkEnumerateInstanceVersion() . "\n";

foreach ($vk->vkEnumerateInstanceExtensionProperties() as $extension) {
    echo $extension->extensionName . "\n";
}
```

### API version

The Vulkan version the application targets. All the macros of Vulkan
(`VK_MAKE_API_VERSION` and others) are available as `vk_*` functions.

```php
use function Serafim\Vulkan\vk_make_api_version;

$info = new VkApplicationInfo(
    applicationName: 'Example',
    apiVersion: vk_make_api_version(0, 1, 3, 0),
);
```

### Queue families

Every queue belongs to a family with its own capabilities. Finds the families
that support graphics, flags are checked with a bit mask.

```php
use Serafim\Vulkan\Enum\VkQueueFlagBits;

foreach ($vk->vkGetPhysicalDeviceQueueFamilyProperties($device) as $index => $family) {
    if ($family->queueFlags & VkQueueFlagBits::VK_QUEUE_GRAPHICS_BIT) {
        echo "Graphics queue family: $index ($family->queueCount queues)\n";
    }
}
```

### Chained structures

Properties are split across extension structures linked by `pNext`. List the
classes you need and read each back by class.

```php
use Serafim\Vulkan\Struct\VkPhysicalDeviceVulkan13Properties;

$properties = $vk->vkGetPhysicalDeviceProperties2($device, [
    VkPhysicalDeviceVulkan13Properties::class,
]);

$vulkan13 = $properties->chain[VkPhysicalDeviceVulkan13Properties::class];

echo $vulkan13->driverName . "\n";   // Vulkan 1.2
echo $vulkan13->deviceUUID . "\n";    // Vulkan 1.1
echo $vulkan13->maxSubgroupSize . "\n";
```

### Logical device and queue

Opens a logical device on a GPU and gets its queue. The device is destroyed
with its PHP handle, see [lifetime of the objects](#lifetime-of-the-objects).

```php
use Serafim\Vulkan\Struct\VkDeviceCreateInfo;
use Serafim\Vulkan\Struct\VkDeviceQueueCreateInfo;

$logical = $vk->vkCreateDevice($device, new VkDeviceCreateInfo(
    queueCreateInfos: [
        new VkDeviceQueueCreateInfo(
            queueFamilyIndex: 0,
            queuePriorities: [1.0],
        ),
    ],
));

$queue = $vk->vkGetDeviceQueue($logical, 0, 0);
$vk->vkQueueWaitIdle($queue);
```

### Enabling features

Structures that extend the one a command takes are given in its `chain` list.
The structure of a Vulkan version holds the features of all the older ones.

```php
use Serafim\Vulkan\Struct\VkPhysicalDeviceVulkan13Features;

$logical = $vk->vkCreateDevice($device, new VkDeviceCreateInfo(
    queueCreateInfos: [new VkDeviceQueueCreateInfo(
        queueFamilyIndex: 0, 
        queuePriorities: [1.0],
    )],
    chain: [new VkPhysicalDeviceVulkan13Features(
        dynamicRendering: true,
        bufferDeviceAddress: true, // Vulkan 1.2
        multiview: true,           // Vulkan 1.1
    )],
));
```

### Lifetime of the objects

An object is destroyed when its PHP handle is, the objects created from it
first. A handle keeps its parent alive (a buffer keeps the device) and what the
native object refers to (the memory bound to a buffer). The `vkDestroy*` and
`vkFree*` commands are optional: a call destroys the object right away, its
children first, and the handle does not destroy it again. Using a handle after
that is an error of the application, as in C.

```php
use Serafim\Vulkan\Enum\VkBufferUsageFlagBits;
use Serafim\Vulkan\Struct\VkBufferCreateInfo;

$buffer = $vk->vkCreateBuffer($logical, new VkBufferCreateInfo(
    size: 1024,
    usage: VkBufferUsageFlagBits::VK_BUFFER_USAGE_VERTEX_BUFFER_BIT,
));

unset($buffer);                             // destroyed with the handle
// $vk->vkDestroyBuffer($logical, $buffer); // or right away
```

### Extensions and unavailable commands

Extensions are enabled by name in `enabledExtensionNames` of
`VkInstanceCreateInfo` and `VkDeviceCreateInfo`, the names are the
`VK_*_EXTENSION_NAME` constants. A command of an extension that is not enabled,
or that the physical device does not support, throws
`CommandNotAvailableException` and nothing is called. A command promoted from
an extension has the methods of both names (`vkCmdBeginRendering()` and
`vkCmdBeginRenderingKHR()`), the library calls the one the driver provides.

```php
use Serafim\Vulkan\Enum\VkTimeDomainKHR;
use Serafim\Vulkan\Exception\CommandNotAvailableException;
use Serafim\Vulkan\Struct\VkCalibratedTimestampInfoKHR;

use const Serafim\Vulkan\VK_KHR_SWAPCHAIN_EXTENSION_NAME;

$logical = $vk->vkCreateDevice($device, new VkDeviceCreateInfo(
    queueCreateInfos: [new VkDeviceQueueCreateInfo(
        queueFamilyIndex: 0,
        queuePriorities: [1.0],
    )],
    enabledExtensionNames: [VK_KHR_SWAPCHAIN_EXTENSION_NAME],
));

try {
    $vk->vkGetCalibratedTimestampsKHR($logical, [
        new VkCalibratedTimestampInfoKHR(
            timeDomain: VkTimeDomainKHR::VK_TIME_DOMAIN_DEVICE_KHR,
        ),
    ]);
} catch (CommandNotAvailableException $e) {
    echo "Not enabled or not supported\n";
}
```

### Errors

A failed command throws `CommandFailedException`, its code is the `VkResult`
value.

```php
use Serafim\Vulkan\Enum\VkResult;
use Serafim\Vulkan\Exception\CommandFailedException;

try {
    $vk->vkCreateInstance(new VkInstanceCreateInfo(
        enabledLayerNames: ['missing'],
    ));
} catch (CommandFailedException $e) {
    $result = VkResult::from($e->getCode());

    echo $result->name;
}
```

### Limitations

- A value the driver returns and the bundled registry does not know (a new
  `VkPresentModeKHR` or `VkDriverId`) throws `UnknownEnumValueException`.
  Update the package to the release built for the newer registry.
- PHP does not allow an exception to leave a callback called by native code
  (`pfnUserCallback` of the debug messenger), it is a fatal error. Catch the
  exceptions inside the closure.
- `VkAllocationCallbacks` are not supported, every command passes `NULL`.
- `ext-ffi` has to be enabled for the SAPI with `ffi.enable=1`, the default
  `preload` value allows FFI in CLI only.
- Out of scope: the Android, iOS, OHOS, Fuchsia, QNX, DirectFB, GGP, Nintendo,
  UBM and NvSci platforms, Vulkan SC, the beta (provisional) extensions and
  the codec structures of video (`StdVideo*`).

More [in `./examples/*.php`](examples/)
