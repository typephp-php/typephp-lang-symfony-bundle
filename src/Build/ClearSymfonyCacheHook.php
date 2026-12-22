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
        if (! is_file($this->consolePath)) {
            return;
        }

        $cmd = [\PHP_BINARY, $this->consolePath, 'cache:clear', '--no-interaction'];
        if ($this->env !== null && $this->env !== '') {
            $cmd[] = '--env=' . $this->env;
        }

        $proc = @proc_open($cmd, [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], $pipes);
        if (\is_resource($proc)) {
            proc_close($proc);
        }
    }
}
