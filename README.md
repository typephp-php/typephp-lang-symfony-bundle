# TypePHP Symfony Bundle

Write Symfony 7.4 and 8.x apps in [TypePHP (`.tphp`)](https://github.com/typephp-php/lang) without having to manually wire up every controller, service, and entity like it's 2012.

Symfony normally scans `src/` looking exclusively for `.php` files, which means `.tphp` controllers politely return 404s unless you register them by hand. This bundle teaches Symfony's container and Doctrine ORM to pick up `.tphp` files automatically in dev, and seamlessly read from your compiled `dist/` directory in production (with `typephp/lang` completely uninstalled).

## What It Handles For You

- **Controllers & Services:** Auto-registers concrete `.tphp` classes with `autowire` and `autoconfigure`, so `#[Route]`, `#[AsCommand]`, `#[AsEventListener]`, and `#[AsMessageHandler]` just work.
- **Interface Autowiring:** Automatically creates private aliases for interfaces implemented by a single concrete service (e.g. `UserRepositoryInterface` -> `UserRepository.tphp`).
- **Doctrine ORM Entities:** Automatically upgrades Doctrine's `AttributeDriver` when `doctrine/orm` is installed so `src/Entity/*.tphp` works out of the box.
- **Zero Prod Overhead:** Scans `.tphp` files in dev JIT mode and switches to your compiled `dist/` `.php` files when `typephp/lang` is absent (or `TPHP_USE_DIST=1`).
- **PHP Config First:** Configured via `config/packages/typephp.php` (completely optional; defaults inherit straight from `typephp.php`).

## Requirements

- PHP 8.3+
- Symfony 7.4 or 8.x
- `typephp/lang` in dev (`composer require --dev typephp/lang`)

## Installation

1. Install the bundle and `typephp/lang`:

```bash
composer require typephp/lang-symfony-bundle
composer require --dev typephp/lang
```

2. Initialize TypePHP and the dual-mode autoload bridge:

```bash
vendor/bin/tphp config:init
composer dump-autoload
```

This sets up `typephp.php`, creates `tphp_autoload.php`, and registers it in `composer.json`.

3. If you aren't using a Flex recipe yet, enable the bundle in `config/bundles.php`:

```php
<?php

return [
    // ...
    TypePHP\Symfony\TypePhpBundle::class => ['all' => true],
];
```

Now go drop a `.tphp` controller in `src/Controller/` and hit the route.

## Example

```php
<?php

namespace App\Controller;

use App\Entity\Animal;
use App\Entity\Dog;
use Ramsey\Collection\Collection;
use Ramsey\Collection\CollectionInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class WebController extends AbstractController
{
    #[Route('/test', name: 'test')]
    public function index(): Response
    {
        $dogs = new Collection<Dog>(Dog::class);
        $dogs->add(new Dog('Rex'));

        return $this->json(['count' => $this->countAnimals($dogs)]);
    }

    private function countAnimals(CollectionInterface<Animal> $animals): int
    {
        return $animals->count();
    }
}
```

## Configuration (Optional)

If you use standard `src/` and `dist/`, you don't need a config file at all. `paths` and `dist_dir` automatically inherit `lang.paths` and `lang.out_dir` from `typephp.php`.

If you want Symfony-specific overrides, create `config/packages/typephp.php`:

```php
<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('typephp', [
        // Empty = inherit from typephp.php (or src/)
        'paths' => [
            '%kernel.project_dir%/src',
        ],

        // Keep data objects out of DI autowiring (just like services.yaml excludes Entity/)
        'exclude' => [
            '%kernel.project_dir%/src/Entity',
            '%kernel.project_dir%/src/Dto',
            '%kernel.project_dir%/src/Collection',
            '%kernel.project_dir%/src/Kernel.php',
        ],

        // Null = inherit lang.out_dir from typephp.php (or dist/)
        'dist_dir' => null,

        // Auto-discover .tphp entities when doctrine/orm is installed
        'doctrine_entities' => true,

        // Default bindings applied to auto-registered .tphp services
        'bind' => [
            'string $projectDir' => '%kernel.project_dir%',
            '$logger' => '@logger',
            'string $handle' => '@@typephp', // literal "@typephp"
        ],
    ]);
};
```

A couple quick gotchas:
- **DTOs and generic value objects:** If you put a `Box<T>(public T $item)` in a scanned folder, Symfony will try to autowire `$item` and complain loudly. Exclude those folders in `exclude` or slap `#[Symfony\Component\DependencyInjection\Attribute\Exclude]` on the class.
- **`_defaults.bind` in `services.yaml`:** Symfony keeps `services.yaml` bindings scoped to that file, so they don't carry over to bundle passes. Use `#[Autowire(...)]` on your `.tphp` parameters or set `bind` in `config/packages/typephp.php` above.

## Custom Output Directories & Production Builds

- **Changed `out_dir` in `typephp.php`?** (e.g. `'build'` instead of `'dist'`)
  Both service discovery and Doctrine entity mapping read `lang.out_dir` from `typephp.php` automatically. Just remember to re-run `vendor/bin/tphp build --init-bridge` so `tphp_autoload.php` points to the new folder too.
- **Overridden only via `--out=custom_dir` (or shipping a Docker image without `typephp.php`)?**
  Set `'dist_dir' => '%kernel.project_dir%/custom_dir'` in `config/packages/typephp.php`.
- **Using side-by-side mode (`'out_dir' => null`)?**
  Compiled `.php` files sit right next to your `.tphp` sources in `src/`, so Symfony picks them up natively in prod with nothing extra to configure.

Typical production build:

```bash
vendor/bin/tphp build --strict
composer install --no-dev --optimize-autoloader
php bin/console cache:clear --env=prod
```

*(If your Docker image copies only `dist/` and deletes `src/`, set `'copy_php' => true` in `typephp.php` or pass `--copy-php`.)*

### Auto-Clear Symfony Cache on Build

Want `tphp build` to clear Symfony's cache automatically afterward? Add `ClearSymfonyCacheHook` to `typephp.php`:

```php
use TypePHP\Symfony\Build\ClearSymfonyCacheHook;

return [
    // ...
    'lang' => [
        'paths' => ['src/**'],
        'out_dir' => 'dist',
        'hooks' => [
            'after_build' => [
                ClearSymfonyCacheHook::class,
                // Or customize path/env:
                // new ClearSymfonyCacheHook('bin/console', 'prod'),
            ],
        ],
    ],
];
```

## Quality & Tests

```bash
composer qa
```

Runs Pint (`--parallel`), PHPStan (`level: max`), and Pest.

## License

MIT. See [LICENSE.md](LICENSE.md).
