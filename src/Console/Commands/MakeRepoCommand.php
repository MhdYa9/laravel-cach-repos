<?php

namespace MhdYa9\LaravelCachRepos\Console\Commands;

use Composer\Autoload\ClassLoader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use MhdYa9\LaravelCachRepos\Support\CacheManager;
use MhdYa9\LaravelCachRepos\Support\InterfaceParser;
use ReflectionClass;
use RuntimeException;

/**
 * Artisan command: make:repo
 *
 * Usage:
 *   php artisan make:repo Role --interface  -> creates RolesInterface (shell, fill manually)
 *   php artisan make:repo Role --core       -> reads RolesInterface, creates RolesRepository
 *   php artisan make:repo Role --cached     -> reads RolesInterface, creates CachedRoles + RolesKeys enum
 *   php artisan make:repo Role --all        -> creates interface, core, cached decorator, and cache-keys enum
 *   php artisan make:repo Role --refresh    -> adds newly defined interface methods to existing Core and Cached repos
 */
class MakeRepoCommand extends Command
{
    protected $signature = 'make:repo
                            {name : Singular resource name (e.g. Role)}
                            {--interface : Generate the interface stub only}
                            {--core : Generate the core repository}
                            {--cached : Generate the cached decorator and cache-keys enum}
                            {--all : Generate interface, core, cached decorator, and cache-keys enum}
                            {--refresh : Add newly defined interface methods to existing Core and Cached repos}
                            {--force : Overwrite existing generated files}';

    protected $description = 'Scaffold repository interface, core implementation, cached decorator, and cache-key enum';

    private string $singular;

    private string $plural;

    private string $lower;

    private InterfaceParser $parser;

    public function __construct(?InterfaceParser $parser = null)
    {
        parent::__construct();
        $this->parser = $parser ?? new InterfaceParser;
    }

