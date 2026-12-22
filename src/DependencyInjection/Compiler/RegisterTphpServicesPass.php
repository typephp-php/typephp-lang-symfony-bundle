<?php

declare(strict_types=1);

namespace TypePHP\Symfony\DependencyInjection\Compiler;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;
use TypePHP\Symfony\Internal\SymbolScanner;

/**
 * Registers concrete `.tphp` classes (dev JIT) or compiled `dist/` `.php` classes (prod AOT)
 * as autowired + autoconfigured Symfony services so `routing.controllers`, `#[Route]`,
 * `#[AsCommand]`, and `#[AsEventListener]` work without manual `Kernel.php` or `services.yaml` entries.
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

        $jitActive = self::isTphpJitActive();

        /** @var list<class-string> $registeredClasses */
        $registeredClasses = [];

        if ($jitActive) {
            foreach ($scanDirs as $dir) {
                if (! is_dir($dir)) {
                    continue;
                }

                $container->addResource(new DirectoryResource($dir, '/\.tphp$/'));
                $this->registerFromDirectory($container, $dir, 'tphp', $excludes, $distDir, $registeredClasses, $bindings);
            }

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
            $this->registerFromDirectory($container, $mappedDist, 'php', $allExcludes, $distDir, $registeredClasses, $bindings);
        }

        $this->registerSinglyImplementedInterfaces($container, $registeredClasses);
    }

    /**
     * @param list<string> $excludes
     * @param list<class-string> $registeredClasses
     * @param array<string, BoundArgument> $bindings
     */
    private function registerFromDirectory(
        ContainerBuilder $container,
        string $directory,
        string $extension,
        array $excludes,
        ?string $distDir,
        array &$registeredClasses,
        array $bindings = [],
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
                    || $ref->isAbstract()
                    || $ref->isInterface()
                    || $ref->isTrait()
                    || $ref->isEnum()
                    || $ref->implementsInterface(Throwable::class)
                    || $ref->implementsInterface(KernelInterface::class)
                    || $ref->getAttributes(Exclude::class) !== []
                ) {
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
            }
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
