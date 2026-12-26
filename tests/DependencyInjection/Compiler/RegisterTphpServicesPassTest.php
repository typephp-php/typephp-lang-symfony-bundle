<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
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
            $container->addCompilerPass(new RegisterTphpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);

            $boundFqcn = $ns . '\\Controller\\BoundController';
            $noArgsFqcn = $ns . '\\Controller\\NoArgsController';

            $container->addCompilerPass(new class ($boundFqcn, $noArgsFqcn) implements CompilerPassInterface {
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
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 150);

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

    test('applies #[Lazy], #[Autoconfigure], and #[AutoconfigureTag] from abstract .tphp classes and interfaces in both JIT and prod dist modes', function () {
        $tmpDir = symTestCreateDir('tphp-sym-abstract-attrs');
        $ns = 'SymAbstractAttr_' . bin2hex(random_bytes(3));
        $distNs = 'SymAbstractDist_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Report', 0777, true);

            file_put_contents($tmpDir . '/src/Report/AbstractReport.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

use Symfony\Component\DependencyInjection\Attribute\Lazy;

#[Lazy]
abstract class AbstractReport {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/MidReport.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('app.report')]
abstract class MidReport extends AbstractReport {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/SalesReport.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

final class SalesReport extends MidReport {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/PlainPhpReport.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$ns}\Report;

final class PlainPhpReport extends AbstractReport {}
PHP);

            file_put_contents($tmpDir . '/src/Report/ExporterInterface.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(lazy: true, shared: false)]
interface ExporterInterface {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/CsvExporter.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

final class CsvExporter implements ExporterInterface {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/ExcludedAbstract.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\Lazy;

#[Exclude]
#[Lazy]
abstract class ExcludedAbstract {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/ChildOfExcluded.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

final class ChildOfExcluded extends ExcludedAbstract {}
TPHP);

            file_put_contents($tmpDir . '/src/Report/HelperTrait.tphp', <<<TPHP
<?php

namespace {$ns}\Report;

trait HelperTrait {}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();
            require_once $tmpDir . '/src/Report/PlainPhpReport.php';

            $salesFqcn = $ns . '\\Report\\SalesReport';
            $plainPhpFqcn = $ns . '\\Report\\PlainPhpReport';
            $csvFqcn = $ns . '\\Report\\CsvExporter';
            $excludedChildFqcn = $ns . '\\Report\\ChildOfExcluded';

            $container = new ContainerBuilder();
            $container->setParameter('kernel.project_dir', $tmpDir);
            $container->setParameter('kernel.environment', 'dev');
            $container->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $container->setParameter('.typephp.exclude', []);
            $container->setParameter('.typephp.dist_dir', null);

            // Simulate a plain .php child registered by Symfony's FileLoader
            $container->register($plainPhpFqcn, $plainPhpFqcn)
                ->setAutowired(true)
                ->setAutoconfigured(true)
                ->setPublic(true)
            ;

            $container->addCompilerPass(new RegisterTphpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
            $container->addCompilerPass(new class ([$salesFqcn, $csvFqcn, $excludedChildFqcn]) implements CompilerPassInterface {
                /**
                 * @param list<string> $ids
                 */
                public function __construct(private readonly array $ids)
                {
                }

                public function process(ContainerBuilder $container): void
                {
                    foreach ($this->ids as $id) {
                        $container->getDefinition($id)->setPublic(true);
                    }
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 150);

            $container->compile();

            expect($container->getDefinition($salesFqcn)->isLazy())->toBeTrue()
                ->and($container->getDefinition($salesFqcn)->hasTag('app.report'))->toBeTrue()
                ->and($container->getDefinition($plainPhpFqcn)->isLazy())->toBeTrue()
                ->and($container->getDefinition($csvFqcn)->isLazy())->toBeTrue()
                ->and($container->getDefinition($csvFqcn)->isShared())->toBeFalse()
                ->and($container->getDefinition($excludedChildFqcn)->isLazy())->toBeFalse()
                ->and($container->hasDefinition('.abstract.' . $ns . '\\Report\\AbstractReport'))->toBeFalse()
                ->and($container->hasDefinition('.abstract.' . $ns . '\\Report\\MidReport'))->toBeFalse()
                ->and($container->hasDefinition('.abstract.' . $ns . '\\Report\\ExporterInterface'))->toBeFalse()
                ->and($container->hasDefinition('.abstract.' . $ns . '\\Report\\HelperTrait'))->toBeFalse()
            ;

            // Verify prod AOT (dist/) mode as well
            mkdir($tmpDir . '/dist/src/Report', 0777, true);
            $distAbstract = $tmpDir . '/dist/src/Report/DistAbstractReport.php';
            $distChild = $tmpDir . '/dist/src/Report/DistSalesReport.php';

            file_put_contents($distAbstract, <<<PHP
<?php

declare(strict_types=1);

namespace {$distNs}\Report;

use Symfony\Component\DependencyInjection\Attribute\Lazy;

#[Lazy]
abstract class DistAbstractReport {}
PHP);

            file_put_contents($distChild, <<<PHP
<?php

declare(strict_types=1);

namespace {$distNs}\Report;

final class DistSalesReport extends DistAbstractReport {}
PHP);

            require_once $distAbstract;
            require_once $distChild;
            putenv('TPHP_USE_DIST=1');

            $distChildFqcn = $distNs . '\\Report\\DistSalesReport';
            $prodContainer = new ContainerBuilder();
            $prodContainer->setParameter('kernel.project_dir', $tmpDir);
            $prodContainer->setParameter('kernel.environment', 'prod');
            $prodContainer->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $prodContainer->setParameter('.typephp.exclude', []);
            $prodContainer->setParameter('.typephp.dist_dir', $tmpDir . '/dist');

            $prodContainer->addCompilerPass(new RegisterTphpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
            $prodContainer->addCompilerPass(new class ($distChildFqcn) implements CompilerPassInterface {
                public function __construct(private readonly string $id)
                {
                }

                public function process(ContainerBuilder $container): void
                {
                    $container->getDefinition($this->id)->setPublic(true);
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 150);

            $prodContainer->compile();

            expect($prodContainer->getDefinition($distChildFqcn)->isLazy())->toBeTrue()
                ->and($prodContainer->hasDefinition('.abstract.' . $distNs . '\\Report\\DistAbstractReport'))->toBeFalse()
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('honors #[When] and #[WhenNot] on concrete and abstract .tphp classes and throws on conflicting attributes', function () {
        $tmpDir = symTestCreateDir('tphp-sym-when');
        $ns = 'SymWhen_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Env', 0777, true);

            file_put_contents($tmpDir . '/src/Env/DevOrTestService.tphp', <<<TPHP
<?php

namespace {$ns}\Env;

use Symfony\Component\DependencyInjection\Attribute\When;

#[When(env: 'dev')]
#[When(env: 'test')]
final class DevOrTestService {}
TPHP);

            file_put_contents($tmpDir . '/src/Env/NotProdService.tphp', <<<TPHP
<?php

namespace {$ns}\Env;

use Symfony\Component\DependencyInjection\Attribute\WhenNot;

#[WhenNot(env: 'prod')]
final class NotProdService {}
TPHP);

            file_put_contents($tmpDir . '/src/Env/NeverService.tphp', <<<TPHP
<?php

namespace {$ns}\Env;

use Symfony\Component\DependencyInjection\Attribute\When;

#[When(env: 'never')]
final class NeverService {}
TPHP);

            file_put_contents($tmpDir . '/src/Env/DevOnlyLazyBase.tphp', <<<TPHP
<?php

namespace {$ns}\Env;

use Symfony\Component\DependencyInjection\Attribute\Lazy;
use Symfony\Component\DependencyInjection\Attribute\When;

#[When(env: 'dev')]
#[Lazy]
abstract class DevOnlyLazyBase {}
TPHP);

            file_put_contents($tmpDir . '/src/Env/ChildOfDevLazy.tphp', <<<TPHP
<?php

namespace {$ns}\Env;

final class ChildOfDevLazy extends DevOnlyLazyBase {}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $buildForEnv = static function (string $env) use ($tmpDir, $ns): ContainerBuilder {
                $c = new ContainerBuilder();
                $c->setParameter('kernel.project_dir', $tmpDir);
                $c->setParameter('kernel.environment', $env);
                $c->setParameter('.typephp.paths', [$tmpDir . '/src']);
                $c->setParameter('.typephp.exclude', []);
                $c->setParameter('.typephp.dist_dir', null);

                $c->addCompilerPass(new RegisterTphpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
                $c->addCompilerPass(new class ($ns . '\\Env\\ChildOfDevLazy') implements CompilerPassInterface {
                    public function __construct(private readonly string $childId)
                    {
                    }

                    public function process(ContainerBuilder $container): void
                    {
                        foreach ($container->getDefinitions() as $id => $def) {
                            if (str_starts_with($id, \dirname(str_replace('\\', '/', $this->childId))) || $id === $this->childId) {
                                $def->setPublic(true);
                            }
                        }
                    }
                }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 150);

                return $c;
            };

            $devContainer = $buildForEnv('dev');
            (new RegisterTphpServicesPass())->process($devContainer);
            expect($devContainer->hasDefinition($ns . '\\Env\\DevOrTestService'))->toBeTrue()
                ->and($devContainer->hasDefinition($ns . '\\Env\\NotProdService'))->toBeTrue()
                ->and($devContainer->hasDefinition($ns . '\\Env\\NeverService'))->toBeFalse()
                ->and($devContainer->hasDefinition('.abstract.' . $ns . '\\Env\\DevOnlyLazyBase'))->toBeTrue()
            ;

            $prodCompiled = new ContainerBuilder();
            $prodCompiled->setParameter('kernel.project_dir', $tmpDir);
            $prodCompiled->setParameter('kernel.environment', 'prod');
            $prodCompiled->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $prodCompiled->setParameter('.typephp.exclude', []);
            $prodCompiled->setParameter('.typephp.dist_dir', null);
            $prodCompiled->addCompilerPass(new RegisterTphpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 200);
            $prodCompiled->addCompilerPass(new class ($ns . '\\Env\\ChildOfDevLazy') implements CompilerPassInterface {
                public function __construct(private readonly string $id)
                {
                }

                public function process(ContainerBuilder $container): void
                {
                    $container->getDefinition($this->id)->setPublic(true);
                }
            }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 150);
            $prodCompiled->compile();

            expect($prodCompiled->hasDefinition($ns . '\\Env\\DevOrTestService'))->toBeFalse()
                ->and($prodCompiled->hasDefinition($ns . '\\Env\\NotProdService'))->toBeFalse()
                ->and($prodCompiled->hasDefinition($ns . '\\Env\\NeverService'))->toBeFalse()
                ->and($prodCompiled->getDefinition($ns . '\\Env\\ChildOfDevLazy')->isLazy())->toBeFalse()
            ;

            file_put_contents($tmpDir . '/src/Env/ConflictingWhen.tphp', <<<TPHP
<?php

namespace {$ns}\Env;

use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;

#[When(env: 'dev')]
#[WhenNot(env: 'prod')]
final class ConflictingWhen {}
TPHP);

            $conflictContainer = new ContainerBuilder();
            $conflictContainer->setParameter('kernel.project_dir', $tmpDir);
            $conflictContainer->setParameter('kernel.environment', 'dev');
            $conflictContainer->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $conflictContainer->setParameter('.typephp.exclude', []);
            $conflictContainer->setParameter('.typephp.dist_dir', null);

            expect(static fn () => (new RegisterTphpServicesPass())->process($conflictContainer))
                ->toThrow(LogicException::class, 'cannot have both #[When] and #[WhenNot] attributes')
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('processes #[AsAlias] attributes including single-interface shorthand, public, when, and Symfony 8.1+ target', function () {
        $tmpDir = symTestCreateDir('tphp-sym-asalias');
        $ns = 'SymAsAlias_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Alias', 0777, true);

            file_put_contents($tmpDir . '/src/Alias/FormatterInterface.tphp', "<?php\nnamespace {$ns}\\Alias;\ninterface FormatterInterface {}\n");
            file_put_contents($tmpDir . '/src/Alias/GatewayInterface.tphp', "<?php\nnamespace {$ns}\\Alias;\ninterface GatewayInterface {}\n");

            file_put_contents($tmpDir . '/src/Alias/TextFormatter.tphp', <<<TPHP
<?php

namespace {$ns}\Alias;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(public: true)]
#[AsAlias(id: 'app.formatter.test', when: 'test')]
final class TextFormatter implements FormatterInterface {}
TPHP);

            file_put_contents($tmpDir . '/src/Alias/HtmlFormatter.tphp', <<<TPHP
<?php

namespace {$ns}\Alias;

final class HtmlFormatter implements FormatterInterface {}
TPHP);

            file_put_contents($tmpDir . '/src/Alias/StripeGateway.tphp', <<<TPHP
<?php

namespace {$ns}\Alias;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(id: GatewayInterface::class, when: 'prod')]
final class StripeGateway implements GatewayInterface {}
TPHP);

            file_put_contents($tmpDir . '/src/Alias/FakeGateway.tphp', <<<TPHP
<?php

namespace {$ns}\Alias;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(id: GatewayInterface::class, when: ['dev', 'test'])]
final class FakeGateway implements GatewayInterface {}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $testContainer = new ContainerBuilder();
            $testContainer->setParameter('kernel.project_dir', $tmpDir);
            $testContainer->setParameter('kernel.environment', 'test');
            $testContainer->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $testContainer->setParameter('.typephp.exclude', []);
            $testContainer->setParameter('.typephp.dist_dir', null);

            (new RegisterTphpServicesPass())->process($testContainer);

            $formatterIface = $ns . '\\Alias\\FormatterInterface';
            $gatewayIface = $ns . '\\Alias\\GatewayInterface';

            expect($testContainer->hasAlias($formatterIface))->toBeTrue()
                ->and((string) $testContainer->getAlias($formatterIface))->toBe($ns . '\\Alias\\TextFormatter')
                ->and($testContainer->getAlias($formatterIface)->isPublic())->toBeTrue()
                ->and($testContainer->hasAlias('app.formatter.test'))->toBeTrue()
                ->and((string) $testContainer->getAlias('app.formatter.test'))->toBe($ns . '\\Alias\\TextFormatter')
                ->and($testContainer->hasAlias($gatewayIface))->toBeTrue()
                ->and((string) $testContainer->getAlias($gatewayIface))->toBe($ns . '\\Alias\\FakeGateway')
            ;

            $prodContainer = new ContainerBuilder();
            $prodContainer->setParameter('kernel.project_dir', $tmpDir);
            $prodContainer->setParameter('kernel.environment', 'prod');
            $prodContainer->setParameter('.typephp.paths', [$tmpDir . '/src']);
            $prodContainer->setParameter('.typephp.exclude', []);
            $prodContainer->setParameter('.typephp.dist_dir', null);

            (new RegisterTphpServicesPass())->process($prodContainer);

            expect($prodContainer->hasAlias('app.formatter.test'))->toBeFalse()
                ->and((string) $prodContainer->getAlias($gatewayIface))->toBe($ns . '\\Alias\\StripeGateway')
            ;

            if (property_exists(AsAlias::class, 'target')) {
                $targetDir = symTestCreateDir('tphp-sym-asalias-target');
                $targetNs = 'SymAsAliasTarget_' . bin2hex(random_bytes(3));

                try {
                    mkdir($targetDir . '/src', 0777, true);
                    file_put_contents($targetDir . '/src/StorageInterface.tphp', "<?php\nnamespace {$targetNs};\ninterface StorageInterface {}\n");
                    file_put_contents($targetDir . '/src/ImageStorage.tphp', <<<TPHP
<?php

namespace {$targetNs};

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(StorageInterface::class, target: 'image')]
final class ImageStorage implements StorageInterface {}
TPHP);

                    Lang::addPsr4($targetNs . '\\', $targetDir . '/src');
                    Lang::boot();

                    $targetContainer = new ContainerBuilder();
                    $targetContainer->setParameter('kernel.project_dir', $targetDir);
                    $targetContainer->setParameter('kernel.environment', 'dev');
                    $targetContainer->setParameter('.typephp.paths', [$targetDir . '/src']);
                    $targetContainer->setParameter('.typephp.exclude', []);
                    $targetContainer->setParameter('.typephp.dist_dir', null);

                    (new RegisterTphpServicesPass())->process($targetContainer);

                    $targetAliasId = $targetNs . '\\StorageInterface $image';
                    expect($targetContainer->hasAlias($targetAliasId))->toBeTrue()
                        ->and((string) $targetContainer->getAlias($targetAliasId))->toBe($targetNs . '\\ImageStorage')
                    ;
                } finally {
                    symTestRemoveDir($targetDir);
                }
            }
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });

    test('throws LogicException on ambiguous #[AsAlias] without id or duplicate #[AsAlias] definitions', function () {
        $tmpDir = symTestCreateDir('tphp-sym-asalias-err');
        $ns = 'SymAsAliasErr_' . bin2hex(random_bytes(3));

        try {
            mkdir($tmpDir . '/src/Ambiguous', 0777, true);
            mkdir($tmpDir . '/src/Duplicate', 0777, true);

            file_put_contents($tmpDir . '/src/Ambiguous/AInterface.tphp', "<?php\nnamespace {$ns}\\Ambiguous;\ninterface AInterface {}\n");
            file_put_contents($tmpDir . '/src/Ambiguous/BInterface.tphp', "<?php\nnamespace {$ns}\\Ambiguous;\ninterface BInterface {}\n");
            file_put_contents($tmpDir . '/src/Ambiguous/MultiImpl.tphp', <<<TPHP
<?php

namespace {$ns}\Ambiguous;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias]
final class MultiImpl implements AInterface, BInterface {}
TPHP);

            file_put_contents($tmpDir . '/src/Duplicate/First.tphp', <<<TPHP
<?php

namespace {$ns}\Duplicate;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(id: 'app.dup')]
final class First {}
TPHP);

            file_put_contents($tmpDir . '/src/Duplicate/Second.tphp', <<<TPHP
<?php

namespace {$ns}\Duplicate;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(id: 'app.dup')]
final class Second {}
TPHP);

            Lang::addPsr4($ns . '\\', $tmpDir . '/src');
            Lang::boot();

            $ambContainer = new ContainerBuilder();
            $ambContainer->setParameter('kernel.project_dir', $tmpDir);
            $ambContainer->setParameter('.typephp.paths', [$tmpDir . '/src/Ambiguous']);
            $ambContainer->setParameter('.typephp.exclude', []);
            $ambContainer->setParameter('.typephp.dist_dir', null);

            expect(static fn () => (new RegisterTphpServicesPass())->process($ambContainer))
                ->toThrow(LogicException::class, 'Alias cannot be automatically determined')
            ;

            $dupContainer = new ContainerBuilder();
            $dupContainer->setParameter('kernel.project_dir', $tmpDir);
            $dupContainer->setParameter('.typephp.paths', [$tmpDir . '/src/Duplicate']);
            $dupContainer->setParameter('.typephp.exclude', []);
            $dupContainer->setParameter('.typephp.dist_dir', null);

            expect(static fn () => (new RegisterTphpServicesPass())->process($dupContainer))
                ->toThrow(LogicException::class, 'has already been defined with the #[AsAlias] attribute')
            ;
        } finally {
            symTestRemoveDir($tmpDir);
        }
    });
});
