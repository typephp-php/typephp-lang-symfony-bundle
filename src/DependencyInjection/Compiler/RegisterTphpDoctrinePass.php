<?php

declare(strict_types=1);

namespace TypePHP\Symfony\DependencyInjection\Compiler;

use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use TypePHP\Symfony\Doctrine\TphpAttributeDriver;

/**
 * Upgrades Doctrine ORM `AttributeDriver` services to `TphpAttributeDriver` and remaps
 * entity paths into `dist/` during production builds when `doctrine/orm` is installed.
 */
final class RegisterTphpDoctrinePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (! class_exists(AttributeDriver::class)) {
            return;
        }

        $enabled = ! $container->hasParameter('.typephp.doctrine_entities')
            || (bool) $container->getParameter('.typephp.doctrine_entities');

        if (! $enabled) {
            return;
        }

        $bag = $container->getParameterBag();
        $rawProjectDir = $container->hasParameter('kernel.project_dir')
            ? $container->getParameter('kernel.project_dir')
            : null;
        $projectDir = (\is_string($rawProjectDir) && $rawProjectDir !== '')
            ? self::normalizePath($rawProjectDir)
            : null;

        $jitActive = self::isTphpJitActive();
        $distDir = (! $jitActive && $projectDir !== null)
            ? self::resolveDistDir($container, $projectDir)
            : null;

        foreach ($container->getDefinitions() as $definition) {
            $rawClass = $definition->getClass();
            if ($rawClass === null) {
                continue;
            }

            $resolvedClass = $bag->resolveValue($rawClass);
            if ($resolvedClass !== AttributeDriver::class) {
                continue;
            }

            $definition->setClass(TphpAttributeDriver::class);

            if ($projectDir !== null && $distDir !== null && is_dir($distDir)) {
                self::remapDriverPathsForDist($definition, $container, $projectDir, $distDir);
            }
        }
    }

    private static function remapDriverPathsForDist(
        Definition $definition,
        ContainerBuilder $container,
        string $projectDir,
        string $distDir,
    ): void {
        $args = $definition->getArguments();
        $pathsKey = \array_key_exists(0, $args)
            ? 0
            : (\array_key_exists('$paths', $args) ? '$paths' : null);

        if ($pathsKey === null) {
            return;
        }

        $resolvedPaths = $container->getParameterBag()->resolveValue($args[$pathsKey]);
        if (! \is_array($resolvedPaths)) {
            return;
        }

        /** @var list<mixed> $updated */
        $updated = [];
        /** @var array<string, true> $seen */
        $seen = [];
        $changed = false;

        foreach ($resolvedPaths as $entry) {
            if (! \is_string($entry) || trim($entry) === '') {
                $updated[] = $entry;

                continue;
            }

            $normEntry = self::normalizePath($entry);
            $mappedDist = self::mapDirToDist($normEntry, $projectDir, $distDir);

            if ($mappedDist !== null && is_dir($mappedDist)) {
                if (is_dir($normEntry)) {
                    self::appendUniquePath($updated, $seen, $normEntry);
                }
                self::appendUniquePath($updated, $seen, $mappedDist);
                $changed = true;

                continue;
            }

            self::appendUniquePath($updated, $seen, $normEntry);
        }

        if ($changed) {
            $definition->setArgument($pathsKey, $updated);
        }
    }

    /**
     * @param list<mixed> $list
     * @param array<string, true> $seen
     */
    private static function appendUniquePath(array &$list, array &$seen, string $path): void
    {
        $key = \DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
        if (! isset($seen[$key])) {
            $seen[$key] = true;
            $list[] = $path;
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

    private static function resolveDistDir(ContainerBuilder $container, string $projectDir): ?string
    {
        $configured = $container->hasParameter('.typephp.dist_dir')
            ? $container->getParameterBag()->resolveValue($container->getParameter('.typephp.dist_dir'))
            : null;

        if (\is_string($configured) && trim($configured) !== '') {
            return self::resolveProjectPath($configured, $projectDir);
        }

        $configFile = $projectDir . '/typephp.php';
        if (is_file($configFile)) {
            $loaded = @include $configFile;
            if (\is_array($loaded) && \is_array($loaded['lang'] ?? null) && \array_key_exists('out_dir', $loaded['lang'])) {
                $outDir = $loaded['lang']['out_dir'];

                return (\is_string($outDir) && trim($outDir) !== '')
                    ? self::resolveProjectPath($outDir, $projectDir)
                    : null;
            }
        }

        return $projectDir . '/dist';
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
