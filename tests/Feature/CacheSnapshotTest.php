<?php

use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use MhdYa9\LaravelCachRepos\Support\CacheSnapshot;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Models\AbstractFixtureModel;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Models\RequiresConstructorArgModel;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Models\SampleLesson;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\OtherModels\DisallowedModel;

it('rejects models outside allowed namespaces by default on capture and restore', function () {
    $lesson = (new SampleLesson)->setRawAttributes(['id' => 1], true);

    $defaultSnapshot = new CacheSnapshot;
    expect(fn () => $defaultSnapshot->capture($lesson))->toThrow(DomainException::class, 'Unsupported cache result.');

    $captured = (new CacheSnapshot(['MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models\\']))->capture($lesson);
    expect(fn () => (new CacheSnapshot)->restore($captured))->toThrow(DomainException::class, 'Unknown cached model.');
});

it('allows models via explicit allowed_models, normalized namespaces, or wildcard', function () {
    $disallowed = (new DisallowedModel)->setRawAttributes(['id' => 5], true);

    config()->set('cach-repos.snapshot.allowed_models', [DisallowedModel::class]);
    $snapshotByClass = new CacheSnapshot;
    $restored = $snapshotByClass->restore($snapshotByClass->capture($disallowed));
    expect($restored)->toBeInstanceOf(DisallowedModel::class)
        ->and($restored->id)->toBe(5);

    config()->set('cach-repos.snapshot.allowed_models', []);
    config()->set('cach-repos.snapshot.allowed_model_namespaces', ['MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Other']);
    expect(fn () => (new CacheSnapshot)->capture($disallowed))->toThrow(DomainException::class, 'Unsupported cache result.');

    config()->set('cach-repos.snapshot.allowed_model_namespaces', ['*']);
    $wildcard = new CacheSnapshot;
    expect($wildcard->restore($wildcard->capture($disallowed)))->toBeInstanceOf(DisallowedModel::class);
});

it('rejects models with runtime changes or runtime casts', function () {
    config()->set('cach-repos.snapshot.allowed_model_namespaces', ['*']);

    $lessonWithCasts = (new SampleLesson)->setRawAttributes(['id' => 1], true)->mergeCasts(['extra' => 'string']);
    expect(fn () => (new CacheSnapshot)->capture($lessonWithCasts))
        ->toThrow(DomainException::class, 'Model has runtime changes or casts.');

    $changedLesson = (new SampleLesson)->setRawAttributes(['id' => 1, 'title' => 'New'], true);
    $changedLesson->syncChanges();
    $changedLesson->setRawAttributes(['id' => 1, 'title' => 'Old'], false);
    // Simulate a persisted change list via reflection-free Eloquent flow:
    $lessonWithChanges = new class extends SampleLesson
    {
        public function getChanges(): array
        {
            return ['title' => 'Updated'];
        }
    };
    expect(fn () => (new CacheSnapshot)->capture($lessonWithChanges))
        ->toThrow(DomainException::class, 'Model has runtime changes or casts.');
});

it('rejects morph pivots without stored discriminator', function () {
    $parent = (new SampleLesson)->setRawAttributes(['id' => 1], true);
    $pivot = MorphPivot::fromRawAttributes($parent, ['lesson_id' => 1], 'taggables', true);
    $pivot->setMorphType('taggable_type');

    expect(fn () => (new CacheSnapshot(['*']))->capture($pivot))
        ->toThrow(DomainException::class, 'Morph pivot has no stored discriminator.');
});

it('enforces max depth on nested values', function () {
    $snapshot = new CacheSnapshot(maxDepth: 2);
    $deep = [[['too-deep']]];

    expect(fn () => $snapshot->capture($deep))->toThrow(DomainException::class, 'Result exceeds cache snapshot depth.');
});

it('rejects malformed snapshot payloads cleanly with DomainException', function (mixed $payload) {
    $snapshot = new CacheSnapshot(['*']);

    expect(fn () => $snapshot->restore($payload))->toThrow(DomainException::class);
})->with([
    'object' => [new stdClass],
    'associative array' => [['kind' => 'array']],
    'empty array' => [[]],
    'single element array' => [['array']],
    'unknown kind' => [['bogus', []]],
    'missing reference' => [['reference', 99]],
    'non-array model payload' => [['model', 'bad']],
    'incomplete model payload' => [['model', ['class' => SampleLesson::class]]],
    'non-model in model collection' => [[ModelCollection::class, [123]]],
]);