    public function handle(): int
    {
        $rawName = trim((string) $this->argument('name'));
        $this->singular = Str::studly($rawName);
        if ($this->singular === '') {
            $this->error('Resource name cannot be blank.');

            return self::FAILURE;
        }

        $this->plural = Str::plural($this->singular);
        $this->lower = Str::snake($this->plural);

        $makeAll = (bool) $this->option('all');
        $refresh = (bool) $this->option('refresh');
        $force = (bool) $this->option('force');

        try {
            if ($refresh) {
                return $this->refreshRepositories() ? self::SUCCESS : self::FAILURE;
            }

            if (! $makeAll && ! $this->option('interface') && ! $this->option('core') && ! $this->option('cached')) {
                $this->error('Please provide at least one option: --interface, --core, --cached, --all, or --refresh');
                $this->line('  Usage: php artisan make:repo Role --interface');
                $this->line('         php artisan make:repo Role --core');
                $this->line('         php artisan make:repo Role --cached');
                $this->line('         php artisan make:repo Role --all');
                $this->line('         php artisan make:repo Role --refresh');

                return self::FAILURE;
            }

            if ($makeAll || $this->option('interface')) {
                $this->makeInterface($force);
            }

            if ($makeAll || $this->option('core')) {
                $this->makeCoreRepo($force);
            }

            if ($makeAll || $this->option('cached')) {
                $this->makeCacheKeysEnum($force);
                $this->makeCachedDecorator($force);
            }
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function makeInterface(bool $force): void
    {
        $className = "{$this->plural}Interface";
        $path = $this->targetPath('interfaces', "{$className}.php");

        if (! $force && File::exists($path)) {
            $this->warn("  Interface already exists: {$className}");

            return;
        }

        $stub = $this->loadStub('repo.interface');
        $stub = $this->replace($stub, [
            '{{ namespace }}' => $this->configuredNamespace('interfaces', 'App\\Repositories\\Interfaces'),
            '{{ interface }}' => $className,
        ]);

        $this->writeFile($path, $stub);
        $this->info("  Created interface: {$path}");
    }

    private function makeCoreRepo(bool $force): void
    {
        $className = "{$this->plural}Repository";
        $interfaceName = "{$this->plural}Interface";
        $path = $this->targetPath('core', "{$className}.php");

        if (! $force && File::exists($path)) {
            $this->warn("  Core repository already exists: {$className}");

            return;
        }

        $methods = $this->buildCoreMethodsFromInterface($interfaceName);

        $stub = $this->loadStub('repo.core');
        $stub = $this->replace($stub, [
            '{{ namespace }}' => $this->configuredNamespace('core', 'App\\Repositories\\Core'),
            '{{ modelNamespace }}' => $this->configuredNamespace('models', 'App\\Models'),
            '{{ interfaceNamespace }}' => $this->configuredNamespace('interfaces', 'App\\Repositories\\Interfaces'),
            '{{ model }}' => $this->singular,
            '{{ interface }}' => $interfaceName,
            '{{ class }}' => $className,
            '{{ methods }}' => $methods,
        ]);
        $stub = $this->cleanEmptyMethodsBlock($stub, $methods);

        $this->writeFile($path, $stub);
        $this->info("  Created core repository: {$path}");
    }

    private function makeCachedDecorator(bool $force): void
    {
        $className = "Cached{$this->plural}";
        $coreClass = "{$this->plural}Repository";
        $interfaceName = "{$this->plural}Interface";
        $keysEnum = "{$this->plural}Keys";
        $path = $this->targetPath('decorators', "{$className}.php");

        if (! $force && File::exists($path)) {
            $this->warn("  Cached decorator already exists: {$className}");

            return;
        }

        $methods = $this->buildCachedMethodsFromInterface($interfaceName);

        $stub = $this->loadStub('repo.cached');
        $stub = $this->replace($stub, [
            '{{ namespace }}' => $this->configuredNamespace('decorators', 'App\\Repositories\\Decorators'),
            '{{ cacheManagerClass }}' => CacheManager::class,
            '{{ coreNamespace }}' => $this->configuredNamespace('core', 'App\\Repositories\\Core'),
            '{{ interfaceNamespace }}' => $this->configuredNamespace('interfaces', 'App\\Repositories\\Interfaces'),
            '{{ keysNamespace }}' => $this->configuredNamespace('cache_keys', 'App\\Enums\\CacheKeys'),
            '{{ keysEnum }}' => $keysEnum,
            '{{ coreClass }}' => $coreClass,
            '{{ interface }}' => $interfaceName,
            '{{ class }}' => $className,
            '{{ methods }}' => $methods,
        ]);
        $stub = $this->cleanEmptyMethodsBlock($stub, $methods);

        $this->writeFile($path, $stub);
        $this->info("  Created cached decorator: {$path}");
    }

    private function makeCacheKeysEnum(bool $force): void
    {
        $className = "{$this->plural}Keys";
        $path = $this->targetPath('cache_keys', "{$className}.php");

        if (! $force && File::exists($path)) {
            $this->warn("  Cache-keys enum already exists: {$className}");

            return;
        }

        $stub = $this->loadStub('repo.cachekeys');
        $stub = $this->replace($stub, [
            '{{ namespace }}' => $this->configuredNamespace('cache_keys', 'App\\Enums\\CacheKeys'),
            '{{ class }}' => $className,
            '{{ prefix }}' => $this->lower,
        ]);

        $this->writeFile($path, $stub);
        $this->info("  Created cache-keys enum: {$path}");
    }

    private function refreshRepositories(): bool
    {
        $interfaceName = "{$this->plural}Interface";
        $file = $this->targetPath('interfaces', "{$interfaceName}.php");

        if (! File::exists($file)) {
            $this->error("  Interface {$interfaceName} does not exist. Cannot refresh.");

            return false;
        }

        $methods = $this->interfaceMethods($file, $interfaceName);

        $this->refreshCoreRepo($methods);
        $this->refreshCachedDecorator($methods);

        return true;
    }

    /**
     * @param  list<array{name: string, signature: string, callArguments: string, closureUses: string, paramNames: list<string>, returnsVoid: bool, returnsByRef: bool, isStatic: bool}>  $interfaceMethods
     */
    private function refreshCoreRepo(array $interfaceMethods): void
    {
        $className = "{$this->plural}Repository";
        $path = $this->targetPath('core', "{$className}.php");

        if (! File::exists($path)) {
            $this->warn("  Core repository {$className} does not exist. Skipping core refresh.");

            return;
        }

        $content = File::get($path);
        $existingMethods = array_map('strtolower', $this->parser->extractClassMethods($content));
        $newBlocks = [];

        foreach ($interfaceMethods as $method) {
            if (in_array(strtolower($method['name']), $existingMethods, true)) {
                continue;
            }

            $newBlocks[] = $this->renderCoreMethod($method['signature']);
            $existingMethods[] = strtolower($method['name']);
        }

        if ($newBlocks === []) {
            $this->info("  Core repository {$className} is already up-to-date.");

            return;
        }

        $updated = $this->appendMethodsToClass($content, $newBlocks);
        if ($updated === null) {
            $this->warn("  Could not locate class closing brace in {$className}.php. Skipping core refresh.");

            return;
        }

        File::put($path, $updated);
        $this->info('  Refreshed core repository: Added '.count($newBlocks)." missing methods to {$className}.php");
    }

    /**
     * @param  list<array{name: string, signature: string, callArguments: string, closureUses: string, paramNames: list<string>, returnsVoid: bool, returnsByRef: bool, isStatic: bool}>  $interfaceMethods
     */
    private function refreshCachedDecorator(array $interfaceMethods): void
    {
        $className = "Cached{$this->plural}";
        $path = $this->targetPath('decorators', "{$className}.php");

        if (! File::exists($path)) {
            $this->warn("  Cached decorator {$className} does not exist. Skipping cached refresh.");

            return;
        }

        $content = File::get($path);
        $existingMethods = array_map('strtolower', $this->parser->extractClassMethods($content));
        $newBlocks = [];

        foreach ($interfaceMethods as $method) {
            if (in_array(strtolower($method['name']), $existingMethods, true)) {
                continue;
            }

            $newBlocks[] = $this->renderCachedMethod($method);
            $existingMethods[] = strtolower($method['name']);
        }

        if ($newBlocks === []) {
            $this->info("  Cached decorator {$className} is already up-to-date.");

            return;
        }

        $updated = $this->appendMethodsToClass($content, $newBlocks);
        if ($updated === null) {
            $this->warn("  Could not locate class closing brace in {$className}.php. Skipping cached refresh.");

            return;
        }

        File::put($path, $updated);
        $this->info('  Refreshed cached decorator: Added '.count($newBlocks)." missing methods to {$className}.php");
    }

    private function buildCoreMethodsFromInterface(string $interfaceName): string
    {
        $file = $this->targetPath('interfaces', "{$interfaceName}.php");
        if (! File::exists($file)) {
            $namespace = $this->configuredNamespace('interfaces', 'App\\Repositories\\Interfaces');
            $this->warn("  Interface {$namespace}\\{$interfaceName} not found; generating empty method placeholder.");

            return $this->indent('// TODO: implement interface methods', 1);
        }

        $methods = $this->interfaceMethods($file, $interfaceName);
        $blocks = array_map(
            fn (array $method): string => $this->renderCoreMethod($method['signature']),
            $methods
        );

        return implode("\n\n", $blocks);
    }

    private function buildCachedMethodsFromInterface(string $interfaceName): string
    {
        $file = $this->targetPath('interfaces', "{$interfaceName}.php");
        if (! File::exists($file)) {
            $namespace = $this->configuredNamespace('interfaces', 'App\\Repositories\\Interfaces');
            $this->warn("  Interface {$namespace}\\{$interfaceName} not found; generating empty method placeholder.");

            return $this->indent('// TODO: implement cached methods', 1);
        }

        $methods = $this->interfaceMethods($file, $interfaceName);
        $blocks = array_map(
            fn (array $method): string => $this->renderCachedMethod($method),
            $methods
        );

        return implode("\n\n", $blocks);
    }

    /**
     * @return list<array{name: string, signature: string, callArguments: string, closureUses: string, paramNames: list<string>, returnsVoid: bool, returnsByRef: bool, isStatic: bool}>
     */
    private function interfaceMethods(string $file, string $interfaceName): array
    {
        $namespace = $this->configuredNamespace('interfaces', 'App\Repositories\Interfaces');

        return $this->parser->parseHierarchy(
            File::get($file),
            $namespace.'\\'.$interfaceName,
            fn (string $parent): ?string => $this->readInterfaceSource($parent, $namespace.'\\'),
        );
    }

    private function readInterfaceSource(string $interface, string $namespacePrefix): ?string
    {
        if (str_starts_with(strtolower($interface), strtolower($namespacePrefix))) {
            $relativePath = str_replace('\\', '/', substr($interface, strlen($namespacePrefix)));
            $path = $this->targetPath('interfaces', $relativePath.'.php');
            if (File::isFile($path)) {
                return File::get($path);
            }
        }

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $path = $loader->findFile($interface);
            if ($path !== false) {
                return File::get($path);
            }
        }

        if (interface_exists($interface, false)) {
            $reflection = new ReflectionClass($interface);
            $path = $reflection->getFileName();

            return $path === false
                ? $this->internalInterfaceSource($reflection)
                : File::get($path);
        }

        return null;
    }

    /** @param ReflectionClass<object> $interface */
    private function internalInterfaceSource(ReflectionClass $interface): string
    {
        $methods = [];
        foreach ($interface->getMethods() as $method) {
            $parameters = [];
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->hasType() ? $parameter->getType().' ' : '';
                $reference = $parameter->isPassedByReference() ? '&' : '';
                $variadic = $parameter->isVariadic() ? '...' : '';
                $default = $parameter->isDefaultValueAvailable() ? ' = '.var_export($parameter->getDefaultValue(), true) : '';
                $parameters[] = $type.$reference.$variadic.'$'.$parameter->getName().$default;
            }

            $static = $method->isStatic() ? 'static ' : '';
            $reference = $method->returnsReference() ? '&' : '';
            $returnType = $method->getReturnType() ?? $method->getTentativeReturnType();
            $return = $returnType === null ? '' : ': '.$returnType;
            $methods[] = 'public '.$static.'function '.$reference.$method->getName().'('.implode(', ', $parameters).')'.$return.';';
        }

        $namespace = $interface->inNamespace() ? 'namespace '.$interface->getNamespaceName().'; ' : '';

        return '<?php '.$namespace.'interface '.$interface->getShortName().' { '.implode(' ', $methods).' }';
    }

