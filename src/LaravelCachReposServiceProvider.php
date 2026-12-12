<?php

namespace MhdYa9\LaravelCachRepos;

use Illuminate\Support\ServiceProvider;
use MhdYa9\LaravelCachRepos\Console\Commands\MakeRepoCommand;

class LaravelCachReposServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cach-repos.php', 'cach-repos');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cach-repos.php' => config_path('cach-repos.php'),
            ], 'cach-repos-config');

            $this->publishes([
                __DIR__.'/../stubs' => base_path('stubs/cach-repos'),
            ], 'cach-repos-stubs');

            $this->commands([
                MakeRepoCommand::class,
            ]);
        }
    }
}
