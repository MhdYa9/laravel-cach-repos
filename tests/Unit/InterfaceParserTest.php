<?php

use MhdYa9\LaravelCachRepos\Support\InterfaceParser;

it('ignores comments, docblocks, attributes, function/const imports, and handles DNF types and trailing commas', function () {
    $code = <<<'PHP'
<?php

namespace App\Repositories\Interfaces;

use App\Contracts\Cacheable;
use App\Contracts\Sortable;
use App\Models\Item;
use function Illuminate\Support\enum_value;
use const PHP_INT_MAX;

#[AllowDynamicProperties]
interface ItemsInterface
{
    /**
     * public function fakeInDocblock(): void;
     */
    // public function fakeInComment(): void;
    #[Deprecated('use search')]
    public function search(
        #[SensitiveParameter] string $query,
        (Cacheable&Sortable)|null $spec = null,
        int $limit = PHP_INT_MAX,
    ): Item|array|null;

    function implicitPublic(namespace\Sub\Filter $filter): never;
}
PHP;

    $methods = (new InterfaceParser)->parseInterface($code);

    expect($methods)->toHaveCount(2)
        ->and($methods[0]['name'])->toBe('search')
        ->and($methods[0]['signature'])->toBe(
            'public function search(string $query, (\App\Contracts\Cacheable&\App\Contracts\Sortable)|null $spec = null, int $limit = PHP_INT_MAX): \App\Models\Item|array|null'
        )
        ->and($methods[0]['callArguments'])->toBe('$query, $spec, $limit')
        ->and($methods[0]['closureUses'])->toBe('$query, $spec, $limit')
        ->and($methods[0]['returnsVoid'])->toBeFalse()
        ->and($methods[1]['name'])->toBe('implicitPublic')
        ->and($methods[1]['signature'])->toBe('public function implicitPublic(\App\Repositories\Interfaces\Sub\Filter $filter): never')
        ->and($methods[1]['returnsVoid'])->toBeTrue();
});

it('extracts only top-level class methods and ignores closures, anonymous classes, and strings', function () {
    $code = <<<'PHP'
<?php

namespace App\Repositories\Core;

class ItemsRepository
{
    public function first(): void
    {
        $fn = function () {
            $s = 'function fakeInString()';
        };
        $anon = new class {
            public function innerMethod(): void {}
        };
        $klass = ItemsRepository::class;
    }

    public function second(): int
    {
        return 1;
    }
}
PHP;

    $parser = new InterfaceParser;
    $methods = $parser->extractClassMethods($code);
    $offset = $parser->findClassClosingBraceOffset($code);

    expect($methods)->toBe(['first', 'second'])
        ->and($offset)->not->toBeNull()
        ->and($code[$offset])->toBe('}')
        ->and($offset)->toBe(strrpos($code, '}'));
});

it('parses static modifiers, return-by-reference, keyword method names, braced namespaces, and mixed group uses', function () {
    $code = <<<'PHP'
<?php

namespace App\Repositories\Interfaces {
    use App\Models\{Item, function helperFn, const MAX_ITEMS};

    interface AdvancedInterface
    {
        public const int LIMIT = 10;

        #[Deprecated('old')]
        public static function findFeatured(): static;

        static public #[Deprecated] function purge(int $days): void;

        public function list(): array;

        public function &getRef(int &$count): array;

        public function match(Item $item): bool;
    }
}
PHP;

    $methods = (new InterfaceParser)->parseInterface($code);

    expect($methods)->toHaveCount(5)
        ->and($methods[0])->toMatchArray([
            'name' => 'findFeatured',
            'signature' => 'public static function findFeatured(): static',
            'returnsVoid' => false,
            'isStatic' => true,
        ])
        ->and($methods[1])->toMatchArray([
            'name' => 'purge',
            'signature' => 'public static function purge(int $days): void',
            'callArguments' => '$days',
            'closureUses' => '$days',
            'returnsVoid' => true,
            'isStatic' => true,
        ])
        ->and($methods[2])->toMatchArray([
            'name' => 'list',
            'signature' => 'public function list(): array',
            'isStatic' => false,
        ])
        ->and($methods[3])->toMatchArray([
            'name' => 'getRef',
            'signature' => 'public function &getRef(int &$count): array',
            'callArguments' => '$count',
            'closureUses' => '&$count',
            'isStatic' => false,
        ])
        ->and($methods[4])->toMatchArray([
            'name' => 'match',
            'signature' => 'public function match(\App\Models\Item $item): bool',
            'isStatic' => false,
        ]);
});

it('extracts static, by-reference, and keyword-named class methods accurately', function () {
    $code = <<<'PHP'
<?php

namespace App\Repositories\Core;

class AdvancedRepository
{
    public static function findFeatured(): static
    {
        return new static;
    }

    public function list(): array
    {
        return [];
    }

    public function &getRef(): array
    {
        $items = [];

        return $items;
    }
}
PHP;

    expect((new InterfaceParser)->extractClassMethods($code))
        ->toBe(['findFeatured', 'list', 'getRef']);
});

it('ignores top-level closure use clauses before import statements and resolves imports accurately', function () {
    $code = <<<'PHP'
<?php

namespace App\Repositories\Interfaces;

$fn = function () use ($a, $b) {
    if ($a) {
        return $b;
    }

    return null;
};

use App\Models\Role;

interface RolesInterface
{
    public function find(int $id): ?Role;
}
PHP;

    $methods = (new InterfaceParser)->parseInterface($code);

    expect($methods)->toHaveCount(1)
        ->and($methods[0])->toMatchArray([
            'name' => 'find',
            'signature' => 'public function find(int $id): ?\App\Models\Role',
            'paramNames' => ['$id'],
            'returnsByRef' => false,
            'isStatic' => false,
        ]);
});

it('exposes parameter names and returnsByRef metadata and handles attributes or heredocs when locating closing brace', function () {
    $interfaceCode = <<<'PHP'
<?php

namespace App\Repositories\Interfaces;

use Closure;

interface SettingsInterface
{
    public function &findByKey(string $key, ?string $tag = null): array;

    public function filter(Closure $fn = static function (int $x): bool { return $x > 0; }): array;
}
PHP;

    $methods = (new InterfaceParser)->parseInterface($interfaceCode);

    expect($methods)->toHaveCount(2)
        ->and($methods[0])->toMatchArray([
            'name' => 'findByKey',
            'paramNames' => ['$key', '$tag'],
            'returnsByRef' => true,
        ])
        ->and($methods[1])->toMatchArray([
            'name' => 'filter',
            'signature' => 'public function filter(\Closure $fn = static function (int $x): bool { return $x > 0; }): array',
            'paramNames' => ['$fn'],
            'returnsByRef' => false,
        ]);

    $classCode = <<<'PHP'
<?php

namespace App\Repositories\Core;

class SettingsRepository
{
    #[SomeAttr(['}' => 1])]
    public function greet(string $name): string
    {
        $a = "Hello {$name}";
        $b = <<<EOT
        Hi {$name}
        EOT;

        return $a.$b;
    }
}
PHP;

    $parser = new InterfaceParser;
    $offset = $parser->findClassClosingBraceOffset($classCode);

    expect($offset)->toBe(strrpos($classCode, '}'))
        ->and($parser->extractClassMethods($classCode))->toBe(['greet']);
});
