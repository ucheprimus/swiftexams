<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ExamAssignment;
use App\Models\Candidate;
use App\Models\ExamAttempt;
use App\Models\Exam;
use App\Models\Question;
use App\Models\Result;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TakeExamController extends Controller
{
    const SESSION_PREFIX = 'exam_session_';
    const SESSION_TTL = 10800; // 3 hours



public function verifyPassword(Request $request)
{
    Log::info('=== EXAM VERIFICATION START ===');
    Log::info('Request data:', $request->all());
    
    try {
        $validated = $request->validate([
            'registration_number' => 'required|string',
            'assignment_id' => 'nullable|integer|exists:exam_assignments,id',
        ]);

        Log::info('✅ Validation passed');
        Log::info('Registration Number: ' . $validated['registration_number']);

        $candidate = Candidate::where('registration_number', $validated['registration_number'])->first();

        if (!$candidate) {
            Log::warning('❌ CANDIDATE NOT FOUND');
            return response()->json([
                'success' => false,
                'message' => 'Invalid registration number',
                'details' => 'Please check your registration number and try again'
            ], 401);
        }

        Log::info('✅ CANDIDATE FOUND', ['id' => $candidate->id, 'name' => $candidate->name]);

        // Find assignment
        $assignment = null;
        if ($request->has('assignment_id')) {
            $assignment = ExamAssignment::find($validated['assignment_id']);
            if (!$assignment) {
                Log::warning('❌ ASSIGNMENT NOT FOUND');
                return response()->json(['success' => false, 'message' => 'Assignment not found'], 404);
            }
            if ($assignment->class_name !== $candidate->class) {
                Log::warning('❌ CLASS MISMATCH', [
                    'assignment_class' => $assignment->class_name,
                    'candidate_class' => $candidate->class
                ]);
                return response()->json(['success' => false, 'message' => 'You are not assigned to this exam'], 403);
            }
        } else {
            Log::info('🔍 Looking for active assignment for class: ' . $candidate->class);
            
            $assignment = ExamAssignment::where('class_name', $candidate->class)
                ->where('is_published', true)
                ->where('status', 'active')
                ->where('start_date', '<=', now())
                ->where('end_date', '>=', now())
                ->first();

            if (!$assignment) {
                Log::warning('❌ NO ACTIVE ASSIGNMENT FOUND');
                return response()->json([
                    'success' => false,
                    'message' => 'No exam available',
                    'details' => 'No exam is currently assigned to your class'
                ], 404);
            }
            
            Log::info('✅ ASSIGNMENT FOUND', ['id' => $assignment->id]);
        }

        $exam = $assignment->exam;
        if (!$exam) {
            Log::error('❌ EXAM NOT FOUND FOR ASSIGNMENT');
            return response()->json(['success' => false, 'message' => 'Exam not found'], 404);
        }

        Log::info('✅ EXAM LOADED', ['id' => $exam->id, 'title' => $exam->title]);

        // Check for existing attempts
        $existingAttempt = ExamAttempt::where('candidate_id', $candidate->id)
            ->where('assignment_id', $assignment->id)
            ->first();

        // CRITICAL FIX: Block if status is 'completed'
        if ($existingAttempt && $existingAttempt->status === ExamAttempt::STATUS_COMPLETED) {
            Log::warning('❌ EXAM ALREADY COMPLETED', ['attempt_id' => $existingAttempt->id]);
            return response()->json([
                'success' => false,
                'message' => 'Exam already completed',
                'details' => 'You have already submitted this exam',
                'attempt_status' => 'completed'
            ], 409);
        }

        // Create session
        $sessionId = Str::uuid()->toString();
        $sessionData = [
            'candidate_id' => $candidate->id,
            'assignment_id' => $assignment->id,
            'exam_id' => $exam->id,
            'created_at' => now(),
        ];
        
        Cache::put(self::SESSION_PREFIX . $sessionId, $sessionData, now()->addMinutes(30));

        Log::info('✅ SESSION CREATED', ['session_id' => $sessionId]);

        // Load subject relationship
        $exam->load('subject');
        
        // Prepare response data
        $responseData = [
            'success' => true,
            'session_id' => $sessionId,
            'candidate' => [
                'id' => $candidate->id,
                'name' => $candidate->name,
                'class' => $candidate->class,
                'registration_number' => $candidate->registration_number,
            ],
            'exam' => [
                'id' => $exam->id,
                'title' => $exam->title,
                'subject' => $exam->subject?->name ?? 'General',
                'subjects' => $exam->subjects ?? [],
                'duration' => $exam->duration,
                'total_marks' => $exam->total_marks,
            ],
            'assignment' => [
                'id' => $assignment->id,
                'start_date' => $assignment->start_date,
                'end_date' => $assignment->end_date,
                'class_name' => $assignment->class_name,
                'duration_minutes' => $assignment->duration_minutes,
            ],
            'existing_attempt' => $existingAttempt ? [
                'id' => $existingAttempt->id,
                'status' => $existingAttempt->status,
                'started_at' => $existingAttempt->started_at,
            ] : null,
        ];
        
        Log::info('✅ VERIFICATION COMPLETE - Sending response');
        Log::info('Response data:', $responseData);
        
        return response()->json($responseData);
        
    } catch (\Illuminate\Validation\ValidationException $e) {
        Log::error('❌ VALIDATION ERROR', ['errors' => $e->errors()]);
        return response()->json([
            'success' => false,
            'message' => 'Validation failed',
            'errors' => $e->errors()
        ], 422);
    } catch (\Exception $e) {
        Log::error('❌ VERIFICATION EXCEPTION', [
            'error' => $e->getMessage(),
            'line' => $e->getLine(),
            'file' => $e->getFile()
        ]);
        return response()->json([
            'success' => false,
            'message' => 'Verification failed',
            'details' => config('app.debug') ? $e->getMessage() : 'An error occurred'
        ], 500);
    }
}

    public function startExam(Request $request)
    {
        $request->validate(['session_id' => 'required|string']);

        try {
            $sessionData = Cache::get(self::SESSION_PREFIX . $request->session_id);

            if (!$sessionData) {
                return response()->json([
                    'success' => false,
                    'error' => 'Session expired',
                    'message' => 'Please verify your password again'
                ], 401);
            }

            $assignment = ExamAssignment::findOrFail($sessionData['assignment_id']);

            // FIXED: Check for in_progress attempts only
            $existingAttempt = ExamAttempt::where('candidate_id', $sessionData['candidate_id'])
                ->where('assignment_id', $sessionData['assignment_id'])
                ->where('status', ExamAttempt::STATUS_IN_PROGRESS)
                ->first();

            if ($existingAttempt) {
                Cache::put(self::SESSION_PREFIX . $request->session_id, array_merge($sessionData, [
                    'attempt_id' => $existingAttempt->id,
                ]), self::SESSION_TTL);

                Log::info('✅ RESUMED EXISTING ATTEMPT', ['attempt_id' => $existingAttempt->id]);

                return response()->json([
                    'success' => true,
                    'message' => 'Resumed existing exam attempt',
                    'session_id' => $request->session_id,
                    'attempt_id' => $existingAttempt->id,
                    'duration_minutes' => $assignment->duration_minutes,
                    'time_remaining' => $existingAttempt->calculateTimeRemaining(),
                    'started_at' => $existingAttempt->started_at,
                    'resumed' => true,
                ]);
            }

            // Create new attempt
            DB::beginTransaction();

            $attempt = ExamAttempt::create([
                'candidate_id' => $sessionData['candidate_id'],
                'exam_id' => $sessionData['exam_id'],
                'assignment_id' => $sessionData['assignment_id'],
                'started_at' => now(),
                'last_activity_at' => now(),
                'status' => ExamAttempt::STATUS_IN_PROGRESS,
                'answers' => [],
                'total_questions' => 0,
                'questions_attempted' => 0,
                'time_spent_seconds' => 0,
                'total_duration_seconds' => $assignment->duration_minutes * 60,
            ]);

            Cache::put(self::SESSION_PREFIX . $request->session_id, array_merge($sessionData, [
                'attempt_id' => $attempt->id,
            ]), self::SESSION_TTL);

            DB::commit();

            Log::info('✅ NEW ATTEMPT CREATED', ['attempt_id' => $attempt->id]);

            return response()->json([
                'success' => true,
                'message' => 'Exam started successfully',
                'session_id' => $request->session_id,
                'attempt_id' => $attempt->id,
                'duration_minutes' => $assignment->duration_minutes,
                'time_remaining' => $attempt->calculateTimeRemaining(),
                'started_at' => $attempt->started_at,
                'resumed' => false,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('START EXAM FAILED', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'error' => 'Failed to start exam'], 500);
        }
    }

    public function getQuestions(Request $request)
    {
        $request->validate(['session_id' => 'required|string']);

        try {
            $sessionData = Cache::get(self::SESSION_PREFIX . $request->session_id);

            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'error' => 'Session invalid'], 401);
            }

            $attempt = ExamAttempt::findOrFail($sessionData['attempt_id']);

            // FIXED: Only allow in_progress status
            if ($attempt->status !== ExamAttempt::STATUS_IN_PROGRESS) {
                return response()->json([
                    'success' => false,
                    'error' => 'Exam not in progress',
                    'message' => 'This exam is ' . $attempt->status
                ], 400);
            }

            $assignment = ExamAssignment::findOrFail($attempt->assignment_id);
            $exam = $assignment->exam;

            $questions = $exam->questions()
                ->with(['subject', 'options' => function ($q) {
                    $q->orderBy('order');
                }])
                ->orderBy('order')
                ->get();

            $savedAnswers = $attempt->answers ?? [];

            $formattedQuestions = $questions->map(function ($question) use ($savedAnswers) {
                $questionId = (string)$question->id;
                $savedAnswer = $savedAnswers[$questionId] ?? null;

                $data = [
                    'id' => $question->id,
                    'question_text' => $question->question_text,
                    'question_type' => $question->question_type,
                    'marks' => $question->marks,
                    'has_answer' => !empty($savedAnswer),
                    'difficulty_level' => $question->difficulty_level ?? 'medium',
                    'subject' => $question->subject ? $question->subject->name : 'General',
                ];

                if (in_array($question->question_type, ['mcq', 'true_false'])) {
                    $data['options'] = $question->options->map(function ($option) {
                        return [
                            'id' => $option->id,
                            'option_letter' => $option->option_letter,
                            'option_text' => $option->option_text,
                        ];
                    });
                    $data['saved_answer'] = $savedAnswer['selected_option_ids'] ?? [];
                } elseif ($question->question_type === 'theory') {
                    $data['saved_answer'] = $savedAnswer['answer_text'] ?? '';
                }

                return $data;
            });

            if ($attempt->total_questions === 0) {
                $attempt->update(['total_questions' => $formattedQuestions->count()]);
            }

            return response()->json([
                'success' => true,
                'questions' => $formattedQuestions,
                'total_questions' => $formattedQuestions->count(),
                'time_remaining' => $attempt->calculateTimeRemaining(),
                'exam_title' => $exam->title,
            ]);
        } catch (\Exception $e) {
            Log::error('GET QUESTIONS FAILED', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'error' => 'Failed to get questions'], 500);
        }
    }

    public function saveAnswer(Request $request)
    {
        $request->validate([
            'session_id' => 'required|string',
            'question_id' => 'required|exists:questions,id',
            'selected_option_ids' => 'nullable|array',
            'answer_text' => 'nullable|string',
        ]);

        try {
            $sessionData = Cache::get(self::SESSION_PREFIX . $request->session_id);

            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'error' => 'Session invalid'], 401);
            }

            $attempt = ExamAttempt::findOrFail($sessionData['attempt_id']);

            if ($attempt->status !== ExamAttempt::STATUS_IN_PROGRESS) {
                return response()->json(['success' => false, 'error' => 'Exam not in progress'], 400);
            }

            // Update last activity
            $attempt->recordActivity();

            $answers = $attempt->answers ?? [];
            $questionId = (string)$request->question_id; // Convert to string for JSON key

            $answerData = ['answered_at' => now()->toDateTimeString()];

            if ($request->selected_option_ids) {
                $answerData['selected_option_ids'] = $request->selected_option_ids;
            }
            if ($request->answer_text !== null) {
                $answerData['answer_text'] = $request->answer_text;
            }

            $wasAlreadyAnswered = isset($answers[$questionId]);
            $answers[$questionId] = $answerData;

            $questionsAttempted = count(array_filter($answers, function ($answer) {
                return !empty($answer['selected_option_ids']) || !empty($answer['answer_text']);
            }));

            $attempt->update([
                'answers' => $answers,
                'questions_attempted' => $questionsAttempted,
            ]);

            $progressPercentage = $attempt->total_questions > 0 
                ? round(($questionsAttempted / $attempt->total_questions) * 100, 2) 
                : 0;

            return response()->json([
                'success' => true,
                'message' => 'Answer saved successfully',
                'saved_at' => now()->toDateTimeString(),
                'questions_attempted' => $questionsAttempted,
                'total_questions' => $attempt->total_questions,
                'progress_percentage' => $progressPercentage,
                'was_already_answered' => $wasAlreadyAnswered,
            ]);
        } catch (\Exception $e) {
            Log::error('SAVE ANSWER FAILED', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'error' => 'Failed to save answer'], 500);
        }
    }


    public function submitExam(Request $request)
{
    Log::info('=== SUBMIT EXAM START ===', ['request' => $request->all()]);

    try {
        $validated = $request->validate(['session_id' => 'required|string']);
        $sessionId = $validated['session_id'];
        $cacheKey = self::SESSION_PREFIX . $sessionId;

        $sessionData = Cache::get($cacheKey);

        if (!$sessionData) {
            Log::error('❌ SESSION NOT FOUND', ['key' => $cacheKey]);
            return response()->json(['success' => false, 'error' => 'Session expired'], 401);
        }

        if (!isset($sessionData['attempt_id'])) {
            Log::error('❌ NO ATTEMPT ID IN SESSION');
            return response()->json(['success' => false, 'error' => 'No exam attempt found'], 400);
        }

        $attempt = ExamAttempt::find($sessionData['attempt_id']);

        if (!$attempt) {
            Log::error('❌ ATTEMPT NOT FOUND IN DB', ['attempt_id' => $sessionData['attempt_id']]);
            return response()->json(['success' => false, 'error' => 'Exam attempt not found'], 404);
        }

        Log::info('📋 ATTEMPT FOUND', [
            'id' => $attempt->id,
            'status' => $attempt->status,
            'candidate_id' => $attempt->candidate_id
        ]);

        // CRITICAL FIX: Check if already completed
        if ($attempt->status === ExamAttempt::STATUS_COMPLETED) {
            Log::warning('⚠️ ALREADY COMPLETED - RETURNING EXISTING RESULTS');
            $result = Result::where('attempt_id', $attempt->id)->first();
            if ($result) {
                return response()->json([
                    'success' => true,
                    'message' => 'Exam already submitted',
                    'results' => $this->formatResults($attempt, $result)
                ]);
            }
        }

        // Only allow submission if in_progress
        if ($attempt->status !== ExamAttempt::STATUS_IN_PROGRESS) {
            Log::error('❌ INVALID STATUS FOR SUBMISSION', ['status' => $attempt->status]);
            return response()->json([
                'success' => false,
                'error' => 'Exam not in progress',
                'message' => 'Current status: ' . $attempt->status
            ], 400);
        }

        Log::info('🔄 STARTING SUBMISSION PROCESS');

        DB::beginTransaction();

        // Load exam with questions and subjects
        $exam = Exam::with(['questions.subject', 'questions.options'])->findOrFail($attempt->exam_id);

        // Calculate overall score
        $score = $this->calculateScore($attempt);

        Log::info('📊 OVERALL SCORE CALCULATED', $score);

        // ✅ NEW: Calculate subject-wise scores
        $subjectScores = $this->calculateSubjectScores($attempt, $exam);

        Log::info('📊 SUBJECT SCORES CALCULATED', ['count' => count($subjectScores)]);

        // Update attempt status to COMPLETED
        $attempt->update([
            'completed_at' => now(),
            'status' => ExamAttempt::STATUS_COMPLETED,
            'score' => $score['total_score'],
            'correct_answers' => $score['correct_count'],
            'questions_attempted' => $score['questions_attempted'],
            'time_spent_seconds' => $attempt->calculateActualTimeSpent(),
        ]);

        Log::info('✅ ATTEMPT UPDATED TO COMPLETED');

        // Create main result
        $result = Result::create([
            'exam_id' => $attempt->exam_id,
            'candidate_id' => $attempt->candidate_id,
            'attempt_id' => $attempt->id,
            'assignment_id' => $attempt->assignment_id,
            'total_marks' => $score['total_marks'],
            'obtained_marks' => $score['total_score'],
            'percentage' => $score['percentage'],
            'status' => $score['percentage'] >= 50 ? 'passed' : 'failed',
            'started_at' => $attempt->started_at,
            'submitted_at' => now(),
            'time_taken' => $attempt->time_spent_seconds,
        ]);

        // Calculate and set grade
        $result->grade = $this->calculateGrade($result->percentage);
        $result->save();

        Log::info('✅ MAIN RESULT CREATED', ['result_id' => $result->id]);

        // ✅ NEW: Create subject results
        foreach ($subjectScores as $subjectScore) {
            $subjectResult = SubjectResult::create([
                'result_id' => $result->id,
                'subject_id' => $subjectScore['subject_id'],
                'total_marks' => $subjectScore['total_marks'],
                'obtained_marks' => $subjectScore['obtained_marks'],
                'percentage' => $subjectScore['percentage'],
                'correct_answers' => $subjectScore['correct_answers'],
                'total_questions' => $subjectScore['total_questions'],
                'breakdown' => $subjectScore['breakdown'] ?? null,
            ]);

            Log::info('✅ SUBJECT RESULT CREATED', [
                'id' => $subjectResult->id,
                'subject_id' => $subjectScore['subject_id'],
                'percentage' => $subjectScore['percentage']
            ]);
        }

        DB::commit();

        // Clear session
        Cache::forget($cacheKey);

        Log::info('=== SUBMIT COMPLETE ===', [
            'result_id' => $result->id,
            'percentage' => $score['percentage'],
            'status' => $result->status,
            'subject_results_count' => count($subjectScores)
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Exam submitted successfully!',
            'results' => [
                'total_score' => $score['total_score'],
                'total_marks' => $score['total_marks'],
                'percentage' => $score['percentage'],
                'correct_answers' => $score['correct_count'],
                'total_questions' => $score['total_questions'],
                'time_taken' => $result->time_taken,
                'submitted_at' => $result->submitted_at->format('Y-m-d H:i:s'),
                'status' => $result->status,
                'passed' => $result->status === 'passed',
            ]
        ]);
    } catch (\Exception $e) {
        DB::rollBack();
        Log::error('❌ SUBMIT FAILED', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
            'line' => $e->getLine(),
            'file' => $e->getFile()
        ]);

        return response()->json([
            'success' => false,
            'error' => 'Submit failed',
            'message' => 'An error occurred: ' . $e->getMessage()
        ], 500);
    }
}

