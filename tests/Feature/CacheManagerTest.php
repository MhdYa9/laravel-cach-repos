<?php

use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use MhdYa9\LaravelCachRepos\Support\CacheManager;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\AlternateStatus;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\PureKey;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\SampleStatus;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\StringKey;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Models\SampleLesson;

beforeEach(function () {
    config()->set('cach-repos.snapshot.allowed_model_namespaces', [
        'App\\Models\\',
        'MhdYa9\\LaravelCachRepos\\Tests\\Fixtures\\Models\\',
    ]);
});

it('caches nullable and falsy values until expiry', function (mixed $value) {
    $calls = 0;
    $load = function () use (&$calls, $value) {
        $calls++;

        return $value;
    };

    expect(CacheManager::cache('key', 5, null, $load))->toBe($value)
        ->and(CacheManager::cache('key', 5, null, $load))->toBe($value);

    $this->travel(6)->seconds();
    CacheManager::cache('key', 5, null, $load);

    expect($calls)->toBe(2);
})->with([[null], [false], [0], [''], [[]]]);

it('preserves models, casts, collections, pivot metadata, circular references, and marker-shaped arrays', function () {
    $lesson = (new SampleLesson)->setRawAttributes([
        'id' => 8,
        'is_published' => 1,
        'meta' => json_encode(['level' => 'beginner']),
        'status' => 200,
    ], true)->setTable('lessons');
    $lesson->exists = true;
    $lesson->wasRecentlyCreated = true;
    $lesson->makeHidden(['meta'])->append(['computed']);

    $pivot = Pivot::fromRawAttributes($lesson, ['lesson_id' => 8, 'tag_id' => 3], 'lesson_tag', true);
    $pivot->setPivotKeys('lesson_id', 'tag_id');
    $lesson->setRelation('pivot', $pivot);

    $morphPivot = MorphPivot::fromRawAttributes($lesson, [
        'lesson_id' => 8,
        'taggable_type' => 'lesson',
        'tag_id' => 4,
    ], 'taggables', true);
    $morphPivot->setPivotKeys('lesson_id', 'tag_id')->setMorphType('taggable_type')->setMorphClass('lesson');
    $lesson->setRelation('morphPivot', $morphPivot);

    $result = [
        '__cache_model' => 'literal',
        'items' => collect(['key' => $lesson]),
        'models' => new ModelCollection([$lesson]),
        'empty' => new ModelCollection,
    ];

    CacheManager::cache('lesson', null, null, fn () => $result);
    $hit = CacheManager::cache('lesson', null, null, fn () => throw new LogicException('Should hit cache'));

    $copy = $hit['items']->get('key');
    expect($hit['__cache_model'])->toBe('literal')
        ->and($hit['items']::class)->toBe(Collection::class)
        ->and($hit['models'])->toBeInstanceOf(ModelCollection::class)
        ->and($hit['empty'])->toBeInstanceOf(ModelCollection::class)
        ->and($copy)->toBeInstanceOf(SampleLesson::class)
        ->and($hit['models']->first())->toBe($copy)
        ->and($copy->exists)->toBeTrue()
        ->and($copy->wasRecentlyCreated)->toBeTrue()
        ->and($copy->is_published)->toBeTrue()
        ->and($copy->meta)->toBe(['level' => 'beginner'])
        ->and($copy->status)->toBe(SampleStatus::Ok)
        ->and($copy->getHidden())->toBe(['meta'])
        ->and($copy->getAppends())->toBe(['computed'])
        ->and($copy->pivot->pivotParent)->toBe($copy)
        ->and($copy->pivot->getRelatedKey())->toBe('tag_id')
        ->and($copy->morphPivot)->toBeInstanceOf(MorphPivot::class)
        ->and($copy->morphPivot->getMorphType())->toBe('taggable_type')
        ->and($copy->morphPivot->getQueueableId())->toBe('lesson_id:8:tag_id:4:taggable_type:lesson');
});

it('isolates tagged keys, bypasses null keys and non-positive TTLs, and supports forget and flushTag', function () {
    CacheManager::cache('lesson', null, 'staff', fn () => 1);
    CacheManager::cache('lesson', null, 'public', fn () => 2);

    expect(CacheManager::cache('lesson', 0, 'staff', fn () => 3))->toBe(3)
        ->and(CacheManager::cache('lesson', -10, 'staff', fn () => 9))->toBe(9)
        ->and(CacheManager::cache(null, 30, null, fn () => 4))->toBe(4);

    expect(CacheManager::forget('lesson', 'staff'))->toBeTrue()
        ->and(CacheManager::cache('lesson', null, 'staff', fn () => 5))->toBe(5)
        ->and(CacheManager::cache('lesson', null, 'public', fn () => 99))->toBe(2);

    expect(CacheManager::flushTag('staff'))->toBeTrue()
        ->and(CacheManager::cache('lesson', null, 'staff', fn () => 6))->toBe(6)
        ->and(CacheManager::cache('lesson', null, 'public', fn () => 7))->toBe(2);
});

