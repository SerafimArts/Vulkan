<?php

declare(strict_types=1);

namespace Serafim\Vulkan\Build\Generator\Emitter;

use Serafim\Vulkan\Build\Generator\Analysis\CommandPlan;
use Serafim\Vulkan\Build\Generator\Analysis\ParameterRole;
use Serafim\Vulkan\Build\Generator\Registry\Registry;

/**
 * Writes what the library has to know to find the procedure of a command:
 * the other names of the command and the extensions a physical device has to
 * support.
 *
 * @internal this is an internal library class, please do not use it in your code
 * @psalm-internal Serafim\Vulkan\Build
 */
final readonly class CommandTableEmitter
{
    /**
     * The handle whose commands the loader does not check for the support.
     */
    private const string PHYSICAL_DEVICE = 'VkPhysicalDevice';

    private PhpFiles $files;

    public function __construct(
        private Registry $registry,
    ) {
        $this->files = new PhpFiles();
    }

    /**
     * @param list<CommandPlan> $commands
     */
    public function emit(array $commands): GeneratedFile
    {
        $aliases = [];
        $extensions = [];

        foreach ($commands as $command) {
            $name = $command->command->name;
            $names = $this->registry->findAliases($name);

            if ($names !== []) {
                $aliases[$name] = $names;
            }

            if (!$this->isPhysicalDeviceCommand($command)) {
                continue;
            }

            foreach ([$name, ...$names] as $native) {
                $required = $this->registry->findDeviceExtensions($native);

                if ($required !== []) {
                    $extensions[$native] = $required;
                }
            }
        }

        \ksort($aliases);
        \ksort($extensions);

        $file = $this->files->create();
        $class = $file->addNamespace(Locations::DRIVER_NAMESPACE)->addClass('CommandTable');

        $class->setFinal();
        $class->addComment('What the registry tells about the procedures of the commands.');
        $class->addComment('');
        $class->addComment('@internal this is an internal library class, please do not use it in your code');
        $class->addComment('@psalm-internal Serafim\Vulkan\Internal\Driver');

        $class->addConstant('ALIASES', $aliases)
            ->setPublic()
            ->setType('array')
            ->addComment('The other names of a command by its name: a driver may know the command')
            ->addComment('by the name of the extension it has come from.')
            ->addComment('')
            ->addComment('@var array<non-empty-string, non-empty-list<non-empty-string>>');

        $class->addConstant('DEVICE_EXTENSIONS', $extensions)
            ->setPublic()
            ->setType('array')
            ->addComment('The device extensions by the names of the commands of a physical device')
            ->addComment('that only the extensions provide: the physical device has to support')
            ->addComment('one of them.')
            ->addComment('')
            ->addComment('@var array<non-empty-string, non-empty-list<non-empty-string>>');

        $class->addMethod('__construct')->setPrivate();

        return new GeneratedFile(
            Locations::createPath('Internal/Driver/NativeDriver', 'CommandTable'),
            $this->files->print($file),
        );
    }

    private function isPhysicalDeviceCommand(CommandPlan $plan): bool
    {
        foreach ($plan->parameters as $parameter) {
            if ($parameter->role === ParameterRole::HANDLE) {
                return $parameter->field->type === self::PHYSICAL_DEVICE;
            }
        }

        return false;
    }
}
