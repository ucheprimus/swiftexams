<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\ExamShuffleService;
use App\Models\ExamAssignment;

class ExamController extends Controller
{
    //

    // app/Http/Controllers/Student/ExamController.php

public function getAvailableExams()
{
    $student = auth()->user();
    
    // Get assignments for student's class
    $assignments = ExamAssignment::where('class_name', $student->class)
        ->where('institution_id', $student->institution_id)
        ->where('is_published', true)
        ->where('is_licensed', true)
        ->where('status', 'active')
        ->where('start_date', '<=', now())
        ->where('end_date', '>=', now())
        ->with(['exam' => function($query) {
            $query->select('id', 'title', 'subject', 'description', 'duration', 'total_marks');
        }])
        ->get();

    // Filter out exams already attempted
    $attemptedExamIds = ExamAttempt::where('student_id', $student->id)
        ->pluck('exam_id')
        ->toArray();

    $availableExams = $assignments->filter(function($assignment) use ($attemptedExamIds) {
        return !in_array($assignment->exam_id, $attemptedExamIds);
    });

    if ($availableExams->isEmpty()) {
        return response()->json([
            'message' => 'No exams available at the moment',
            'check_again' => 'Please check back later or contact your institution'
        ]);
    }

    return response()->json([
        'exams' => $availableExams,
        'count' => $availableExams->count()
    ]);
}

public function checkExamAccess($examId)
{
    $student = auth()->user();
    
    $assignment = ExamAssignment::where('exam_id', $examId)
        ->where('class_name', $student->class)
        ->where('institution_id', $student->institution_id)
        ->where('is_published', true)
        ->first();

    if (!$assignment) {
        return response()->json([
            'error' => 'Exam not found or not assigned to your class',
            'message' => 'You do not have access to this exam'
        ], 404);
    }

    if (!$assignment->is_licensed) {
        return response()->json([
            'error' => 'Exam not licensed',
            'message' => 'This exam requires license pins. Please contact your institution.'
        ], 403);
    }

    if ($assignment->status !== 'active') {
        return response()->json([
            'error' => 'Exam not available',
            'message' => 'This exam is not currently active. Status: ' . $assignment->status
        ], 403);
    }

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
    $attempt = ExamAttempt::where('student_id', $student->id)
        ->where('exam_id', $examId)
        ->first();

    if ($attempt) {
        return response()->json([
            'error' => 'Already attempted',
            'message' => 'You have already attempted this exam',
            'attempt_id' => $attempt->id,
            'score' => $attempt->score
        ], 409);
    }

    return response()->json([
        'access_granted' => true,
        'assignment' => $assignment,
        'exam' => $assignment->exam,
        'time_remaining' => $assignment->end_date->diffForHumans(null, true)
    ]);
}


public function getExamQuestions($examId)
{
    $student = auth()->user();
    $shuffleService = new ExamShuffleService();
    
    // Find assignment for this student's class
    $assignment = ExamAssignment::where('exam_id', $examId)
        ->where('class_name', $student->class)
        ->where('institution_id', $student->institution_id)
        ->where('is_published', true)
        ->where('is_licensed', true)
        ->where('status', 'active')
        ->firstOrFail();
    
    $exam = $assignment->exam;
    
    // Get shuffled questions
    $questions = $shuffleService->getShuffledExam($exam, $assignment, $student->id);
    
    // Get correct answer mapping (for server-side validation)
    $correctAnswers = $shuffleService->getCorrectAnswerMapping($questions, $assignment);
    
    // Store the mapping in session for later validation
    session()->put("exam_{$examId}_answers_{$student->id}", $correctAnswers);
    
    return response()->json([
        'exam' => [
            'id' => $exam->id,
            'title' => $exam->title,
            'duration' => $assignment->duration_minutes,
            'total_marks' => $exam->total_marks,
            'instructions' => $exam->instructions,
        ],
        'assignment' => [
            'shuffle_questions' => $assignment->shuffle_questions,
            'shuffle_options' => $assignment->shuffle_options,
            'randomize_question_order' => $assignment->randomize_question_order,
        ],
        'questions' => $questions,
        'question_count' => count($questions),
        'shuffle_notice' => $assignment->shuffle_questions || $assignment->shuffle_options 
            ? 'Questions and/or options have been shuffled for fairness.'
            : null
    ]);
}


}
