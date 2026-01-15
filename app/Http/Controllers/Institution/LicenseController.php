<?php

namespace App\Http\Controllers\Institution;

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
    }

    /**
     * Get institution license stats and balance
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
        
        $availablePins = $this->licenseService->getAvailablePins($institutionId);
        $totalPins = $this->licenseService->getTotalPins($institutionId);
        $usedPins = $this->licenseService->getUsedPins($institutionId);
        
        // Get monthly consumption
        $monthlyConsumption = $this->licenseService->getMonthlyConsumption($institutionId);
        
        // Get upcoming expirations
        $upcomingExpirations = $this->licenseService->getUpcomingExpirations($institutionId);
        
        return response()->json([
            'success' => true,
            'data' => [
                'balance' => [
                    'available' => $availablePins,
                    'total_purchased' => $totalPins,
                    'total_consumed' => $usedPins,
                    'balance_percentage' => $totalPins > 0 ? ($availablePins / $totalPins) * 100 : 0
                ],
                'monthly_usage' => $monthlyConsumption,
                'upcoming_expirations' => $upcomingExpirations,
                'institution_id' => $institutionId
            ]
        ]);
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
        // Hardcoded for now, will be from database later
        $plans = [
            [
                'id' => 1,
                'name' => 'Starter',
                'pins' => 100,
                'price_per_pin' => 50,
                'total' => 5000,
                'description' => 'Perfect for small classes',
                'features' => ['Basic support', 'Email assistance']
            ],
            [
                'id' => 2,
                'name' => 'School',
                'pins' => 500,
                'price_per_pin' => 45,
                'total' => 22500,
                'description' => 'For medium-sized schools',
                'features' => ['Priority support', 'Phone assistance', 'Bulk upload']
            ],
            [
                'id' => 3,
                'name' => 'District',
                'pins' => 1000,
                'price_per_pin' => 40,
                'total' => 40000,
                'description' => 'For large institutions',
                'features' => ['Dedicated support', 'Custom integration', 'Advanced analytics']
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
            'payment_method' => 'required|in:card,transfer'
        ]);
        
        $institutionId = Auth::user()->institution_id;
        $institution = Auth::user()->institution;
        
        // For now, create a manual purchase request
        // When Paystack is integrated, this will create a payment link
        
        $reference = 'PURCHASE-' . time() . '-' . strtoupper(substr(md5(microtime()), 0, 6));
        
        if ($request->payment_method === 'transfer') {
            // Manual bank transfer
            return response()->json([
                'success' => true,
                'data' => [
                    'payment_method' => 'transfer',
                    'reference' => $reference,
                    'amount' => $request->pins * 50, // ₦50 per pin
                    'bank_details' => [
                        'bank_name' => 'GTBank',
                        'account_name' => 'SwiftExamz Limited',
                        'account_number' => '0123456789',
                        'reference' => $reference
                    ],
                    'instructions' => 'Send payment proof to payments@swiftexamz.com',
                    'status' => 'pending'
                ],
                'message' => 'Bank transfer details generated. Please make payment and send proof.'
            ]);
        } else {
            // Card payment (Paystack integration later)
            return response()->json([
                'success' => true,
                'data' => [
                    'payment_method' => 'card',
                    'reference' => $reference,
                    'amount' => $request->pins * 50,
                    'status' => 'pending_payment_gateway',
                    'message' => 'Payment gateway integration in progress. Contact support for manual processing.'
                ]
            ]);
        }
    }
}