<?php

namespace MhdYa9\LaravelCachRepos\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;
use MhdYa9\LaravelCachRepos\Tests\Fixtures\Enums\SampleStatus;

class SampleLesson extends Model
{
    protected $table = 'lessons';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'meta' => 'array',
            'status' => SampleStatus::class,
        ];
    }
}