/**
 * ✅ NEW METHOD: Calculate subject-wise scores
 */
private function calculateSubjectScores(ExamAttempt $attempt, Exam $exam)
{
    $answers = $attempt->answers ?? [];
    $subjectScores = [];

    // Get all questions grouped by subject
    $questions = $exam->questions;
    $questionsBySubject = $questions->groupBy('subject_id');

    Log::info('📚 CALCULATING SUBJECT SCORES', [
        'total_questions' => $questions->count(),
        'subjects_count' => $questionsBySubject->count()
    ]);

    foreach ($questionsBySubject as $subjectId => $subjectQuestions) {
        if (!$subjectId) {
            Log::warning('⚠️ SKIPPING QUESTIONS WITHOUT SUBJECT');
            continue;
        }

        $totalMarks = 0;
        $obtainedMarks = 0;
        $correctAnswers = 0;
        $totalQuestions = $subjectQuestions->count();
        $breakdown = [];

        foreach ($subjectQuestions as $question) {
            $questionId = (string)$question->id;
            $totalMarks += $question->marks;

            $questionBreakdown = [
                'question_id' => $question->id,
                'question_text' => $question->question_text,
                'marks' => $question->marks,
                'answered' => false,
                'correct' => false,
                'marks_obtained' => 0
            ];

            if (!isset($answers[$questionId])) {
                $breakdown[] = $questionBreakdown;
                continue;
            }

            $answerData = $answers[$questionId];

            // Check if answered
            if (isset($answerData['selected_option_ids']) && !empty($answerData['selected_option_ids'])) {
                $questionBreakdown['answered'] = true;

                $correctOptions = $question->options()
                    ->where('is_correct', true)
                    ->pluck('id')
                    ->toArray();
                
                $selectedOptions = $answerData['selected_option_ids'];

                sort($correctOptions);
                sort($selectedOptions);

                if ($correctOptions === $selectedOptions) {
                    $obtainedMarks += $question->marks;
                    $correctAnswers++;
                    $questionBreakdown['correct'] = true;
                    $questionBreakdown['marks_obtained'] = $question->marks;
                }
            } elseif (isset($answerData['answer_text']) && trim($answerData['answer_text']) !== '') {
                // Theory question - mark as answered but not auto-graded
                $questionBreakdown['answered'] = true;
                $questionBreakdown['answer_text'] = $answerData['answer_text'];
            }

            $breakdown[] = $questionBreakdown;
        }

        $percentage = $totalMarks > 0 ? ($obtainedMarks / $totalMarks) * 100 : 0;

        $subjectScores[] = [
            'subject_id' => $subjectId,
            'total_marks' => $totalMarks,
            'obtained_marks' => $obtainedMarks,
            'percentage' => round($percentage, 2),
            'correct_answers' => $correctAnswers,
            'total_questions' => $totalQuestions,
            'breakdown' => $breakdown,
        ];

        Log::info('📊 SUBJECT SCORE', [
            'subject_id' => $subjectId,
            'obtained' => $obtainedMarks,
            'total' => $totalMarks,
            'percentage' => round($percentage, 2),
            'correct' => $correctAnswers
        ]);
    }

    return $subjectScores;
}

