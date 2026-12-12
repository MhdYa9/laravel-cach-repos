# Laravel Cache Repos

Typed cache manager, safe Eloquent model snapshot serializer, cache-key enum convention, and `make:repo` scaffolding for the **Interface -> Core Repository -> Cached Decorator** pattern in Laravel.

## Requirements

- PHP `^8.2`
- Laravel `11.x`, `12.x`, or `13.x`

## Installation

`MhdYa9\LaravelCachRepos\LaravelCachReposServiceProvider` is registered automatically via Laravel package auto-discovery.

### Option 1: From Packagist

```bash
composer require mhdya9/laravel-cach-repos
```

### Option 2: From a Private or Public Git VCS Repository

Add the VCS repository entry to your application's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/MhdYa9/laravel-cach-repos.git"
        }
    ]
}
```

For a private repository over SSH, use `"url": "git@github.com:MhdYa9/laravel-cach-repos.git"`.

Then require the package:

```bash
composer require mhdya9/laravel-cach-repos:^1.0
```

If the repository does not have tagged releases yet, require a branch (for example `dev-main` or `dev-master`):

```bash
composer require mhdya9/laravel-cach-repos:dev-main
```

### Option 3: From a Local Path Repository (Monorepo / Local Development)

Add a `path` repository in your application's `composer.json` pointing to your local checkout:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "../laravel-cach-repos",
            "options": {
                "symlink": true
            }
        }
    ]
}
```

Then require the package:

```bash
composer require mhdya9/laravel-cach-repos:@dev
```

## Publishing Configuration & Stubs

Publish the configuration file (`config/cach-repos.php`):

```bash
php artisan vendor:publish --tag=cach-repos-config
```

Optionally publish the generator stubs to `stubs/cach-repos/` to customize scaffolded files:

```bash
php artisan vendor:publish --tag=cach-repos-stubs
```

When published stubs exist in `base_path('stubs/cach-repos')`, `make:repo` uses them instead of the package defaults (`repo.interface.stub`, `repo.core.stub`, `repo.cached.stub`, `repo.cachekeys.stub`).

## Configuration

`config/cach-repos.php`:

```php
return [
    'cache' => [
        // Cache store name (null uses Laravel's default cache store).
        'store' => env('CACH_REPOS_STORE'),

        // Key prefix applied before hashing logical cache keys.
        'prefix' => env('CACH_REPOS_PREFIX', 'cach-repos:v1:'),
    ],

    'snapshot' => [
        // Maximum recursion depth when capturing nested models, arrays, and collections.
        'max_depth' => 48,

        // Model class namespace prefixes allowed to be captured and restored.
        // Use ['*'] to allow any Eloquent Model subclass.
        'allowed_model_namespaces' => [
            'App\\Models\\',
        ],

        // Explicit Eloquent Model classes outside the allowed namespaces.
        'allowed_models' => [],
    ],

    'generator' => [
        'namespaces' => [
            'interfaces' => 'App\\Repositories\\Interfaces',
            'core' => 'App\\Repositories\\Core',
            'decorators' => 'App\\Repositories\\Decorators',
            'cache_keys' => 'App\\Enums\\CacheKeys',
            'models' => 'App\\Models',
        ],

        // Paths relative to base_path() (or absolute paths).
        'paths' => [
            'interfaces' => 'app/Repositories/Interfaces',
            'core' => 'app/Repositories/Core',
            'decorators' => 'app/Repositories/Decorators',
            'cache_keys' => 'app/Enums/CacheKeys',
        ],
    ],
];
```

### Environment Variables

- `CACH_REPOS_STORE`: Optional cache store name defined in `config/cache.php` (for example `redis` or `array`). Leave unset/`null` to use Laravel's default store.
- `CACH_REPOS_PREFIX`: Prefix prepended to SHA-256 hashed cache keys (defaults to `'cach-repos:v1:'`).

## Scaffolding Repositories (`make:repo`)

`make:repo` scaffolds a consistent 4-part structure from a singular resource name (for example `Role`):

| Option | Purpose | Generated Files (default paths) |
| --- | --- | --- |
| `--interface` | Create the contract interface | `app/Repositories/Interfaces/RolesInterface.php` |
| `--core` | Create the database/Eloquent repository implementing the interface | `app/Repositories/Core/RolesRepository.php` |
| `--cached` | Create the cache-keys enum and cached decorator wrapping the core repo | `app/Enums/CacheKeys/RolesKeys.php`, `app/Repositories/Decorators/CachedRoles.php` |
| `--all` | Run `--interface`, `--core`, and `--cached` together | All four files above |
| `--refresh` | Parse the interface and append missing methods to existing Core and Cached classes | Updates `RolesRepository.php` and `CachedRoles.php` |
| `--force` | Overwrite existing generated files (`--interface`, `--core`, `--cached`, `--all`) | Target file(s) |

