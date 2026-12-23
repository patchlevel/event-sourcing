<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Metadata\Message;

use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Metadata\ClassLocator;
use ReflectionClass;

use function array_key_exists;
use function count;

final class AttributeMessageHeaderRegistryFactory implements MessageHeaderRegistryFactory
{
    public function create(ClassLocator $locator): MessageHeaderRegistry
    {
        $names = [];
        $aliasesByClass = [];

        foreach ($locator->locate() as $class) {
            $reflection = new ReflectionClass($class);
            $attributes = $reflection->getAttributes(Header::class);

            if (count($attributes) === 0) {
                throw new ClassIsNotAHeader($class);
            }

            $attribute = $attributes[0]->newInstance();

            if (array_key_exists($attribute->name, $names)) {
                if ($names[$attribute->name] === $class) {
                    continue;
                }

                throw new HeaderAlreadyInRegistry($attribute->name, $names[$attribute->name], $class);
            }

            $names[$attribute->name] = $class;
            $aliasesByClass[$class] = $attribute->aliases;
        }

        $headers = $names;

        foreach ($aliasesByClass as $class => $classAliases) {
            foreach ($classAliases as $alias) {
                if (array_key_exists($alias, $headers)) {
                    throw new HeaderAlreadyInRegistry($alias, $headers[$alias], $class);
                }

                $headers[$alias] = $class;
            }
        }

        return new MessageHeaderRegistry($headers);
    }
}
