<?php

declare(strict_types=1);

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
});
