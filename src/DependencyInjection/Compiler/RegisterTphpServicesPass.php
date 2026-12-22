<?php

declare(strict_types=1);

namespace TypePHP\Symfony\DependencyInjection\Compiler;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Config\Resource\DirectoryResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
        $excludes = self::resolveExcludes($container, $projectDir);
        $distDir = self::resolveDistDir($container, $projectDir, $typephpConfig);

        $jitActive = self::isTphpJitActive();

        if ($jitActive) {
            foreach ($scanDirs as $dir) {
                if (! is_dir($dir)) {
                    continue;
                }

                $container->addResource(new DirectoryResource($dir, '/\.tphp$/'));
                $this->registerFromDirectory($container, $dir, 'tphp', $excludes, $distDir);
            }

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
            $this->registerFromDirectory($container, $mappedDist, 'php', $allExcludes, $distDir);
        }
    }

    /**
     * @param list<string> $excludes
     */
    private function registerFromDirectory(
        ContainerBuilder $container,
        string $directory,
        string $extension,
        array $excludes,
        ?string $distDir,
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
                    || $ref->getAttributes(Exclude::class) !== []
                ) {
                    continue;
                }

                $container->register($fqcn, $fqcn)
                    ->setAutowired(true)
                    ->setAutoconfigured(true)
                ;
            }
        }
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
     * @return array<string, mixed>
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
     * @param array<string, mixed> $typephpConfig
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
     * @return list<string>
     */
    private static function resolveExcludes(ContainerBuilder $container, string $projectDir): array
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
                    $excludes[] = self::resolveProjectPath($entry, $projectDir);
                }
            }
        }

        return array_values(array_unique($excludes));
    }

    /**
     * @param array<string, mixed> $typephpConfig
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
        $prefix = $projectDir . '/';
        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        $rel = substr($path, \strlen($prefix));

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
