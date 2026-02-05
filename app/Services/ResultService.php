<?php

namespace App\Services;

use App\Models\Result;
use App\Models\Exam;
use App\Models\User;
use App\Models\Subject;
use App\Models\SubjectResult;
use Illuminate\Support\Facades\DB;

class ResultService
{
    public function calculateAndStoreResult(Result $result): Result
    {
        return DB::transaction(function () use ($result) {
            // Calculate subject-wise results
            $subjectResults = $this->calculateSubjectResults($result);
            
            // Update main result
            $totalObtained = $subjectResults->sum('obtained_marks');
            $totalMarks = $subjectResults->sum('total_marks');
            $percentage = $totalMarks > 0 ? ($totalObtained / $totalMarks) * 100 : 0;
            
            $result->update([
                'obtained_marks' => $totalObtained,
                'total_marks' => $totalMarks,
                'percentage' => round($percentage, 2),
                'grade' => $this->calculateGrade($percentage),
                'status' => $percentage >= 40 ? 'passed' : 'failed'
            ]);
            
            // Store subject results
            foreach ($subjectResults as $subjectResult) {
                SubjectResult::updateOrCreate(
                    [
                        'result_id' => $result->id,
                        'subject_id' => $subjectResult['subject_id']
                    ],
                    $subjectResult
                );
            }
            
            // Calculate positions
            $this->calculatePositions($result->exam);
            
            return $result->fresh();
        });
    }

    private function calculateSubjectResults(Result $result): array
    {
        $subjectResults = [];
        $answers = $result->answers ?? [];
        
        // Get exam with questions grouped by subject
        $exam = Exam::with(['questions.subject'])->findOrFail($result->exam_id);
        $questionsBySubject = $exam->questions->groupBy('subject_id');
        
        foreach ($questionsBySubject as $subjectId => $questions) {
            $subjectTotalMarks = 0;
            $subjectObtainedMarks = 0;
            $correctAnswers = 0;
            $breakdown = [];
            
            foreach ($questions as $question) {
                $questionId = $question->id;
                $questionMarks = $question->marks ?? 1;
                $subjectTotalMarks += $questionMarks;
                
                $studentAnswer = $answers[$questionId] ?? null;
                $isCorrect = false;
                $marksObtained = 0;
                
                if ($studentAnswer !== null) {
                    switch ($question->type) {
                        case 'mcq':
                        case 'true_false':
                            $isCorrect = $this->checkObjectiveAnswer($question, $studentAnswer);
                            $marksObtained = $isCorrect ? $questionMarks : 0;
                            break;
                        case 'theory':
                            // For theory questions, marks should be manually graded
                            // If not graded yet, default to 0
                            $marksObtained = 0;
                            break;
                    }
                    
                    if ($isCorrect) $correctAnswers++;
                }
                
                $subjectObtainedMarks += $marksObtained;
                
                $breakdown[] = [
                    'question_id' => $questionId,
                    'question_type' => $question->type,
                    'marks' => $questionMarks,
                    'obtained_marks' => $marksObtained,
                    'is_correct' => $isCorrect,
                    'student_answer' => $studentAnswer
                ];
            }
            
            $subjectPercentage = $subjectTotalMarks > 0 ? 
                ($subjectObtainedMarks / $subjectTotalMarks) * 100 : 0;
            
            $subjectResults[] = [
                'result_id' => $result->id,
                'subject_id' => $subjectId,
                'total_marks' => $subjectTotalMarks,
                'obtained_marks' => $subjectObtainedMarks,
                'percentage' => round($subjectPercentage, 2),
                'correct_answers' => $correctAnswers,
                'total_questions' => $questions->count(),
                'breakdown' => $breakdown
            ];
        }
        
        return $subjectResults;
    }

