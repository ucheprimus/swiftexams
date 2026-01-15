<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LicenseController extends Controller
{
    protected $licenseService;

    public function __construct(LicenseService $licenseService)
    {
        $this->licenseService = $licenseService;
        $this->middleware('auth:sanctum');
    }

    /**
     * Get institution's license stats
     */
    public function stats()
    {
        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        $stats = $this->licenseService->getLicenseStats($institution);
        
        return response()->json([
            'success' => true,
            'data' => $stats,
        ]);
    }

    /**
     * Validate license requirements
     */
    public function validateRequirement(Request $request)
    {
        $request->validate([
            'students' => 'required|integer|min:1',
            'subjects' => 'required|integer|min:1',
        ]);

        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        $validation = $this->licenseService->validatePointsAvailability(
            $institution,
            $request->students,
            $request->subjects
        );

        return response()->json([
            'success' => true,
            'data' => $validation,
        ]);
    }

    /**
     * Consume points for exam
     */
    public function consumePoints(Request $request)
    {
        $request->validate([
            'students' => 'required|integer|min:1',
            'subjects' => 'required|integer|min:1',
            'reference' => 'required|string',
            'description' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        try {
            $institution = Auth::user()->institution;
            
            if (!$institution) {
                return response()->json(['error' => 'No institution found'], 404);
            }

            $result = $this->licenseService->consumePoints($institution, $request->all());

            return response()->json([
                'success' => true,
                'message' => 'Points consumed successfully',
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Get consumption history
     */
    public function history(Request $request)
    {
        $request->validate([
            'limit' => 'nullable|integer|min:1|max:100',
            'type' => 'nullable|in:purchase,exam,refund,adjustment',
        ]);

        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        $query = $institution->licenseConsumptions()
            ->with('licensePin');

        if ($request->type) {
            $query->where('transaction_type', $request->type);
        }

        $history = $query->latest()
            ->limit($request->limit ?? 50)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $history,
        ]);
    }

    /**
     * Get active license pins
     */
    public function pins()
    {
        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        $pins = $institution->licensePins()
            ->active()
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $pins,
        ]);
    }
}