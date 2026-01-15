<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Institution;
use Illuminate\Http\Request;

class InstitutionController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth:sanctum', 'check.superadmin']);
    }

    /**
     * Get all institutions
     */
    public function index(Request $request)
    {
        $query = Institution::withCount('users');
        
        if ($request->has('search')) {
            $query->where('name', 'like', '%' . $request->search . '%')
                  ->orWhere('code', 'like', '%' . $request->search . '%');
        }
        
        $institutions = $query->paginate($request->per_page ?? 20);
        
        return response()->json($institutions);
    }

    /**
     * Create new institution
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50|unique:institutions',
            'contact_email' => 'required|email',
            'contact_phone' => 'nullable|string',
            'address' => 'nullable|string',
            'license_balance' => 'integer|min:0',
        ]);

        $institution = Institution::create($validated);
        
        return response()->json($institution, 201);
    }

    /**
     * Get institution details
     */
    public function show(Institution $institution)
    {
        $institution->load(['users', 'licenseConsumptions' => function ($query) {
            $query->latest()->limit(20);
        }]);
        
        return response()->json($institution);
    }

    /**
     * Update institution
     */
    public function update(Request $request, Institution $institution)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'contact_email' => 'sometimes|email',
            'contact_phone' => 'nullable|string',
            'address' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $institution->update($validated);
        
        return response()->json($institution);
    }

    /**
     * Delete institution
     */
    public function destroy(Institution $institution)
    {
        $institution->delete();
        
        return response()->json(['message' => 'Institution deleted']);
    }

    /**
     * Get institution statistics
     */
    public function statistics(Institution $institution)
    {
        $stats = [
            'total_users' => $institution->users()->count(),
            'total_exams' => 0, // Will be implemented later
            'total_candidates' => 0, // Will be implemented later
            'license_balance' => $institution->license_balance,
            'total_license_used' => $institution->licenseConsumptions()
                ->where('transaction_type', 'exam')
                ->sum('points'),
            'recent_activity' => $institution->licenseConsumptions()
                ->latest()
                ->limit(10)
                ->get(),
        ];
        
        return response()->json($stats);
    }
}