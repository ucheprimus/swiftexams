<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\Subject;
use App\Models\Question;
use App\Models\QuestionOption;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ExamController extends Controller
{
    /**
     * Get all exams for the institution
     */
    public function index(Request $request)
    {
        try {
            $user = auth()->user();
            
            // FIXED: Use institution_id directly instead of relationship
            $institutionId = $user->institution_id;
            
            Log::info('ExamController::index called', [
                'user_id' => $user->id,
                'institution_id' => $institutionId,
                'is_published_param' => $request->get('is_published'),
                'all_params' => $request->all()
            ]);
            
            if (!$institutionId) {
                Log::error('No institution_id found for user', ['user_id' => $user->id]);
                return response()->json([
                    'success' => false,
                    'message' => 'No institution found for user'
                ], 404);
            }
            
            // Start with institution's exams
            $exams = Exam::where('institution_id', $institutionId)
                ->with(['subject', 'subjects', 'creator:id,name,email'])
                ->latest();

            // Apply filters
            if ($request->has('subject_id') && $request->subject_id) {
                $exams->where('subject_id', $request->subject_id);
                Log::info('Filtering by subject_id', ['subject_id' => $request->subject_id]);
            }

            if ($request->has('exam_type') && in_array($request->exam_type, ['objective', 'theory', 'mixed'])) {
                $exams->where('exam_type', $request->exam_type);
                Log::info('Filtering by exam_type', ['exam_type' => $request->exam_type]);
            }

            // FIXED: Support both 'is_published' and handle boolean conversion properly
            if ($request->filled('is_published')) {
                $isPublished = filter_var($request->is_published, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                
                // Handle string 'true'/'false'
                if ($request->is_published === 'true') {
                    $isPublished = true;
                } elseif ($request->is_published === 'false') {
                    $isPublished = false;
                }
                
                $exams->where('is_published', $isPublished);
                Log::info('Filtering by is_published', [
                    'raw_value' => $request->is_published,
                    'converted_value' => $isPublished
                ]);
            }

            if ($request->has('search') && $request->search) {
                $exams->search($request->search);
                Log::info('Searching', ['search' => $request->search]);
            }

            // Get results
            $results = $exams->get();
            
            Log::info('Exams query results', [
                'total_found' => $results->count(),
                'institution_id' => $institutionId,
                'sample_exam_ids' => $results->pluck('id')->take(5)->toArray()
            ]);

            // Pagination
            $perPage = $request->get('per_page', 10);
            $exams = $exams->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => $exams->items(),
                'meta' => [
                    'current_page' => $exams->currentPage(),
                    'last_page' => $exams->lastPage(),
                    'per_page' => $exams->perPage(),
                    'total' => $exams->total(),
                    'institution_id' => $institutionId // Add this for debugging
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Exam index error: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch exams',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create exam via file import
     */

    public function import(Request $request)
{
    $validator = Validator::make($request->all(), [
        'title' => 'required|string|max:255',
        'file' => 'required|file|mimes:docx,doc,txt|max:20480',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'errors' => $validator->errors()
        ], 422);
    }

    try {
        $user = auth()->user();

        if (!$user->hasAnyRole(['admin', 'examiner', 'super-admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to create exams. Required roles: admin, examiner, or super-admin'
            ], 403);
        }

        // FIXED: Use institution_id directly
        $institutionId = $user->institution_id;
        
        if (!$institutionId) {
            return response()->json([
                'success' => false,
                'message' => 'No institution found for user'
            ], 404);
        }

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $fileName = time() . '_' . preg_replace('/[^A-Za-z0-9\.\-]/', '', $originalName);
        $filePath = $file->storeAs('uploads/exams', $fileName, 'public');

        $exam = Exam::create([
            'institution_id' => $institutionId, // ADDED: institution_id
            'title' => $request->title,
            'description' => 'Imported from ' . $originalName,
            'subject_id' => null, // Will be updated in parseExamDocument
            'exam_type' => 'mixed',
            'duration' => 180,
            'total_marks' => 0,
            'passing_marks' => 0,
            'instructions' => 'Follow instructions in the question paper.',
            'is_published' => false,
            'is_multi_subject' => true,
            'scheduled_at' => now()->addDays(7),
            'created_by' => $user->id,
            'exam_file_path' => $filePath,
            'exam_file_name' => $fileName,
            'exam_file_type' => 'document',
            'parsing_status' => 'uploaded',
            'file_analysis' => json_encode([
                'original_name' => $originalName,
                'file_size' => $file->getSize(),
                'file_type' => $file->getClientOriginalExtension(),
                'uploaded_at' => now()->toDateTimeString(),
            ])
        ]);

        $this->parseExamDocument($exam);

        // Refresh to get updated subject_id
        $exam->refresh();

        return response()->json([
            'success' => true,
            'data' => [
                'exam_id' => $exam->id,
                'title' => $exam->title,
                'message' => 'Exam imported successfully. Processing questions...',
                'parsing_status' => $exam->parsing_status,
                'subject_id' => $exam->subject_id, // Add this for debugging
                'subjects_count' => $exam->subjects()->count() // Add this for debugging
            ]
        ], 201);
    } catch (\Exception $e) {
        Log::error('Exam import failed: ' . $e->getMessage());
        Log::error($e->getTraceAsString());

        return response()->json([
            'success' => false,
            'message' => 'Failed to import exam: ' . $e->getMessage()
        ], 500);
    }
}


    /**
     * Parse exam document
     */


    /**
 * Parse exam document
 */
private function parseExamDocument(Exam $exam)
{
    try {
        Log::info("=== START PARSING EXAM #{$exam->id} ===");
        $exam->update(['parsing_status' => 'parsing']);
        
        $filePath = storage_path('app/public/' . $exam->exam_file_path);

        if (!file_exists($filePath)) {
            throw new \Exception('Exam file not found at: ' . $filePath);
        }

        Log::info('File exists, size: ' . filesize($filePath) . ' bytes');
        
        $parser = new \App\Services\WindowsCompatibleDocxParser();
        
        try {
            $parsedData = $parser->parse($filePath);
            Log::info('Parser returned data:', [
                'subjects_count' => count($parsedData['subjects'] ?? []),
                'total_questions' => $parsedData['total_questions'] ?? 0
            ]);
        } catch (\Exception $parserError) {
            Log::error('Parser service failed: ' . $parserError->getMessage());
            throw new \Exception('Parser error: ' . $parserError->getMessage());
        }

        $totalMarks = 0;
        $totalQuestions = 0;

        if (empty($parsedData['subjects'])) {
            Log::warning('No subjects found in parsed data');
            throw new \Exception('No subjects found in the document');
        }

        $subjectIds = []; // Store created subject IDs
        
        // Create subjects and questions
        foreach ($parsedData['subjects'] as $subjectData) {
            Log::info("Processing subject: {$subjectData['name']} with " . count($subjectData['questions']) . " questions");
            
            // Generate proper subject code
            $subjectCode = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $subjectData['name']), 0, 3)) . '_' . time();
            
            $subject = Subject::firstOrCreate(
                [
                    'name' => $subjectData['name']
                ],
                [
                    'code' => $subjectCode,
                    'description' => 'Auto-created from exam import: ' . $exam->title,
                    'is_active' => true
                ]
            );
            
            $subjectIds[] = $subject->id; // Store subject ID
            
            Log::info("Subject created/found: {$subject->name} (ID: {$subject->id})");
            
            // Link subject to exam via pivot table
            $exam->subjects()->syncWithoutDetaching([
                $subject->id => [
                    'subject_order' => $subjectData['order'],
                    'marks_per_question' => 1,
                    'negative_marks' => 0
                ]
            ]);
            
            // Create questions for this subject
            foreach ($subjectData['questions'] as $questionData) {
                $questionMarks = $questionData['marks'] ?? 1;
                $totalMarks += $questionMarks;
                $totalQuestions++;
                
                $question = Question::create([
                    'exam_id' => $exam->id,
                    'subject_id' => $subject->id,
                    'question_text' => $questionData['text'] ?? 'No question text provided',
                    'question_type' => 'mcq',
                    'marks' => $questionMarks,
                    'order' => $questionData['order'] ?? 1,
                    'difficulty_level' => 'medium'
                ]);
                
                Log::info("Created question #{$question->id}: " . substr($questionData['text'] ?? '', 0, 50));
                
                // Create options
                if (!empty($questionData['options'])) {
                    foreach ($questionData['options'] as $index => $optionData) {
                        QuestionOption::create([
                            'question_id' => $question->id,
                            'option_text' => $optionData['text'] ?? 'No option text',
                            'is_correct' => $optionData['is_correct'] ?? false,
                            'option_letter' => $optionData['option_letter'] ?? chr(65 + $index),
                            'order' => $index
                        ]);
                    }
                    
                    Log::info("Created " . count($questionData['options']) . " options for question #{$question->id}");
                } else {
                    Log::warning("No options found for question #{$question->id}");
                    
                    // Create default options if none provided
                    $defaultOptions = [
                        ['text' => 'Option A', 'is_correct' => true, 'option_letter' => 'A'],
                        ['text' => 'Option B', 'is_correct' => false, 'option_letter' => 'B'],
                        ['text' => 'Option C', 'is_correct' => false, 'option_letter' => 'C'],
                        ['text' => 'Option D', 'is_correct' => false, 'option_letter' => 'D'],
                    ];
                    
                    foreach ($defaultOptions as $index => $optionData) {
                        QuestionOption::create([
                            'question_id' => $question->id,
                            'option_text' => $optionData['text'],
                            'is_correct' => $optionData['is_correct'],
                            'option_letter' => $optionData['option_letter'],
                            'order' => $index
                        ]);
                    }
                }
            }
        }

        // FIX: Set the first subject as primary subject_id
        $primarySubjectId = !empty($subjectIds) ? $subjectIds[0] : null;
        
        // Update exam with final stats
        $exam->update([
            'subject_id' => $primarySubjectId, // SET PRIMARY SUBJECT HERE
            'parsing_status' => 'parsed',
            'total_marks' => $totalMarks,
            'passing_marks' => round($totalMarks * 0.4),
            'duration' => $parsedData['duration'] ?? 180,
            'description' => "Imported exam with {$totalQuestions} questions across " . count($parsedData['subjects']) . " subject(s)"
        ]);

        Log::info("=== EXAM #{$exam->id} PARSED SUCCESSFULLY ===");
        Log::info("Total: {$totalQuestions} questions, {$totalMarks} marks, " . count($parsedData['subjects']) . " subjects");
        Log::info("Primary subject ID set to: {$primarySubjectId}");
        
    } catch (\Exception $e) {
        Log::error("=== EXAM PARSING FAILED FOR EXAM #{$exam->id} ===");
        Log::error('Error: ' . $e->getMessage());
        Log::error('Stack trace: ' . $e->getTraceAsString());
        
        $exam->update([
            'parsing_status' => 'failed',
            'parsing_error' => $e->getMessage()
        ]);
    }
}

    /**
     * Get exam details
     */
    public function show($id)
    {
        try {
            $exam = Exam::with(['subject', 'creator', 'subjects'])->findOrFail($id);

            $user = auth()->user();
            
            // Check institution access
            if ($exam->institution_id !== $user->institution_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authorized to view this exam'
                ], 403);
            }

            return response()->json([
                'success' => true,
                'data' => $exam
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Exam not found'
            ], 404);
        }
    }

    /**
     * Toggle publish status
     */
    public function togglePublish($id)
    {
        try {
            $exam = Exam::findOrFail($id);

            $user = auth()->user();
            
            // Check institution access
            if ($exam->institution_id !== $user->institution_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authorized to modify this exam'
                ], 403);
            }

            if (!$exam->is_published && $exam->parsing_status !== 'parsed') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot publish exam that is still being parsed. Current status: ' . $exam->parsing_status
                ], 400);
            }

            $exam->update([
                'is_published' => !$exam->is_published
            ]);

            return response()->json([
                'success' => true,
                'data' => $exam,
                'message' => 'Exam ' . ($exam->is_published ? 'published' : 'unpublished') . ' successfully'
            ]);
        } catch (\Exception $e) {
            Log::error('Exam publish toggle failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update exam status'
            ], 500);
        }
    }

    /**
     * Delete exam
     */
    public function destroy($id)
    {
        try {
            $exam = Exam::findOrFail($id);

            $user = auth()->user();
            
            // Check institution access
            if ($exam->institution_id !== $user->institution_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authorized to delete this exam'
                ], 403);
            }

            if ($exam->results()->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete exam that has results'
                ], 400);
            }

            $exam->delete();

            return response()->json([
                'success' => true,
                'message' => 'Exam deleted successfully'
            ]);
        } catch (\Exception $e) {
            Log::error('Exam deletion failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete exam'
            ], 500);
        }
    }

    /**
     * Get parsing status
     */
    public function getParsingStatus($id)
    {
        try {
            $exam = Exam::with(['subjects'])->findOrFail($id);

            $user = auth()->user();
            
            // Check institution access
            if ($exam->institution_id !== $user->institution_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not authorized to view this exam'
                ], 403);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'exam_id' => $exam->id,
                    'title' => $exam->title,
                    'parsing_status' => $exam->parsing_status,
                    'is_multi_subject' => $exam->is_multi_subject,
                    'subjects_count' => $exam->subjects()->count(),
                    'questions_count' => $exam->questions()->count(),
                    'total_marks' => $exam->total_marks,
                    'passing_marks' => $exam->passing_marks,
                    'error' => $exam->parsing_error,
                    'is_ready' => $exam->parsing_status === 'parsed',
                    'can_publish' => $exam->parsing_status === 'parsed' && !$exam->is_published
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Get parsing status failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get parsing status'
            ], 500);
        }
    }

    public function downloadTemplate()
    {
        try {
            $user = auth()->user();
            if (!$user) {
                return response()->json(['error' => 'Unauthenticated'], 401);
            }

            if (!$user->hasAnyRole(['admin', 'examiner', 'super-admin'])) {
                return response()->json(['error' => 'Unauthorized'], 403);
            }

            $templatePath = resource_path('templates/exam-template.docx');

            Log::info('=== TEMPLATE DOWNLOAD DEBUG ===');
            Log::info('Template path: ' . $templatePath);
            Log::info('File exists: ' . (file_exists($templatePath) ? 'YES' : 'NO'));
            Log::info('User: ' . $user->email);

            if (!file_exists($templatePath)) {
                Log::info('Template not found, creating directory...');

                $templateDir = dirname($templatePath);
                if (!is_dir($templateDir)) {
                    if (!mkdir($templateDir, 0755, true)) {
                        Log::error('Failed to create directory: ' . $templateDir);
                        return response()->json(['error' => 'Cannot create template directory'], 500);
                    }
                    Log::info('Created directory: ' . $templateDir);
                }

                Log::info('Attempting to create template...');
                if (!$this->createSimpleTemplate($templatePath)) {
                    Log::error('Failed to create template');
                    return response()->json(['error' => 'Template file not found and could not be created'], 404);
                }

                Log::info('Template created successfully');
            }

            if (!file_exists($templatePath)) {
                Log::error('Template still does not exist after creation attempt');
                return response()->json(['error' => 'Template file not found'], 404);
            }

            if (!is_readable($templatePath)) {
                Log::error('Template file exists but is not readable');
                return response()->json(['error' => 'Template file not readable'], 500);
            }

            Log::info('Sending file for download...');

            return response()->download(
                $templatePath,
                'exam-template.docx',
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'Content-Disposition' => 'attachment; filename="exam-template.docx"'
                ]
            );
        } catch (\Throwable $e) {
            Log::error('=== TEMPLATE DOWNLOAD ERROR ===');
            Log::error('Error: ' . $e->getMessage());
            Log::error('File: ' . $e->getFile());
            Log::error('Line: ' . $e->getLine());
            Log::error('Trace: ' . $e->getTraceAsString());

            return response()->json([
                'error' => 'Failed to download template',
                'message' => $e->getMessage(),
                'debug' => config('app.debug') ? [
                    'file' => $e->getFile(),
                    'line' => $e->getLine()
                ] : null
            ], 500);
        }
    }

    private function createSimpleTemplate($path)
    {
        try {
            if (class_exists('\PhpOffice\PhpWord\PhpWord')) {
                return $this->createDefaultTemplate();
            }

            $content = <<<EOT
EXAM TEMPLATE - INSTRUCTIONS

This template shows you how to format your exam questions for upload.

FORMATTING RULES:
1. Each subject should start with "SUBJECT: [Subject Name]"
2. Questions should be numbered: "Question 1:", "Question 2:", etc.
3. Options should be labeled: A), B), C), D)
4. Mark the correct answer with a checkmark: ✓
5. Leave a blank line between questions