it('throws DomainException instead of TypeError or offset errors on corrupted model state fields', function (Closure $mutateState) {
    $lesson = (new SampleLesson)->setRawAttributes(['id' => 10], true);
    $snapshot = new CacheSnapshot(['*']);
    $captured = $snapshot->capture($lesson);
    $captured[1] = $mutateState($captured[1]);

    expect(fn () => $snapshot->restore($captured))->toThrow(DomainException::class);
})->with([
    'string id' => [fn (array $s) => [...$s, 'id' => '0']],
    'negative id' => [fn (array $s) => [...$s, 'id' => -1]],
    'float id' => [fn (array $s) => [...$s, 'id' => 1.5]],
    'bool id' => [fn (array $s) => [...$s, 'id' => true]],
    'null id' => [fn (array $s) => [...$s, 'id' => null]],
    'array id' => [fn (array $s) => [...$s, 'id' => ['bad']]],
    'abstract model class' => [fn (array $s) => [...$s, 'class' => AbstractFixtureModel::class]],
    'model requiring constructor args' => [fn (array $s) => [...$s, 'class' => RequiresConstructorArgModel::class]],
    'non-string class' => [fn (array $s) => [...$s, 'class' => 123]],
    'null table' => [fn (array $s) => [...$s, 'table' => null]],
    'empty table' => [fn (array $s) => [...$s, 'table' => '']],
    'non-string table' => [fn (array $s) => [...$s, 'table' => ['lessons']]],
    'null keyName' => [fn (array $s) => [...$s, 'keyName' => null]],
    'empty keyName' => [fn (array $s) => [...$s, 'keyName' => '']],
    'non-string keyName' => [fn (array $s) => [...$s, 'keyName' => 123]],
    'null keyType' => [fn (array $s) => [...$s, 'keyType' => null]],
    'empty keyType' => [fn (array $s) => [...$s, 'keyType' => '']],
    'non-string keyType' => [fn (array $s) => [...$s, 'keyType' => ['int']]],
    'empty connection' => [fn (array $s) => [...$s, 'connection' => '']],
    'non-string connection' => [fn (array $s) => [...$s, 'connection' => 123]],
    'non-bool incrementing' => [fn (array $s) => [...$s, 'incrementing' => 1]],
    'non-bool exists' => [fn (array $s) => [...$s, 'exists' => 'true']],
    'non-bool recent' => [fn (array $s) => [...$s, 'recent' => null]],
    'non-bool timestamps' => [fn (array $s) => [...$s, 'timestamps' => []]],
    'non-bool preventLazyLoading' => [fn (array $s) => [...$s, 'preventLazyLoading' => 0]],
    'non-array hidden' => [fn (array $s) => [...$s, 'hidden' => 'meta']],
    'non-string item in hidden' => [fn (array $s) => [...$s, 'hidden' => [123]]],
    'non-array visible' => [fn (array $s) => [...$s, 'visible' => 123]],
    'non-string item in visible' => [fn (array $s) => [...$s, 'visible' => [['nested']]]],
    'non-array appends' => [fn (array $s) => [...$s, 'appends' => null]],
    'non-string item in appends' => [fn (array $s) => [...$s, 'appends' => [false]]],
    'scalar original' => [fn (array $s) => [...$s, 'original' => 'bad']],
    'null original' => [fn (array $s) => [...$s, 'original' => null]],
    'model-typed original' => [fn (array $s) => [...$s, 'original' => ['reference', 0]]],
    'scalar attributes' => [fn (array $s) => [...$s, 'attributes' => 42]],
    'collection-typed attributes' => [fn (array $s) => [...$s, 'attributes' => [Collection::class, []]]],
    'scalar relations' => [fn (array $s) => [...$s, 'relations' => 'bad']],
    'null relations' => [fn (array $s) => [...$s, 'relations' => null]],
    'integer-keyed relations' => [fn (array $s) => [...$s, 'relations' => ['array', [0 => 'bad']]]],
    'empty-keyed relations' => [fn (array $s) => [...$s, 'relations' => ['array', ['' => 'bad']]]],
]);

