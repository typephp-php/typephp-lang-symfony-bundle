<?php

declare(strict_types=1);

namespace TypePHP\Symfony\Doctrine;

use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use TypePHP\Symfony\Internal\SymbolScanner;

/**
 * Extends Doctrine ORM's `AttributeDriver` to discover both `.php` and `.tphp` entities.
 */
class TphpAttributeDriver extends AttributeDriver
{
    /**
     * @return list<string>
     */
    public function getAllClassNames(): array
    {
        /** @var list<string> $classes */
        $classes = array_values(parent::getAllClassNames());
        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($classes as $cls) {
            $seen[strtolower($cls)] = true;
        }

        foreach ($this->paths as $path) {
            if (! is_dir($path)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                    continue;
                }
                if (strtolower($file->getExtension()) !== 'tphp') {
                    continue;
                }

                $filePath = str_replace('\\', '/', $file->getPathname());
                if ($this->isExcludedEntityPath($filePath)) {
                    continue;
                }

                $source = @file_get_contents($filePath);
                if (! \is_string($source) || $source === '') {
                    continue;
                }

                foreach (SymbolScanner::extractDeclaredSymbols($source) as $fqcn) {
                    $key = strtolower($fqcn);
                    if (isset($seen[$key])) {
                        continue;
                    }

                    if (! class_exists($fqcn) || $this->isTransient($fqcn)) {
                        continue;
                    }

                    $seen[$key] = true;
                    $classes[] = $fqcn;
                }
            }
        }

        return $classes;
    }

    private function isExcludedEntityPath(string $filePath): bool
    {
        $isWin = \DIRECTORY_SEPARATOR === '\\';
        $cmpFile = $isWin ? strtolower($filePath) : $filePath;

        foreach ($this->excludePaths as $excluded) {
            $norm = rtrim(str_replace('\\', '/', $excluded), '/');
            $cmpNorm = $isWin ? strtolower($norm) : $norm;
            if ($cmpFile === $cmpNorm || str_starts_with($cmpFile, $cmpNorm . '/')) {
                return true;
            }
        }

        return false;
    }
}
