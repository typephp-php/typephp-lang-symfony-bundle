<?php

declare(strict_types=1);

use TypePHP\Lang\Internal\Build\Config;
use TypePHP\Lang\Lang;
use TypePHP\Symfony\Build\ClearSymfonyCacheHook;

describe('ClearSymfonyCacheHook', function () {
    test('no-ops cleanly when console script does not exist', function () {
        $hook = new ClearSymfonyCacheHook('/nonexistent/bin/console');
        $hook->afterBuild([], null);

        expect(true)->toBeTrue();
    });

    test('invokes bin/console cache:clear --no-interaction with optional --env flag', function () {
        $tmpDir = sys_get_temp_dir() . '/tphp-hook-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $console = $tmpDir . '/console';
        $logFile = $tmpDir . '/args.json';

        file_put_contents(
            $console,
            '<?php file_put_contents(' . var_export($logFile, true) . ', json_encode(array_slice($argv, 1)));',
        );

        try {
            (new ClearSymfonyCacheHook($console))->afterBuild([], null);
            expect(json_decode((string) file_get_contents($logFile), true))
                ->toBe(['cache:clear', '--no-interaction'])
            ;

            (new ClearSymfonyCacheHook($console, 'prod'))->afterBuild([], 'dist');
            expect(json_decode((string) file_get_contents($logFile), true))
                ->toBe(['cache:clear', '--no-interaction', '--env=prod'])
            ;
        } finally {
            @unlink($console);
            @unlink($logFile);
            @rmdir($tmpDir);
        }
    });

    test('throws RuntimeException when bin/console exits with a non-zero status code', function () {
        $tmpDir = sys_get_temp_dir() . '/tphp-hook-fail-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $console = $tmpDir . '/console';
        file_put_contents($console, '<?php exit(2);');

        try {
            expect(static fn () => (new ClearSymfonyCacheHook($console))->afterBuild([], null))
                ->toThrow(RuntimeException::class, 'exit code 2')
            ;
        } finally {
            @unlink($console);
            @rmdir($tmpDir);
        }
    });

    test('resolves relative consolePath against Config::getProjectRoot() when invoked outside project root', function () {
        $tmpDir = sys_get_temp_dir() . '/tphp-hook-root-' . bin2hex(random_bytes(4));
        mkdir($tmpDir . '/bin', 0777, true);
        $realDir = str_replace('\\', '/', realpath($tmpDir) ?: $tmpDir);
        $console = $realDir . '/bin/console';
        $logFile = $realDir . '/ran.txt';

        file_put_contents($console, '<?php file_put_contents(' . var_export($logFile, true) . ', "ok");');

        try {
            Config::setProjectRoot($realDir);
            (new ClearSymfonyCacheHook('bin/console'))->afterBuild([], null);

            expect(is_file($logFile))->toBeTrue()
                ->and((string) file_get_contents($logFile))->toBe('ok')
            ;
        } finally {
            Lang::reset();
            @unlink($logFile);
            @unlink($console);
            @rmdir($realDir . '/bin');
            @rmdir($realDir);
        }
    });
});
