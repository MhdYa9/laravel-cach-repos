<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Cache Storage Settings
    |--------------------------------------------------------------------------
    */
    'cache' => [
        // Cache store name (null uses Laravel's default cache store).
        'store' => env('CACH_REPOS_STORE'),

        // Key prefix applied before hashing logical cache keys.
        'prefix' => env('CACH_REPOS_PREFIX', 'cach-repos:v1:'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Eloquent Snapshot Settings
    |--------------------------------------------------------------------------
    */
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

    /*
    |--------------------------------------------------------------------------
    | Repository Generator Settings
    |--------------------------------------------------------------------------
    */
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