    private function renderCoreMethod(string $signature): string
    {
        return <<<PHP
    {$signature}
    {
        // TODO: implement
    }
PHP;
    }

    /**
     * @param  array{name: string, signature: string, callArguments: string, closureUses: string, paramNames: list<string>, returnsVoid: bool, returnsByRef: bool, isStatic: bool}  $method
     */
    private function renderCachedMethod(array $method): string
    {
        $signature = $method['signature'];
        $name = $method['name'];
        $callArguments = $method['callArguments'];
        $closureUses = $method['closureUses'];
        $coreClass = "{$this->plural}Repository";
        $target = $method['isStatic'] ? "{$coreClass}::{$name}" : "\$this->repository->{$name}";

        if ($method['returnsByRef']) {
            return <<<PHP
    {$signature}
    {
        return {$target}({$callArguments});
    }
PHP;
        }

        if ($method['returnsVoid']) {
            return <<<PHP
    {$signature}
    {
        {$target}({$callArguments});
    }
PHP;
        }

        $reserved = $method['paramNames'];
        $keyVar = $this->resolveCacheVariableName('$key', '$cacheKey', $reserved);
        $ttlVar = $this->resolveCacheVariableName('$ttl', '$cacheTtl', $reserved);
        $tagVar = $this->resolveCacheVariableName('$tag', '$cacheTag', $reserved);
        $useClause = $closureUses !== '' ? " use ({$closureUses})" : '';

        return <<<PHP
    {$signature}
    {
        {$keyVar} = null; // TODO: fill key
        {$ttlVar} = null;
        {$tagVar} = null;

        return CacheManager::cache({$keyVar}, {$ttlVar}, {$tagVar}, function (){$useClause} {
            return {$target}({$callArguments});
        });
    }
PHP;
    }

