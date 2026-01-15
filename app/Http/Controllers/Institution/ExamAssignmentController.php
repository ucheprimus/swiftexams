<?php

// app/Http\Controllers\Institution\ExamAssignmentController.php

namespace App\Http\Controllers\Institution;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAssignment;
use App\Models\Candidate;
use App\Services\LicenseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ExamAssignmentController extends Controller
{
    protected $licenseService;

    public function __construct(LicenseService $licenseService)
    {
        $this->licenseService = $licenseService;
    }


    public function index()
{
    try {
        $user = auth()->user();
        $institutionId = $user->institution_id;
        
        if (!$institutionId) {
            return response()->json([
                'success' => false,
                'error' => 'No institution found'
            ], 404);
        }
        
        $assignments = ExamAssignment::where('institution_id', $institutionId)
            ->with(['exam', 'exam.subject', 'publisher'])
            ->latest()
            ->get();
        
        // Return consistent structure
        return response()->json([
            'success' => true,
            'data' => $assignments
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to fetch exam assignments: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'error' => 'Failed to load assignments',
            'message' => $e->getMessage()
        ], 500);
    }
}

public function store(Request $request)
{
    $validator = Validator::make($request->all(), [
        'exam_id' => 'required|exists:exams,id',
        'class_name' => 'required|string|max:100',
        'start_date' => 'required|date|after:now',
        'end_date' => 'required|date|after:start_date',
        'duration_minutes' => 'required|integer|min:1|max:300',
        'shuffle_questions' => 'boolean',
        'shuffle_options' => 'boolean',
        'randomize_question_order' => 'boolean',
    ]);

    if ($validator->fails()) {
        return response()->json(['errors' => $validator->errors()], 422);
    }

    // Get exam details
    $exam = Exam::where('id', $request->exam_id)
        ->where('institution_id', auth()->user()->institution_id)
        ->firstOrFail();

    // Count candidates in the class
    $candidateCount = Candidate::where('institution_id', auth()->user()->institution_id)
        ->where('class', $request->class_name)
        ->where('is_active', true)
        ->count();

    if ($candidateCount === 0) {
        return response()->json([
            'error' => 'No active candidates found in this class'
        ], 400);
    }

    // Calculate subject count (simplified - assuming 1 subject per exam)
    $subjectCount = 1;
    if ($exam->is_multi_subject) {
        // You might want to implement actual subject counting here
        $subjectCount = 1; // Placeholder
    }

    $pinRequired = $subjectCount * $candidateCount;

    // Check for duplicate assignment
    $existing = ExamAssignment::where('exam_id', $request->exam_id)
        ->where('class_name', $request->class_name)
        ->where('institution_id', auth()->user()->institution_id)
        ->first();

    if ($existing) {
        return response()->json(['error' => 'Exam already assigned to this class'], 409);
    }

    DB::beginTransaction();
    try {
        $assignment = ExamAssignment::create([
            'exam_id' => $exam->id,
            'class_name' => $request->class_name,
            'institution_id' => auth()->user()->institution_id,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'duration_minutes' => $request->duration_minutes,
            'shuffle_questions' => $request->boolean('shuffle_questions', false),
            'shuffle_options' => $request->boolean('shuffle_options', false),
            'randomize_question_order' => $request->boolean('randomize_question_order', false),
            'subject_count' => $subjectCount,
            'candidate_count' => $candidateCount,
            'pin_required' => $pinRequired,
            'status' => 'draft'
        ]);

        DB::commit();
        return response()->json([
            'message' => 'Exam assigned successfully',
            'assignment' => $assignment->load('exam'),
            'license_info' => [
                'candidates' => $candidateCount,
                'subjects' => $subjectCount,
                'pins_required' => $pinRequired
            ]
        ], 201);
    } catch (\Exception $e) {
        DB::rollBack();
        return response()->json(['error' => 'Failed to assign exam: ' . $e->getMessage()], 500);
    }
}

// Add these methods to ExamAssignmentController.php

public function show($id)
{
    try {
        $assignment = ExamAssignment::where('id', $id)
            ->where('institution_id', auth()->user()->institution_id)
            ->with(['exam', 'exam.subject', 'publisher', 'attempts'])
            ->firstOrFail();
            
        return response()->json($assignment);
    } catch (\Exception $e) {
        return response()->json(['error' => 'Assignment not found'], 404);
    }
}

public function update(Request $request, $id)
{
    $assignment = ExamAssignment::where('id', $id)
        ->where('institution_id', auth()->user()->institution_id)
        ->firstOrFail();
        
    $validator = Validator::make($request->all(), [
        'start_date' => 'date|after:now',
        'end_date' => 'date|after:start_date',
        'duration_minutes' => 'integer|min:1|max:300',
        'shuffle_questions' => 'boolean',
        'shuffle_options' => 'boolean',
        'randomize_question_order' => 'boolean',
    ]);
    
    if ($validator->fails()) {
        return response()->json(['errors' => $validator->errors()], 422);
    }
    
    $assignment->update($request->only([
        'start_date', 'end_date', 'duration_minutes',
        'shuffle_questions', 'shuffle_options', 'randomize_question_order'
    ]));
    
    return response()->json([
        'message' => 'Assignment updated successfully',
        'assignment' => $assignment
    ]);
}

public function destroy($id)
{
    $assignment = ExamAssignment::where('id', $id)
        ->where('institution_id', auth()->user()->institution_id)
        ->firstOrFail();
        
    // Check if assignment is already published
    if ($assignment->is_published) {
        return response()->json([
            'error' => 'Cannot delete a published assignment. Unpublish it first.'
        ], 400);
    }
    
    $assignment->delete();
    
    return response()->json([
        'message' => 'Assignment deleted successfully'
    ]);
}

// This method already exists, just adding it here for completeness
public function getClasses()
{
    $classes = Candidate::where('institution_id', auth()->user()->institution_id)
        ->where('is_active', true)
        ->distinct()
        ->pluck('class')
        ->filter()
        ->values()
        ->map(function($class) {
            $count = Candidate::where('institution_id', auth()->user()->institution_id)
                ->where('class', $class)
                ->where('is_active', true)
                ->count();
            
            return [
                'name' => $class,
                'student_count' => $count
            ];
        });

    return response()->json($classes);
}

    public function publish($id)
    {
        $assignment = ExamAssignment::where('id', $id)
            ->where('institution_id', auth()->user()->institution_id)
            ->where('is_published', false)
            ->firstOrFail();

        // Check license balance
        $availablePins = $this->licenseService->getAvailablePins(auth()->user()->institution_id);

        if ($availablePins < $assignment->pin_required) {
            return response()->json([
                'error' => 'Insufficient license pins',
                'available' => $availablePins,
                'required' => $assignment->pin_required,
                'action_required' => 'Please purchase more pins to publish this exam'
            ], 400);
        }

        DB::beginTransaction();
        try {
            // Consume pins
            $transaction = $this->licenseService->consumePins(
                auth()->user()->institution_id,
                $assignment->pin_required,
                'exam_assignment',
                $assignment->id,
                "Exam assignment: {$assignment->exam->title} for {$assignment->class_name}"
            );

            // Update assignment
            $assignment->update([
                'is_published' => true,
                'is_licensed' => true,
                'status' => 'scheduled',
                'pins_consumed' => $assignment->pin_required,
                'published_at' => now(),
                'published_by' => auth()->id()
            ]);

            // Update exam status if needed
            $assignment->exam()->update(['is_published' => true]);

            DB::commit();
            
            return response()->json([
                'message' => 'Exam published successfully!',
                'assignment' => $assignment->fresh(['exam', 'publisher']),
                'license_transaction' => $transaction
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to publish exam: ' . $e->getMessage()], 500);
        }
    }

    public function checkLicenseStatus($id)
    {
        $assignment = ExamAssignment::where('id', $id)
            ->where('institution_id', auth()->user()->institution_id)
            ->firstOrFail();

        $availablePins = $this->licenseService->getAvailablePins(auth()->user()->institution_id);
        $totalPins = $this->licenseService->getTotalPins(auth()->user()->institution_id);
        $usedPins = $this->licenseService->getUsedPins(auth()->user()->institution_id);

        return response()->json([
            'assignment' => [
                'id' => $assignment->id,
                'exam_title' => $assignment->exam->title,
                'class_name' => $assignment->class_name,
                'pin_required' => $assignment->pin_required,
                'is_published' => $assignment->is_published,
                'is_licensed' => $assignment->is_licensed
            ],
            'license_status' => [
                'available' => $availablePins,
                'total' => $totalPins,
                'used' => $usedPins,
                'has_sufficient_pins' => $availablePins >= $assignment->pin_required
            ]
        ]);
    }


    public function getCandidatesByClass($className)
    {
        $candidates = Candidate::where('institution_id', auth()->user()->institution_id)
            ->where('class', $className)
            ->where('is_active', true)
            ->select(['id', 'name', 'email', 'phone'])
            ->get();

        return response()->json($candidates);
    }

}