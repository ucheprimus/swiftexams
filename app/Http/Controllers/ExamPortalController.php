<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamAssignment;
use App\Models\Candidate;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\ExamAnswer;
use App\Services\ExamShuffleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExamPortalController extends Controller
{
    // Show exam portal page (public)
    public function showExamPortal($examUuid)
    {
        // Find exam by UUID (you need to add uuid field to exams table)
        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->first();
        
        if (!$exam) {
            return response()->json(['error' => 'Exam not found'], 404);
        }
        
        // Get active assignments for this exam
        $assignments = ExamAssignment::where('exam_id', $exam->id)
            ->where('is_published', true)
            ->where('is_licensed', true)
            ->where('status', 'active')
            ->where('start_date', '<=', now())
            ->where('end_date', '>=', now())
            ->get(['id', 'class_name', 'start_date', 'end_date', 'duration_minutes']);
        
        return response()->json([
            'exam' => [
                'id' => $exam->id,
                'uuid' => $exam->uuid ?? $exam->exam_code,
                'title' => $exam->title,
                'subject' => $exam->subject,
                'description' => $exam->description,
                'instructions' => $exam->instructions,
                'total_marks' => $exam->total_marks,
            ],
            'assignments' => $assignments,
            'exam_active' => $assignments->isNotEmpty(),
            'current_time' => now()->toDateTimeString(),
            'portal_url' => config('app.url') . '/exam-portal/exam/' . $examUuid
        ]);
    }

    // Verify student and generate token
    public function verifyStudent(Request $request, $examUuid)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Find exam
        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->firstOrFail();

        // Find candidate
        $candidate = Candidate::where('email', $request->email)
            ->where('is_active', true)
            ->first();

        if (!$candidate || !Hash::check($request->password, $candidate->password)) {
            return response()->json([
                'error' => 'Invalid credentials',
                'message' => 'Email or password is incorrect'
            ], 401);
        }

        // Check if student has access to this exam
        $assignment = ExamAssignment::where('exam_id', $exam->id)
            ->where('class_name', $candidate->class)
            ->where('institution_id', $candidate->institution_id)
            ->where('is_published', true)
            ->where('is_licensed', true)
            ->where('status', 'active')
            ->first();

        if (!$assignment) {
            return response()->json([
                'error' => 'Access denied',
                'message' => 'You are not assigned to take this exam'
            ], 403);
        }

        // Check exam timing
        $now = now();
        if ($now < $assignment->start_date) {
            return response()->json([
                'error' => 'Exam not started',
                'message' => 'This exam starts on ' . $assignment->start_date->format('M d, Y H:i'),
                'starts_in' => $assignment->start_date->diffForHumans()
            ], 403);
        }

        if ($now > $assignment->end_date) {
            return response()->json([
                'error' => 'Exam expired',
                'message' => 'This exam ended on ' . $assignment->end_date->format('M d, Y H:i')
            ], 403);
        }

        // Check if already attempted
        $attempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('exam_id', $exam->id)
            ->first();

        if ($attempt && $attempt->status === 'completed') {
            return response()->json([
                'error' => 'Already completed',
                'message' => 'You have already completed this exam',
                'attempt_id' => $attempt->id,
                'score' => $attempt->score
            ], 409);
        }

        // Create exam session token
        $examToken = Str::random(60);
        $tokenExpiry = now()->addHours(3); // Valid for 3 hours

        // Store exam session
        session()->put("exam_session_{$examToken}", [
            'candidate_id' => $candidate->id,
            'exam_id' => $exam->id,
            'assignment_id' => $assignment->id,
            'expires_at' => $tokenExpiry->timestamp,
            'created_at' => now()->timestamp
        ]);

        // Create Sanctum token if needed
        $authToken = $candidate->createToken('exam-portal-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Verification successful',
            'candidate' => [
                'id' => $candidate->id,
                'name' => $candidate->name,
                'email' => $candidate->email,
                'class' => $candidate->class,
                'student_id' => $candidate->student_id,
            ],
            'exam' => [
                'id' => $exam->id,
                'title' => $exam->title,
                'subject' => $exam->subject,
                'duration' => $assignment->duration_minutes,
            ],
            'assignment' => [
                'id' => $assignment->id,
                'start_date' => $assignment->start_date,
                'end_date' => $assignment->end_date,
                'time_remaining' => $assignment->end_date->diffForHumans(null, true),
            ],
            'tokens' => [
                'exam_token' => $examToken,
                'auth_token' => $authToken,
                'expires_at' => $tokenExpiry->toDateTimeString()
            ],
            'redirect_to' => '/exam-portal/exam/' . $examUuid . '/details'
        ]);
    }

    // Get exam details after verification
    public function getExamDetails(Request $request, $examUuid)
    {
        $candidate = $request->user();
        
        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->firstOrFail();

        $assignment = ExamAssignment::where('exam_id', $exam->id)
            ->where('class_name', $candidate->class)
            ->where('institution_id', $candidate->institution_id)
            ->where('is_published', true)
            ->firstOrFail();

        // Get attempt if exists
        $attempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('exam_id', $exam->id)
            ->first();

        return response()->json([
            'candidate' => [
                'name' => $candidate->name,
                'student_id' => $candidate->student_id,
                'class' => $candidate->class,
                'email' => $candidate->email,
            ],
            'exam' => [
                'title' => $exam->title,
                'subject' => $exam->subject,
                'description' => $exam->description,
                'instructions' => $exam->instructions,
                'total_marks' => $exam->total_marks,
                'duration' => $assignment->duration_minutes,
            ],
            'assignment' => [
                'start_date' => $assignment->start_date->format('M d, Y H:i'),
                'end_date' => $assignment->end_date->format('M d, Y H:i'),
                'time_remaining' => $assignment->end_date->diffForHumans(null, true),
                'shuffle_questions' => $assignment->shuffle_questions,
                'shuffle_options' => $assignment->shuffle_options,
            ],
            'attempt' => $attempt ? [
                'status' => $attempt->status,
                'started_at' => $attempt->started_at,
                'completed_at' => $attempt->completed_at,
                'score' => $attempt->score,
            ] : null,
            'rules' => [
                'no_external_help' => true,
                'no_copying' => true,
                'no_mobile_phones' => true,
                'complete_before_deadline' => true,
                'save_progress_automatically' => true,
            ]
        ]);
    }

    // Start exam (creates attempt)
    public function startExam(Request $request, $examUuid)
    {
        $candidate = $request->user();
        
        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->firstOrFail();

        $assignment = ExamAssignment::where('exam_id', $exam->id)
            ->where('class_name', $candidate->class)
            ->where('institution_id', $candidate->institution_id)
            ->where('is_published', true)
            ->firstOrFail();

        // Check if already has an attempt
        $existingAttempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('exam_id', $exam->id)
            ->first();

        if ($existingAttempt) {
            if ($existingAttempt->status === 'completed') {
                return response()->json([
                    'error' => 'Exam already completed',
                    'message' => 'You have already completed this exam',
                    'score' => $existingAttempt->score
                ], 400);
            }
            
            // Resume existing attempt
            $attempt = $existingAttempt;
        } else {
            // Create new attempt
            $attempt = ExamAttempt::create([
                'candidate_id' => $candidate->id,
                'exam_id' => $exam->id,
                'exam_assignment_id' => $assignment->id,
                'started_at' => now(),
                'status' => 'in_progress',
                'time_remaining' => $assignment->duration_minutes * 60, // in seconds
                'attempt_code' => Str::random(8),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Exam started successfully',
            'attempt' => [
                'id' => $attempt->id,
                'code' => $attempt->attempt_code,
                'started_at' => $attempt->started_at,
                'time_remaining' => $attempt->time_remaining,
                'status' => $attempt->status,
            ],
            'exam' => [
                'title' => $exam->title,
                'duration' => $assignment->duration_minutes,
                'total_questions' => $exam->questions()->count(),
            ]
        ]);
    }

    // Get questions for exam
    public function getQuestions(Request $request, $examUuid)
    {
        $candidate = $request->user();
        
        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->firstOrFail();

        $assignment = ExamAssignment::where('exam_id', $exam->id)
            ->where('class_name', $candidate->class)
            ->firstOrFail();

        $attempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('exam_id', $exam->id)
            ->where('status', 'in_progress')
            ->firstOrFail();

        // Get questions with shuffling
        $shuffleService = new ExamShuffleService();
        $questions = $shuffleService->getShuffledExam($exam, $assignment, $candidate->id);

        // Get saved answers
        $savedAnswers = ExamAnswer::where('exam_attempt_id', $attempt->id)
            ->get()
            ->keyBy('question_id');

        // Format questions with saved answers
        $formattedQuestions = collect($questions)->map(function($question) use ($savedAnswers) {
            $savedAnswer = $savedAnswers->get($question['id']);
            
            return [
                'id' => $question['id'],
                'question_text' => $question['question_text'],
                'question_type' => $question['question_type'],
                'marks' => $question['marks'],
                'options' => $question['options'] ?? null,
                'saved_answer' => $savedAnswer ? [
                    'selected_option_ids' => $savedAnswer->selected_option_ids,
                    'answer_text' => $savedAnswer->answer_text,
                ] : null
            ];
        });

        return response()->json([
            'attempt_id' => $attempt->id,
            'questions' => $formattedQuestions,
            'total_questions' => count($questions),
            'time_remaining' => $attempt->time_remaining,
            'shuffle_notice' => $assignment->shuffle_questions || $assignment->shuffle_options 
                ? 'Questions and/or options are shuffled for fairness.'
                : null
        ]);
    }

    // Save progress during exam
    public function saveProgress(Request $request, $examUuid)
    {
        $candidate = $request->user();
        
        $request->validate([
            'question_id' => 'required|exists:questions,id',
            'selected_option_ids' => 'nullable|array',
            'answer_text' => 'nullable|string',
        ]);

        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->firstOrFail();

        $attempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('exam_id', $exam->id)
            ->where('status', 'in_progress')
            ->firstOrFail();

        // Save or update answer
        ExamAnswer::updateOrCreate(
            [
                'exam_attempt_id' => $attempt->id,
                'question_id' => $request->question_id,
            ],
            [
                'selected_option_ids' => $request->selected_option_ids,
                'answer_text' => $request->answer_text,
                'answered_at' => now(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Progress saved',
            'saved_at' => now()->toDateTimeString()
        ]);
    }

    // Submit exam
    public function submitExam(Request $request, $examUuid)
    {
        $candidate = $request->user();
        
        $exam = Exam::where('uuid', $examUuid)
            ->orWhere('exam_code', $examUuid)
            ->firstOrFail();

        $attempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('exam_id', $exam->id)
            ->where('status', 'in_progress')
            ->firstOrFail();

        DB::beginTransaction();
        try {
            // Calculate score
            $score = $this->calculateExamScore($attempt);
            
            // Update attempt
            $attempt->update([
                'completed_at' => now(),
                'status' => 'completed',
                'score' => $score['total_score'],
                'percentage' => $score['percentage'],
                'answers_data' => json_encode($score['answers']),
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Exam submitted successfully!',
                'results' => [
                    'total_score' => $score['total_score'],
                    'total_marks' => $score['total_marks'],
                    'percentage' => $score['percentage'],
                    'correct_answers' => $score['correct_count'],
                    'total_questions' => $score['total_questions'],
                    'submitted_at' => now()->toDateTimeString()
                ],
                'certificate' => [
                    'available' => $score['percentage'] >= 40, // 40% threshold
                    'download_url' => $score['percentage'] >= 40 
                        ? '/certificates/' . $attempt->attempt_code 
                        : null
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Failed to submit exam: ' . $e->getMessage()
            ], 500);
        }
    }

    // Helper: Calculate exam score
    private function calculateExamScore($attempt)
    {
        $answers = ExamAnswer::where('exam_attempt_id', $attempt->id)
            ->with(['question', 'question.options'])
            ->get();

        $totalScore = 0;
        $totalMarks = 0;
        $correctCount = 0;
        $detailedAnswers = [];

        foreach ($answers as $answer) {
            $question = $answer->question;
            $totalMarks += $question->marks;
            
            $isCorrect = false;
            $score = 0;

            if ($question->question_type === 'multiple_choice') {
                $correctOptionIds = $question->options->where('is_correct', true)->pluck('id')->toArray();
                $selectedOptionIds = $answer->selected_option_ids ?: [];
                
                sort($correctOptionIds);
                sort($selectedOptionIds);
                
                if ($correctOptionIds === $selectedOptionIds) {
                    $isCorrect = true;
                    $score = $question->marks;
                    $correctCount++;
                }
            }
            // For short answer, manual grading needed

            $totalScore += $score;

            $detailedAnswers[] = [
                'question_id' => $question->id,
                'question_text' => $question->question_text,
                'question_type' => $question->question_type,
                'marks' => $question->marks,
                'selected_answer' => $question->question_type === 'multiple_choice' 
                    ? $answer->selected_option_ids 
                    : $answer->answer_text,
                'is_correct' => $isCorrect,
                'score' => $score,
                'correct_answer' => !$isCorrect && $question->question_type === 'multiple_choice'
                    ? $question->options->where('is_correct', true)->pluck('option_text')->toArray()
                    : null
            ];
        }

        $percentage = $totalMarks > 0 ? ($totalScore / $totalMarks) * 100 : 0;

        return [
            'total_score' => $totalScore,
            'total_marks' => $totalMarks,
            'percentage' => $percentage,
            'correct_count' => $correctCount,
            'total_questions' => $answers->count(),
            'answers' => $detailedAnswers
        ];
    }
}