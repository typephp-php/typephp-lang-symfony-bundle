<?php

declare(strict_types=1);

namespace TypePHP\Symfony\DependencyInjection\Compiler;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;
use TypePHP\Symfony\Internal\SymbolScanner;

/**
 * Registers concrete `.tphp` classes (dev JIT) or compiled `dist/` `.php` classes (prod AOT)
 * as autowired + autoconfigured Symfony services so `routing.controllers`, `#[Route]`,
 * `#[AsCommand]`, `#[AsEventListener]`, `#[Lazy]`, `#[Autoconfigure]`, `#[When]`, `#[WhenNot]`,
 * and `#[AsAlias]` work without manual `Kernel.php` or `services.yaml` entries.
 */
final class RegisterTphpServicesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (! $container->hasParameter('kernel.project_dir')) {
            return;
        }

        $rawProjectDir = $container->getParameter('kernel.project_dir');
        if (! \is_string($rawProjectDir) || $rawProjectDir === '') {
            return;
        }
        $projectDir = self::normalizePath($rawProjectDir);

        $typephpConfig = self::readTypePhpConfig($projectDir, $container);
        $scanDirs = self::resolveScanDirectories($container, $projectDir, $typephpConfig);
        $excludes = self::resolveExcludes($container, $projectDir, $typephpConfig);
        $distDir = self::resolveDistDir($container, $projectDir, $typephpConfig);
        $bindings = self::resolveBindings($container);
        $env = self::resolveEnvironment($container);

        $jitActive = self::isTphpJitActive();

        /** @var list<class-string> $registeredClasses */
        $registeredClasses = [];
        /** @var array<string, Alias> $asAliases */
        $asAliases = [];
        /** @var array<string, string> $aliasedTargets */
        $aliasedTargets = [];

        if ($jitActive) {
            foreach ($scanDirs as $dir) {
                if (! is_dir($dir)) {
                    continue;
                }

                $container->addResource(new DirectoryResource($dir, '/\.tphp$/'));
                $this->registerFromDirectory(
                    $container,
                    $dir,
                    'tphp',
                    $excludes,
                    $distDir,
                    $registeredClasses,
                    $bindings,
                    $env,
                    $asAliases,
                    $aliasedTargets,
                );
            }

            self::applyAsAliases($container, $asAliases);
            $this->registerSinglyImplementedInterfaces($container, $registeredClasses);

            return;
        }

        if ($distDir === null || ! is_dir($distDir)) {
            return;
        }

        $distExcludes = self::mirrorPathsIntoDist($excludes, $projectDir, $distDir);
        $allExcludes = array_values(array_unique([...$excludes, ...$distExcludes, $distDir . '/autoload.php']));

        foreach ($scanDirs as $dir) {
            $mappedDist = self::mapDirToDist($dir, $projectDir, $distDir);
            if ($mappedDist === null || ! is_dir($mappedDist)) {
                continue;
            }

            $container->addResource(new DirectoryResource($mappedDist, '/\.php$/'));
            $this->registerFromDirectory(
                $container,
                $mappedDist,
                'php',
                $allExcludes,
                $distDir,
                $registeredClasses,
                $bindings,
                $env,
                $asAliases,
                $aliasedTargets,
            );
        }

        self::applyAsAliases($container, $asAliases);
        $this->registerSinglyImplementedInterfaces($container, $registeredClasses);
    }

    /**
     * @param list<string> $excludes
     * @param list<class-string> $registeredClasses
     * @param array<string, BoundArgument> $bindings
     * @param array<string, Alias> $asAliases
     * @param array<string, string> $aliasedTargets
     */
    private function registerFromDirectory(
        ContainerBuilder $container,
        string $directory,
        string $extension,
        array $excludes,
        ?string $distDir,
        array &$registeredClasses,
        array $bindings,
        ?string $env,
        array &$asAliases,
        array &$aliasedTargets,
    ): void {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            if (strtolower($file->getExtension()) !== $extension) {
                continue;
            }

            $path = self::normalizePath($file->getPathname());
            if ($distDir !== null && $extension === 'tphp' && self::isInsidePath($path, $distDir)) {
                continue;
            }

            if (self::isExcluded($path, $excludes)) {
                continue;
            }

            $source = @file_get_contents($path);
            if (! \is_string($source) || $source === '') {
                continue;
            }

            $container->addResource(new FileResource($path));

            foreach (SymbolScanner::extractDeclaredSymbols($source) as $fqcn) {
                if ($container->hasDefinition($fqcn) || $container->hasAlias($fqcn)) {
                    continue;
                }

                $ref = $container->getReflectionClass($fqcn, throw: false);
                if (
                    $ref === null
                    || $ref->isTrait()
                    || $ref->isEnum()
                    || $ref->implementsInterface(Throwable::class)
                    || $ref->implementsInterface(KernelInterface::class)
                    || $ref->getAttributes(Exclude::class) !== []
                ) {
                    continue;
                }

                if ($env !== null && self::isExcludedByEnvironment($ref, $fqcn, $env)) {
                    continue;
                }

                if ($ref->isAbstract() || $ref->isInterface()) {
                    $abstractId = '.abstract.' . $fqcn;
                    if (! $container->hasDefinition($abstractId)) {
                        $container->register($abstractId, $fqcn)
                            ->setAbstract(true)
                            ->setAutowired(true)
                            ->setAutoconfigured(true)
                            ->addTag('container.excluded', ['source' => 'because the class is abstract'])
                        ;
                    }

                    continue;
                }

                $definition = $container->register($fqcn, $fqcn)
                    ->setAutowired(true)
                    ->setAutoconfigured(true)
                ;

                if ($bindings !== []) {
                    $definition->setBindings($bindings);
                }

                /** @var class-string $fqcn */
                $registeredClasses[] = $fqcn;

                self::collectAsAliases($container, $ref, $fqcn, $env, $asAliases, $aliasedTargets);
            }
        }
    }

    /**
     * Evaluates repeatable `#[When]` / `#[WhenNot]` class attributes against the active
     * Symfony environment (matching `FileLoader::registerClasses()`).
     *
     * @param ReflectionClass<object> $ref
     */
    private static function isExcludedByEnvironment(ReflectionClass $ref, string $fqcn, string $env): bool
    {
        $whenAttributes = $ref->getAttributes(When::class, ReflectionAttribute::IS_INSTANCEOF);
        $whenNotAttributes = $ref->getAttributes(WhenNot::class, ReflectionAttribute::IS_INSTANCEOF);

        if ($whenAttributes !== [] && $whenNotAttributes !== []) {
            throw new LogicException(\sprintf('The "%s" class cannot have both #[When] and #[WhenNot] attributes.', $fqcn));
        }

        if ($whenAttributes !== []) {
            foreach ($whenAttributes as $attr) {
                if ($attr->newInstance()->env === $env) {
                    return false;
                }
            }

            return true;
        }

        foreach ($whenNotAttributes as $attr) {
            if ($attr->newInstance()->env === $env) {
                return true;
            }
        }

        return false;
    }

    /**
     * Processes repeatable `#[AsAlias]` attributes on concrete services (matching
     * `FileLoader::registerClasses()`, including single-interface inference, `when`,
     * and Symfony 8.1+ `target` named aliases).
     *
     * @param ReflectionClass<object> $ref
     * @param array<string, Alias> $asAliases
     * @param array<string, string> $aliasedTargets
     */
    private static function collectAsAliases(
        ContainerBuilder $container,
        ReflectionClass $ref,
        string $fqcn,
        ?string $env,
        array &$asAliases,
        array &$aliasedTargets,
    ): void {
        $attributes = $ref->getAttributes(AsAlias::class, ReflectionAttribute::IS_INSTANCEOF);
        if ($attributes === []) {
            return;
        }

        $interfaces = $ref->getInterfaceNames();
        $defaultAlias = \count($interfaces) === 1 ? $interfaces[0] : null;

        foreach ($attributes as $attr) {
            $attribute = $attr->newInstance();
            $alias = $attribute->id ?? $defaultAlias;
            $public = $attribute->public;

            if ($alias === null) {
                throw new LogicException(\sprintf(
                    'Alias cannot be automatically determined for class "%s". If you have used the #[AsAlias] attribute with a class implementing multiple interfaces, add the interface you want to alias to the first parameter of #[AsAlias].',
                    $fqcn,
                ));
            }

            if ($attribute->when !== [] && ! \in_array($env, $attribute->when, true)) {
                continue;
            }

            $attrVars = get_object_vars($attribute);
            $target = isset($attrVars['target']) && \is_string($attrVars['target']) && $attrVars['target'] !== ''
                ? $attrVars['target']
                : null;

            if ($target === null) {
                if (isset($asAliases[$alias])) {
                    throw new LogicException(\sprintf(
                        'The "%s" alias has already been defined with the #[AsAlias] attribute in "%s".',
                        $alias,
                        (string) $asAliases[$alias],
                    ));
                }

                $asAliases[$alias] = new Alias($fqcn, $public);

                continue;
            }

            if ($public) {
                throw new LogicException(\sprintf('#[AsAlias] attributes with a target cannot be public in "%s".', $fqcn));
            }

            $parsedName = (new Target($target))->getParsedName();
            $targetKey = $alias . ' $' . $parsedName;
            if (isset($aliasedTargets[$targetKey])) {
                throw new LogicException(\sprintf(
                    'The "%s" alias has already been defined with the #[AsAlias] attribute in "%s".',
                    $targetKey,
                    $aliasedTargets[$targetKey],
                ));
            }

            $container->registerAliasForArgument($fqcn, $alias, $target);
            $aliasedTargets[$targetKey] = $fqcn;
        }
    }

    /**
     * @param array<string, Alias> $asAliases
     */
    private static function applyAsAliases(ContainerBuilder $container, array $asAliases): void
    {
        foreach ($asAliases as $alias => $aliasDefinition) {
            $container->setAlias($alias, $aliasDefinition);
        }
    }

    /**
     * Registers private aliases for userland interfaces implemented by exactly one concrete service
     * in the container (matching Symfony's FileLoader::registerClasses() behavior).
     *
     * @param list<class-string> $registeredClasses
     */
    private function registerSinglyImplementedInterfaces(ContainerBuilder $container, array $registeredClasses): void
    {
        if ($registeredClasses === []) {
            return;
        }

        $autoconfigured = $container->getAutoconfiguredInstanceof();

        /** @var array<string, true> $candidateInterfaces */
        $candidateInterfaces = [];
        foreach ($registeredClasses as $class) {
            $ref = $container->getReflectionClass($class, throw: false);
            if ($ref === null) {
                continue;
            }

            foreach ($ref->getInterfaceNames() as $iface) {
                if (
                    isset($autoconfigured[$iface])
                    || $container->hasDefinition($iface)
                    || $container->hasAlias($iface)
                ) {
                    continue;
                }

                $ifaceRef = $container->getReflectionClass($iface, throw: false);
                if ($ifaceRef === null || $ifaceRef->isInternal()) {
                    continue;
                }

                $candidateInterfaces[$iface] = true;
            }
        }

        if ($candidateInterfaces === []) {
            return;
        }

        /** @var array<string, list<string>> $implementors */
        $implementors = [];
        foreach ($container->getDefinitions() as $serviceId => $definition) {
            if ($definition->isAbstract() || $definition->isSynthetic()) {
                continue;
            }
            $class = $definition->getClass();
            if ($class === null || ! class_exists($class, false)) {
                continue;
            }

            $ref = $container->getReflectionClass($class, throw: false);
            if ($ref === null || $ref->isAbstract()) {
                continue;
            }

            foreach ($ref->getInterfaceNames() as $iface) {
                if (isset($candidateInterfaces[$iface])) {
                    $implementors[$iface][] = $serviceId;
                }
            }
        }

        foreach ($implementors as $iface => $serviceIds) {
            if (\count($serviceIds) === 1) {
                $container->setAlias($iface, $serviceIds[0])->setPublic(false);
            }
        }
    }

    private static function resolveEnvironment(ContainerBuilder $container): ?string
    {
        if (! $container->hasParameter('kernel.environment')) {
            return null;
        }

        $rawEnv = $container->getParameter('kernel.environment');

        return (\is_string($rawEnv) && $rawEnv !== '') ? $rawEnv : null;
    }

    /**
     * @return array<string, BoundArgument>
     */
    private static function resolveBindings(ContainerBuilder $container): array
    {
        if (! $container->hasParameter('.typephp.bind')) {
            return [];
        }

        $rawBindings = $container->getParameter('.typephp.bind');
        if (! \is_array($rawBindings) || $rawBindings === []) {
            return [];
        }

        /** @var array<string, BoundArgument> $bindings */
        $bindings = [];

        foreach ($rawBindings as $key => $value) {
            if (! \is_string($key) || trim($key) === '') {
                continue;
            }

            if (\is_string($value)) {
                if (str_starts_with($value, '@@')) {
                    $value = substr($value, 1);
                } elseif (str_starts_with($value, '@') && \strlen($value) > 1) {
                    $value = new Reference(substr($value, 1));
                }
            }

            $bindings[trim($key)] = new BoundArgument($value, false, BoundArgument::DEFAULTS_BINDING);
        }

        return $bindings;
    }

    private static function isTphpJitActive(): bool
    {
        if (getenv('TPHP_USE_DIST') === '1') {
            return false;
        }

        if (! class_exists(\TypePHP\Lang\Internal\Autoload\TphpAutoloader::class, false)) {
            return false;
        }

        return \TypePHP\Lang\Internal\Autoload\TphpAutoloader::isRegistered();
    }

    /**
     * @return array<mixed, mixed>
     */
    private static function readTypePhpConfig(string $projectDir, ContainerBuilder $container): array
    {
        $configFile = $projectDir . '/typephp.php';
        if (! is_file($configFile)) {
            return [];
        }

        $container->addResource(new FileResource($configFile));
        $loaded = @include $configFile;

        return \is_array($loaded) ? $loaded : [];
    }

    /**
     * @param array<mixed, mixed> $typephpConfig
     *
     * @return list<string>
     */
    private static function resolveScanDirectories(
        ContainerBuilder $container,
        string $projectDir,
        array $typephpConfig,
    ): array {
        $bag = $container->getParameterBag();
        $rawPaths = $container->hasParameter('.typephp.paths')
            ? $bag->resolveValue($container->getParameter('.typephp.paths'))
            : [];

        /** @var list<string> $dirs */
        $dirs = [];

        if (\is_array($rawPaths) && $rawPaths !== []) {
            foreach ($rawPaths as $entry) {
                if (\is_string($entry) && trim($entry) !== '') {
                    $dirs[] = self::resolveProjectPath($entry, $projectDir);
                }
            }

            return array_values(array_unique($dirs));
        }

        $langSection = \is_array($typephpConfig['lang'] ?? null) ? $typephpConfig['lang'] : [];
        $langPaths = \is_array($langSection['paths'] ?? null) ? $langSection['paths'] : [];

        foreach ($langPaths as $pattern) {
            if (! \is_string($pattern) || trim($pattern) === '') {
                continue;
            }
            $dir = self::globToRootDir($pattern, $projectDir);
            if ($dir !== null) {
                $dirs[] = $dir;
            }
        }

        if ($dirs === []) {
            $dirs[] = $projectDir . '/src';
        }

        return array_values(array_unique($dirs));
    }

    /**
     * @param array<mixed, mixed> $typephpConfig
     *
     * @return list<string>
     */
    private static function resolveExcludes(ContainerBuilder $container, string $projectDir, array $typephpConfig = []): array
    {
        $bag = $container->getParameterBag();
        $rawExcludes = $container->hasParameter('.typephp.exclude')
            ? $bag->resolveValue($container->getParameter('.typephp.exclude'))
            : [];

        /** @var list<string> $excludes */
        $excludes = [];
        if (\is_array($rawExcludes)) {
            foreach ($rawExcludes as $entry) {
                if (\is_string($entry) && trim($entry) !== '') {
                    $normalized = self::normalizeExcludeEntry($entry, $projectDir);
                    if ($normalized !== null) {
                        $excludes[] = $normalized;
                    }
                }
            }
        }

        $langSection = \is_array($typephpConfig['lang'] ?? null) ? $typephpConfig['lang'] : [];
        $configExcludes = [
            ...(\is_array($typephpConfig['exclude'] ?? null) ? $typephpConfig['exclude'] : []),
            ...(\is_array($langSection['exclude'] ?? null) ? $langSection['exclude'] : []),
        ];

        foreach ($configExcludes as $entry) {
            if (! \is_string($entry) || trim($entry) === '') {
                continue;
            }
            if (self::isGenericVendorExclude($entry)) {
                continue;
            }
            $normalized = self::normalizeExcludeEntry($entry, $projectDir);
            if ($normalized !== null) {
                $excludes[] = $normalized;
            }
        }

        return array_values(array_unique($excludes));
    }

    private static function isGenericVendorExclude(string $pattern): bool
    {
        $norm = trim(str_replace('\\', '/', $pattern));

        return $norm === 'vendor' || $norm === 'vendor/' || $norm === 'vendor/**' || $norm === 'vendor/*';
    }

    private static function normalizeExcludeEntry(string $entry, string $projectDir): ?string
    {
        $trimmed = trim(str_replace('\\', '/', $entry));
        while (str_ends_with($trimmed, '/**') || str_ends_with($trimmed, '/*')) {
            $trimmed = str_ends_with($trimmed, '/**')
                ? substr($trimmed, 0, -3)
                : substr($trimmed, 0, -2);
        }

        if (str_contains($trimmed, '*')) {
            return null;
        }

        return self::resolveProjectPath($trimmed, $projectDir);
    }

    /**
     * @param array<mixed, mixed> $typephpConfig
     */
    private static function resolveDistDir(
        ContainerBuilder $container,
        string $projectDir,
        array $typephpConfig,
    ): ?string {
        $bag = $container->getParameterBag();
        $configured = $container->hasParameter('.typephp.dist_dir')
            ? $bag->resolveValue($container->getParameter('.typephp.dist_dir'))
            : null;

        if (\is_string($configured) && trim($configured) !== '') {
            return self::resolveProjectPath($configured, $projectDir);
        }

        $langSection = \is_array($typephpConfig['lang'] ?? null) ? $typephpConfig['lang'] : [];
        if (\array_key_exists('out_dir', $langSection)) {
            $outDir = $langSection['out_dir'];

            return (\is_string($outDir) && trim($outDir) !== '')
                ? self::resolveProjectPath($outDir, $projectDir)
                : null;
        }

        return $projectDir . '/dist';
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function mirrorPathsIntoDist(array $paths, string $projectDir, string $distDir): array
    {
        /** @var list<string> $mirrored */
        $mirrored = [];
        foreach ($paths as $path) {
            $mapped = self::mapDirToDist($path, $projectDir, $distDir);
            if ($mapped !== null) {
                $mirrored[] = $mapped;
            }
        }

        return $mirrored;
    }

    private static function mapDirToDist(string $path, string $projectDir, string $distDir): ?string
    {
        $isWin = \DIRECTORY_SEPARATOR === '\\';
        $cmpPath = $isWin ? strtolower($path) : $path;
        $cmpPrefix = ($isWin ? strtolower($projectDir) : $projectDir) . '/';

        if (! str_starts_with($cmpPath, $cmpPrefix)) {
            return null;
        }

        $rel = substr($path, \strlen($projectDir) + 1);

        return $distDir . '/' . $rel;
    }

    private static function globToRootDir(string $pattern, string $projectDir): ?string
    {
        $full = self::resolveProjectPath($pattern, $projectDir);
        $starPos = strpos($full, '*');
        if ($starPos === false) {
            return is_dir($full) ? $full : (is_file($full) ? self::normalizePath(\dirname($full)) : null);
        }

        $beforeStar = substr($full, 0, $starPos);
        $candidate = str_ends_with($beforeStar, '/') ? rtrim($beforeStar, '/') : \dirname($beforeStar);

        return $candidate !== '' ? self::normalizePath($candidate) : null;
    }

    /**
     * @param list<string> $excludes
     */
    private static function isExcluded(string $path, array $excludes): bool
    {
        foreach ($excludes as $excluded) {
            if (self::isInsidePath($path, $excluded)) {
                return true;
            }
        }

        return false;
    }

    private static function isInsidePath(string $path, string $target): bool
    {
        $isWin = \DIRECTORY_SEPARATOR === '\\';
        $a = $isWin ? strtolower($path) : $path;
        $b = $isWin ? strtolower($target) : $target;

        return $a === $b || str_starts_with($a, $b . '/');
    }

    private static function resolveProjectPath(string $entry, string $projectDir): string
    {
        $norm = self::normalizePath(trim($entry));
        $isAbs = str_starts_with($norm, '/')
            || (\strlen($norm) >= 3 && ctype_alpha($norm[0]) && $norm[1] === ':' && $norm[2] === '/');

        return $isAbs ? $norm : ($projectDir . '/' . ltrim($norm, '/'));
    }

    private static function normalizePath(string $path): string
    {
        $norm = str_replace('\\', '/', $path);

        return $norm === '/' ? '/' : rtrim($norm, '/');
    }
}