    private function checkObjectiveAnswer($question, $studentAnswer): bool
    {
        $correctOptions = $question->options()
            ->where('is_correct', true)
            ->pluck('id')
            ->toArray();
        
        if ($question->type === 'true_false') {
            return $studentAnswer === $question->correct_answer;
        }
        
        // For MCQ
        $studentAnswers = is_array($studentAnswer) ? $studentAnswer : [$studentAnswer];
        sort($correctOptions);
        sort($studentAnswers);
        
        return $correctOptions == $studentAnswers;
    }

    private function calculateGrade(float $percentage): string
    {
        if ($percentage >= 90) return 'A+';
        if ($percentage >= 80) return 'A';
        if ($percentage >= 70) return 'B+';
        if ($percentage >= 60) return 'B';
        if ($percentage >= 50) return 'C+';
        if ($percentage >= 40) return 'C';
        return 'F';
    }

    public function calculatePositions(Exam $exam): void
    {
        $results = Result::where('exam_id', $exam->id)
            ->whereNotNull('percentage')
            ->orderByDesc('percentage')
            ->orderBy('time_taken') // Faster time = better if same percentage
            ->get();
        
        $position = 1;
        $previousPercentage = null;
        $previousPosition = 1;
        
        foreach ($results as $result) {
            if ($previousPercentage !== null && $result->percentage == $previousPercentage) {
                $result->update(['position' => $previousPosition]);
            } else {
                $result->update(['position' => $position]);
                $previousPosition = $position;
            }
            
            $previousPercentage = $result->percentage;
            $position++;
        }
        
        // Calculate class positions
        $this->calculateClassPositions($exam);
    }

    private function calculateClassPositions(Exam $exam): void
    {
        $studentsByClass = User::whereHas('results', function ($query) use ($exam) {
                $query->where('exam_id', $exam->id);
            })
            ->with(['results' => function ($query) use ($exam) {
                $query->where('exam_id', $exam->id);
            }])
            ->get()
            ->groupBy('class_id');
        
        foreach ($studentsByClass as $classId => $students) {
            $sortedStudents = $students->sortByDesc(function ($student) {
                return $student->results->first()->percentage ?? 0;
            });
            
            $classPosition = 1;
            $previousPercentage = null;
            $previousClassPosition = 1;
            
            foreach ($sortedStudents as $student) {
                $result = $student->results->first();
                if ($result) {
                    if ($previousPercentage !== null && $result->percentage == $previousPercentage) {
                        $result->update(['class_position' => $previousClassPosition]);
                    } else {
                        $result->update(['class_position' => $classPosition]);
                        $previousClassPosition = $classPosition;
                    }
                    
                    $previousPercentage = $result->percentage;
                    $classPosition++;
                }
            }
        }
    }

    public function generatePerformanceAnalysis(Result $result): array
    {
        $analysis = [
            'strengths' => [],
            'weaknesses' => [],
            'recommendations' => [],
            'subject_analysis' => []
        ];
        
        foreach ($result->subjectResults as $subjectResult) {
            $subjectAnalysis = [
                'subject' => $subjectResult->subject->name,
                'percentage' => $subjectResult->percentage,
                'status' => $subjectResult->getPerformanceStatus(),
                'correct_ratio' => $subjectResult->total_questions > 0 ? 
                    round(($subjectResult->correct_answers / $subjectResult->total_questions) * 100, 2) : 0
            ];
            
            $analysis['subject_analysis'][] = $subjectAnalysis;
            
            if ($subjectResult->percentage >= 75) {
                $analysis['strengths'][] = $subjectResult->subject->name;
            } elseif ($subjectResult->percentage < 50) {
                $analysis['weaknesses'][] = $subjectResult->subject->name;
            }
        }
        
        // Generate recommendations based on weaknesses
        if (!empty($analysis['weaknesses'])) {
            $analysis['recommendations'] = [
                'Focus more on: ' . implode(', ', $analysis['weaknesses']),
                'Practice previous year questions',
                'Revise key concepts regularly'
            ];
        }
        
        return $analysis;
    }
}