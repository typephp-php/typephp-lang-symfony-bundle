<?php

declare(strict_types=1);

use TypePHP\Symfony\Internal\SymbolScanner;

describe('SymbolScanner', function () {
    test('returns empty list for empty source or files with no classlike declarations', function () {
        expect(SymbolScanner::extractDeclaredSymbols(''))->toBe([])
            ->and(SymbolScanner::extractDeclaredSymbols("<?php\nfunction helper(): int { return 1; }\n"))->toBe([])
        ;
    });

    test('extracts generic class, interface, trait, and enum declarations in unbraced namespaces', function () {
        $source = <<<'TPHP'
<?php

namespace App\Domain\Catalog;

#[Entity]
final readonly class Box<covariant T of Animal = Dog> extends BaseBox<T>
{
    public function make(): object
    {
        return new Box<int>();
    }
}

abstract class BaseBox<T> {}
interface Repository<T> {}
trait AuditTrait<T> {}
enum Status: string
{
    case Draft = 'draft';
}
TPHP;

        expect(SymbolScanner::extractDeclaredSymbols($source))->toBe([
            'App\Domain\Catalog\Box',
            'App\Domain\Catalog\BaseBox',
            'App\Domain\Catalog\Repository',
            'App\Domain\Catalog\AuditTrait',
            'App\Domain\Catalog\Status',
        ]);
    });

    test('handles global declarations and multiple braced namespaces including global namespace block', function () {
        $global = "<?php\nclass GlobalService<T> {}\n";
        expect(SymbolScanner::extractDeclaredSymbols($global))->toBe(['GlobalService']);

        $braced = <<<'TPHP'
<?php

namespace Alpha\Sub {
    class First<T> {}
}

namespace {
    class RootClass {}
}

namespace Beta {
    interface Second {}
}
TPHP;

        expect(SymbolScanner::extractDeclaredSymbols($braced))->toBe([
            'Alpha\Sub\First',
            'RootClass',
            'Beta\Second',
        ]);
    });

    test('ignores anonymous classes, ::class, member/const/function keywords, hyphenated .tphp types, strings, comments, and relative namespace calls', function () {
        $source = <<<'TPHP'
<?php

namespace App\Edge;

// class CommentedOut {}
/* interface BlockCommented {} */

class RealController
{
    public const string class = 'const';
    public const string namespace = 'ns';

    public class-string $cls;
    public interface-string $iface;
    public trait-string $tr;
    public enum-string $en;

    public function class(): string
    {
        $a = RealController::class;
        $b = $this->class;
        $c = $this?->class;
        $d = "class FakeInString {}";
        $e = 'interface FakeSingleQuoted {}';
        $anon1 = new class extends Base<int> {};
        $anon2 = new #[Attr] readonly class implements Countable {};
        namespace\helper();
        namespace \helper();
        $this->namespace();

        return $a . $b . $c . $d . $e;
    }
}

class SecondReal {}
TPHP;

        expect(SymbolScanner::extractDeclaredSymbols($source))->toBe([
            'App\Edge\RealController',
            'App\Edge\SecondReal',
        ]);
    });
});
