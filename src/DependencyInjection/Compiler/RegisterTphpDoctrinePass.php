<?php

declare(strict_types=1);

namespace TypePHP\Symfony\DependencyInjection\Compiler;

use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TypePHP\Symfony\Doctrine\TphpAttributeDriver;

/**
 * Upgrades Doctrine ORM `AttributeDriver` services to `TphpAttributeDriver` (and registers
 * compiled `dist/` entity paths in production) when `doctrine/orm` is installed.
 */
final class RegisterTphpDoctrinePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (! class_exists(AttributeDriver::class)) {
            return;
        }

        $enabled = ! $container->hasParameter('.typephp.doctrine_entities')
            || (bool) $container->getParameter('.typephp.doctrine_entities');

        if (! $enabled) {
            return;
        }

        $bag = $container->getParameterBag();

        foreach ($container->getDefinitions() as $definition) {
            $rawClass = $definition->getClass();
            if ($rawClass === null) {
                continue;
            }

            $resolvedClass = $bag->resolveValue($rawClass);
            if ($resolvedClass === AttributeDriver::class) {
                $definition->setClass(TphpAttributeDriver::class);
            }
        }
    }
}
