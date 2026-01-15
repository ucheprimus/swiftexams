<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     * Only exclude the CSRF cookie endpoint itself
     *
     * @var array<int, string>
     */
    protected $except = [
        'sanctum/csrf-cookie',
    ];
}