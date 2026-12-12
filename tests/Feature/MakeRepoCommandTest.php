<?php

use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->tempRoot = sys_get_temp_dir().'/laravel-cach-repos-tests-'.uniqid('', true);
    File::ensureDirectoryExists($this->tempRoot);

    config()->set('cach-repos.generator.paths', [
        'interfaces' => $this->tempRoot.'/Repositories/Interfaces',
        'core' => $this->tempRoot.'/Repositories/Core',
        'decorators' => $this->tempRoot.'/Repositories/Decorators',
        'cache_keys' => $this->tempRoot.'/Enums/CacheKeys',
    ]);
});

afterEach(function () {
    if (isset($this->tempRoot) && File::isDirectory($this->tempRoot)) {
        File::deleteDirectory($this->tempRoot);
    }
});

it('fails with usage instructions when no option or blank name is given', function () {
    $this->artisan('make:repo', ['name' => 'Role'])
        ->expectsOutputToContain('Please provide at least one option')
        ->assertExitCode(1);

    $this->artisan('make:repo', ['name' => '   ', '--all' => true])
        ->expectsOutputToContain('Resource name cannot be blank.')
        ->assertExitCode(1);
});

it('generates interface, core, cached decorator, and keys enum with --all and skips duplicates without --force', function () {
    $this->artisan('make:repo', ['name' => 'CourseLevel', '--all' => true])
        ->assertSuccessful();

    $interfacePath = $this->tempRoot.'/Repositories/Interfaces/CourseLevelsInterface.php';
    $corePath = $this->tempRoot.'/Repositories/Core/CourseLevelsRepository.php';
    $decoratorPath = $this->tempRoot.'/Repositories/Decorators/CachedCourseLevels.php';
    $keysPath = $this->tempRoot.'/Enums/CacheKeys/CourseLevelsKeys.php';

    expect(File::exists($interfacePath))->toBeTrue()
        ->and(File::exists($corePath))->toBeTrue()
        ->and(File::exists($decoratorPath))->toBeTrue()
        ->and(File::exists($keysPath))->toBeTrue();

    expect(File::get($interfacePath))
        ->toContain('namespace App\\Repositories\\Interfaces;')
        ->toContain('interface CourseLevelsInterface');

    expect(File::get($corePath))
        ->toContain('use App\\Models\\CourseLevel;')
        ->toContain('class CourseLevelsRepository implements CourseLevelsInterface')
        ->toContain("class CourseLevelsRepository implements CourseLevelsInterface\n{\n}")
        ->not->toContain("{\n\n}");

    expect(File::get($decoratorPath))
        ->toContain('use MhdYa9\\LaravelCachRepos\\Support\\CacheManager;')
        ->toContain('use App\\Enums\\CacheKeys\\CourseLevelsKeys;')
        ->toContain("public function __construct(private CourseLevelsRepository \$repository) {}\n}")
        ->not->toContain("\n\n}");

    expect(File::get($keysPath))
        ->toContain('namespace App\\Enums\\CacheKeys;')
        ->toContain('enum CourseLevelsKeys: string');

    File::put($interfacePath, File::get($interfacePath)."\n// sentinel\n");

    $this->artisan('make:repo', ['name' => 'CourseLevel', '--interface' => true])
        ->expectsOutputToContain('Interface already exists: CourseLevelsInterface')
        ->assertSuccessful();
    expect(File::get($interfacePath))->toContain('// sentinel');

    $this->artisan('make:repo', ['name' => 'CourseLevel', '--interface' => true, '--force' => true])
        ->assertSuccessful();
    expect(File::get($interfacePath))->not->toContain('// sentinel');
});

