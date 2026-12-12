<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;

it('merges default package configuration and registers make:repo command', function () {
    expect(config('cach-repos.cache.prefix'))->toBe('cach-repos:v1:')
        ->and(config('cach-repos.cache.store'))->toBeNull()
        ->and(config('cach-repos.snapshot.max_depth'))->toBe(48)
        ->and(config('cach-repos.snapshot.allowed_model_namespaces'))->toBe(['App\\Models\\'])
        ->and(config('cach-repos.generator.namespaces.decorators'))->toBe('App\\Repositories\\Decorators');

    expect(Artisan::all())->toHaveKey('make:repo');
});

it('publishes configuration and stub files', function () {
    $configTarget = config_path('cach-repos.php');
    $stubsTarget = base_path('stubs/cach-repos');

    File::delete($configTarget);
    File::deleteDirectory($stubsTarget);

    try {
        $this->artisan('vendor:publish', ['--tag' => 'cach-repos-config', '--force' => true])
            ->assertSuccessful();
        $this->artisan('vendor:publish', ['--tag' => 'cach-repos-stubs', '--force' => true])
            ->assertSuccessful();

        expect(File::exists($configTarget))->toBeTrue()
            ->and(File::exists($stubsTarget.'/repo.interface.stub'))->toBeTrue()
            ->and(File::exists($stubsTarget.'/repo.core.stub'))->toBeTrue()
            ->and(File::exists($stubsTarget.'/repo.cached.stub'))->toBeTrue()
            ->and(File::exists($stubsTarget.'/repo.cachekeys.stub'))->toBeTrue();
    } finally {
        File::delete($configTarget);
        File::deleteDirectory($stubsTarget);
    }
});