    /**
     * @param  list<string>  $reserved
     */
    private function resolveCacheVariableName(string $preferred, string $fallback, array &$reserved): string
    {
        if (! in_array($preferred, $reserved, true)) {
            $reserved[] = $preferred;

            return $preferred;
        }

        $candidate = $fallback;
        $suffix = 2;
        while (in_array($candidate, $reserved, true)) {
            $candidate = $fallback.$suffix;
            $suffix++;
        }

        $reserved[] = $candidate;

        return $candidate;
    }

    /**
     * @param  list<string>  $blocks
     */
    private function appendMethodsToClass(string $content, array $blocks): ?string
    {
        $closingBraceOffset = $this->parser->findClassClosingBraceOffset($content);
        if ($closingBraceOffset === null) {
            return null;
        }

        $before = rtrim(substr($content, 0, $closingBraceOffset));
        $after = substr($content, $closingBraceOffset);
        $insertion = "\n\n".implode("\n\n", $blocks)."\n";

        if (str_ends_with($before, '{')) {
            $insertion = "\n".implode("\n\n", $blocks)."\n";
        }

        return $before.$insertion.$after;
    }

    private function cleanEmptyMethodsBlock(string $stub, string $methods): string
    {
        if (trim($methods) !== '') {
            return $stub;
        }

        return preg_replace('/(?:\r?\n[ \t]*)+(?=\r?\n[ \t]*\})/', '', $stub) ?? $stub;
    }

