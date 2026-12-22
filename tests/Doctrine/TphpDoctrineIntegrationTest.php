<?php

declare(strict_types=1);

use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use TypePHP\Lang\Lang;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpDoctrinePass;
use TypePHP\Symfony\Doctrine\TphpAttributeDriver;

describe('TphpAttributeDriver & RegisterTphpDoctrinePass', function () {
    afterEach(function () {
        Lang::reset();
    });

    test('TphpAttributeDriver discovers both .php and .tphp entities, skips transient non-entities, and honors excludePaths', function () {
        $tmpDir = sys_get_temp_dir() . '/tphp-doctrine-' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/Ignored', 0777, true);
        $realDir = str_replace('\\', '/', realpath($tmpDir) ?: $tmpDir);
        $ns = 'DocEnt_' . bin2hex(random_bytes(3));

        try {
            $plainFile = $realDir . '/PlainEntity.php';
            $typedFile = $realDir . '/TypedEntity.tphp';
            $helperFile = $realDir . '/HelperDto.tphp';
            $ignoredFile = $realDir . '/Ignored/SkippedEntity.tphp';

            file_put_contents($plainFile, "<?php\nnamespace {$ns};\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\nclass PlainEntity {}\n");
            file_put_contents($typedFile, "<?php\nnamespace {$ns};\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\nclass TypedEntity<T> {}\n");
            file_put_contents($helperFile, "<?php\nnamespace {$ns};\nclass HelperDto {}\n");
            file_put_contents($ignoredFile, "<?php\nnamespace {$ns}\\Ignored;\nuse Doctrine\\ORM\\Mapping as ORM;\n#[ORM\\Entity]\nclass SkippedEntity {}\n");

            require_once $plainFile;
            Lang::addPsr4($ns . '\\', $realDir);
            Lang::boot();

            $driver = new TphpAttributeDriver([$realDir]);
            $driver->addExcludePaths([$realDir . '/Ignored']);

            $classes = $driver->getAllClassNames();

            expect($classes)->toContain($ns . '\\PlainEntity')
                ->and($classes)->toContain($ns . '\\TypedEntity')
                ->and($classes)->not()->toContain($ns . '\\HelperDto')
                ->and($classes)->not()->toContain($ns . '\\Ignored\\SkippedEntity')
            ;
        } finally {
            @unlink($realDir . '/PlainEntity.php');
            @unlink($realDir . '/TypedEntity.tphp');
            @unlink($realDir . '/HelperDto.tphp');
            @unlink($realDir . '/Ignored/SkippedEntity.tphp');
            @rmdir($realDir . '/Ignored');
            @rmdir($realDir);
        }
    });

    test('RegisterTphpDoctrinePass swaps AttributeDriver definitions to TphpAttributeDriver unless disabled', function () {
        $container = new ContainerBuilder();
        $container->setParameter('doctrine.driver.class', AttributeDriver::class);
        $container->setParameter('.typephp.doctrine_entities', true);

        $container->setDefinition('doctrine.direct', new Definition(AttributeDriver::class));
        $container->setDefinition('doctrine.param', new Definition('%doctrine.driver.class%'));
        $container->setDefinition('other.service', new Definition(stdClass::class));

        (new RegisterTphpDoctrinePass())->process($container);

        expect($container->getDefinition('doctrine.direct')->getClass())->toBe(TphpAttributeDriver::class)
            ->and($container->getDefinition('doctrine.param')->getClass())->toBe(TphpAttributeDriver::class)
            ->and($container->getDefinition('other.service')->getClass())->toBe(stdClass::class)
        ;

        $disabledContainer = new ContainerBuilder();
        $disabledContainer->setParameter('.typephp.doctrine_entities', false);
        $disabledContainer->setDefinition('doctrine.direct', new Definition(AttributeDriver::class));

        (new RegisterTphpDoctrinePass())->process($disabledContainer);

        expect($disabledContainer->getDefinition('doctrine.direct')->getClass())->toBe(AttributeDriver::class);
    });
});