### Recommended Workflow

1. **Create the interface first**, then define your repository method signatures:

   ```bash
   php artisan make:repo Role --interface
   ```

   Edit `app/Repositories/Interfaces/RolesInterface.php`:

   ```php
   <?php

   namespace App\Repositories\Interfaces;

   use App\Models\Role;
   use Illuminate\Database\Eloquent\Collection;

   interface RolesInterface
   {
       public function all(): Collection;

       public function findById(int $id): ?Role;

       public function create(array $attributes): Role;
   }
   ```

2. **Generate the core repository, cache-keys enum, and cached decorator** from the interface:

   ```bash
   php artisan make:repo Role --core --cached
   ```

   Or generate everything at once and populate the interface before running `--refresh`:

   ```bash
   php artisan make:repo Role --all
   # Add methods to RolesInterface.php, then:
   php artisan make:repo Role --refresh
   ```

   `--refresh` uses the token-based `InterfaceParser` to inspect `RolesInterface` and append only missing methods to `RolesRepository` and `CachedRoles` without overwriting existing method bodies. It supports `use` imports, aliases, group `use` statements, union/intersection/DNF types, defaults, variadics, pass-by-reference, `void`/`never` return types (which bypass `CacheManager::cache()` in the decorator), and `static` interface methods.

3. **Implement the core queries** in `app/Repositories/Core/RolesRepository.php` and configure cache keys, TTLs, tags, and invalidation in `app/Enums/CacheKeys/RolesKeys.php` and `app/Repositories/Decorators/CachedRoles.php`:

   ```php
   <?php

   namespace App\Enums\CacheKeys;

   enum RolesKeys: string
   {
       case Tag = 'roles';
       case All = 'roles:all';

       public static function byId(int $id): string
       {
           return "roles:id:{$id}";
       }
   }
   ```

   ```php
   <?php

   namespace App\Repositories\Decorators;

   use App\Enums\CacheKeys\RolesKeys;
   use App\Models\Role;
   use App\Repositories\Core\RolesRepository;
   use App\Repositories\Interfaces\RolesInterface;
   use Illuminate\Database\Eloquent\Collection;
   use MhdYa9\LaravelCachRepos\Support\CacheManager;

   class CachedRoles implements RolesInterface
   {
       public function __construct(private RolesRepository $repository) {}

       public function all(): Collection
       {
           return CacheManager::cache(
               RolesKeys::All,
               3600,
               RolesKeys::Tag,
               fn () => $this->repository->all(),
           );
       }

       public function findById(int $id): ?Role
       {
           return CacheManager::cache(
               RolesKeys::byId($id),
               3600,
               RolesKeys::Tag,
               fn () => $this->repository->findById($id),
           );
       }

       public function create(array $attributes): Role
       {
           $role = $this->repository->create($attributes);

           CacheManager::flushTag(RolesKeys::Tag);

           return $role;
       }
   }
   ```

## Binding Interfaces to Cached Decorators in `AppServiceProvider`

Because the generated decorator type-hints the concrete core repository (`private RolesRepository $repository`), Laravel's service container resolves the dependency automatically when you bind the interface to the cached decorator in `app/Providers/AppServiceProvider.php`:

```php
<?php

namespace App\Providers;

use App\Repositories\Core\RolesRepository;
use App\Repositories\Decorators\CachedRoles;
use App\Repositories\Interfaces\RolesInterface;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RolesInterface::class, CachedRoles::class);
    }
}
```

If you need to disable caching conditionally (for example via an environment flag), you can swap the binding cleanly:

```php
$this->app->bind(
    RolesInterface::class,
    config('app.env') === 'local' ? RolesRepository::class : CachedRoles::class,
);
```

Controllers, actions, and services then type-hint `RolesInterface` without knowing whether calls hit the database directly or go through `CachedRoles`.

## `CacheManager` Usage

Namespace: `MhdYa9\LaravelCachRepos\Support\CacheManager`

### `CacheManager::cache()`

```php
public static function cache(
    string|UnitEnum|null $key,
    ?int $ttl,
    string|UnitEnum|null $tag,
    callable $callback,
): mixed
```

