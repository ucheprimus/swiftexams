<?php

namespace App\Http\Controllers\Institution;

use App\Http\Controllers\Controller;
use App\Services\LicenseService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    protected $licenseService;

    public function __construct(LicenseService $licenseService)
    {
        // REMOVED: Middleware is already applied in routes/api.php
        // $this->middleware(['auth:sanctum', 'institution.aware']);
        $this->licenseService = $licenseService;
    }

    /**
     * Get institution dashboard data
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $institution = $user->institution;
        
        $licenseSummary = $this->licenseService->getInstitutionSummary($institution);
        
        return response()->json([
            'institution' => $institution,
            'user' => $user,
            'license_summary' => $licenseSummary,
            'stats' => [
                'total_exams' => 0, // To be implemented
                'active_exams' => 0, // To be implemented
                'total_candidates' => 0, // To be implemented
                'exams_today' => 0, // To be implemented
            ],
            'server_info' => [
                'local_url' => 'http://' . request()->getHost() . ':8000',
                'connection_code' => $institution->code,
                'server_time' => now()->toDateTimeString(),
            ],
        ]);
    }

    /**
     * Activate a license pin
     */
    public function activateLicense(Request $request)
    {
        $request->validate([
            'pin' => 'required|string|size:19', // XXXX-XXXX-XXXX-XXXX
        ]);
        
        $user = $request->user();
        $institution = $user->institution;
        
        try {
            $result = $this->licenseService->activateLicense($request->pin, $institution);
            
            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 400);
        }
    }
}