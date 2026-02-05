<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Result;
use App\Models\SubjectResult;
use App\Models\ExamAttempt;
use App\Models\Exam;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackfillSubjectResults extends Command
{
    protected $signature = 'backfill:subject-results';
    protected $description = 'Backfill subject results for existing exam results';

    public function handle()
    {
        $this->info('Starting to backfill subject results...');

        // Get all results that don't have subject results
        $results = Result::whereDoesntHave('subjectResults')->get();

        if ($results->isEmpty()) {
            $this->info('✅ No results need backfilling. All results have subject breakdowns.');
            return 0;
        }

        $this->info("Found {$results->count()} results without subject breakdown.");

        $bar = $this->output->createProgressBar($results->count());
        $bar->start();

        $successCount = 0;
        $errorCount = 0;

        foreach ($results as $result) {
            try {
                DB::beginTransaction();

                // Get the attempt
                $attempt = ExamAttempt::find($result->attempt_id);
                if (!$attempt) {
                    $this->warn("\n⚠️  No attempt found for result #{$result->id}");
                    $errorCount++;
                    $bar->advance();
                    continue;
                }

                // Load exam with questions
                $exam = Exam::with(['questions.subject', 'questions.options'])->find($result->exam_id);
                if (!$exam) {
                    $this->warn("\n⚠️  No exam found for result #{$result->id}");
                    $errorCount++;
                    $bar->advance();
                    continue;
                }

                // Calculate subject scores
                $subjectScores = $this->calculateSubjectScores($attempt, $exam);

                if (empty($subjectScores)) {
                    $this->warn("\n⚠️  No subjects found for result #{$result->id}");
                    $errorCount++;
                    $bar->advance();
                    continue;
                }

                // Create subject results
                foreach ($subjectScores as $subjectScore) {
                    SubjectResult::create([
                        'result_id' => $result->id,
                        'subject_id' => $subjectScore['subject_id'],
                        'total_marks' => $subjectScore['total_marks'],
                        'obtained_marks' => $subjectScore['obtained_marks'],
                        'percentage' => $subjectScore['percentage'],
                        'correct_answers' => $subjectScore['correct_answers'],
                        'total_questions' => $subjectScore['total_questions'],
                        'breakdown' => $subjectScore['breakdown'] ?? null,
                    ]);
                }

                DB::commit();
                $successCount++;

            } catch (\Exception $e) {
                DB::rollBack();
                $this->error("\n❌ Error processing result #{$result->id}: " . $e->getMessage());
                $errorCount++;
            }

            $bar->advance();
        }

        $bar->finish();

        $this->newLine(2);
        $this->info("✅ Backfill complete!");
        $this->info("Success: {$successCount}");
        $this->info("Errors: {$errorCount}");

        return 0;
    }

    private function calculateSubjectScores(ExamAttempt $attempt, Exam $exam)
    {
        $answers = $attempt->answers ?? [];
        $subjectScores = [];

        // Get all questions grouped by subject
        $questions = $exam->questions;
        $questionsBySubject = $questions->groupBy('subject_id');

        foreach ($questionsBySubject as $subjectId => $subjectQuestions) {
            if (!$subjectId) {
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
                    'marks' => $question->marks,
                    'answered' => false,
                    'correct' => false,
                    'marks_obtained' => 0
                ];

                if (isset($answers[$questionId])) {
                    $answerData = $answers[$questionId];

                    // Check MCQ/True-False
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
                    } 
                    // Check Theory
                    elseif (isset($answerData['answer_text']) && trim($answerData['answer_text']) !== '') {
                        $questionBreakdown['answered'] = true;
                    }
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
        }

        return $subjectScores;
    }
}