- **Caching & bypass rules**:
  - `$key === null` or `$ttl !== null && $ttl <= 0` bypasses the cache and executes `$callback()` directly.
  - `$ttl === null` caches the entry indefinitely (until forgotten or evicted).
  - `$tag === null` uses the untagged cache store.
  - When `$tag` is non-null on a store that does not support tags (such as `file` or `database`), caching is safely bypassed and `$callback()` is executed directly.
- **Typed key isolation**:
  - Plain strings, `BackedEnum` cases (using `$enum->value`), and pure `UnitEnum` cases (using `$enum->name`) are scoped by type/class before SHA-256 hashing, so `Status::Ok` (backed by `200`), `OtherStatus::Ok` (also `200`), and `'200'` never collide.
  - Blank non-null keys or tags (e.g. `''` or whitespace-only) throw `InvalidArgumentException`.
- **Exception & snapshot handling**:
  - Exceptions thrown by `$callback()` propagate normally.
  - Store connection/serialization failures or corrupted cached snapshots are reported via Laravel's exception handler (`report()`) and recover gracefully by invoking `$callback()`.
  - Return values outside `CacheSnapshot`'s supported types (such as arbitrary non-Model objects or closures) are returned directly without failing the request.

### `CacheManager::forget()`

```php
public static function forget(string|UnitEnum $key, string|UnitEnum|null $tag = null): bool
```

Removes a single cached entry using the same `$key` type and `$tag` used when storing it. Returns `false` if a non-null `$tag` is passed on a cache store that does not support tags. Throws `InvalidArgumentException` for blank keys or tags.

### `CacheManager::flushTag()`

```php
public static function flushTag(string|UnitEnum $tag): bool
```

Flushes all cached entries under the given tag when supported by the store (returns `false` on stores without tag support). Throws `InvalidArgumentException` for a blank tag.

## `CacheSnapshot` Usage

Namespace: `MhdYa9\LaravelCachRepos\Support\CacheSnapshot`

`CacheSnapshot` converts read results into plain tagged arrays (instead of PHP object serialization) and reconstructs them on cache read. This prevents `__PHP_Incomplete_Class` errors, avoids PHP `unserialize()` object-injection risks, and preserves model state across array, database, file, and Redis stores.

### Supported Types

- `null` and scalars (`int`, `float`, `string`, `bool`)
- Nested `array`s (including arrays with arbitrary string keys)
- `Illuminate\Support\Collection` and `Illuminate\Database\Eloquent\Collection`
- Allowed `Illuminate\Database\Eloquent\Model` subclasses (preserving `table`, `keyName`, `keyType`, `incrementing`, `connection`, `exists`, `wasRecentlyCreated`, `timestamps`, `preventsLazyLoading`, `hidden`, `visible`, `appends`, raw originals, attributes, class-defined casts, and loaded relations)
- `Pivot` and `MorphPivot` relations (preserving `pivotParent`, `pivotRelated`, `foreignKey`, `relatedKey`, `morphType`, and `morphClass`)
- Shared and circular model object references within a single snapshot

### Direct Usage

```php
use MhdYa9\LaravelCachRepos\Support\CacheSnapshot;

$snapshot = new CacheSnapshot();

$encoded = $snapshot->capture($lessonWithRelations);
$restored = $snapshot->restore($encoded);
```

You can also pass explicit overrides to the constructor:

```php
$snapshot = new CacheSnapshot(
    allowedModelNamespaces: ['App\\Models\\', 'Domain\\Catalog\\Models\\'],
    allowedModels: [\Spatie\Permission\Models\Role::class],
    maxDepth: 64,
);
```

### Safety & Validation Rules

`CacheSnapshot` throws `DomainException` when:

- A model class is not instantiable, is not a `Model` subclass, or is outside `allowed_model_namespaces` / `allowed_models` (on both `capture()` and `restore()`).
- A model has runtime `getChanges()` or runtime-merged `getCasts()` differing from class defaults.
- A `MorphPivot` has no stored morph discriminator.
- Nesting depth exceeds `snapshot.max_depth`.
- A snapshot payload passed to `restore()` is malformed or corrupted (invalid marker structure, unknown reference, invalid `id`/metadata types, non-array model state fields, invalid `ModelCollection` entries, or corrupted pivot/morph pivot fields).

## Testing & Code Formatting

Run the package test suite, code style check, and Composer validation:

```bash
composer test
vendor/bin/pint --test
composer validate --strict
```

## License

The MIT License (MIT). Please see [LICENSE](LICENSE) for more information.