    private function loadStub(string $stubName): string
    {
        $publishedPath = base_path("stubs/cach-repos/{$stubName}.stub");
        if (File::exists($publishedPath)) {
            return File::get($publishedPath);
        }

        $packagePath = dirname(__DIR__, 3)."/stubs/{$stubName}.stub";
        if (File::exists($packagePath)) {
            return File::get($packagePath);
        }

        throw new RuntimeException("Stub file not found: {$stubName}.stub");
    }

    private function targetPath(string $key, string $fileName): string
    {
        $defaults = [
            'interfaces' => 'app/Repositories/Interfaces',
            'core' => 'app/Repositories/Core',
            'decorators' => 'app/Repositories/Decorators',
            'cache_keys' => 'app/Enums/CacheKeys',
        ];

        $configured = config("cach-repos.generator.paths.{$key}", $defaults[$key]);
        $directory = is_string($configured) && $configured !== '' ? $configured : $defaults[$key];

        if (! $this->isAbsolutePath($directory)) {
            $directory = base_path($directory);
        }

        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$fileName;
    }

    private function configuredNamespace(string $key, string $default): string
    {
        $configured = config("cach-repos.generator.namespaces.{$key}", $default);

        return is_string($configured) && $configured !== ''
            ? trim($configured, '\\')
            : $default;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function replace(string $stub, array $replacements): string
    {
        return str_replace(array_keys($replacements), array_values($replacements), $stub);
    }

    private function writeFile(string $path, string $content): void
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $content);
    }

    private function indent(string $text, int $tabs): string
    {
        $pad = str_repeat('    ', $tabs);

        return implode("\n", array_map(fn (string $line): string => $pad.$line, explode("\n", $text)));
    }
}
