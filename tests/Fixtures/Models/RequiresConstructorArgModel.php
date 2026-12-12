<?php

namespace MhdYa9\LaravelCachRepos\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

class RequiresConstructorArgModel extends Model
{
    public function __construct(string $requiredDependency)
    {
        parent::__construct();
    }

    public static function bootHasEvents(): void {}
}
