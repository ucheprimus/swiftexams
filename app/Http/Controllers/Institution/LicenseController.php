<?php

namespace App\Http\Controllers\Institution;

use App\Http\Controllers\Controller;
use App\Services\LicenseService;
use App\Models\Institution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LicenseController extends Controller
{
    protected $licenseService;

    public function __construct(LicenseService $licenseService)
    {
        $this->licenseService = $licenseService;
    }

    /**
     * Get license statistics
     */
    public function stats()
    {
        $institutionId = Auth::user()->institution_id;
        
        if (!$institutionId) {
            return response()->json([
                'success' => false,
                'error' => 'No institution found'
            ], 404);
        }
        
        // Get the license summary from service
        $summary = $this->licenseService->getLicenseSummary($institutionId);
        
        // If you want to temporarily keep debug info for troubleshooting, use this:
        // $summary['debug'] = $this->getDebugInfo($institutionId);
        
        return response()->json($summary);
    }

    /**
     * Get debug information (optional - for troubleshooting)
     */
    private function getDebugInfo($institutionId)
    {
        $institution = Institution::find($institutionId);
        
        if (!$institution) {
            return ['error' => 'Institution not found'];
        }
        
        return [
            'institution_id' => $institution->id,
            'institution_name' => $institution->name,
            'institution_license_balance' => $institution->license_balance,
            'license_pins_count' => $institution->licensePins()->count(),
            'active_license_pins_count' => $institution->licensePins()->active()->count(),
            'active_license_pins_points' => $institution->licensePins()->active()->sum('points'),
            'license_consumptions_count' => $institution->licenseConsumptions()->count(),
            'license_consumptions_total_points' => $institution->licenseConsumptions()->sum('points'),
            'manual_calculation' => [
                'total_from_active_pins' => $institution->licensePins()->active()->sum('points'),
                'consumed_points_total' => $institution->licenseConsumptions()->sum('points'),
                'calculated_available' => max(0, 
                    $institution->licensePins()->active()->sum('points') - 
                    $institution->licenseConsumptions()->sum('points')
                ),
            ]
        ];
    }

    /**
     * Get license transaction history
     */
    public function history(Request $request)
    {
        $institutionId = Auth::user()->institution_id;
        
        if (!$institutionId) {
            return response()->json([
                'success' => false,
                'error' => 'No institution found'
            ], 404);
        }
        
        $transactions = $this->licenseService->getTransactionHistory(
            $institutionId,
            $request->get('limit', 50),
            $request->get('type'),
            $request->get('start_date'),
            $request->get('end_date')
        );
        
        return response()->json([
            'success' => true,
            'data' => $transactions
        ]);
    }

    /**
     * Get available license pins
     */
    public function pins()
    {
        $institutionId = Auth::user()->institution_id;
        
        if (!$institutionId) {
            return response()->json([
                'success' => false,
                'error' => 'No institution found'
            ], 404);
        }
        
        $pins = $this->licenseService->getAvailableLicensePins($institutionId);
        
        return response()->json([
            'success' => true,
            'data' => $pins
        ]);
    }

    /**
     * Validate license requirement
     */
    public function validateRequirement(Request $request)
    {
        $request->validate([
            'pins_required' => 'required|integer|min:1',
            'purpose' => 'nullable|string',
            'reference_id' => 'nullable|string'
        ]);
        
        $institutionId = Auth::user()->institution_id;
        $pinsRequired = $request->pins_required;
        
        $availablePins = $this->licenseService->getAvailablePins($institutionId);
        $hasSufficientPins = $availablePins >= $pinsRequired;
        
        return response()->json([
            'success' => true,
            'data' => [
                'pins_required' => $pinsRequired,
                'available_pins' => $availablePins,
                'has_sufficient_pins' => $hasSufficientPins,
                'deficit' => $hasSufficientPins ? 0 : $pinsRequired - $availablePins,
                'message' => $hasSufficientPins 
                    ? 'Sufficient license pins available' 
                    : 'Insufficient license pins'
            ]
        ]);
    }

    /**
     * Consume license points
     */
    public function consumePoints(Request $request)
    {
        $request->validate([
            'points' => 'required|integer|min:1',
            'purpose' => 'required|string',
            'reference' => 'required|string',
            'description' => 'nullable|string',
            'metadata' => 'nullable|array'
        ]);
        
        $institutionId = Auth::user()->institution_id;
        
        try {
            $transaction = $this->licenseService->consumePins(
                $institutionId,
                $request->points,
                $request->purpose,
                $request->reference,
                $request->description ?? "License consumption for {$request->purpose}",
                $request->metadata
            );
            
            return response()->json([
                'success' => true,
                'message' => 'License points consumed successfully',
                'data' => $transaction
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * Get pricing plans (for future purchase)
     */
    public function pricingPlans()
    {
        $plans = [
            [
                'id' => 1,
                'name' => 'Starter',
                'pins' => 100,
                'price_per_pin' => 50,
                'total' => 5000,
                'description' => 'Perfect for small classes',
                'features' => ['Basic support', 'Email assistance'],
                'popular' => false
            ],
            [
                'id' => 2,
                'name' => 'School',
                'pins' => 500,
                'price_per_pin' => 45,
                'total' => 22500,
                'description' => 'For medium-sized schools',
                'features' => ['Priority support', 'Phone assistance', 'Bulk upload'],
                'popular' => true
            ],
            [
                'id' => 3,
                'name' => 'District',
                'pins' => 1000,
                'price_per_pin' => 40,
                'total' => 40000,
                'description' => 'For large institutions',
                'features' => ['Dedicated support', 'Custom integration', 'Advanced analytics'],
                'popular' => false
            ],
            [
                'id' => 4,
                'name' => 'State',
                'pins' => 5000,
                'price_per_pin' => 35,
                'total' => 175000,
                'description' => 'For state-wide deployment',
                'features' => ['24/7 Support', 'API Access', 'Custom Development'],
                'popular' => false
            ]
        ];
        
        return response()->json([
            'success' => true,
            'data' => $plans
        ]);
    }

    /**
     * Create purchase request
     */
    public function purchaseRequest(Request $request)
    {
        $request->validate([
            'plan_id' => 'nullable|integer',
            'pins' => 'required|integer|min:10|max:10000',
            'payment_method' => 'required|in:card,transfer',
            'amount' => 'nullable|numeric|min:0'
        ]);
        
        $institutionId = Auth::user()->institution_id;
        $institution = Institution::find($institutionId);
        
        if (!$institution) {
            return response()->json([
                'success' => false,
                'error' => 'Institution not found'
            ], 404);
        }
        
        $reference = 'PURCHASE-' . time() . '-' . strtoupper(substr(md5(microtime()), 0, 6));
        $pins = $request->pins;
        $amount = $request->amount ?? ($pins * 50);
        
        if ($request->payment_method === 'transfer') {
            return response()->json([
                'success' => true,
                'data' => [
                    'payment_method' => 'transfer',
                    'reference' => $reference,
                    'pins' => $pins,
                    'amount' => $amount,
                    'amount_formatted' => '₦' . number_format($amount, 2),
                    'bank_details' => [
                        'bank_name' => 'GTBank',
                        'account_name' => 'SwiftExamz Limited',
                        'account_number' => '0123456789',
                        'reference' => $reference
                    ],
                    'instructions' => 'Send payment proof to payments@swiftexamz.com. Pins will be added within 24 hours after payment confirmation.',
                    'status' => 'pending',
                    'created_at' => now()->format('Y-m-d H:i:s')
                ],
                'message' => 'Bank transfer details generated. Please make payment and send proof.'
            ]);
        } else {
            return response()->json([
                'success' => true,
                'data' => [
                    'payment_method' => 'card',
                    'reference' => $reference,
                    'pins' => $pins,
                    'amount' => $amount,
                    'amount_formatted' => '₦' . number_format($amount, 2),
                    'status' => 'pending_payment_gateway',
                    'created_at' => now()->format('Y-m-d H:i:s'),
                    'note' => 'Payment gateway integration in progress. For now, please use bank transfer or contact support.'
                ],
                'message' => 'Card payment integration is in progress. Please use bank transfer for now.'
            ]);
        }
    }

    /**
     * Activate a license pin (optional - if you have this feature)
     */
    public function activatePin(Request $request)
    {
        $request->validate([
            'pin_code' => 'required|string|size:12',
        ]);
        
        $institutionId = Auth::user()->institution_id;
        
        try {
            // Find the pin
            $pin = \App\Models\LicensePin::where('pin', $request->pin_code)
                ->where('status', 'active')
                ->whereNull('used_by')
                ->first();
            
            if (!$pin) {
                return response()->json([
                    'success' => false,
                    'error' => 'Invalid or already used license pin'
                ], 400);
            }
            
            // Assign to institution
            $pin->used_by = $institutionId;
            $pin->save();
            
            // Record purchase transaction
            $institution = Institution::find($institutionId);
            \App\Models\LicenseConsumption::create([
                'institution_id' => $institutionId,
                'license_pin_id' => $pin->id,
                'transaction_type' => 'purchase',
                'points' => $pin->points,
                'balance_before' => $this->licenseService->getAvailablePins($institutionId),
                'balance_after' => $this->licenseService->getAvailablePins($institutionId) + $pin->points,
                'reference' => 'pin_activation_' . $pin->pin,
                'description' => "Activated license pin: {$pin->pin}",
                'metadata' => ['pin_code' => $pin->pin]
            ]);
            
            return response()->json([
                'success' => true,
                'message' => 'License pin activated successfully',
                'data' => [
                    'pin' => $pin->pin,
                    'points' => $pin->points,
                    'new_balance' => $this->licenseService->getAvailablePins($institutionId)
                ]
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * Get license consumption summary (monthly/yearly)
     */
    public function consumptionSummary(Request $request)
    {
        $institutionId = Auth::user()->institution_id;
        
        if (!$institutionId) {
            return response()->json([
                'success' => false,
                'error' => 'No institution found'
            ], 404);
        }
        
        $period = $request->get('period', 'monthly'); // monthly, yearly
        
        if ($period === 'monthly') {
            $summary = $this->licenseService->getMonthlyConsumption($institutionId);
        } else {
            // Implement yearly consumption if needed
            $summary = [
                'period' => 'yearly',
                'total_consumed' => \App\Models\LicenseConsumption::where('institution_id', $institutionId)
                    ->where('transaction_type', 'exam')
                    ->sum('points'),
                'year' => now()->year
            ];
        }
        
        return response()->json([
            'success' => true,
            'data' => $summary
        ]);
    }
}