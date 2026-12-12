<?php

namespace MhdYa9\LaravelCachRepos\Support;

use BackedEnum;
use DomainException;
use Exception;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

final class CacheManager
{
    /**
     * Return the stored value or call the loader and cache its result when supported.
     * Tagged calls bypass caching on stores without tag support. Loader exceptions propagate.
     *
     * @template T
     *
     * @param  string|UnitEnum|null  $key  Logical key, including any query or access scope that changes the result. Null bypasses the cache.
     * @param  int|null  $ttl  Lifetime in seconds. Null stores indefinitely. Zero or less bypasses the cache.
     * @param  string|UnitEnum|null  $tag  Invalidation group. Null uses the untagged store.
     * @param  callable(): T  $callback  No-argument loader called on a cache miss or bypass.
     * @return T The cached or freshly loaded result, including null.
     *
     * @throws InvalidArgumentException If a key or tag used for caching is blank.
     */
    public static function cache(string|UnitEnum|null $key, ?int $ttl, string|UnitEnum|null $tag, callable $callback): mixed
    {
        if ($key === null || ($ttl !== null && $ttl <= 0)) {
            return $callback();
        }

        $hashedKey = self::key($key);
        $tagName = $tag === null ? null : self::name($tag);

        try {
            $store = Cache::store(self::storeName());
            if ($tagName !== null && ! $store->supportsTags()) {
                $store = null;
            } elseif ($tagName !== null) {
                $store = $store->tags($tagName);
            }

            $entry = $store?->get($hashedKey);
        } catch (Exception $exception) {
            self::reportException($exception);
            $store = null;
            $entry = null;
        }

        if (is_array($entry) && array_key_exists('snapshot', $entry)) {
            try {
                return (new CacheSnapshot)->restore($entry['snapshot']);
            } catch (Throwable $exception) {
                self::reportException($exception);
            }
        }

        $value = $callback();
        if ($store !== null) {
            try {
                $entry = ['snapshot' => (new CacheSnapshot)->capture($value)];
                $store->put($hashedKey, $entry, $ttl);
            } catch (DomainException) {
                // Return values outside the supported snapshot types directly.
            } catch (Exception $exception) {
                self::reportException($exception);
            }
        }

        return $value;
    }

    /**
     * Remove a single cache entry.
     *
     * @param  string|UnitEnum  $key  The same logical key and type used to cache the value.
     * @param  string|UnitEnum|null  $tag  The same tag used to cache the value, or null for an untagged entry.
     * @return bool Whether the store reports removal. Returns false if the store cannot use the given tag.
     *
     * @throws InvalidArgumentException If the key or tag is blank.
     */
    public static function forget(string|UnitEnum $key, string|UnitEnum|null $tag = null): bool
    {
        $hashedKey = self::key($key);
        $tagName = $tag === null ? null : self::name($tag);

        $store = Cache::store(self::storeName());
        if ($tagName !== null) {
            if (! $store->supportsTags()) {
                return false;
            }
            $store = $store->tags($tagName);
        }

        return (bool) $store->forget($hashedKey);
    }

    /**
     * Flush all entries stored under the given cache tag when supported by the store.
     *
     * @throws InvalidArgumentException If the tag is blank.
     */
    public static function flushTag(string|UnitEnum $tag): bool
    {
        $tagName = self::name($tag);
        $store = Cache::store(self::storeName());

        if (! $store->supportsTags()) {
            return false;
        }

        return (bool) $store->tags($tagName)->flush();
    }

    /**
     * Hash a logical key for storage, separating enum classes from each other and from plain strings.
     */
    private static function key(string|UnitEnum $key): string
    {
        $scope = $key instanceof UnitEnum ? $key::class : 'string';

        return self::prefix().hash('sha256', $scope."\0".self::name($key));
    }

    /**
     * Use a backed enum's value, a pure enum's case name, or the supplied string.
     *
     * @throws InvalidArgumentException If the resulting name is blank.
     */
    private static function name(string|UnitEnum $value): string
    {
        $name = match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            default => $value,
        };

        if (trim($name) === '') {
            throw new InvalidArgumentException('Cache keys and tags must have a name.');
        }

        return $name;
    }

    private static function storeName(): ?string
    {
        $container = Container::getInstance();
        if ($container !== null && $container->bound('config')) {
            $store = $container->make('config')->get('cach-repos.cache.store');

            return is_string($store) && $store !== '' ? $store : null;
        }

        return null;
    }

    private static function prefix(): string
    {
        $container = Container::getInstance();
        if ($container !== null && $container->bound('config')) {
            $prefix = $container->make('config')->get('cach-repos.cache.prefix', 'cach-repos:v1:');

            if (is_string($prefix) && $prefix !== '') {
                return $prefix;
            }
        }

        return 'cach-repos:v1:';
    }

    private static function reportException(Throwable $exception): void
    {
        if (function_exists('report')) {
            report($exception);

            return;
        }

        $container = Container::getInstance();
        if ($container !== null && $container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)->report($exception);
        }
    }
}
