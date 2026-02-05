<?php

use App\Http\Controllers\Api\CandidateController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Institution\ExamAssignmentController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SuperAdmin\InstitutionController;
use App\Http\Controllers\SuperAdmin\LicenseController as SuperAdminLicenseController;
use App\Http\Controllers\Institution\DashboardController;
use App\Http\Controllers\Institution\LicenseController as InstitutionLicenseController;
use App\Http\Controllers\TakeExamController;
use App\Http\Controllers\Api\ResultController;

// Test route
Route::get('/test', function () {
    return response()->json([
        'message' => 'API is working',
        'timestamp' => now()->toDateTimeString(),
        'csrf_token' => csrf_token()
    ]);
});

// Public routes
Route::post('/take-exam/test-submit', [TakeExamController::class, 'testSubmit']);
Route::post('/take-exam/debug', [TakeExamController::class, 'debugExamAssignment']);
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Exam taking routes (public - no auth required, uses session_id)
Route::prefix('take-exam')->group(function () {
    // Step 1: Verify password and get session
    Route::post('/verify', [TakeExamController::class, 'verifyPassword']);

    // Step 2: Start exam (creates/resumes attempt)
    Route::post('/start', [TakeExamController::class, 'startExam']);

    // Step 3: Get questions for the exam
    Route::post('/questions', [TakeExamController::class, 'getQuestions']);

    // Step 4: Save individual answer
    Route::post('/save-answer', [TakeExamController::class, 'saveAnswer']);

    // Step 5: Submit exam
    Route::post('/submit', [TakeExamController::class, 'submitExam']);

    // Timer management routes
    Route::prefix('timer')->group(function () {
        // Get current timer status
        Route::post('/status', [TakeExamController::class, 'getTimerStatus']);

        // Record activity heartbeat (every 30 seconds)
        Route::post('/heartbeat', [TakeExamController::class, 'recordHeartbeat']);

        // Pause timer (on logout/tab close)
        Route::post('/pause', [TakeExamController::class, 'pauseTimer']);

        // Resume timer (on login/tab open)
        Route::post('/resume', [TakeExamController::class, 'resumeTimer']);
    });

    // Legacy time check endpoint (for backward compatibility)
    Route::post('/check-time', [TakeExamController::class, 'checkTime']);
});


