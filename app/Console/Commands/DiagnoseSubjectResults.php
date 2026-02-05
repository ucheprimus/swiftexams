<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Result;
use App\Models\SubjectResult;
use App\Models\ExamAttempt;
use App\Models\Exam;
use Illuminate\Support\Facades\Schema;

class DiagnoseSubjectResults extends Command
{
    protected $signature = 'diagnose:subject-results';
    protected $description = 'Diagnose subject results setup';

    public function handle()
    {
        $this->info('=== SUBJECT RESULTS DIAGNOSTIC ===');
        $this->newLine();

        // 1. Check if table exists
        $this->info('1. Checking subject_results table...');
        if (!Schema::hasTable('subject_results')) {
            $this->error('   ❌ subject_results table does NOT exist!');
            return 1;
        }
        $this->info('   ✅ subject_results table exists');

        // 2. Check if result_id column exists
        $this->info('2. Checking result_id column...');
        if (!Schema::hasColumn('subject_results', 'result_id')) {
            $this->error('   ❌ result_id column does NOT exist!');
            return 1;
        }
        $this->info('   ✅ result_id column exists');

        // 3. Count results
        $this->newLine();
        $totalResults = Result::count();
        $this->info("3. Total Results: {$totalResults}");

        // 4. Count subject results
        $totalSubjectResults = SubjectResult::count();
        $this->info("4. Total Subject Results: {$totalSubjectResults}");

        // 5. Results without subject breakdown
        $resultsWithoutSubjects = Result::whereDoesntHave('subjectResults')->count();
        $this->newLine();
        if ($resultsWithoutSubjects > 0) {
            $this->warn("   ⚠️  {$resultsWithoutSubjects} results don't have subject breakdown");
            $this->info("   💡 Run: php artisan backfill:subject-results");
        } else {
            $this->info("   ✅ All results have subject breakdown");
        }

        // 6. Check recent results
        $this->newLine();
        $this->info('5. Recent Results (last 3):');
        $recentResults = Result::with('subjectResults')
            ->orderBy('created_at', 'desc')
            ->limit(3)
            ->get();

        foreach ($recentResults as $result) {
            $subjectCount = $result->subjectResults->count();
            $status = $subjectCount > 0 ? '✅' : '❌';
            $this->info("   {$status} Result #{$result->id} - {$subjectCount} subjects");
        }

        // 7. Check exam questions have subjects
        $this->newLine();
        $this->info('6. Checking if exam questions have subjects...');
        $examsWithoutSubjects = Exam::whereHas('questions', function($q) {
            $q->whereNull('subject_id');
        })->count();

        if ($examsWithoutSubjects > 0) {
            $this->warn("   ⚠️  {$examsWithoutSubjects} exams have questions without subjects");
            $this->info("   💡 This might cause issues with subject breakdown");
        } else {
            $this->info("   ✅ All questions have subjects assigned");
        }

        $this->newLine();
        $this->info('=== DIAGNOSTIC COMPLETE ===');

        return 0;
    }
}