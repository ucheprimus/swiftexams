<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Production Rate Limiting Configuration
    |--------------------------------------------------------------------------
    |
    | Enterprise-grade rate limiting for SwiftExamz
    |
    */

    'limits' => [
        'api' => [
            'max_attempts' => env('RATE_LIMIT_API', 60),
            'decay_minutes' => 1,
            'strategy' => 'sliding_window', // or 'fixed_window'
        ],
        
        'login' => [
            'max_attempts' => env('RATE_LIMIT_LOGIN', 5),
            'decay_minutes' => 1,
        ],
        
        'exams' => [
            'max_attempts' => env('RATE_LIMIT_EXAMS', 30),
            'decay_minutes' => 1,
        ],
        
        'results' => [
            'max_attempts' => env('RATE_LIMIT_RESULTS', 10),
            'decay_minutes' => 1,
        ],
        
        'reports' => [
            'max_attempts' => env('RATE_LIMIT_REPORTS', 20),
            'decay_minutes' => 1,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting Storage
    |--------------------------------------------------------------------------
    |
    | You can configure where rate limiting data is stored.
    | Recommended: redis for production, cache for development
    |
    */
    'storage' => env('RATE_LIMIT_STORAGE', 'cache'), // 'redis', 'database', 'cache'
    
    /*
    |--------------------------------------------------------------------------
    | Bypass Options (for internal services, cron jobs, etc.)
    |--------------------------------------------------------------------------
    */
    'bypass' => [
        'enabled' => env('RATE_LIMIT_BYPASS_ENABLED', false),
        'tokens' => explode(',', env('RATE_LIMIT_BYPASS_TOKENS', '')),
    ],
];