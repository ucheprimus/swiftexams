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
            
            // NEW: Include assigned subjects in response
            $assignments = ExamAssignment::where('institution_id', $institutionId)
                ->with(['exam', 'exam.subject', 'exam.subjects', 'publisher', 'subjects'])
                ->latest()
                ->get();
            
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
            'subject_ids' => 'required|array|min:1', // NEW: Require subject selection
            'subject_ids.*' => 'exists:subjects,id', // NEW: Validate each subject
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

        // Get exam details WITH SUBJECTS
        $exam = Exam::with(['subjects', 'subject'])
            ->where('id', $request->exam_id)
            ->where('institution_id', auth()->user()->institution_id)
            ->firstOrFail();

        // NEW: Verify selected subjects belong to this exam
        $examSubjectIds = $exam->subjects()->pluck('subjects.id')->toArray();
        $invalidSubjects = array_diff($request->subject_ids, $examSubjectIds);
        
        if (!empty($invalidSubjects)) {
            return response()->json([
                'error' => 'Some selected subjects do not belong to this exam',
                'invalid_subject_ids' => $invalidSubjects,
                'valid_subject_ids' => $examSubjectIds
            ], 422);
        }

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

        // NEW: Use selected subject count instead of all exam subjects
        $subjectCount = count($request->subject_ids);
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
                'status' => 'draft',
                'published_by' => null // Will be set when published
            ]);

            // NEW: Attach selected subjects to this assignment with order
            $subjectData = [];
            foreach ($request->subject_ids as $index => $subjectId) {
                $subjectData[$subjectId] = ['subject_order' => $index + 1];
            }
            $assignment->subjects()->sync($subjectData);

            // Get subject names for response
            $selectedSubjects = \App\Models\Subject::whereIn('id', $request->subject_ids)->get();

            DB::commit();
            
            return response()->json([
                'message' => 'Exam assigned successfully',
                'assignment' => $assignment->load(['exam', 'subjects']),
                'license_info' => [
                    'candidates' => $candidateCount,
                    'subjects' => $subjectCount,
                    'pins_required' => $pinRequired,
                    'is_multi_subject' => $exam->is_multi_subject,
                    'selected_subjects' => $selectedSubjects->pluck('name')->implode(', ')
                ]
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to assign exam: ' . $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        try {
            // NEW: Include assigned subjects
            $assignment = ExamAssignment::where('id', $id)
                ->where('institution_id', auth()->user()->institution_id)
                ->with(['exam', 'exam.subject', 'exam.subjects', 'publisher', 'attempts', 'subjects'])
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
            'subject_ids' => 'array|min:1', // NEW: Allow updating subjects
            'subject_ids.*' => 'exists:subjects,id'
        ]);
        
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        
        // Prevent updates if already published
        if ($assignment->is_published && $request->has('subject_ids')) {
            return response()->json([
                'error' => 'Cannot change subjects after assignment is published'
            ], 400);
        }

        DB::beginTransaction();
        try {
            $assignment->update($request->only([
                'start_date', 'end_date', 'duration_minutes',
                'shuffle_questions', 'shuffle_options', 'randomize_question_order'
            ]));

            // NEW: Update subjects if provided
            if ($request->has('subject_ids') && !$assignment->is_published) {
                $exam = $assignment->exam()->with('subjects')->first();
                $examSubjectIds = $exam->subjects()->pluck('subjects.id')->toArray();
                $invalidSubjects = array_diff($request->subject_ids, $examSubjectIds);
                
                if (!empty($invalidSubjects)) {
                    DB::rollBack();
                    return response()->json([
                        'error' => 'Some selected subjects do not belong to this exam'
                    ], 422);
                }

                // Update subjects and recalculate pins
                $subjectData = [];
                foreach ($request->subject_ids as $index => $subjectId) {
                    $subjectData[$subjectId] = ['subject_order' => $index + 1];
                }
                $assignment->subjects()->sync($subjectData);

                $subjectCount = count($request->subject_ids);
                $assignment->update([
                    'subject_count' => $subjectCount,
                    'pin_required' => $subjectCount * $assignment->candidate_count
                ]);
            }

            DB::commit();
            
            return response()->json([
                'message' => 'Assignment updated successfully',
                'assignment' => $assignment->fresh(['subjects'])
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Update failed: ' . $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        $assignment = ExamAssignment::where('id', $id)
            ->where('institution_id', auth()->user()->institution_id)
            ->firstOrFail();
            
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

        return response()->json([
            'success' => true,
            'data' => $classes
        ]);
    }


    public function publish($id)
    {
        $assignment = ExamAssignment::with(['exam.subjects', 'subjects']) // NEW: Include assignment subjects
            ->where('id', $id)
            ->where('institution_id', auth()->user()->institution_id)
            ->where('is_published', false)
            ->firstOrFail();

        $exam = $assignment->exam;
        
        // NEW: Use assignment's selected subjects count
        $actualSubjectCount = $assignment->subjects()->count();
        
        if ($actualSubjectCount === 0) {
            return response()->json([
                'error' => 'No subjects assigned to this exam assignment. Please select subjects first.'
            ], 400);
        }

        // Update subject count if different
        if ($assignment->subject_count !== $actualSubjectCount) {
            $assignment->subject_count = $actualSubjectCount;
            $assignment->pin_required = $actualSubjectCount * $assignment->candidate_count;
            $assignment->save();
        }

        // Check license balance
        $availablePins = $this->licenseService->getAvailablePins(auth()->user()->institution_id);

        if ($availablePins < $assignment->pin_required) {
            return response()->json([
                'error' => 'Insufficient license pins',
                'available' => $availablePins,
                'required' => $assignment->pin_required,
                'breakdown' => "{$assignment->candidate_count} candidates × {$assignment->subject_count} subjects = {$assignment->pin_required} pins",
                'action_required' => 'Please purchase more pins to publish this exam'
            ], 400);
        }

        DB::beginTransaction();
        try {
            // Get assigned subject names
            $assignedSubjectNames = $assignment->subjects->pluck('name')->implode(', ');

            // Consume pins with metadata
            $transaction = $this->licenseService->consumePins(
                auth()->user()->institution_id,
                $assignment->pin_required,
                'exam_assignment',
                $assignment->id,
                "Exam assignment: {$assignment->exam->title} for {$assignment->class_name}",
                [
                    'students' => $assignment->candidate_count,
                    'subjects' => $assignment->subject_count,
                    'subjects_per_student' => $assignment->subject_count,
                    'exam_title' => $assignment->exam->title,
                    'class_name' => $assignment->class_name,
                    'exam_id' => $assignment->exam_id,
                    'is_multi_subject' => $exam->is_multi_subject,
                    'assigned_subjects' => $assignedSubjectNames // NEW: Show which subjects were assigned
                ]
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
                'assignment' => $assignment->fresh(['exam', 'publisher', 'subjects']),
                'license_transaction' => $transaction,
                'breakdown' => [
                    'pins_consumed' => $assignment->pin_required,
                    'calculation' => "{$assignment->candidate_count} candidates × {$assignment->subject_count} subjects",
                    'per_candidate_cost' => "{$assignment->subject_count} pins",
                    'assigned_subjects' => $assignedSubjectNames
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to publish exam: ' . $e->getMessage()], 500);
        }
    }


    public function fixAssignmentSubjects($assignmentId)
    {
        $assignment = ExamAssignment::with(['exam.subjects', 'subjects'])
            ->where('id', $assignmentId)
            ->where('institution_id', auth()->user()->institution_id)
            ->firstOrFail();

        $exam = $assignment->exam;
        
        // Get assignment's selected subjects count
        $selectedSubjectCount = $assignment->subjects()->count();
        
        // If no subjects selected, use all exam subjects
        if ($selectedSubjectCount === 0 && $exam->subjects()->count() > 0) {
            $examSubjects = $exam->subjects()->get();
            $subjectData = [];
            foreach ($examSubjects as $index => $subject) {
                $subjectData[$subject->id] = ['subject_order' => $index + 1];
            }
            $assignment->subjects()->sync($subjectData);
            $selectedSubjectCount = $examSubjects->count();
        }

        $oldPinRequired = $assignment->pin_required;
        $newPinRequired = $selectedSubjectCount * $assignment->candidate_count;
        
        $assignment->update([
            'subject_count' => $selectedSubjectCount,
            'pin_required' => $newPinRequired
        ]);

        return response()->json([
            'message' => 'Assignment subject count fixed',
            'changes' => [
                'old_subject_count' => $assignment->getOriginal('subject_count'),
                'new_subject_count' => $selectedSubjectCount,
                'old_pins_required' => $oldPinRequired,
                'new_pins_required' => $newPinRequired,
                'difference' => $newPinRequired - $oldPinRequired,
                'assigned_subjects' => $assignment->subjects->pluck('name')->implode(', ')
            ],
            'assignment' => $assignment->fresh(['subjects'])
        ]);
    }

    public function checkLicenseStatus($id)
    {
        $assignment = ExamAssignment::with(['exam.subjects', 'exam.subject', 'subjects'])
            ->where('id', $id)
            ->where('institution_id', auth()->user()->institution_id)
            ->firstOrFail();

        $exam = $assignment->exam;
        
        // Use assignment's selected subjects
        $actualSubjectCount = $assignment->subjects()->count();
        
        $availablePins = $this->licenseService->getAvailablePins(auth()->user()->institution_id);
        $totalPins = $this->licenseService->getTotalPins(auth()->user()->institution_id);
        $usedPins = $this->licenseService->getUsedPins(auth()->user()->institution_id);

        return response()->json([
            'assignment' => [
                'id' => $assignment->id,
                'exam_title' => $assignment->exam->title,
                'class_name' => $assignment->class_name,
                'pin_required' => $assignment->pin_required,
                'candidate_count' => $assignment->candidate_count,
                'subject_count' => $assignment->subject_count,
                'actual_subject_count' => $actualSubjectCount,
                'is_published' => $assignment->is_published,
                'is_licensed' => $assignment->is_licensed,
                'is_multi_subject' => $exam->is_multi_subject,
                'assigned_subjects' => $assignment->subjects->pluck('name')->implode(', ')
            ],
            'license_status' => [
                'available' => $availablePins,
                'total' => $totalPins,
                'used' => $usedPins,
                'has_sufficient_pins' => $availablePins >= $assignment->pin_required,
                'breakdown' => [
                    'candidates' => $assignment->candidate_count,
                    'subjects_per_candidate' => $assignment->subject_count,
                    'total_pins_needed' => $assignment->pin_required,
                    'calculation' => "{$assignment->candidate_count} candidates × {$assignment->subject_count} subjects = {$assignment->pin_required} pins"
                ]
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