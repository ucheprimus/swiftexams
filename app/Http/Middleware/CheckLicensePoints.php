<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Services\LicenseService;
use Illuminate\Support\Facades\Auth;

class CheckLicensePoints
{
    protected $licenseService;

    public function __construct(LicenseService $licenseService)
    {
        $this->licenseService = $licenseService;
    }

    public function handle(Request $request, Closure $next, $minPoints = 1)
    {
        if (Auth::check() && Auth::user()->institution) {
            $institution = Auth::user()->institution;
            $availablePoints = $this->licenseService->getAvailablePoints($institution);
            
            if ($availablePoints < $minPoints) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'error' => 'Insufficient license points',
                        'available_points' => $availablePoints,
                        'required_points' => $minPoints,
                        'action' => 'purchase_required'
                    ], 403);
                }
                
                return redirect()->route('institution.license.dashboard')
                    ->with('warning', "Insufficient license points. Available: {$availablePoints}, Required: {$minPoints}");
            }
        }

        return $next($request);
    }
}