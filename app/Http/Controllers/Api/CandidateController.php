<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Candidate;
use App\Services\ExcelImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class CandidateController extends Controller
{
    protected $excelImportService;

    public function __construct(ExcelImportService $excelImportService)
    {
        $this->excelImportService = $excelImportService;
    }

    /**
     * Get all candidates for the institution
     */

    public function index(Request $request)
{
    $institution = Auth::user()->institution;
    
    if (!$institution) {
        return response()->json(['error' => 'No institution found'], 404);
    }

    $query = $institution->candidates();

    // Search filter
    if ($request->has('search') && !empty($request->search)) {
        $search = $request->search;
        $query->where(function ($q) use ($search) {
            $q->where('name', 'like', "%{$search}%")
              ->orWhere('email', 'like', "%{$search}%")
              ->orWhere('class', 'like', "%{$search}%")
              ->orWhere('password', 'like', "%{$search}%");
        });
    }

    // Class filter
    if ($request->has('class') && !empty($request->class)) {
        $query->where('class', $request->class);
    }

    // Active filter
    if ($request->has('active') && $request->active !== null) {
        $query->where('is_active', filter_var($request->active, FILTER_VALIDATE_BOOLEAN));
    }

    // Pagination
    $perPage = $request->per_page ?? 20;
    $candidates = $query->latest()->paginate($perPage);

    // Include passwords in the response
    $candidates->getCollection()->transform(function ($candidate) {
        return $candidate->withPassword();
    });

    return response()->json([
        'success' => true,
        'data' => $candidates,
        'stats' => [
            'total' => $institution->candidates()->count(),
            'active' => $institution->candidates()->where('is_active', true)->count(),
            'classes' => $institution->candidates()->distinct('class')->pluck('class'),
        ]
    ]);
}

    /**
     * Store a new candidate
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:200',
            'email' => 'nullable|email|max:100|unique:candidates,email',
            'phone' => 'nullable|string|max:20',
            'gender' => 'nullable|in:male,female,other',
            'date_of_birth' => 'nullable|date',
            'class' => 'required|string|max:100',
            'password' => 'nullable|string|size:6|regex:/^[A-Z0-9]+$/',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        try {
            // Prepare data
            $data = $request->all();
            $data['institution_id'] = $institution->id;
            
            // Generate password if not provided
            if (empty($data['password'])) {
                $data['password'] = Candidate::generatePassword();
            }
            
            // Store password in uppercase
            $data['password'] = strtoupper($data['password']);
            
            // Create candidate
            $candidate = Candidate::create($data);

            return response()->json([
                'success' => true,
                'message' => 'Candidate added successfully',
                'data' => $candidate->withPassword(), // Include password in response
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to add candidate: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get a single candidate
     */
    public function show(Candidate $candidate)
    {
        // Check if candidate belongs to user's institution
        if ($candidate->institution_id !== Auth::user()->institution_id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $candidate->withPassword(), // Include password
        ]);
    }

    /**
     * Update a candidate
     */
    public function update(Request $request, Candidate $candidate)
    {
        // Check if candidate belongs to user's institution
        if ($candidate->institution_id !== Auth::user()->institution_id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:200',
            'email' => 'nullable|email|max:100|unique:candidates,email,' . $candidate->id,
            'phone' => 'nullable|string|max:20',
            'gender' => 'nullable|in:male,female,other',
            'date_of_birth' => 'nullable|date',
            'class' => 'required|string|max:100',
            'password' => 'nullable|string|size:6|regex:/^[A-Z0-9]+$/',
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $data = $request->all();
            
            // If password is being updated, ensure it's uppercase
            if (isset($data['password'])) {
                $data['password'] = strtoupper($data['password']);
            }
            
            $candidate->update($data);

            return response()->json([
                'success' => true,
                'message' => 'Candidate updated successfully',
                'data' => $candidate->withPassword(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update candidate: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete a candidate
     */
    public function destroy(Candidate $candidate)
    {
        // Check if candidate belongs to user's institution
        if ($candidate->institution_id !== Auth::user()->institution_id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $candidate->delete();

            return response()->json([
                'success' => true,
                'message' => 'Candidate deleted successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete candidate: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk delete candidates
     */
    public function bulkDestroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'exists:candidates,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        $institutionId = Auth::user()->institution_id;
        
        try {
            // Only delete candidates belonging to the user's institution
            $deleted = Candidate::where('institution_id', $institutionId)
                ->whereIn('id', $request->ids)
                ->delete();

            return response()->json([
                'success' => true,
                'message' => "{$deleted} candidates deleted successfully",
                'deleted_count' => $deleted,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete candidates: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get candidate statistics
     */
    public function statistics()
    {
        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        $stats = DB::table('candidates')
            ->select(
                DB::raw('COUNT(*) as total'),
                DB::raw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active'),
                DB::raw('SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive'),
                DB::raw('COUNT(DISTINCT class) as classes_count'),
                DB::raw('COUNT(DISTINCT gender) as genders_count')
            )
            ->where('institution_id', $institution->id)
            ->first();

        // Get class distribution
        $classDistribution = DB::table('candidates')
            ->select('class', DB::raw('COUNT(*) as count'))
            ->where('institution_id', $institution->id)
            ->groupBy('class')
            ->orderBy('count', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'stats' => $stats,
                'class_distribution' => $classDistribution,
            ],
        ]);
    }

    /**
     * Download CSV template
     */


// In app/Http/Controllers/Api/CandidateController.php

public function downloadTemplate()
{
    try {
        \Log::info('Template download requested by user: ' . Auth::id());
        
        // Return the template directly without calling the service
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="candidate-import-template.csv"',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ];

        $callback = function() {
            $file = fopen('php://output', 'w');
            
            if ($file === false) {
                throw new \Exception('Could not open output stream');
            }
            
            // Add BOM for UTF-8
            fwrite($file, "\xEF\xBB\xBF");
            
            // Headers - Updated to match your import logic
            $headers = [
                'Full Name',           // Column A (required - maps to 'name')
                'Email',               // Column B (optional)
                'Phone',               // Column C (optional)
                'Gender',              // Column D (optional: male/female/other)
                'Date of Birth',       // Column E (optional: YYYY-MM-DD)
                'Class',               // Column F (required)
                'Password (6 chars)',  // Column G (optional - leave empty to auto-generate)
            ];
            
            fputcsv($file, $headers);
            
            // Add instructional rows
            fputcsv($file, ['# IMPORTANT: "Full Name" and "Class" are required fields']);
            fputcsv($file, ['# Password: 6 characters, uppercase letters/numbers only (e.g., ABC123)']);
            fputcsv($file, ['# Gender: male, female, or other (leave empty for unspecified)']);
            fputcsv($file, ['# Date of Birth: YYYY-MM-DD format (e.g., 2005-03-15)']);
            fputcsv($file, ['#']);
            
            // Example data
            $examples = [
                ['John Doe', 'john.doe@example.com', '+1234567890', 'male', '2005-03-15', '10A', 'ABC123'],
                ['Jane Smith', 'jane.smith@example.com', '+1234567891', 'female', '2004-06-20', '10B', ''],
                ['Alex Johnson', '', '', '', '', '11A', 'DEF456'],
            ];
            
            foreach ($examples as $example) {
                fputcsv($file, $example);
            }
            
            fclose($file);
        };
        
        \Log::info('Template generated successfully');
        return response()->stream($callback, 200, $headers);
        
    } catch (\Exception $e) {
        \Log::error('Template download failed: ' . $e->getMessage());
        \Log::error('Stack trace: ' . $e->getTraceAsString());
        
        return response()->json([
            'success' => false,
            'message' => 'Failed to generate template: ' . $e->getMessage(),
            'error_details' => env('APP_DEBUG') ? $e->getTraceAsString() : null
        ], 500);
    }
}

    /**
     * Import candidates from CSV
     */
    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        try {
            $file = $request->file('file');
            $importResults = $this->excelImportService->importCandidates($file, $institution);

            return response()->json([
                'success' => true,
                'message' => 'Import completed',
                'data' => $importResults,
            ]);
        } catch (\Exception $e) {
            \Log::error('Candidate import failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Import failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Toggle candidate active status
     */
    public function toggleActive(Candidate $candidate)
    {
        // Check if candidate belongs to user's institution
        if ($candidate->institution_id !== Auth::user()->institution_id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $candidate->update([
                'is_active' => !$candidate->is_active
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Candidate status updated',
                'data' => $candidate,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update status: ' . $e->getMessage(),
            ], 500);
        }
    }

    // Add this to CandidateController.php - after the statistics method
/**
 * Get unique classes for the institution
 */
public function getClasses()
{
    try {
        $institution = Auth::user()->institution;
        
        if (!$institution) {
            return response()->json(['error' => 'No institution found'], 404);
        }

        // Get unique classes with student counts
        $classes = DB::table('candidates')
            ->select('class as name', DB::raw('COUNT(*) as student_count'))
            ->where('institution_id', $institution->id)
            ->where('is_active', true)
            ->groupBy('class')
            ->orderBy('class')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $classes
        ]);
    } catch (\Exception $e) {
        \Log::error('Get classes error: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to fetch classes'
        ], 500);
    }
}
}