it('parses complex interface signatures accurately and handles --refresh in-process', function () {
    $this->artisan('make:repo', ['name' => 'Role', '--all' => true])
        ->assertSuccessful();

    $interfacePath = $this->tempRoot.'/Repositories/Interfaces/RolesInterface.php';
    $corePath = $this->tempRoot.'/Repositories/Core/RolesRepository.php';
    $decoratorPath = $this->tempRoot.'/Repositories/Decorators/CachedRoles.php';

    // Update interface with rich PHP 8 signatures, imports, grouped use, aliases, defaults, variadics, by-ref, and void.
    File::put($interfacePath, <<<'PHP'
<?php

namespace App\Repositories\Interfaces;

use App\Models\Role;
use Countable;
use Iterator;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\{SampleStatus as StatusAlias};
use Illuminate\Support\Collection;

interface RolesInterface
{
    public function all(): Collection;

    public function findById(int $id, bool $withDeleted = false): ?Role;

    public function findByIdentifier(int|string $identifier, array $columns = ['*']): Role|null;

    public function syncPermissions(Role $role, int ...$permissionIds): void;

    public function findByIds(int ...$ids): array;

    public function inspect(Countable&Iterator $items, int &$count, StatusAlias $status = StatusAlias::Ok): mixed;
}
PHP);

    // Ensure --refresh adds all methods to empty Core and Cached files, and ignores closures/comments.
    $this->artisan('make:repo', ['name' => 'Role', '--refresh' => true])
        ->assertSuccessful();

    $coreContent = File::get($corePath);
    $decoratorContent = File::get($decoratorPath);

    expect($coreContent)
        ->toContain('public function all(): \Illuminate\Support\Collection')
        ->toContain('public function findById(int $id, bool $withDeleted = false): ?\App\Models\Role')
        ->toContain("public function findByIdentifier(int|string \$identifier, array \$columns = ['*']): \App\Models\Role|null")
        ->toContain('public function syncPermissions(\App\Models\Role $role, int ...$permissionIds): void')
        ->toContain('public function findByIds(int ...$ids): array')
        ->toContain('public function inspect(\Countable&\Iterator $items, int &$count, \MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\SampleStatus $status = \MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\SampleStatus::Ok): mixed');

    expect($decoratorContent)
        ->toContain('return CacheManager::cache($key, $ttl, $tag, function () {')
        ->toContain('return $this->repository->all();')
        ->toContain('function () use ($id, $withDeleted)')
        ->toContain('return $this->repository->findById($id, $withDeleted);')
        ->toContain('$this->repository->syncPermissions($role, ...$permissionIds);')
        ->not->toContain('return $this->repository->syncPermissions')
        ->toContain('function () use ($ids)')
        ->toContain('return $this->repository->findByIds(...$ids);')
        ->toContain('function () use ($items, &$count, $status)')
        ->toContain('return $this->repository->inspect($items, $count, $status);');

    // Add a new method while mentioning an existing method inside a closure and comment; refresh should only add the new method.
    File::put($interfacePath, str_replace(
        '}',
        "\n    public function countActive(): int;\n}",
        File::get($interfacePath)
    ));

    $this->artisan('make:repo', ['name' => 'Role', '--refresh' => true])
        ->expectsOutputToContain('Added 1 missing methods')
        ->assertSuccessful();

    expect(File::get($corePath))->toContain('public function countActive(): int')
        ->and(substr_count(File::get($corePath), 'function findById('))->toBe(1)
        ->and(substr_count(File::get($decoratorPath), 'function findById('))->toBe(1);

    // Running refresh again is idempotent.
    $this->artisan('make:repo', ['name' => 'Role', '--refresh' => true])
        ->expectsOutputToContain('already up-to-date')
        ->assertSuccessful();
});

it('fails --refresh cleanly when interface does not exist', function () {
    $this->artisan('make:repo', ['name' => 'MissingResource', '--refresh' => true])
        ->expectsOutputToContain('does not exist. Cannot refresh.')
        ->assertExitCode(1);
});

it('respects custom namespaces and published stub overrides', function () {
    config()->set('cach-repos.generator.namespaces', [
        'interfaces' => 'Domain\\Catalog\\Contracts',
        'core' => 'Domain\\Catalog\\Repositories',
        'decorators' => 'Domain\\Catalog\\Cached',
        'cache_keys' => 'Domain\\Catalog\\CacheKeys',
        'models' => 'Domain\\Catalog\\Models',
    ]);

    $publishedStubDir = base_path('stubs/cach-repos');
    File::ensureDirectoryExists($publishedStubDir);
    File::put($publishedStubDir.'/repo.cachekeys.stub', "<?php\n\nnamespace {{ namespace }};\n\nenum {{ class }}: string\n{\n    case ALL = '{{ prefix }}:all';\n}\n");

    try {
        $this->artisan('make:repo', ['name' => 'Book', '--all' => true])
            ->assertSuccessful();

        expect(File::get($this->tempRoot.'/Enums/CacheKeys/BooksKeys.php'))
            ->toContain('namespace Domain\\Catalog\\CacheKeys;')
            ->toContain("case ALL = 'books:all';");

        expect(File::get($this->tempRoot.'/Repositories/Decorators/CachedBooks.php'))
            ->toContain('namespace Domain\\Catalog\\Cached;')
            ->toContain('use Domain\\Catalog\\Repositories\\BooksRepository;')
            ->toContain('use Domain\\Catalog\\Contracts\\BooksInterface;');
    } finally {
        File::deleteDirectory($publishedStubDir);
    }
});