// Protected routes (require authentication)
Route::middleware(['auth:sanctum'])->group(function () {
    // Auth routes
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Candidate routes
    Route::prefix('candidates')->group(function () {
        Route::get('/', [CandidateController::class, 'index']);
        Route::post('/', [CandidateController::class, 'store']);
        Route::get('/statistics', [CandidateController::class, 'statistics']);
        Route::get('/import/template', [CandidateController::class, 'downloadTemplate'])
            ->withoutMiddleware(['throttle:api']);
        Route::post('/import', [CandidateController::class, 'import']);
        Route::put('/{candidate}', [CandidateController::class, 'update']);
        Route::delete('/{candidate}', [CandidateController::class, 'destroy']);
    });

    // Super Admin routes
    Route::prefix('super-admin')->middleware(['check.superadmin'])->group(function () {
        // Institutions
        Route::apiResource('institutions', InstitutionController::class);
        Route::get('institutions/{institution}/statistics', [InstitutionController::class, 'statistics']);

        // License management - USING SuperAdminLicenseController
        Route::prefix('licenses')->group(function () {
            Route::post('/generate', [SuperAdminLicenseController::class, 'generatePins']);
            Route::get('/', [SuperAdminLicenseController::class, 'index']);
            Route::get('/statistics', [SuperAdminLicenseController::class, 'statistics']);
            Route::post('/{id}/revoke', [SuperAdminLicenseController::class, 'revoke']);
            Route::get('/export', [SuperAdminLicenseController::class, 'export']);
        });
    });

    // Institution routes
    Route::prefix('institution')->middleware(['institution.aware'])->group(function () {
        // Dashboard
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::post('/activate-license', [DashboardController::class, 'activateLicense']);


        Route::get('/classes', [\App\Http\Controllers\Api\ClassesController::class, 'index']);

// Also add a route for getting students by class (optional, but useful):
Route::get('/classes/{className}/students', [\App\Http\Controllers\Api\ClassesController::class, 'getStudentsByClass']);

        // License routes for institution - USING InstitutionLicenseController
        Route::prefix('license')->group(function () {
            Route::get('/stats', [InstitutionLicenseController::class, 'stats']);
            Route::get('/history', [InstitutionLicenseController::class, 'history']);
            Route::get('/pins', [InstitutionLicenseController::class, 'pins']);
            Route::post('/validate-requirement', [InstitutionLicenseController::class, 'validateRequirement']);
            Route::post('/consume-points', [InstitutionLicenseController::class, 'consumePoints']);
            Route::get('/pricing-plans', [InstitutionLicenseController::class, 'pricingPlans']);
            Route::post('/purchase-request', [InstitutionLicenseController::class, 'purchaseRequest']);
        });

        // Candidates routes for institution
        Route::prefix('candidates')->group(function () {
            Route::get('/classes', [CandidateController::class, 'getClasses']);
        });

        // Subject routes for institution
        Route::prefix('subjects')->group(function () {
            Route::get('/', [SubjectController::class, 'index']);
            Route::post('/', [SubjectController::class, 'store']);
            Route::get('/active', [SubjectController::class, 'activeSubjects']);
            Route::get('/{id}', [SubjectController::class, 'show']);
            Route::put('/{id}', [SubjectController::class, 'update']);
            Route::delete('/{id}', [SubjectController::class, 'destroy']);
            Route::patch('/{id}/toggle', [SubjectController::class, 'toggleStatus']);
        });

        // Exam routes for institution
        Route::prefix('exams')->group(function () {
            // Specific routes FIRST
            Route::get('/stats/overview', [ExamController::class, 'getStats']);
            Route::get('/template', [ExamController::class, 'downloadTemplate']);
            Route::post('/import', [ExamController::class, 'import']);

            // List exams
            Route::get('/', [ExamController::class, 'index']);
            Route::post('/', [ExamController::class, 'store']);

            // Dynamic routes LAST
            Route::prefix('{id}')->group(function () {
                Route::get('/', [ExamController::class, 'show']);
                Route::put('/', [ExamController::class, 'update']);
                Route::delete('/', [ExamController::class, 'destroy']);
                Route::patch('/publish', [ExamController::class, 'togglePublish']);
                Route::get('/parsing-status', [ExamController::class, 'getParsingStatus']);
            });
        });

        // Exam Assignment routes
        Route::prefix('exam-assignments')->group(function () {
            // List all assignments
            Route::get('/', [ExamAssignmentController::class, 'index']);
            Route::post('/{assignment}/fix-subjects', [ExamAssignmentController::class, 'fixAssignmentSubjects']);

            // Create new assignment
            Route::post('/', [ExamAssignmentController::class, 'store']);

            // Specific assignment routes
            Route::prefix('{assignment}')->group(function () {
                Route::get('/', [ExamAssignmentController::class, 'show']);
                Route::put('/', [ExamAssignmentController::class, 'update']);
                Route::delete('/', [ExamAssignmentController::class, 'destroy']);
                Route::post('/publish', [ExamAssignmentController::class, 'publish']);
                Route::get('/license-status', [ExamAssignmentController::class, 'checkLicenseStatus']);
                Route::get('/attempts', [ExamAssignmentController::class, 'getAttempts']);
            });

            // Get candidates by class
            Route::get('/classes/{className}/candidates', [ExamAssignmentController::class, 'getCandidatesByClass']);
        });


        // Results routes for institution
        // NOTE: /export MUST come before /{result} — Laravel matches
        // top-to-bottom and /{result} would swallow "export" as an ID.
        Route::prefix('results')->group(function () {
            Route::get('/', [ResultController::class, 'index']);
            Route::get('/export', [ResultController::class, 'export']);                  // ← BEFORE {result}
            Route::post('/exam/{exam}/publish-all', [ResultController::class, 'publishExamResults']);
            Route::get('/{result}', [ResultController::class, 'show']);                  // ← AFTER /export
            Route::post('/{result}/publish', [ResultController::class, 'publish']);
            Route::get('/{result}/download', [ResultController::class, 'downloadIndividual']);
            Route::post('/{result}/recalculate', [ResultController::class, 'recalculate']);
        });
        
        // Student routes for candidates taking exams
        Route::prefix('student')->group(function () {
            Route::get('/available-exams', [ExamAssignmentController::class, 'getAvailableExams']);
            Route::get('/exams/{examId}/check-access', [ExamAssignmentController::class, 'checkExamAccess']);
        });
    });

    // Global Subject routes (for super admin or other roles)
    Route::prefix('subjects')->group(function () {
        Route::get('/', [SubjectController::class, 'index']);
        Route::get('/active', [SubjectController::class, 'activeSubjects']);
        Route::post('/', [SubjectController::class, 'store']);
        Route::get('/{id}', [SubjectController::class, 'show']);
        Route::put('/{id}', [SubjectController::class, 'update']);
        Route::delete('/{id}', [SubjectController::class, 'destroy']);
        Route::patch('/{id}/toggle', [SubjectController::class, 'toggleStatus']);
    });
});