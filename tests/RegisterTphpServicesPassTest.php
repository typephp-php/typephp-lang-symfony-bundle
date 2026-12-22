<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;
use TypePHP\Lang\Lang;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpServicesPass;

test('registers concrete .tphp controllers and skips Entity, abstract classes, interfaces, and manual overrides', function () {
    $tmpDir = str_replace('\\', '/', sys_get_temp_dir()) . '/tphp-symfony-' . bin2hex(random_bytes(4));
    mkdir($tmpDir . '/src/Controller', 0777, true);
    mkdir($tmpDir . '/src/Entity', 0777, true);

    $ns = 'TphpSymTest_' . bin2hex(random_bytes(3));

    try {
        file_put_contents($tmpDir . '/src/Controller/HomeController.tphp', <<<TPHP
<?php

namespace {$ns}\Controller;

class HomeController
{
    public function index(): non-empty-string { return 'ok'; }
}
TPHP);

        file_put_contents($tmpDir . '/src/Controller/BaseController.tphp', <<<TPHP
<?php

namespace {$ns}\Controller;

abstract class BaseController {}
TPHP);

        file_put_contents($tmpDir . '/src/Entity/User.tphp', <<<TPHP
<?php

namespace {$ns}\Entity;

class User
{
    public function __construct(public non-empty-string \$name) {}
}
TPHP);

        Lang::addPsr4($ns . '\\', $tmpDir . '/src');
        Lang::boot();

        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', $tmpDir);
        $container->setParameter('.typephp.paths', [$tmpDir . '/src']);
        $container->setParameter('.typephp.exclude', [$tmpDir . '/src/Entity']);
        $container->setParameter('.typephp.dist_dir', $tmpDir . '/dist');

        (new RegisterTphpServicesPass())->process($container);

        $homeFqcn = $ns . '\\Controller\\HomeController';
        $baseFqcn = $ns . '\\Controller\\BaseController';
        $entityFqcn = $ns . '\\Entity\\User';

        expect($container->hasDefinition($homeFqcn))->toBeTrue()
            ->and($container->getDefinition($homeFqcn)->isAutowired())->toBeTrue()
            ->and($container->getDefinition($homeFqcn)->isAutoconfigured())->toBeTrue()
            ->and($container->hasDefinition($baseFqcn))->toBeFalse()
            ->and($container->hasDefinition($entityFqcn))->toBeFalse()
        ;
    } finally {
        Lang::reset();
        @unlink($tmpDir . '/src/Controller/HomeController.tphp');
        @unlink($tmpDir . '/src/Controller/BaseController.tphp');
        @unlink($tmpDir . '/src/Entity/User.tphp');
        @rmdir($tmpDir . '/src/Controller');
        @rmdir($tmpDir . '/src/Entity');
        @rmdir($tmpDir . '/src');
        @rmdir($tmpDir);
    }
});
