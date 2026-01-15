<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\LicenseService;
use Illuminate\Http\Request;

class LicenseController extends Controller
{
    protected $licenseService;

    public function __construct(LicenseService $licenseService)
    {
        $this->middleware(['auth:sanctum', 'check.superadmin']);
        $this->licenseService = $licenseService;
    }

    /**
     * Generate license pins
     */
    public function generatePins(Request $request)
    {
        $validated = $request->validate([
            'count' => 'required|integer|min:1|max:100',
            'points' => 'required|integer|min:10|max:10000',
            'amount' => 'nullable|numeric|min:0',
            'expires_in_days' => 'integer|min:1|max:1095', // 3 years max
        ]);

        $pins = $this->licenseService->generateLicensePins(
            $validated['count'],
            $validated['points'],
            $validated['amount'] ?? null,
            $validated['expires_in_days'] ?? 365
        );

        return response()->json([
            'message' => 'License pins generated successfully',
            'count' => count($pins),
            'pins' => $pins,
        ], 201);
    }

    /**
     * Get all license pins
     */
    public function index(Request $request)
    {
        $query = \App\Models\LicensePin::with(['generator', 'institution']);
        
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }
        
        if ($request->has('search')) {
            $query->where('pin', 'like', '%' . $request->search . '%');
        }
        
        $pins = $query->latest()->paginate($request->per_page ?? 50);
        
        return response()->json($pins);
    }

    /**
     * Get license pin statistics
     */
    public function statistics()
    {
        $stats = [
            'total_generated' => \App\Models\LicensePin::count(),
            'active' => \App\Models\LicensePin::where('status', 'active')->count(),
            'used' => \App\Models\LicensePin::where('status', 'used')->count(),
            'expired' => \App\Models\LicensePin::where('status', 'expired')->count(),
            'total_points' => \App\Models\LicensePin::sum('points'),
            'total_revenue' => \App\Models\LicensePin::sum('amount'),
            'unused_points' => \App\Models\LicensePin::where('status', 'active')->sum('points'),
        ];
        
        return response()->json($stats);
    }

    /**
     * Revoke a license pin
     */
    public function revoke($id)
    {
        $pin = \App\Models\LicensePin::findOrFail($id);
        
        if ($pin->status === 'used') {
            return response()->json([
                'message' => 'Cannot revoke an already used license pin'
            ], 400);
        }
        
        $pin->update(['status' => 'revoked']);
        
        return response()->json([
            'message' => 'License pin revoked successfully'
        ]);
    }

    /**
     * Export license pins
     */
    public function export(Request $request)
    {
        $pins = \App\Models\LicensePin::whereIn('status', ['active', 'used'])
            ->latest()
            ->get();
        
        $csvData = "Pin,Points,Amount,Status,Generated At,Used At,Used By\n";
        
        foreach ($pins as $pin) {
            $csvData .= implode(',', [
                $pin->pin,
                $pin->points,
                $pin->amount ?? '0',
                $pin->status,
                $pin->created_at->format('Y-m-d H:i:s'),
                $pin->used_at ? $pin->used_at->format('Y-m-d H:i:s') : '',
                $pin->institution ? $pin->institution->name : '',
            ]) . "\n";
        }
        
        return response($csvData, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="license_pins_' . date('Y-m-d') . '.csv"',
        ]);
    }
}