it('generates valid executable PHP classes that integrate with CacheManager end-to-end', function () {
    $nsSuffix = 'Test'.str_replace('.', '', uniqid('', true));
    config()->set('cach-repos.generator.namespaces', [
        'interfaces' => "Generated\\{$nsSuffix}\\Interfaces",
        'core' => "Generated\\{$nsSuffix}\\Core",
        'decorators' => "Generated\\{$nsSuffix}\\Decorators",
        'cache_keys' => "Generated\\{$nsSuffix}\\Keys",
        'models' => 'MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models',
    ]);

    $interfacePath = $this->tempRoot.'/Repositories/Interfaces/SampleLessonsInterface.php';
    $corePath = $this->tempRoot.'/Repositories/Core/SampleLessonsRepository.php';
    $decoratorPath = $this->tempRoot.'/Repositories/Decorators/CachedSampleLessons.php';
    $keysPath = $this->tempRoot.'/Enums/CacheKeys/SampleLessonsKeys.php';

    $this->artisan('make:repo', ['name' => 'SampleLesson', '--interface' => true])
        ->assertSuccessful();

    File::put($interfacePath, <<<PHP
<?php

namespace Generated\\{$nsSuffix}\\Interfaces;

use MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models\\SampleLesson;

interface SampleLessonsInterface
{
    public function findById(int \$id): ?SampleLesson;

    public function notify(int \$id): void;
}
PHP);

    $this->artisan('make:repo', ['name' => 'SampleLesson', '--core' => true, '--cached' => true])
        ->assertSuccessful();

    // Fill in the generated CacheKeys enum and Core/Cached bodies minimally to verify end-to-end compilation & caching.
    File::put($keysPath, <<<PHP
<?php

namespace Generated\\{$nsSuffix}\\Keys;

enum SampleLessonsKeys: string
{
    case TAG = 'sample_lessons';
}
PHP);

    $coreCode = str_replace(
        ['// TODO: implement', 'return null;'],
        ['', ''],
        File::get($corePath)
    );
    $coreCode = preg_replace(
        '/public function findById\(int \$id\): \?\\\\MhdYa9\\\\LaravelCachRepos\\\\Tests\\\\Fixtures\\\\Models\\\\SampleLesson\s*\{\s*\}/',
        <<<'PHP'
public int $calls = 0;
    public int $notifications = 0;

    public function findById(int $id): ?\MhdYa9\LaravelCachRepos\Tests\Fixtures\Models\SampleLesson
    {
        $this->calls++;
        $model = (new SampleLesson)->setRawAttributes(['id' => $id], true);
        $model->exists = true;

        return $model;
    }
PHP,
        $coreCode
    );
    $coreCode = preg_replace(
        '/public function notify\(int \$id\): void\s*\{\s*\}/',
        "public function notify(int \$id): void\n    {\n        \$this->notifications++;\n    }",
        $coreCode
    );
    File::put($corePath, $coreCode);

    $decoratorCode = str_replace(
        '$key = null; // TODO: fill key',
        '$key = "lesson:{$id}";',
        File::get($decoratorPath)
    );
    $decoratorCode = str_replace(
        '$tag = null;',
        '$tag = SampleLessonsKeys::TAG;',
        $decoratorCode
    );
    File::put($decoratorPath, $decoratorCode);

    require_once $interfacePath;
    require_once $keysPath;
    require_once $corePath;
    require_once $decoratorPath;

    config()->set('cach-repos.snapshot.allowed_model_namespaces', [
        'MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models\\',
    ]);

    $coreClass = "Generated\\{$nsSuffix}\\Core\\SampleLessonsRepository";
    $decoratorClass = "Generated\\{$nsSuffix}\\Decorators\\CachedSampleLessons";

    $core = new $coreClass;
    $cached = new $decoratorClass($core);

    $first = $cached->findById(42);
    $second = $cached->findById(42);
    $cached->notify(42);

    expect($first->id)->toBe(42)
        ->and($second->id)->toBe(42)
        ->and($core->calls)->toBe(1)
        ->and($core->notifications)->toBe(1);
});