/**
 * ✅ NEW METHOD: Calculate grade from percentage
 */
private function calculateGrade($percentage)
{
    if ($percentage >= 90) return 'A+';
    if ($percentage >= 80) return 'A';
    if ($percentage >= 70) return 'B+';
    if ($percentage >= 60) return 'B';
    if ($percentage >= 50) return 'C+';
    if ($percentage >= 40) return 'C';
    return 'F';
}

    private function calculateScore(ExamAttempt $attempt)
    {
        $answers = $attempt->answers ?? [];
        $totalScore = 0;
        $totalMarks = 0;
        $correctCount = 0;
        $questionsAttempted = 0;

        Log::info('🔢 CALCULATING SCORE', ['total_answers' => count($answers)]);

        foreach ($answers as $questionId => $answerData) {
            $question = Question::with('options')->find($questionId);

            if (!$question || $question->exam_id != $attempt->exam_id) {
                Log::warning('⚠️ SKIPPING INVALID QUESTION', ['question_id' => $questionId]);
                continue;
            }

            $totalMarks += $question->marks;

            // Check if answered
            if (isset($answerData['selected_option_ids']) && !empty($answerData['selected_option_ids'])) {
                $questionsAttempted++;
                $correctOptions = $question->options()->where('is_correct', true)->pluck('id')->toArray();
                $selectedOptions = $answerData['selected_option_ids'];

                sort($correctOptions);
                sort($selectedOptions);

                if ($correctOptions === $selectedOptions) {
                    $totalScore += $question->marks;
                    $correctCount++;
                    Log::debug('✅ CORRECT', ['question_id' => $questionId, 'marks' => $question->marks]);
                } else {
                    Log::debug('❌ INCORRECT', ['question_id' => $questionId]);
                }
            } else if (isset($answerData['answer_text']) && trim($answerData['answer_text']) !== '') {
                $questionsAttempted++;
                Log::debug('📝 THEORY QUESTION', ['question_id' => $questionId]);
            }
        }

        $percentage = $totalMarks > 0 ? ($totalScore / $totalMarks) * 100 : 0;

        return [
            'total_score' => $totalScore,
            'total_marks' => $totalMarks,
            'percentage' => round($percentage, 2),
            'correct_count' => $correctCount,
            'total_questions' => count($answers),
            'questions_attempted' => $questionsAttempted,
        ];
    }

    private function formatResults(ExamAttempt $attempt, Result $result)
    {
        return [
            'total_score' => $result->obtained_marks,
            'total_marks' => $result->total_marks,
            'percentage' => $result->percentage,
            'correct_answers' => $attempt->correct_answers ?? 0,
            'total_questions' => $attempt->total_questions ?? 0,
            'time_taken' => $result->time_taken,
            'submitted_at' => $result->submitted_at->format('Y-m-d H:i:s'),
            'status' => $result->status,
            'passed' => $result->status === 'passed',
        ];
    }

    // TIMER METHODS - Simplified to work with ExamAttempt model
    public function getTimerStatus(Request $request)
    {
        try {
            $sessionId = $request->input('session_id');
            if (!$sessionId) {
                return response()->json(['success' => false, 'message' => 'Session ID required'], 400);
            }

            $sessionData = Cache::get(self::SESSION_PREFIX . $sessionId);
            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'message' => 'Invalid session'], 404);
            }

            $attempt = ExamAttempt::find($sessionData['attempt_id']);
            if (!$attempt) {
                return response()->json(['success' => false, 'message' => 'Attempt not found'], 404);
            }

            $attempt->recordActivity();
            $timeRemaining = $attempt->calculateTimeRemaining();

            return response()->json([
                'success' => true,
                'time_expired' => $timeRemaining <= 0,
                'data' => [
                    'attempt_id' => $attempt->id,
                    'status' => $attempt->status,
                    'started_at' => $attempt->started_at,
                    'time_remaining_seconds' => $timeRemaining,
                    'time_remaining_formatted' => $attempt->getTimeRemainingFormatted(),
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Timer status error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to get timer status'], 500);
        }
    }

    public function recordHeartbeat(Request $request)
    {
        try {
            $sessionId = $request->input('session_id');
            if (!$sessionId) {
                return response()->json(['success' => false, 'message' => 'Session ID required'], 400);
            }

            $sessionData = Cache::get(self::SESSION_PREFIX . $sessionId);
            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'message' => 'Invalid session'], 404);
            }

            $attempt = ExamAttempt::find($sessionData['attempt_id']);
            if (!$attempt) {
                return response()->json(['success' => false, 'message' => 'Attempt not found'], 404);
            }

            $attempt->recordActivity();
            $timeRemaining = $attempt->calculateTimeRemaining();

            return response()->json([
                'success' => true,
                'time_expired' => $timeRemaining <= 0,
                'time_remaining_seconds' => $timeRemaining
            ]);
        } catch (\Exception $e) {
            Log::error('Heartbeat error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Heartbeat failed'], 500);
        }
    }

    public function pauseTimer(Request $request)
    {
        try {
            $sessionId = $request->input('session_id');
            if (!$sessionId) {
                return response()->json(['success' => false, 'message' => 'Session ID required'], 400);
            }

            $sessionData = Cache::get(self::SESSION_PREFIX . $sessionId);
            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'message' => 'Invalid session'], 404);
            }

            $attempt = ExamAttempt::find($sessionData['attempt_id']);
            if ($attempt) {
                $attempt->pauseTimer();
            }

            return response()->json(['success' => true, 'message' => 'Timer paused']);
        } catch (\Exception $e) {
            Log::error('Pause timer error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to pause timer'], 500);
        }
    }

    public function resumeTimer(Request $request)
    {
        try {
            $sessionId = $request->input('session_id');
            if (!$sessionId) {
                return response()->json(['success' => false, 'message' => 'Session ID required'], 400);
            }

            $sessionData = Cache::get(self::SESSION_PREFIX . $sessionId);
            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'message' => 'Invalid session'], 404);
            }

            $attempt = ExamAttempt::find($sessionData['attempt_id']);
            if (!$attempt) {
                return response()->json(['success' => false, 'message' => 'Attempt not found'], 404);
            }

            $attempt->resumeTimer();
            $timeRemaining = $attempt->calculateTimeRemaining();

            return response()->json([
                'success' => true,
                'message' => 'Timer resumed',
                'time_remaining_seconds' => $timeRemaining,
                'time_remaining_formatted' => $attempt->getTimeRemainingFormatted()
            ]);
        } catch (\Exception $e) {
            Log::error('Resume timer error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to resume timer'], 500);
        }
    }

    public function checkTime(Request $request)
    {
        try {
            $sessionId = $request->input('session_id');
            if (!$sessionId) {
                return response()->json(['success' => false, 'message' => 'Session ID required'], 400);
            }

            $sessionData = Cache::get(self::SESSION_PREFIX . $sessionId);
            if (!$sessionData || !isset($sessionData['attempt_id'])) {
                return response()->json(['success' => false, 'message' => 'Invalid session'], 404);
            }

            $attempt = ExamAttempt::find($sessionData['attempt_id']);
            if (!$attempt) {
                return response()->json(['success' => false, 'message' => 'Attempt not found'], 404);
            }

            $attempt->recordActivity();
            $timeRemaining = $attempt->calculateTimeRemaining();

            return response()->json([
                'success' => true,
                'time_remaining' => $timeRemaining,
                'time_expired' => $timeRemaining <= 0
            ]);
        } catch (\Exception $e) {
            Log::error('Time check failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to check time'], 500);
        }
    }
}