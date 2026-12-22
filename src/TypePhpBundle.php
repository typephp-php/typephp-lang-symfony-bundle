<?php

declare(strict_types=1);

namespace TypePHP\Symfony;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpDoctrinePass;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpServicesPass;

final class TypePhpBundle extends AbstractBundle
{
    protected string $extensionAlias = 'typephp';

    public function configure(DefinitionConfigurator $definition): void
    {
        $root = $definition->rootNode();
        if (! $root instanceof ArrayNodeDefinition) {
            return;
        }

        $root
            ->children()
                ->arrayNode('paths')
                    ->info('Source directories scanned for .tphp services/controllers. Defaults to lang.paths in typephp.php or src/.')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('exclude')
                    ->info('Paths excluded from DI service auto-registration (entities, DTOs, value objects, Kernel).')
                    ->scalarPrototype()->end()
                    ->defaultValue([
                        '%kernel.project_dir%/src/Entity',
                        '%kernel.project_dir%/src/Dto',
                        '%kernel.project_dir%/src/Kernel.php',
                    ])
                ->end()
                ->scalarNode('dist_dir')
                    ->info('AOT compiled output directory used when typephp/lang is absent. Defaults to lang.out_dir in typephp.php (or dist).')
                    ->defaultNull()
                ->end()
                ->booleanNode('doctrine_entities')
                    ->info('Enable automatic .tphp entity discovery for Doctrine ORM AttributeDriver when doctrine/orm is installed.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('bind')
                    ->info('Default argument bindings applied to auto-registered .tphp services (e.g. "string $projectDir" => "%kernel.project_dir%", "$logger" => "@logger").')
                    ->useAttributeAsKey('name')
                    ->variablePrototype()->end()
                    ->defaultValue([])
                ->end()
            ->end()
        ;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $paths = \is_array($config['paths'] ?? null) ? $config['paths'] : [];
        $exclude = \is_array($config['exclude'] ?? null) ? $config['exclude'] : [];
        $distDir = \is_string($config['dist_dir'] ?? null) ? $config['dist_dir'] : null;
        $bind = \is_array($config['bind'] ?? null) ? $config['bind'] : [];

        $builder->setParameter('.typephp.paths', $paths);
        $builder->setParameter('.typephp.exclude', $exclude);
        $builder->setParameter('.typephp.dist_dir', $distDir);
        $builder->setParameter('.typephp.bind', $bind);
        $builder->setParameter('.typephp.doctrine_entities', (bool) ($config['doctrine_entities'] ?? true));
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new RegisterTphpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
        $container->addCompilerPass(new RegisterTphpDoctrinePass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 50);
    }
}