it('propagates a failing callback and allows a later retry', function () {
    expect(fn () => CacheManager::cache('failure', 60, null, fn () => throw new RuntimeException('failed')))
        ->toThrow(RuntimeException::class, 'failed');

    expect(CacheManager::cache('failure', 60, null, fn () => 1))->toBe(1);
});

it('keeps string keys, pure enums, and distinct backed enums separate', function () {
    expect(CacheManager::cache(SampleStatus::Ok, null, null, fn () => 1))->toBe(1)
        ->and(CacheManager::cache(AlternateStatus::Ok, null, null, fn () => 2))->toBe(2)
        ->and(CacheManager::cache('200', null, null, fn () => 3))->toBe(3)
        ->and(CacheManager::cache(SampleStatus::Blank, null, null, fn () => 4))->toBe(4)
        ->and(CacheManager::cache('0', null, null, fn () => 5))->toBe(5)
        ->and(CacheManager::cache(PureKey::All, null, PureKey::Featured, fn () => 6))->toBe(6)
        ->and(CacheManager::cache('All', null, PureKey::Featured, fn () => 7))->toBe(7);

    expect(CacheManager::cache(SampleStatus::Ok, null, null, fn () => 99))->toBe(1)
        ->and(CacheManager::cache(AlternateStatus::Ok, null, null, fn () => 99))->toBe(2)
        ->and(CacheManager::cache('200', null, null, fn () => 99))->toBe(3)
        ->and(CacheManager::cache(PureKey::All, null, PureKey::Featured, fn () => 99))->toBe(6);
});

it('rejects blank keys and tags consistently', function () {
    expect(fn () => CacheManager::cache('   ', 60, null, fn () => 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CacheManager::cache('valid', 60, '   ', fn () => 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CacheManager::cache(StringKey::Blank, 60, null, fn () => 1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CacheManager::forget('  '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CacheManager::flushTag('  '))->toThrow(InvalidArgumentException::class);

    Cache::setDefaultDriver('database');
    expect(fn () => CacheManager::forget('key', '   '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => CacheManager::flushTag('   '))->toThrow(InvalidArgumentException::class);
});

it('bypasses unsupported values and tagged operations on stores without tag support', function () {
    $object = new stdClass;
    expect(CacheManager::cache('object', 60, null, fn () => $object))->toBe($object)
        ->and(CacheManager::cache('object', 60, null, fn () => 'fresh'))->toBe('fresh');

    Cache::setDefaultDriver('database');
    expect(CacheManager::cache('key', 60, 'tag', fn () => 1))->toBe(1)
        ->and(CacheManager::cache('key', 60, 'tag', fn () => 2))->toBe(2)
        ->and(CacheManager::forget('key', 'tag'))->toBeFalse()
        ->and(CacheManager::flushTag('tag'))->toBeFalse();
});

it('respects configured prefix and store', function () {
    config()->set('cache.stores.custom_array', ['driver' => 'array']);
    config()->set('cach-repos.cache.store', 'custom_array');
    config()->set('cach-repos.cache.prefix', 'myapp:v2:');

    expect(CacheManager::cache('item', 60, null, fn () => 'from-custom'))->toBe('from-custom');

    $expectedKey = 'myapp:v2:'.hash('sha256', "string\0item");
    expect(Cache::store('custom_array')->has($expectedKey))->toBeTrue()
        ->and(Cache::store('array')->has($expectedKey))->toBeFalse();
});

it('reports corrupted snapshot payloads and recovers by invoking the callback', function () {
    Exceptions::fake();

    $hashedKey = 'cach-repos:v1:'.hash('sha256', "string\0corrupt");
    Cache::store()->put($hashedKey, ['snapshot' => ['unknown_kind', []]], 60);

    expect(CacheManager::cache('corrupt', 60, null, fn () => 'recomputed'))->toBe('recomputed')
        ->and(CacheManager::cache('corrupt', 60, null, fn () => 'stale'))->toBe('recomputed');

    Exceptions::assertReported(DomainException::class);
});
