<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;

// Test if Laravel is running
Route::get('/', function () {
    return response()->json([
        'message' => 'SwiftExamz API is running',
        'laravel_version' => app()->version(),
        'timestamp' => now()->toDateTimeString(),
        'status' => 'operational',
        'endpoints' => [
            'GET /' => 'API status',
            'GET /health' => 'Health check',
            'GET /sanctum/csrf-cookie' => 'Get CSRF token',
            'POST /api/login' => 'Login',
            'POST /api/register' => 'Register',
        ]
    ]);
});

// Health check
Route::get('/health', function () {
    return response()->json([
        'status' => 'healthy',
        'service' => 'SwiftExamz API',
        'timestamp' => now()->toISOString(),
    ]);
});

// Sanctum CSRF endpoint
Route::get('/sanctum/csrf-cookie', function (Request $request) {
    // Laravel will automatically set the XSRF-TOKEN cookie
    return response()->json([
        'message' => 'CSRF cookie set successfully',
        'csrf_token' => csrf_token(),
    ]);
});