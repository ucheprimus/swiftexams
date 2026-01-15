<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class InstitutionAware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        
        if ($user && !$user->is_super_admin && !$user->institution_id) {
            return response()->json([
                'message' => 'User is not associated with any institution'
            ], 403);
        }

        return $next($request);
    }
}