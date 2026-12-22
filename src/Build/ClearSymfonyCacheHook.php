<?php

declare(strict_types=1);

namespace TypePHP\Symfony\Build;

use TypePHP\Lang\Build\AfterBuildHook;

final class ClearSymfonyCacheHook implements AfterBuildHook
{
    public function __construct(
        private readonly string $consolePath = 'bin/console',
        private readonly ?string $env = null,
    ) {
    }

    public function afterBuild(array $emittedFiles, ?string $outDir): void
    {
        $console = $this->consolePath;
        if (! is_file($console) && class_exists(\TypePHP\Lang\Internal\Build\Config::class)) {
            $candidate = \TypePHP\Lang\Internal\Build\Config::getProjectRoot() . '/' . ltrim(str_replace('\\', '/', $console), '/');
            if (is_file($candidate)) {
                $console = $candidate;
            }
        }

        if (! is_file($console)) {
            return;
        }

        $cmd = [\PHP_BINARY, $console, 'cache:clear', '--no-interaction'];
        if ($this->env !== null && $this->env !== '') {
            $cmd[] = '--env=' . $this->env;
        }

        $proc = @proc_open($cmd, [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], $pipes);
        if (\is_resource($proc)) {
            $exitCode = proc_close($proc);
            if ($exitCode !== 0) {
                throw new \RuntimeException("Symfony cache:clear failed with exit code {$exitCode}.");
            }
        }
    }
}
