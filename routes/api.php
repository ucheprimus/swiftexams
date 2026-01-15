<?php

use App\Http\Controllers\Api\CandidateController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Institution\ExamAssignmentController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SuperAdmin\InstitutionController;
use App\Http\Controllers\SuperAdmin\LicenseController;
use App\Http\Controllers\Institution\DashboardController;
use App\Http\Controllers\Institution\LicenseController as InstitutionLicenseController;

// Test route
Route::get('/test', function () {
    return response()->json([
        'message' => 'API is working',
        'timestamp' => now()->toDateTimeString(),
        'csrf_token' => csrf_token()
    ]);
});

// Public routes
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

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
        Route::get('/import/template', [CandidateController::class, 'downloadTemplate']);
        Route::post('/import', [CandidateController::class, 'import']);
        Route::put('/{candidate}', [CandidateController::class, 'update']);
        Route::delete('/{candidate}', [CandidateController::class, 'destroy']);
    });
    
    // Super Admin routes
    Route::prefix('super-admin')->middleware(['check.superadmin'])->group(function () {
        // Institutions
        Route::apiResource('institutions', InstitutionController::class);
        Route::get('institutions/{institution}/statistics', [InstitutionController::class, 'statistics']);
        
        // License management
        Route::prefix('licenses')->group(function () {
            Route::post('/generate', [LicenseController::class, 'generatePins']);
            Route::get('/', [LicenseController::class, 'index']);
            Route::get('/statistics', [LicenseController::class, 'statistics']);
            Route::post('/{id}/revoke', [LicenseController::class, 'revoke']);
            Route::get('/export', [LicenseController::class, 'export']);
        });
    });
    
    // Institution routes
    Route::prefix('institution')->middleware(['institution.aware'])->group(function () {
        // Dashboard
        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::post('/activate-license', [DashboardController::class, 'activateLicense']);
        // Add to institution routes
Route::get('/license/pricing-plans', [InstitutionLicenseController::class, 'pricingPlans']);
Route::post('/purchase-request', [InstitutionLicenseController::class, 'purchaseRequest']);
        // License routes for institution
        Route::get('/stats', [LicenseController::class, 'stats']);
        Route::post('/validate', [LicenseController::class, 'validateRequirement']);
        Route::post('/consume', [LicenseController::class, 'consumePoints']);
        Route::get('/history', [LicenseController::class, 'history']);
        Route::get('/pins', [LicenseController::class, 'pins']);
        
        // FIXED: Candidates routes for institution (moved before subjects)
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
            
            // Create new assignment
            Route::post('/', [ExamAssignmentController::class, 'store']);
            
            // REMOVED: Duplicate classes route (now in candidates prefix above)
            // Route::get('/classes', [ExamAssignmentController::class, 'getClasses']);
            
            // Specific assignment routes
            Route::prefix('{assignment}')->group(function () {
                // Show assignment details
                Route::get('/', [ExamAssignmentController::class, 'show']);
                
                // Update assignment
                Route::put('/', [ExamAssignmentController::class, 'update']);
                
                // Delete assignment
                Route::delete('/', [ExamAssignmentController::class, 'destroy']);
                
                // Publish assignment (consumes license pins)
                Route::post('/publish', [ExamAssignmentController::class, 'publish']);
                
                // Check license status
                Route::get('/license-status', [ExamAssignmentController::class, 'checkLicenseStatus']);
                
                // Get attempts for this assignment
                Route::get('/attempts', [ExamAssignmentController::class, 'getAttempts']);
            });
            
            // Get candidates by class
            Route::get('/classes/{className}/candidates', [ExamAssignmentController::class, 'getCandidatesByClass']);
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

    // Global Exam routes
    Route::prefix('exams')->group(function () {
        // Specific routes FIRST (these must come before /{id} routes)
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
});