it('rejects duplicate model ids and corrupted pivot or morph pivot fields with DomainException', function () {
    $parent = (new SampleLesson)->setRawAttributes(['id' => 1], true);
    $snapshot = new CacheSnapshot(['*']);

    $lessonWithDupId = $snapshot->capture($parent);
    $childPayload = $snapshot->capture($parent);
    $lessonWithDupId[1]['relations'] = ['array', ['dup' => $childPayload]];
    expect(fn () => $snapshot->restore($lessonWithDupId))->toThrow(DomainException::class);

    $pivot = Pivot::fromRawAttributes($parent, ['lesson_id' => 1, 'tag_id' => 2], 'lesson_tag', true);
    $pivot->setPivotKeys('lesson_id', 'tag_id');
    $capturedPivot = $snapshot->capture($pivot);

    foreach ([
        fn (array $s) => array_diff_key($s, ['parent' => true]),
        fn (array $s) => [...$s, 'parent' => 'not-a-model'],
        fn (array $s) => [...$s, 'related' => ['array', []]],
        fn (array $s) => [...$s, 'foreignKey' => 123],
        fn (array $s) => [...$s, 'foreignKey' => ''],
        fn (array $s) => [...$s, 'relatedKey' => ['tag_id']],
        fn (array $s) => [...$s, 'relatedKey' => ''],
    ] as $mutate) {
        $payload = $capturedPivot;
        $payload[1] = $mutate($payload[1]);
        expect(fn () => $snapshot->restore($payload))->toThrow(DomainException::class);
    }

    $morphPivot = MorphPivot::fromRawAttributes($parent, [
        'lesson_id' => 1,
        'taggable_type' => 'lesson',
        'tag_id' => 2,
    ], 'taggables', true);
    $morphPivot->setPivotKeys('lesson_id', 'tag_id')->setMorphType('taggable_type')->setMorphClass('lesson');
    $capturedMorph = $snapshot->capture($morphPivot);

    foreach ([
        fn (array $s) => array_diff_key($s, ['morphType' => true]),
        fn (array $s) => [...$s, 'morphType' => null],
        fn (array $s) => [...$s, 'morphType' => ''],
        fn (array $s) => [...$s, 'morphType' => 123],
        fn (array $s) => [...$s, 'morphClass' => null],
        fn (array $s) => [...$s, 'morphClass' => ''],
        fn (array $s) => [...$s, 'morphClass' => ['lesson']],
    ] as $mutate) {
        $payload = $capturedMorph;
        $payload[1] = $mutate($payload[1]);
        expect(fn () => $snapshot->restore($payload))->toThrow(DomainException::class);
    }
});

it('allows unkeyed pivots and supports reusing the same CacheSnapshot instance safely', function () {
    $parent = (new SampleLesson)->setRawAttributes(['id' => 7], true);
    $pivot = Pivot::fromRawAttributes($parent, ['lesson_id' => 7, 'tag_id' => 3], 'lesson_tag', true);

    $snapshot = new CacheSnapshot(['*']);
    $firstCaptured = $snapshot->capture($pivot);
    $secondCaptured = $snapshot->capture($parent);

    $restoredPivot = $snapshot->restore($firstCaptured);
    $restoredLesson = $snapshot->restore($secondCaptured);

    expect($restoredPivot)->toBeInstanceOf(Pivot::class)
        ->and($restoredPivot->getForeignKey())->toBeNull()
        ->and($restoredPivot->getRelatedKey())->toBeNull()
        ->and($restoredLesson)->toBeInstanceOf(SampleLesson::class)
        ->and($restoredLesson->id)->toBe(7);
});

it('rejects string references and models requiring constructor arguments with DomainException', function () {
    $lesson = (new SampleLesson)->setRawAttributes(['id' => 11], true);
    $snapshot = new CacheSnapshot(['*']);
    $captured = $snapshot->capture($lesson);

    expect(fn () => $snapshot->restore(['array', [$captured, ['reference', '0']]]))
        ->toThrow(DomainException::class, 'Unknown cache snapshot reference.')
        ->and(fn () => $snapshot->restore(['array', [$captured, ['reference', -1]]]))
        ->toThrow(DomainException::class, 'Unknown cache snapshot reference.');

    $requiresArg = new RequiresConstructorArgModel('dep');
    expect(fn () => $snapshot->capture($requiresArg))
        ->toThrow(DomainException::class, 'Unsupported cache result.');
});
