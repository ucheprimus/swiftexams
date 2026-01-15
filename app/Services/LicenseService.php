<?php

namespace App\Services;

use App\Models\Institution;
use App\Models\LicensePin;
use App\Models\LicenseConsumption;
use Illuminate\Support\Facades\DB;

class LicenseService
{
    /**
     * Calculate points needed for an exam
     * 1 point = 1 student × 1 subject capacity
     */
    public function calculatePointsRequired(int $students, int $subjects): array
    {
        $pointsNeeded = $students * $subjects;
        
        return [
            'students' => $students,
            'subjects' => $subjects,
            'points_needed' => $pointsNeeded,
            'formula' => "{$students} × {$subjects} = {$pointsNeeded} points",
        ];
    }

    /**
     * Get institution's available points
     */
    public function getAvailablePoints(Institution $institution): int
    {
        // Sum of all points from active pins
        $totalPoints = $this->getTotalPoints($institution);
        
        // Sum of consumed points
        $consumedPoints = LicenseConsumption::where('institution_id', $institution->id)
            ->where('transaction_type', 'exam')
            ->sum('points');
            
        return max(0, $totalPoints - $consumedPoints);
    }

    /**
     * Get total points purchased by institution
     */
    public function getTotalPoints(Institution $institution): int
    {
        return $institution->licensePins()
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                      ->orWhere('expires_at', '>', now());
            })
            ->sum('points');
    }

    /**
     * Validate if institution has enough points
     */
    public function validatePointsAvailability(Institution $institution, int $students, int $subjects): array
    {
        $calculation = $this->calculatePointsRequired($students, $subjects);
        $availablePoints = $this->getAvailablePoints($institution);
        
        return [
            'is_valid' => $availablePoints >= $calculation['points_needed'],
            'available_points' => $availablePoints,
            'required_points' => $calculation['points_needed'],
            'deficit' => max(0, $calculation['points_needed'] - $availablePoints),
            'calculation' => $calculation,
            'institution' => [
                'id' => $institution->id,
                'name' => $institution->name,
            ]
        ];
    }

    /**
     * Consume points for an exam
     */
    public function consumePoints(Institution $institution, array $data): array
    {
        return DB::transaction(function () use ($institution, $data) {
            $validation = $this->validatePointsAvailability(
                $institution,
                $data['students'],
                $data['subjects']
            );

            if (!$validation['is_valid']) {
                throw new \Exception("Insufficient points. Available: {$validation['available_points']}, Required: {$validation['required_points']}");
            }

            $pointsNeeded = $validation['required_points'];
            $remainingPoints = $pointsNeeded;
            $consumedPins = [];
            $balanceBefore = $validation['available_points'];

            // Find active pins and consume points from them
            $pins = $institution->activeLicensePins()
                ->orderBy('created_at')
                ->get();

            foreach ($pins as $pin) {
                if ($remainingPoints <= 0) break;

                $pointsToTake = min($pin->points, $remainingPoints);
                
                // Update pin points
                $pin->points -= $pointsToTake;
                if ($pin->points <= 0) {
                    $pin->status = 'used';
                }
                $pin->save();

                // Record consumption for this pin
                $consumption = LicenseConsumption::create([
                    'institution_id' => $institution->id,
                    'license_pin_id' => $pin->id,
                    'transaction_type' => 'exam',
                    'points' => $pointsToTake,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceBefore - $pointsToTake,
                    'reference' => $data['reference'], // exam_id
                    'description' => $data['description'] ?? "Exam publication: {$data['students']} students × {$data['subjects']} subjects",
                    'metadata' => [
                        'exam_data' => $data,
                        'consumed_from_pin' => $pin->pin,
                        'points_taken' => $pointsToTake,
                        'pin_remaining_points' => $pin->points,
                    ]
                ]);

                $consumedPins[] = [
                    'pin' => $pin->pin,
                    'points_taken' => $pointsToTake,
                    'remaining_points' => $pin->points,
                    'consumption_id' => $consumption->id,
                ];

                $remainingPoints -= $pointsToTake;
                $balanceBefore -= $pointsToTake;
            }

            if ($remainingPoints > 0) {
                throw new \Exception("Failed to consume all required points. Remaining: {$remainingPoints}");
            }

            return [
                'success' => true,
                'total_consumed' => $pointsNeeded,
                'consumed_pins' => $consumedPins,
                'remaining_points' => $this->getAvailablePoints($institution),
                'reference' => $data['reference'],
            ];
        });
    }

    /**
     * Purchase points (add license pin to institution)
     */
    public function purchasePoints(Institution $institution, array $pinData): LicensePin
    {
        return DB::transaction(function () use ($institution, $pinData) {
            // Create or assign license pin
            $pin = LicensePin::create([
                'pin' => $pinData['pin'] ?? $this->generatePin(),
                'points' => $pinData['points'],
                'amount' => $pinData['amount'] ?? null,
                'currency' => $pinData['currency'] ?? 'USD',
                'status' => 'active',
                'used_by' => $institution->id,
                'expires_at' => $pinData['expires_at'] ?? null,
                'metadata' => $pinData['metadata'] ?? null,
            ]);

            // Record purchase transaction
            $currentBalance = $this->getAvailablePoints($institution);
            $newBalance = $currentBalance + $pinData['points'];

            LicenseConsumption::create([
                'institution_id' => $institution->id,
                'license_pin_id' => $pin->id,
                'transaction_type' => 'purchase',
                'points' => $pinData['points'],
                'balance_before' => $currentBalance,
                'balance_after' => $newBalance,
                'reference' => $pinData['purchase_reference'] ?? 'manual',
                'description' => $pinData['description'] ?? "Purchased {$pinData['points']} points",
                'metadata' => $pinData['metadata'] ?? null,
            ]);

            return $pin;
        });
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

    /**
     * Get license usage statistics
     */
    public function getLicenseStats(Institution $institution): array
    {
        $totalPoints = $this->getTotalPoints($institution);
        $availablePoints = $this->getAvailablePoints($institution);
        $consumedPoints = $totalPoints - $availablePoints;

        return [
            'total_points' => $totalPoints,
            'available_points' => $availablePoints,
            'consumed_points' => $consumedPoints,
            'utilization_percentage' => $totalPoints > 0 ? ($consumedPoints / $totalPoints) * 100 : 0,
            'active_pins_count' => $institution->activeLicensePins()->count(),
            'total_pins_count' => $institution->licensePins()->count(),
        ];
    }

    /**
     * Get consumption history
     */
    public function getConsumptionHistory(Institution $institution, $limit = 50)
    {
        return $institution->licenseConsumptions()
            ->with('licensePin')
            ->latest()
            ->limit($limit)
            ->get();
    }

    /****************************************************************
     * NEW METHODS ADDED FOR INSTITUTION LICENSE DASHBOARD
     ****************************************************************/

    /**
     * Get available pins (alias for getAvailablePoints for compatibility)
     */
    public function getAvailablePins($institutionId): int
    {
        $institution = Institution::find($institutionId);
        if (!$institution) {
            return 0;
        }
        return $this->getAvailablePoints($institution);
    }

    /**
     * Get total pins (alias for getTotalPoints)
     */
    public function getTotalPins($institutionId): int
    {
        $institution = Institution::find($institutionId);
        if (!$institution) {
            return 0;
        }
        return $this->getTotalPoints($institution);
    }

    /**
     * Get used pins
     */
    public function getUsedPins($institutionId): int
    {
        $institution = Institution::find($institutionId);
        if (!$institution) {
            return 0;
        }
        
        $totalPoints = $this->getTotalPoints($institution);
        $availablePoints = $this->getAvailablePoints($institution);
        
        return $totalPoints - $availablePoints;
    }

    /**
     * Get monthly consumption
     */
    public function getMonthlyConsumption($institutionId): array
    {
        $institution = Institution::find($institutionId);
        if (!$institution) {
            return ['this_month' => 0, 'last_month' => 0];
        }
        
        $now = now();
        $thisMonthStart = $now->copy()->startOfMonth();
        $lastMonthStart = $now->copy()->subMonth()->startOfMonth();
        $lastMonthEnd = $now->copy()->subMonth()->endOfMonth();
        
        $thisMonthConsumed = LicenseConsumption::where('institution_id', $institutionId)
            ->where('transaction_type', 'exam')
            ->where('created_at', '>=', $thisMonthStart)
            ->sum('points');
        
        $lastMonthConsumed = LicenseConsumption::where('institution_id', $institutionId)
            ->where('transaction_type', 'exam')
            ->whereBetween('created_at', [$lastMonthStart, $lastMonthEnd])
            ->sum('points');
        
        return [
            'this_month' => $thisMonthConsumed,
            'last_month' => $lastMonthConsumed,
            'percentage_change' => $lastMonthConsumed > 0 
                ? (($thisMonthConsumed - $lastMonthConsumed) / $lastMonthConsumed) * 100 
                : 0
        ];
    }

    /**
     * Get upcoming expirations
     */
    public function getUpcomingExpirations($institutionId): int
    {
        return LicensePin::where('used_by', $institutionId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addDays(30))
            ->sum('points');
    }

    /**
     * Get transaction history
     */
    public function getTransactionHistory($institutionId, $limit = 50, $type = null, $startDate = null, $endDate = null)
    {
        $query = LicenseConsumption::where('institution_id', $institutionId)
            ->with(['licensePin' => function($q) {
                $q->select('id', 'pin', 'points');
            }])
            ->orderBy('created_at', 'desc');
        
        if ($type) {
            $query->where('transaction_type', $type);
        }
        
        if ($startDate) {
            $query->where('created_at', '>=', $startDate);
        }
        
        if ($endDate) {
            $query->where('created_at', '<=', $endDate);
        }
        
        return $query->limit($limit)->get()->map(function($transaction) {
            return [
                'id' => $transaction->id,
                'type' => $transaction->transaction_type,
                'points' => $transaction->points,
                'balance_before' => $transaction->balance_before,
                'balance_after' => $transaction->balance_after,
                'description' => $transaction->description,
                'reference' => $transaction->reference,
                'created_at' => $transaction->created_at->format('Y-m-d H:i:s'),
                'pin' => $transaction->licensePin ? $transaction->licensePin->pin : null,
                'exam_title' => isset($transaction->metadata['exam_data']['exam_title']) 
                    ? $transaction->metadata['exam_data']['exam_title'] 
                    : null
            ];
        });
    }

    /**
     * Get available license pins (with details)
     */
    public function getAvailableLicensePins($institutionId)
    {
        return LicensePin::where('used_by', $institutionId)
            ->where('status', 'active')
            ->where(function($query) {
                $query->whereNull('expires_at')
                      ->orWhere('expires_at', '>', now());
            })
            ->select(['id', 'pin', 'points', 'expires_at', 'created_at'])
            ->get()
            ->map(function($pin) {
                return [
                    'id' => $pin->id,
                    'pin' => $pin->pin,
                    'points' => $pin->points,
                    'expires_at' => $pin->expires_at ? $pin->expires_at->format('Y-m-d') : null,
                    'days_remaining' => $pin->expires_at ? now()->diffInDays($pin->expires_at, false) : null,
                    'created_at' => $pin->created_at->format('Y-m-d')
                ];
            });
    }

    /**
     * Consume pins (alias for consumePoints for compatibility)
     */
    public function consumePins($institutionId, $points, $purpose, $reference, $description = null, $metadata = null)
    {
        $institution = Institution::find($institutionId);
        if (!$institution) {
            throw new \Exception('Institution not found');
        }
        
        // For exam assignments, we need to get student and subject count from metadata
        if ($purpose === 'exam_assignment' && $metadata) {
            $examData = [
                'students' => $metadata['students'] ?? 1,
                'subjects' => $metadata['subjects'] ?? 1,
                'reference' => $reference,
                'description' => $description ?? "Exam assignment",
                'metadata' => $metadata
            ];
            
            return $this->consumePoints($institution, $examData);
        }
        
        // For general consumption
        $validation = $this->validatePointsAvailability($institution, 1, $points);
        
        if (!$validation['is_valid']) {
            throw new \Exception("Insufficient points. Available: {$validation['available_points']}, Required: {$points}");
        }
        
        return DB::transaction(function () use ($institution, $points, $purpose, $reference, $description, $metadata) {
            $balanceBefore = $this->getAvailablePoints($institution);
            $remainingPoints = $points;
            $consumedPins = [];
            
            $pins = $institution->activeLicensePins()
                ->orderBy('created_at')
                ->get();
            
            foreach ($pins as $pin) {
                if ($remainingPoints <= 0) break;
                
                $pointsToTake = min($pin->points, $remainingPoints);
                $pin->points -= $pointsToTake;
                
                if ($pin->points <= 0) {
                    $pin->status = 'used';
                }
                $pin->save();
                
                LicenseConsumption::create([
                    'institution_id' => $institution->id,
                    'license_pin_id' => $pin->id,
                    'transaction_type' => $purpose,
                    'points' => $pointsToTake,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceBefore - $pointsToTake,
                    'reference' => $reference,
                    'description' => $description ?? "Points consumption for {$purpose}",
                    'metadata' => $metadata
                ]);
                
                $consumedPins[] = [
                    'pin' => $pin->pin,
                    'points_taken' => $pointsToTake,
                    'remaining_points' => $pin->points
                ];
                
                $remainingPoints -= $pointsToTake;
                $balanceBefore -= $pointsToTake;
            }
            
            if ($remainingPoints > 0) {
                throw new \Exception("Failed to consume all points. Remaining: {$remainingPoints}");
            }
            
            return [
                'success' => true,
                'total_consumed' => $points,
                'consumed_pins' => $consumedPins,
                'new_balance' => $this->getAvailablePoints($institution),
                'reference' => $reference
            ];
        });
    }

    /**
     * Get institution's license summary
     */
    public function getLicenseSummary($institutionId): array
    {
        $institution = Institution::find($institutionId);
        if (!$institution) {
            return [
                'success' => false,
                'error' => 'Institution not found'
            ];
        }
        
        $availablePins = $this->getAvailablePins($institutionId);
        $totalPins = $this->getTotalPins($institutionId);
        $usedPins = $this->getUsedPins($institutionId);
        $monthlyUsage = $this->getMonthlyConsumption($institutionId);
        $upcomingExpirations = $this->getUpcomingExpirations($institutionId);
        $availableLicensePins = $this->getAvailableLicensePins($institutionId);
        
        return [
            'success' => true,
            'data' => [
                'balance' => [
                    'available' => $availablePins,
                    'total_purchased' => $totalPins,
                    'total_consumed' => $usedPins,
                    'balance_percentage' => $totalPins > 0 ? ($availablePins / $totalPins) * 100 : 0
                ],
                'monthly_usage' => $monthlyUsage,
                'upcoming_expirations' => $upcomingExpirations,
                'available_pins' => $availableLicensePins,
                'institution' => [
                    'id' => $institution->id,
                    'name' => $institution->name,
                    'license_balance' => $institution->license_balance
                ]
            ]
        ];
    }
}