EXAMPLE FOR SINGLE SUBJECT:

SUBJECT: MATHEMATICS

Question 1: What is 2 + 2?
A) 3
B) 4 ✓
C) 5
D) 6

Question 2: What is the square root of 9?
A) 2
B) 3 ✓
C) 4
D) 5
EOT;

            file_put_contents($path . '.txt', $content);

            Log::warning('Created text template instead of DOCX. Please install phpoffice/phpword for proper DOCX support.');
            Log::warning('Manually create a .docx template at: ' . $path);

            return false;

        } catch (\Exception $e) {
            Log::error('Failed to create simple template: ' . $e->getMessage());
            return false;
        }
    }

    private function createDefaultTemplate()
    {
        try {
            $templatePath = resource_path('templates/exam-template.docx');
            $templateDir = dirname($templatePath);

            if (!is_dir($templateDir)) {
                mkdir($templateDir, 0755, true);
                Log::info('Created template directory: ' . $templateDir);
            }

            if (!class_exists('\PhpOffice\PhpWord\PhpWord')) {
                Log::error('PHPWord library not available');
                return false;
            }

            $phpWord = new \PhpOffice\PhpWord\PhpWord();
            $section = $phpWord->addSection();

            $section->addText('EXAM TEMPLATE', ['bold' => true, 'size' => 16]);
            $section->addTextBreak(2);

            $section->addText('INSTRUCTIONS:', ['bold' => true]);
            $section->addText('1. Use this template to create your exam');
            $section->addText('2. Each subject should start with "SUBJECT: [Subject Name]"');
            $section->addText('3. Questions should be numbered (1., 2., etc.)');
            $section->addText('4. Options should be labeled A), B), C), D)');
            $section->addText('5. Mark correct answers with ✓ symbol');
            $section->addTextBreak(2);

            $section->addText('EXAMPLE:', ['bold' => true]);
            $section->addTextBreak(1);
            $section->addText('SUBJECT: MATHEMATICS', ['bold' => true]);
            $section->addTextBreak(1);
            $section->addText('Question 1: What is 2 + 2?');
            $section->addText('A) 3');
            $section->addText('B) 4 ✓');
            $section->addText('C) 5');
            $section->addText('D) 6');

            $objWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
            $objWriter->save($templatePath);

            Log::info('Default exam template created successfully at: ' . $templatePath);
            return true;
        } catch (\Exception $e) {
            Log::error('Failed to create template: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            return false;
        }
    }

    public function getStats()
    {
        try {
            $user = auth()->user();

            if (!$user->hasAnyRole(['admin', 'examiner', 'super-admin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to view statistics'
                ], 403);
            }

            // FIXED: Use institution_id directly
            $institutionId = $user->institution_id;
            
            if (!$institutionId) {
                return response()->json([
                    'success' => false,
                    'message' => 'No institution found for user'
                ], 404);
            }

            $totalExams = Exam::where('institution_id', $institutionId)->count();
            $publishedExams = Exam::where('institution_id', $institutionId)
                ->where('is_published', true)
                ->count();
            $recentExams = Exam::where('institution_id', $institutionId)
                ->where('created_at', '>=', now()->subDays(30))
                ->count();

            return response()->json([
                'success' => true,
                'data' => [
                    'total_exams' => $totalExams,
                    'published_exams' => $publishedExams,
                    'recent_exams' => $recentExams
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Fetch exam stats failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch exam statistics'
            ], 500);
        }
    }
}