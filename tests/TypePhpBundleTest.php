<?php

declare(strict_types=1);

use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpDoctrinePass;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpServicesPass;
use TypePHP\Symfony\TypePhpBundle;

describe('TypePhpBundle', function () {
    test('defines expected default configuration and accepts PHP-style overrides', function () {
        $bundle = new TypePhpBundle();
        $extension = $bundle->getContainerExtension();
        expect($extension)->not()->toBeNull();

        $configTree = $extension->getConfiguration([], new ContainerBuilder());
        expect($configTree)->not()->toBeNull();

        $processor = new Processor();
        $defaults = $processor->processConfiguration($configTree, []);

        expect($defaults)->toBe([
            'paths' => [],
            'exclude' => [
                '%kernel.project_dir%/src/Entity',
                '%kernel.project_dir%/src/Dto',
                '%kernel.project_dir%/src/Kernel.php',
            ],
            'dist_dir' => null,
            'doctrine_entities' => true,
            'bind' => [],
        ]);

        $custom = $processor->processConfiguration($configTree, [[
            'paths' => ['%kernel.project_dir%/app'],
            'exclude' => ['%kernel.project_dir%/app/Models'],
            'dist_dir' => '%kernel.project_dir%/build',
            'doctrine_entities' => false,
            'bind' => ['string $projectDir' => '%kernel.project_dir%'],
        ]]);

        expect($custom)->toBe([
            'paths' => ['%kernel.project_dir%/app'],
            'exclude' => ['%kernel.project_dir%/app/Models'],
            'dist_dir' => '%kernel.project_dir%/build',
            'doctrine_entities' => false,
            'bind' => ['string $projectDir' => '%kernel.project_dir%'],
        ]);
    });

    test('loadExtension() populates dot-prefixed build parameters and build() registers both compiler passes', function () {
        $bundle = new TypePhpBundle();
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = $bundle->getContainerExtension();
        expect($extension)->not()->toBeNull();

        $extension->load([[
            'paths' => ['%kernel.project_dir%/src'],
            'exclude' => ['%kernel.project_dir%/src/Entity'],
            'dist_dir' => '%kernel.project_dir%/dist',
            'doctrine_entities' => false,
            'bind' => ['string $projectDir' => '%kernel.project_dir%'],
        ]], $container);

        expect($container->getParameter('.typephp.paths'))->toBe(['%kernel.project_dir%/src'])
            ->and($container->getParameter('.typephp.exclude'))->toBe(['%kernel.project_dir%/src/Entity'])
            ->and($container->getParameter('.typephp.dist_dir'))->toBe('%kernel.project_dir%/dist')
            ->and($container->getParameter('.typephp.bind'))->toBe(['string $projectDir' => '%kernel.project_dir%'])
            ->and($container->getParameter('.typephp.doctrine_entities'))->toBeFalse()
        ;

        $bundle->build($container);
        $passClasses = array_map(
            static fn (object $pass): string => $pass::class,
            $container->getCompilerPassConfig()->getBeforeOptimizationPasses(),
        );

        expect($passClasses)->toContain(RegisterTphpServicesPass::class)
            ->and($passClasses)->toContain(RegisterTphpDoctrinePass::class)
        ;
    });
});
