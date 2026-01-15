<?php

namespace App\Services;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class ExamTemplateService
{
    /**
     * Download exam template DOCX file
     */
    public function downloadTemplate(): Response
    {
        try {
            // Path to your pre-made template
            $templatePath = resource_path('templates/exam-template.docx');
            
            Log::info('Attempting to download exam template from: ' . $templatePath);
            
            // Check if template exists
            if (!file_exists($templatePath)) {
                Log::error('Exam template not found at: ' . $templatePath);
                throw new \Exception('Template file not found. Please contact support.');
            }
            
            // Check if file is readable
            if (!is_readable($templatePath)) {
                Log::error('Exam template is not readable: ' . $templatePath);
                throw new \Exception('Template file cannot be read. Please check file permissions.');
            }
            
            // Get file size
            $fileSize = filesize($templatePath);
            
            Log::info('Template file found, size: ' . $fileSize . ' bytes');
            
            // Return the file with proper headers
            return response()->download(
                $templatePath, 
                'exam-template.docx',
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'Content-Length' => $fileSize,
                    'Content-Disposition' => 'attachment; filename="exam-template.docx"',
                    'Cache-Control' => 'no-cache, no-store, must-revalidate',
                    'Pragma' => 'no-cache',
                    'Expires' => '0',
                ]
            );
            
        } catch (\Exception $e) {
            Log::error('Failed to download exam template: ' . $e->getMessage());
            
            // Fallback to text instructions
            return $this->createFallbackInstructions($e->getMessage());
        }
    }
    
    /**
     * Create fallback instructions if template fails
     */
    private function createFallbackInstructions(string $errorMessage = ''): Response
    {
        $content = "EXAM QUESTION PAPER TEMPLATE\n";
        $content .= "===============================\n\n";
        
        if ($errorMessage) {
            $content .= "NOTE: Could not load template file. " . $errorMessage . "\n\n";
        }
        
        $content .= "INSTRUCTIONS:\n";
        $content .= "1. Open Microsoft Word\n";
        $content .= "2. Create a new document with the following structure:\n";
        $content .= "3. Save as .docx file\n\n";
        
        $content .= "REQUIRED FORMAT:\n";
        $content .= "----------------\n";
        $content .= "SUBJECT: [Your Subject Name Here]\n\n";
        
        $content .= "1. Sample Multiple Choice Question:\n";
        $content .= "   Question text here?\n";
        $content .= "   A) Option 1\n";
        $content .= "   B) Option 2 ✓ (Mark correct answer with ✓)\n";
        $content .= "   C) Option 3\n";
        $content .= "   D) Option 4\n\n";
        
        $content .= "2. Sample Theory Question:\n";
        $content .= "   [Leave space for answer]\n\n";
        
        $content .= "3. Sample Question with Diagram:\n";
        $content .= "   [Insert diagram/image here]\n\n";
        
        $content .= "FORMATTING RULES:\n";
        $content .= "• Each subject must start with \"SUBJECT: [Name]\"\n";
        $content .= "• Mark correct answers with \"✓\" symbol\n";
        $content .= "• For diagrams, insert images in Word\n";
        $content .= "• Save file as .docx format\n";
        $content .= "• Maximum file size: 10MB\n\n";
        
        $content .= "TIPS:\n";
        $content .= "• Use Arial or Times New Roman font\n";
        $content .= "• Font size: 11-12 for questions\n";
        $content .= "• Use clear section headings\n";
        $content .= "• Number all questions\n\n";
        
        $content .= "Need help? Contact support@example.com";
        
        $fileName = 'exam-format-instructions-' . time() . '.txt';
        $filePath = storage_path('app/templates/' . $fileName);
        
        // Ensure directory exists
        if (!file_exists(dirname($filePath))) {
            mkdir(dirname($filePath), 0755, true);
        }
        
        file_put_contents($filePath, $content);
        
        return response()->download($filePath, 'exam-format-instructions.txt', [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="exam-format-instructions.txt"',
        ])->deleteFileAfterSend(true);
    }
    
    /**
     * Get template information (for debugging)
     */
    public function getTemplateInfo(): array
    {
        $templatePath = resource_path('templates/exam-template.docx');
        
        $info = [
            'path' => $templatePath,
            'exists' => file_exists($templatePath),
            'readable' => is_readable($templatePath),
            'writable' => is_writable(dirname($templatePath)),
        ];
        
        if (file_exists($templatePath)) {
            $info['size'] = filesize($templatePath);
            $info['modified'] = date('Y-m-d H:i:s', filemtime($templatePath));
            $info['type'] = mime_content_type($templatePath);
        }
        
        return $info;
    }
}