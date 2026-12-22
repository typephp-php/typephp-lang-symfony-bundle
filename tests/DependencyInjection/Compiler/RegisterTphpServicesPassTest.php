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

    test('aliases singly-implemented userland interfaces while skipping ambiguous, internal, autoconfigured, and already-aliased interfaces', function () {
        $tmpDir = symTestCreateDir('tphp-sym-ifaces');
        $ns = 'SymIface_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Service', 0777, true);

            file_put_contents($tmpDir . '/src/Service/UserRepoInterface.tphp', "<?php\nnamespace {$ns}\\Service;\ninterface UserRepoInterface {}\n");
            file_put_contents($tmpDir . '/src/Service/NotifierInterface.tphp', "<?php\nnamespace {$ns}\\Service;\ninterface NotifierInterface {}\n");
            file_put_contents($tmpDir . '/src/Service/FrameworkMarker.tphp', "<?php\nnamespace {$ns}\\Service;\ninterface FrameworkMarker {}\n");
            file_put_contents($tmpDir . '/src/Service/PreAliasedInterface.tphp', "<?php\nnamespace {$ns}\\Service;\ninterface PreAliasedInterface {}\n");

            file_put_contents($tmpDir . '/src/Service/UserRepo.tphp', <<<TPHP
<?php

namespace {$ns}\Service;

class UserRepo implements UserRepoInterface, FrameworkMarker, PreAliasedInterface, \Stringable
{
    public function __toString(): string { return 'repo'; }
}
TPHP);

            file_put_contents($tmpDir . '/src/Service/EmailNotifier.tphp', "<?php\nnamespace {$ns}\\Service;\nclass EmailNotifier implements NotifierInterface {}\n");
            file_put_contents($tmpDir . '/src/Service/SmsNotifier.tphp', "<?php\nnamespace {$ns}\\Service;\nclass SmsNotifier implements NotifierInterface {}\n");

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $container->setParameter('.typephp.exclude', []);
            $container->setParameter('.typephp.dist_dir', null);

            $container->registerForAutoconfiguration($ns . '\\Service\\FrameworkMarker')->addTag('app.marker');
            $container->setAlias($ns . '\\Service\\PreAliasedInterface', 'custom.service');

            (new RegisterTphpServicesPass())->process($container);

            $userRepoIface = $ns . '\\Service\\UserRepoInterface';
            $userRepoClass = $ns . '\\Service\\UserRepo';

            expect($container->hasAlias($userRepoIface))->toBeTrue()
                ->and((string) $container->getAlias($userRepoIface))->toBe($userRepoClass)
                ->and($container->getAlias($userRepoIface)->isPublic())->toBeFalse()
                ->and($container->hasAlias($ns . '\\Service\\NotifierInterface'))->toBeFalse()
                ->and($container->hasAlias($ns . '\\Service\\FrameworkMarker'))->toBeFalse()
                ->and($container->hasAlias(Stringable::class))->toBeFalse()
                ->and((string) $container->getAlias($ns . '\\Service\\PreAliasedInterface'))->toBe('custom.service')
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('honors trailing glob excludes (/** and /*), inherits typephp.php lang.exclude, and skips KernelInterface subclasses', function () {
        $tmpDir = symTestCreateDir('tphp-sym-excludes');
        $ns = 'SymExcl_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Controller', 0777, true);
            mkdir($tmpDir . '/src/Dto', 0777, true);
            mkdir($tmpDir . '/src/ValueObject', 0777, true);
            mkdir($tmpDir . '/src/Generated', 0777, true);

            file_put_contents($tmpDir . '/typephp.php', <<<'PHP'
<?php

return [
    'lang' => [
        'paths' => ['src/**'],
        'exclude' => ['vendor/**', 'src/Generated/**'],
    ],
];
PHP);

            file_put_contents($tmpDir . '/src/Controller/ApiController.tphp', "<?php\nnamespace {$ns}\\Controller;\nclass ApiController {}\n");
            file_put_contents($tmpDir . '/src/Dto/OrderDto.tphp', "<?php\nnamespace {$ns}\\Dto;\nclass OrderDto {}\n");
            file_put_contents($tmpDir . '/src/ValueObject/Money.tphp', "<?php\nnamespace {$ns}\\ValueObject;\nclass Money {}\n");
            file_put_contents($tmpDir . '/src/Generated/AutoStub.tphp', "<?php\nnamespace {$ns}\\Generated;\nclass AutoStub {}\n");
            file_put_contents($tmpDir . '/src/CustomKernel.tphp', <<<TPHP
<?php

namespace {$ns};

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\HttpKernel\Kernel;

class CustomKernel extends Kernel
{
    public function registerBundles(): iterable { return []; }
    public function registerContainerConfiguration(LoaderInterface \$loader): void {}
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('.typephp.paths', []);
            $container->setParameter('.typephp.exclude', [
                '%kernel.project_dir%/src/Dto/**',
                '%kernel.project_dir%/src/ValueObject/*',
            ]);
            $container->setParameter('.typephp.dist_dir', null);

            (new RegisterTphpServicesPass())->process($container);

            expect($container->hasDefinition($ns . '\\Controller\\ApiController'))->toBeTrue()
                ->and($container->hasDefinition($ns . '\\Dto\\OrderDto'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\ValueObject\\Money'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\Generated\\AutoStub'))->toBeFalse()
                ->and($container->hasDefinition($ns . '\\CustomKernel'))->toBeFalse()
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('applies configured bind defaults (params, @service refs, and @@ literals) through full Symfony container compilation without failing on unused bindings', function () {
        $tmpDir = symTestCreateDir('tphp-sym-bind');
        $ns = 'SymBind_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Controller', 0777, true);

            file_put_contents($tmpDir . '/src/Controller/BoundController.tphp', <<<TPHP
<?php

namespace {$ns}\Controller;

use stdClass;

class BoundController
{
    public function __construct(
        public non-empty-string \$projectDir,
        public stdClass \$helper,
        public non-empty-string \$handle,
    ) {}
}
TPHP);

            file_put_contents($tmpDir . '/src/Controller/NoArgsController.tphp', <<<TPHP
<?php

namespace {$ns}\Controller;

class NoArgsController
{
    public function __construct() {}
}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $container->setParameter('.typephp.exclude', []);
            $container->setParameter('.typephp.dist_dir', null);
            $container->setParameter('.typephp.bind', [
                'string $projectDir' => '%kernel.project_dir%',
                '$helper' => '@app.helper',
                'string $handle' => '@@typephp',
            ]);

            $container->register('app.helper', stdClass::class)->setPublic(true);
            $container->addCompilerPass(new RegisterTphpServicesPass(), Symfony\Component\DependencyInjection\Compiler\PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);

            $boundFqcn = $ns . '\\Controller\\BoundController';
            $noArgsFqcn = $ns . '\\Controller\\NoArgsController';

            $container->addCompilerPass(new class ($boundFqcn, $noArgsFqcn) implements Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface {
                public function __construct(
                    private readonly string $a,
                    private readonly string $b,
                ) {
                }

                public function process(ContainerBuilder $container): void
                {
                    $container->getDefinition($this->a)->setPublic(true);
                    $container->getDefinition($this->b)->setPublic(true);
                }
            }, Symfony\Component\DependencyInjection\Compiler\PassConfig::TYPE_BEFORE_OPTIMIZATION, 150);

            $container->compile();

            $bound = $container->get($boundFqcn);
            $helper = $container->get('app.helper');

            expect($bound)->toBeInstanceOf($boundFqcn)
                ->and($bound->projectDir)->toBe($tmpDir)
                ->and($bound->helper)->toBe($helper)
                ->and($bound->handle)->toBe('@typephp')
                ->and($container->get($noArgsFqcn))->toBeInstanceOf($noArgsFqcn)
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });
});
