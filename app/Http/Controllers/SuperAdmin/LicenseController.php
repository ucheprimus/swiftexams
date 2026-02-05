<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\LicensePin;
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


    /**
 * Generate license pins (for super admin)
 */
public function generateLicensePins(int $count, int $points, ?float $amount = null, int $expiresInDays = 365): array
{
    $pins = [];
    
    for ($i = 0; $i < $count; $i++) {
        $pin = LicensePin::create([
            'pin' => $this->generatePin(),
            'points' => $points,
            'amount' => $amount,
            'currency' => 'NGN', // or 'USD' depending on your needs
            'status' => 'active',
            'generated_by' => auth()->id(),
            'expires_at' => now()->addDays($expiresInDays),
        ]);
        
        $pins[] = [
            'id' => $pin->id,
            'pin' => $pin->pin,
            'points' => $pin->points,
            'amount' => $pin->amount,
            'expires_at' => $pin->expires_at->format('Y-m-d'),
        ];
    }
    
    return $pins;
}

/**
 * Generate unique pin code
 */
private function generatePin(): string
{
    do {
        $pin = strtoupper(substr(md5(uniqid()), 0, 12));
    } while (LicensePin::where('pin', $pin)->exists());

    return $pin;
}
}