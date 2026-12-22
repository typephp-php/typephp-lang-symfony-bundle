<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use TypePHP\Lang\Lang;
use TypePHP\Symfony\DependencyInjection\Compiler\RegisterTphpServicesPass;

function symTestCreateDir(string $prefix): string
{
    $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    mkdir($dir, 0777, true);
    $real = realpath($dir);

    return str_replace('\\', '/', $real !== false ? $real : $dir);
}

function symTestRemoveDir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($it as $item) {
        if (! $item instanceof SplFileInfo) {
            continue;
        }
        if ($item->isDir() && ! $item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

describe('RegisterTphpServicesPass', function () {
    afterEach(function () {
        Lang::reset();
        putenv('TPHP_USE_DIST');
    });

    test('registers concrete .tphp classes in JIT mode while skipping excluded dirs, abstract/interface/trait/enum, Throwable, #[Exclude], and existing definitions/aliases', function () {
        $tmpDir = symTestCreateDir('tphp-sym-jit');
        $ns = 'SymJit_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Controller', 0777, true);
            mkdir($tmpDir . '/src/Entity', 0777, true);

            file_put_contents($tmpDir . '/src/Controller/WebController.tphp', <<<TPHP
<?php

namespace {$ns}\Controller;

class WebController
{
    public function index(): non-empty-string { return 'ok'; }
}
TPHP);

            file_put_contents($tmpDir . '/src/Controller/ManualController.tphp', "<?php\nnamespace {$ns}\\Controller;\nclass ManualController {}\n");
            file_put_contents($tmpDir . '/src/Controller/AliasedService.tphp', "<?php\nnamespace {$ns}\\Controller;\nclass AliasedService {}\n");
            file_put_contents($tmpDir . '/src/Controller/BaseController.tphp', "<?php\nnamespace {$ns}\\Controller;\nabstract class BaseController {}\n");
            file_put_contents($tmpDir . '/src/Controller/Contract.tphp', "<?php\nnamespace {$ns}\\Controller;\ninterface Contract {}\n");
            file_put_contents($tmpDir . '/src/Controller/Status.tphp', "<?php\nnamespace {$ns}\\Controller;\nenum Status: string { case Ok = 'ok'; }\n");
            file_put_contents($tmpDir . '/src/Controller/DomainError.tphp', "<?php\nnamespace {$ns}\\Controller;\nclass DomainError extends \\RuntimeException {}\n");
            file_put_contents($tmpDir . '/src/Controller/ExcludedDto.tphp', <<<TPHP
<?php

namespace {$ns}\Controller;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
class ExcludedDto
{
    public function __construct(public non-empty-string \$label) {}
}
TPHP);

            file_put_contents($tmpDir . '/src/Entity/User.tphp', "<?php\nnamespace {$ns}\\Entity;\nclass User {}\n");

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('.typephp.paths', []);
            $container->setParameter('.typephp.exclude', ['%kernel.project_dir%/src/Entity']);
            $container->setParameter('.typephp.dist_dir', null);

            $manualFqcn = $ns . '\\Controller\\ManualController';
            $manualDef = (new Definition($manualFqcn))->setAutowired(false)->setPublic(true);
            $container->setDefinition($manualFqcn, $manualDef);

            $aliasedFqcn = $ns . '\\Controller\\AliasedService';
            $container->setAlias($aliasedFqcn, $manualFqcn);

            (new RegisterTphpServicesPass())->process($container);

            $webFqcn = $ns . '\\Controller\\WebController';
            expect($container->hasDefinition($webFqcn))->toBeTrue()
                ->and($container->getDefinition($webFqcn)->isAutowired())->toBeTrue()
                ->and($container->getDefinition($webFqcn)->isAutoconfigured())->toBeTrue()
                ->and($container->getDefinition($manualFqcn))->toBe($manualDef)
                ->and($container->getDefinition($manualFqcn)->isAutowired())->toBeFalse()
                ->and($container->hasAlias($aliasedFqcn))->toBeTrue()
                ->and($container->hasDefinition($ns . '\\Controller\\BaseController'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\Controller\\Contract'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\Controller\\Status'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\Controller\\DomainError'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\Controller\\ExcludedDto'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\Entity\\User'))->toBeFalse()
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('falls back to typephp.php lang.paths and scans dist/ in prod mode (TPHP_USE_DIST=1) while skipping dist/autoload.php and mirrored excludes', function () {
        $tmpDir = symTestCreateDir('tphp-sym-prod');
        $ns = 'SymProd_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/dist/app/Controller', 0777, true);
            mkdir($tmpDir . '/dist/app/Entity', 0777, true);

            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'paths' => ['app/**'],
        'out_dir' => 'dist',
    ],
];
PHP);

            $prodCtrlFile = $tmpDir . '/dist/app/Controller/ProdController.php';
            $prodEntityFile = $tmpDir . '/dist/app/Entity/ProdUser.php';

            file_put_contents($prodCtrlFile, "<?php\ndeclare(strict_types=1);\nnamespace {$ns}\\Controller;\nclass ProdController {}\n");
            file_put_contents($prodEntityFile, "<?php\ndeclare(strict_types=1);\nnamespace {$ns}\\Entity;\nclass ProdUser {}\n");
            file_put_contents($tmpDir . '/dist/autoload.php', "<?php\ndeclare(strict_types=1);\nclass DistAutoloadDummy {}\n");

            require_once $prodCtrlFile;
            require_once $prodEntityFile;

            putenv('TPHP_USE_DIST=1');

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('.typephp.paths', []);
            $container->setParameter('.typephp.exclude', ['%kernel.project_dir%/app/Entity']);
            $container->setParameter('.typephp.dist_dir', null);

            (new RegisterTphpServicesPass())->process($container);

            expect($container->hasDefinition($ns . '\\Controller\\ProdController'))->toBeTrue()
                ->and($container->hasDefinition($ns . '\\Entity\\ProdUser'))->toBeFalse()
                ->and($container->hasDefinition('DistAutoloadDummy'))->toBeFalse()
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('no-ops cleanly when kernel.project_dir is absent or out_dir is null in prod mode', function () {
        $emptyContainer = new ContainerBuilder();
        (new RegisterTphpServicesPass())->process($emptyContainer);
        expect($emptyContainer->getDefinitions())->toHaveCount(1);

        $tmpDir = symTestCreateDir('tphp-sym-side');

        try {
            file_put_contents($tmpDir . '/typephp.php', "<?php\nreturn ['lang' => ['out_dir' => null]];\n");
            putenv('TPHP_USE_DIST=1');

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('.typephp.paths', []);
            $container->setParameter('.typephp.exclude', []);
            $container->setParameter('.typephp.dist_dir', null);

            (new RegisterTphpServicesPass())->process($container);
            expect($container->getDefinitions())->toHaveCount(1);
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });
});
