<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Candidate;
use App\Services\ExcelImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;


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
              ->orWhere('registration_number', 'like', "%{$search}%"); // ADD THIS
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
            'registration_number' => 'nullable|string|max:50|unique:candidates,registration_number',
            'email' => 'nullable|email|max:100|unique:candidates,email',
            'phone' => 'nullable|string|max:20',
            'gender' => 'nullable|in:male,female,other',
            'date_of_birth' => 'nullable|date',
            'class' => 'required|string|max:100',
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

            // Handle registration number
            if (empty($data['registration_number'])) {
                // Generate random alphanumeric registration number between 4-8 characters
                $data['registration_number'] = $this->generateSimpleRegistrationNumber();
            }

            // Set password to registration number for login
            $data['password'] = strtoupper($data['registration_number']);

            // Create candidate
            $candidate = Candidate::create($data);

            return response()->json([
                'success' => true,
                'message' => 'Candidate added successfully',
                'data' => [
                    'id' => $candidate->id,
                    'name' => $candidate->name,
                    'registration_number' => $candidate->registration_number,
                    'email' => $candidate->email,
                    'class' => $candidate->class,
                    'phone' => $candidate->phone,
                    'gender' => $candidate->gender,
                    'date_of_birth' => $candidate->date_of_birth,
                    'password' => $candidate->password, // Same as registration number
                    'is_active' => $candidate->is_active,
                ],
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to add candidate: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generate a simple random alphanumeric registration number
     * Between 4-8 characters, random length
     */
    private function generateSimpleRegistrationNumber()
    {
        // Generate random length between 4 and 8
        $length = rand(4, 8);

        // Available characters (removed similar looking characters if needed)
        // You can customize this as needed
        $characters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // Removed: I, O, 0, 1, 8 (ambiguous)

        $registrationNumber = '';

        for ($i = 0; $i < $length; $i++) {
            $registrationNumber .= $characters[rand(0, strlen($characters) - 1)];
        }

        // Ensure uniqueness
        while (Candidate::where('registration_number', $registrationNumber)->exists()) {
            // Regenerate if duplicate
            $registrationNumber = '';
            for ($i = 0; $i < $length; $i++) {
                $registrationNumber .= $characters[rand(0, strlen($characters) - 1)];
            }
        }

        return $registrationNumber;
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
            'password' => 'nullable|string|regex:/^[A-Z0-9]{4,8}$/',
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
     * Import candidates from CSV
     */
    public function import(Request $request)
    {

        $request->validate([
            'file' => 'required|file|mimes:csv,txt,xlsx,xls|max:5120',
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

    // In CandidateController.php
public function getClasses(Request $request)
{
    try {
        $user = Auth::user();
        
        if (!$user->institution_id) {
            return response()->json([
                'success' => false,
                'message' => 'No institution found for this user'
            ], 400);
        }
        
        // Get unique classes from candidates in this institution
        $classes = User::where('institution_id', $user->institution_id)
            ->whereNotNull('class')
            ->where('class', '!=', '')
            ->distinct()
            ->pluck('class')
            ->filter()
            ->values()
            ->toArray();
        
        // Or if you have a separate Class model
        // $classes = InstitutionClass::where('institution_id', $user->institution_id)->get();
        
        return response()->json([
            'success' => true,
            'data' => $classes,
            'count' => count($classes)
        ]);
        
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Failed to fetch classes: ' . $e->getMessage()
        ], 500);
    }
}

    public function downloadTemplate()
    {
        try {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            // Set column widths
            $sheet->getColumnDimension('A')->setWidth(20);
            $sheet->getColumnDimension('B')->setWidth(25);
            $sheet->getColumnDimension('C')->setWidth(15);
            $sheet->getColumnDimension('D')->setWidth(10);
            $sheet->getColumnDimension('E')->setWidth(15);
            $sheet->getColumnDimension('F')->setWidth(20);
            $sheet->getColumnDimension('G')->setWidth(12);

            // Headers
            $headers = ['Full Name', 'Email', 'Phone', 'Gender', 'Date of Birth', 'Class', 'Password'];
            $sheet->fromArray($headers, null, 'A1');

            // Header styling
            $headerStyle = [
                'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '4472C4']
                ],
            ];
            $sheet->getStyle('A1:G1')->applyFromArray($headerStyle);

            // Sample data
            $sampleData = [
                ['John Smith', 'john.smith@example.com', '1234567890', 'male', '2005-03-15', 'Grade 10A', 'ABC123'],
                ['Jane Doe', 'jane.doe@example.com', '0987654321', 'female', '2004-11-22', 'Grade 11B', ''],
                ['Alex Johnson', '', '', '', '', 'Grade 9C', 'DEF456'],
            ];

            $sheet->fromArray($sampleData, null, 'A2');

            // Format columns
            $sheet->getStyle('C2:C4')->getNumberFormat()
                ->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
            $sheet->getStyle('E2:E4')->getNumberFormat()
                ->setFormatCode('yyyy-mm-dd');

            // Add a separator row
            $sheet->setCellValue('A5', '');

            // Instructions
            $instructionRow = 6;
            $instructions = [
                ['⚠️ INSTRUCTIONS - DELETE THESE ROWS BEFORE IMPORTING ⚠️'],
                ['1. REQUIRED: Full Name and Class must be filled'],
                ['2. Password: 6 uppercase letters/numbers (leave empty to auto-generate)'],
                ['3. Date format: YYYY-MM-DD (e.g., 2005-03-15)'],
                ['4. Gender: male, female, or other (lowercase)'],
                ['5. Delete rows 6-12 (these instruction rows) before importing'],
                ['6. Do NOT change column order or headers'],
            ];

            foreach ($instructions as $index => $instruction) {
                $sheet->setCellValue('A' . ($instructionRow + $index), $instruction[0]);
            }

            // Style instructions with yellow background
            $sheet->getStyle('A6:G12')->applyFromArray([
                'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '666666']],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => 'FFF3CD'] // Light yellow
                ]
            ]);

            // Make first instruction row bold and red
            $sheet->getStyle('A6')->applyFromArray([
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'DC3545']],
            ]);

            // Create writer and save to temp file
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

            $tempFile = tempnam(sys_get_temp_dir(), 'candidate_template_');
            $writer->save($tempFile);

            return response()->download($tempFile, 'candidate-import-template.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            \Log::error('Template download error: ' . $e->getMessage());
            \Log::error($e->getTraceAsString());

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate template: ' . $e->getMessage(),
            ], 500);
        }
    }
}
