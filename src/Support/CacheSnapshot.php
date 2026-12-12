<?php

namespace MhdYa9\LaravelCachRepos\Support;

use DomainException;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use ReflectionClass;
use SplObjectStorage;

/** Encode read models and collections as plain data for stores that disallow PHP objects. */
final class CacheSnapshot
{
    /** @var SplObjectStorage<Model, int> */
    private SplObjectStorage $seen;

    /** @var array<int, Model> */
    private array $restored = [];

    /** @var list<string> */
    private array $allowedModelNamespaces;

    /** @var list<class-string<Model>> */
    private array $allowedModels;

    private int $maxDepth;

    /**
     * Initialize model reference tracking for one snapshot operation.
     *
     * @param  list<string>|null  $allowedModelNamespaces
     * @param  list<class-string<Model>>|null  $allowedModels
     */
    public function __construct(
        ?array $allowedModelNamespaces = null,
        ?array $allowedModels = null,
        ?int $maxDepth = null,
    ) {
        $this->seen = new SplObjectStorage;
        $this->allowedModelNamespaces = array_values(array_filter(
            $allowedModelNamespaces ?? $this->resolveConfigArray('cach-repos.snapshot.allowed_model_namespaces', ['App\\Models\\']),
            fn (mixed $namespace): bool => is_string($namespace) && $namespace !== ''
        ));
        $this->allowedModels = array_values(array_filter(
            $allowedModels ?? $this->resolveConfigArray('cach-repos.snapshot.allowed_models', []),
            fn (mixed $class): bool => is_string($class) && $class !== ''
        ));
        $configuredMaxDepth = $maxDepth ?? $this->resolveConfigInt('cach-repos.snapshot.max_depth', 48);
        $this->maxDepth = max(0, $configuredMaxDepth);
    }