it('scaffolds and refreshes static interface methods without using $this->repository', function () {
    $nsSuffix = 'Static'.str_replace('.', '', uniqid('', true));
    config()->set('cach-repos.generator.namespaces', [
        'interfaces' => "Generated\\{$nsSuffix}\\Interfaces",
        'core' => "Generated\\{$nsSuffix}\\Core",
        'decorators' => "Generated\\{$nsSuffix}\\Decorators",
        'cache_keys' => "Generated\\{$nsSuffix}\\Keys",
        'models' => 'MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models',
    ]);

    $interfacePath = $this->tempRoot.'/Repositories/Interfaces/TagsInterface.php';
    $corePath = $this->tempRoot.'/Repositories/Core/TagsRepository.php';
    $decoratorPath = $this->tempRoot.'/Repositories/Decorators/CachedTags.php';

    $this->artisan('make:repo', ['name' => 'Tag', '--all' => true])
        ->assertSuccessful();

    expect(File::get($corePath))->toContain("class TagsRepository implements TagsInterface\n{\n}");

    File::put($interfacePath, <<<PHP
<?php

namespace Generated\\{$nsSuffix}\\Interfaces;

interface TagsInterface
{
    public static function popular(int \$limit = 5): array;

    public static function clearStats(): void;
}
PHP);

    $this->artisan('make:repo', ['name' => 'Tag', '--refresh' => true])
        ->assertSuccessful();

    $coreContent = File::get($corePath);
    $decoratorContent = File::get($decoratorPath);

    expect($coreContent)
        ->toContain("class TagsRepository implements TagsInterface\n{\n    public static function popular(int \$limit = 5): array")
        ->toContain('public static function clearStats(): void');

    expect($decoratorContent)
        ->toContain('public static function popular(int $limit = 5): array')
        ->toContain('return TagsRepository::popular($limit);')
        ->toContain('public static function clearStats(): void')
        ->toContain('TagsRepository::clearStats();')
        ->not->toContain('$this->repository->popular')
        ->not->toContain('$this->repository->clearStats');

    // Verify generated PHP files parse with zero syntax errors.
    $coreCode = str_replace('// TODO: implement', 'return [];', $coreContent);
    $coreCode = preg_replace('/(public static function clearStats\(\): void\s*\{\s*)return \[\];/', '$1', $coreCode);
    File::put($corePath, $coreCode);

    require_once $interfacePath;
    require_once $this->tempRoot.'/Enums/CacheKeys/TagsKeys.php';
    require_once $corePath;
    require_once $decoratorPath;

    $decoratorClass = "Generated\\{$nsSuffix}\\Decorators\\CachedTags";
    expect($decoratorClass::popular())->toBe([]);
    $decoratorClass::clearStats();
});

it('avoids parameter shadowing for $key/$ttl/$tag, preserves return-by-reference, and resolves via container binding', function () {
    $nsSuffix = 'Edge'.str_replace('.', '', uniqid('', true));
    config()->set('cach-repos.generator.namespaces', [
        'interfaces' => "Generated\\{$nsSuffix}\\Interfaces",
        'core' => "Generated\\{$nsSuffix}\\Core",
        'decorators' => "Generated\\{$nsSuffix}\\Decorators",
        'cache_keys' => "Generated\\{$nsSuffix}\\Keys",
        'models' => 'MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models',
    ]);

    $interfacePath = $this->tempRoot.'/Repositories/Interfaces/SettingsInterface.php';
    $corePath = $this->tempRoot.'/Repositories/Core/SettingsRepository.php';
    $decoratorPath = $this->tempRoot.'/Repositories/Decorators/CachedSettings.php';
    $keysPath = $this->tempRoot.'/Enums/CacheKeys/SettingsKeys.php';

    $this->artisan('make:repo', ['name' => 'Setting', '--interface' => true])
        ->assertSuccessful();

    File::put($interfacePath, <<<PHP
<?php

namespace Generated\\{$nsSuffix}\\Interfaces;

interface SettingsInterface
{
    public function findByKey(string \$key, ?string \$tag = null, int \$ttl = 60): array;

    public function &getRef(): array;
}
PHP);

    $this->artisan('make:repo', ['name' => 'Setting', '--core' => true, '--cached' => true])
        ->assertSuccessful();

    $decoratorContent = File::get($decoratorPath);
    expect($decoratorContent)
        ->toContain('$cacheKey = null; // TODO: fill key')
        ->toContain('$cacheTtl = null;')
        ->toContain('$cacheTag = null;')
        ->toContain('return CacheManager::cache($cacheKey, $cacheTtl, $cacheTag, function () use ($key, $tag, $ttl)')
        ->toContain('return $this->repository->findByKey($key, $tag, $ttl);');

    $coreContent = str_replace(
        <<<'PHP'
    public function findByKey(string $key, ?string $tag = null, int $ttl = 60): array
    {
        // TODO: implement
    }

    public function &getRef(): array
    {
        // TODO: implement
    }
PHP,
        <<<'PHP'
    public function findByKey(string $key, ?string $tag = null, int $ttl = 60): array
    {
        return [$key, $tag, $ttl];
    }

    private array $items = ['ok'];

    public function &getRef(): array
    {
        return $this->items;
    }
PHP,
        File::get($corePath)
    );
    File::put($corePath, $coreContent);

    require_once $interfacePath;
    require_once $keysPath;
    require_once $corePath;
    require_once $decoratorPath;

    $interfaceClass = "Generated\\{$nsSuffix}\\Interfaces\\SettingsInterface";
    $decoratorClass = "Generated\\{$nsSuffix}\\Decorators\\CachedSettings";

    $this->app->bind($interfaceClass, $decoratorClass);
    $resolved = $this->app->make($interfaceClass);

    expect($resolved)->toBeInstanceOf($decoratorClass)
        ->and($resolved->findByKey('site.name', 'config', 120))->toBe(['site.name', 'config', 120]);

    $ref = &$resolved->getRef();
    $ref[] = 'updated';

    expect($resolved->getRef())->toBe(['ok', 'updated']);
});

it('includes inherited methods when generating and refreshing repositories', function (bool $refresh) {
    $this->artisan('make:repo', ['name' => 'Report', '--all' => $refresh, '--interface' => ! $refresh])
        ->assertSuccessful();

    $interfaces = $this->tempRoot.'/Repositories/Interfaces';
    File::put($interfaces.'/Readable.php', <<<'PHP'
<?php

namespace App\Repositories\Interfaces;

interface Readable
{
    public function find(int $id): ?array;

    public function count(): int;
}
PHP);
    File::put($interfaces.'/ReportsInterface.php', <<<'PHP'
<?php

namespace App\Repositories\Interfaces;

use App\Repositories\Interfaces\Readable as ParentContract;
use Illuminate\Contracts\Support\Arrayable;

interface ReportsInterface extends ParentContract, Exportable, Arrayable, \IteratorAggregate
{
    public function find(int $id): array;
}

interface Exportable extends Readable
{
    public function export(): string;
}
PHP);

    $options = $refresh ? ['--refresh' => true] : ['--core' => true, '--cached' => true];
    $this->artisan('make:repo', ['name' => 'Report', ...$options])->assertSuccessful();

    foreach (['Core/ReportsRepository.php', 'Decorators/CachedReports.php'] as $file) {
        $source = File::get($this->tempRoot.'/Repositories/'.$file);
        expect($source)->toContain(
            'public function find(int $id): array',
            'public function count(): int',
            'public function export(): string',
            'public function toArray()',
            'public function getIterator(): \Traversable',
        );
        expect(substr_count($source, 'public function find('))->toBe(1);
        expect(substr_count($source, 'public function count('))->toBe(1);
    }
})->with(['generation' => false, 'refresh' => true]);