    /**
     * Convert a read result to plain data while tracking shared model references.
     *
     * @param  mixed  $value  A scalar, null, array, supported collection, or supported Eloquent model.
     * @param  int  $depth  Internal nesting counter. Leave it at zero when starting a snapshot.
     * @return mixed Scalars, null, or a tagged array representing the result.
     *
     * @throws DomainException If the value, model state, or nesting cannot be cached.
     */
    public function capture(mixed $value, int $depth = 0): mixed
    {
        if ($depth === 0) {
            $this->seen = new SplObjectStorage;
        }
        if ($depth > $this->maxDepth) {
            throw new DomainException('Result exceeds cache snapshot depth.');
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        $capture = fn (mixed $item): mixed => $this->capture($item, $depth + 1);
        if (is_array($value)) {
            return ['array', array_map($capture, $value)];
        }
        if ($value instanceof Collection && in_array($value::class, [Collection::class, ModelCollection::class], true)) {
            return [$value::class, array_map($capture, $value->all())];
        }
        if (! $value instanceof Model || ! $this->supportsModel($value::class)) {
            throw new DomainException('Unsupported cache result.');
        }
        if (isset($this->seen[$value])) {
            return ['reference', $this->seen[$value]];
        }

        $class = $value::class;
        $defaults = new $class;
        if ($value->getChanges() !== [] || $value->getCasts() !== $defaults->getCasts()) {
            throw new DomainException('Model has runtime changes or casts.');
        }

        $id = count($this->seen);
        $this->seen[$value] = $id;
        $state = [
            'id' => $id,
            'class' => $class,
            'table' => $value->getTable(),
            'keyName' => $value->getKeyName(),
            'keyType' => $value->getKeyType(),
            'incrementing' => $value->getIncrementing(),
            'connection' => $value->getConnectionName(),
            'exists' => $value->exists,
            'recent' => $value->wasRecentlyCreated,
            'timestamps' => $value->timestamps,
            'preventLazyLoading' => $value->preventsLazyLoading,
            'hidden' => $value->getHidden(),
            'visible' => $value->getVisible(),
            'appends' => $value->getAppends(),
            'original' => $capture($value->getRawOriginal()),
            'attributes' => $capture($value->getAttributes()),
            'relations' => $capture($value->getRelations()),
        ];

        if ($value instanceof Pivot) {
            $state['parent'] = $capture($value->pivotParent);
            $state['related'] = $capture($value->pivotRelated);
            $state['foreignKey'] = $value->getForeignKey();
            $state['relatedKey'] = $value->getRelatedKey();
            if ($value instanceof MorphPivot) {
                $state['morphType'] = $value->getMorphType();
                $state['morphClass'] = is_string($state['morphType']) && $state['morphType'] !== ''
                    ? $value->getRawOriginal($state['morphType'])
                    : null;
                if (! is_string($state['morphClass']) || $state['morphClass'] === '') {
                    throw new DomainException('Morph pivot has no stored discriminator.');
                }
            }
        }

        return ['model', $state];
    }

    /**
     * Rebuild the result and its model references from captured data.
     *
     * @param  mixed  $snapshot  Plain data produced by capture().
     * @return mixed The reconstructed value in its original supported type.
     *
     * @throws DomainException If the snapshot payload is malformed or references an unsupported model.
     */
    public function restore(mixed $snapshot): mixed
    {
        $this->restored = [];

        return $this->restoreValue($snapshot);
    }

    /**
     * Recursively rebuild a snapshot value while tracking restored model references.
     *
     * @throws DomainException If the snapshot payload is malformed or references an unsupported model.
     */
    private function restoreValue(mixed $snapshot): mixed
    {
        if (! is_array($snapshot)) {
            if ($snapshot !== null && ! is_scalar($snapshot)) {
                throw new DomainException('Invalid cache snapshot.');
            }

            return $snapshot;
        }

        if (! array_is_list($snapshot) || count($snapshot) !== 2) {
            throw new DomainException('Invalid cache snapshot.');
        }

        [$kind, $data] = $snapshot;

        if ($kind === 'reference') {
            if (! is_int($data) || $data < 0 || ! array_key_exists($data, $this->restored)) {
                throw new DomainException('Unknown cache snapshot reference.');
            }

            return $this->restored[$data];
        }

        if (! is_array($data)) {
            throw new DomainException('Invalid cache snapshot.');
        }

        return match ($kind) {
            'array' => array_map($this->restoreValue(...), $data),
            Collection::class => new Collection(array_map($this->restoreValue(...), $data)),
            ModelCollection::class => $this->restoreModelCollection($data),
            'model' => $this->restoreModel($data),
            default => throw new DomainException('Unknown cache snapshot type.'),
        };
    }

    /**
     * Rebuild an Eloquent model collection and ensure every entry is a Model instance.
     *
     * @param  array<array-key, mixed>  $items
     */
    private function restoreModelCollection(array $items): ModelCollection
    {
        $models = [];
        foreach ($items as $key => $item) {
            $restored = $this->restoreValue($item);
            if (! $restored instanceof Model) {
                throw new DomainException('Invalid cached model collection.');
            }

            $models[$key] = $restored;
        }

        return new ModelCollection($models);
    }

    /**
     * Rebuild one model from its saved attributes, relations, and instance settings.
     *
     * @param  array<string, mixed>  $state  Model state from capture(), including its local reference ID.
     */
    private function restoreModel(array $state): Model
    {
        $requiredKeys = [
            'id',
            'class',
            'table',
            'keyName',
            'keyType',
            'incrementing',
            'connection',
            'exists',
            'recent',
            'timestamps',
            'preventLazyLoading',
            'hidden',
            'visible',
            'appends',
            'original',
            'attributes',
            'relations',
        ];

        foreach ($requiredKeys as $requiredKey) {
            if (! array_key_exists($requiredKey, $state)) {
                throw new DomainException('Invalid cached model snapshot.');
            }
        }

        $id = $state['id'];
        if (! is_int($id) || $id < 0 || array_key_exists($id, $this->restored)) {
            throw new DomainException('Invalid cached model snapshot.');
        }

        $class = $state['class'];
        if (! is_string($class) || ! $this->supportsModel($class)) {
            throw new DomainException('Unknown cached model.');
        }

        if (! is_string($state['table']) || $state['table'] === ''
            || ! is_string($state['keyName']) || $state['keyName'] === ''
            || ! is_string($state['keyType']) || $state['keyType'] === ''
            || ($state['connection'] !== null && (! is_string($state['connection']) || $state['connection'] === ''))
            || ! is_bool($state['incrementing'])
            || ! is_bool($state['exists'])
            || ! is_bool($state['recent'])
            || ! is_bool($state['timestamps'])
            || ! is_bool($state['preventLazyLoading'])
            || ! $this->isStringArray($state['hidden'])
            || ! $this->isStringArray($state['visible'])
            || ! $this->isStringArray($state['appends'])) {
            throw new DomainException('Invalid cached model snapshot.');
        }

        $model = new $class;

        if ($model instanceof Pivot) {
            if (! array_key_exists('parent', $state)
                || ! array_key_exists('related', $state)
                || ! array_key_exists('foreignKey', $state)
                || ! array_key_exists('relatedKey', $state)
                || ($state['foreignKey'] !== null && (! is_string($state['foreignKey']) || $state['foreignKey'] === ''))
                || ($state['relatedKey'] !== null && (! is_string($state['relatedKey']) || $state['relatedKey'] === ''))) {
                throw new DomainException('Invalid cached pivot snapshot.');
            }

            if ($model instanceof MorphPivot) {
                if (! array_key_exists('morphType', $state)
                    || ! array_key_exists('morphClass', $state)
                    || ! is_string($state['morphType'])
                    || $state['morphType'] === ''
                    || ! is_string($state['morphClass'])
                    || $state['morphClass'] === '') {
                    throw new DomainException('Invalid cached morph pivot snapshot.');
                }
            }
        }

        $this->restored[$id] = $model;
        $model->setTable($state['table'])->setConnection($state['connection']);
        $model->setKeyName($state['keyName'])->setKeyType($state['keyType'])->setIncrementing($state['incrementing']);
        $model->exists = $state['exists'];
        $model->wasRecentlyCreated = $state['recent'];
        $model->timestamps = $state['timestamps'];
        $model->preventsLazyLoading = $state['preventLazyLoading'];
        $model->setHidden($state['hidden'])->setVisible($state['visible'])->setAppends($state['appends']);

        $original = $this->restoreValue($state['original']);
        if (! is_array($original)) {
            throw new DomainException('Invalid cached model snapshot.');
        }
        $model->setRawAttributes($original, true);

        $attributes = $this->restoreValue($state['attributes']);
        if (! is_array($attributes)) {
            throw new DomainException('Invalid cached model snapshot.');
        }
        $model->setRawAttributes($attributes);

        $relations = $this->restoreValue($state['relations']);
        if (! is_array($relations)) {
            throw new DomainException('Invalid cached model snapshot.');
        }
        foreach ($relations as $relationName => $relationValue) {
            if (! is_string($relationName) || $relationName === '') {
                throw new DomainException('Invalid cached model snapshot.');
            }
        }
        $model->setRelations($relations);

        if ($model instanceof Pivot) {
            $parent = $this->restoreValue($state['parent']);
            $related = $this->restoreValue($state['related']);
            if (($parent !== null && ! $parent instanceof Model)
                || ($related !== null && ! $related instanceof Model)) {
                throw new DomainException('Invalid cached pivot snapshot.');
            }

            $model->pivotParent = $parent;
            $model->pivotRelated = $related;
            $model->setPivotKeys($state['foreignKey'], $state['relatedKey']);

            if ($model instanceof MorphPivot) {
                $model->setMorphType($state['morphType'])->setMorphClass($state['morphClass']);
            }
        }

        return $model;
    }

    private function isStringArray(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check whether a class is a supported Eloquent pivot or an allowed Eloquent model.
     */
    private function supportsModel(string $class): bool
    {
        if (in_array($class, [Pivot::class, MorphPivot::class], true)) {
            return true;
        }

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if (! $reflection->isInstantiable()
            || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            return false;
        }

        if (in_array($class, $this->allowedModels, true)) {
            return true;
        }

        foreach ($this->allowedModelNamespaces as $namespace) {
            if ($namespace === '*') {
                return true;
            }

            $prefix = rtrim($namespace, '\\').'\\';
            if (str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $default
     * @return list<mixed>
     */
    private function resolveConfigArray(string $key, array $default): array
    {
        $container = Container::getInstance();
        if ($container !== null && $container->bound('config')) {
            $value = $container->make('config')->get($key, $default);

            return is_array($value) ? array_values($value) : $default;
        }

        return $default;
    }

    private function resolveConfigInt(string $key, int $default): int
    {
        $container = Container::getInstance();
        if ($container !== null && $container->bound('config')) {
            $value = $container->make('config')->get($key, $default);

            return is_int($value) ? $value : $default;
        }

        return $default;
    }
}
