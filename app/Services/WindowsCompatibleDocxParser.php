<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class WindowsCompatibleDocxParser
{
    public function parse($filePath)
    {
        Log::info('WindowsCompatibleDocxParser: Starting to parse file: ' . $filePath);
        
        try {
            // Check if file exists
            if (!file_exists($filePath)) {
                throw new \Exception('File not found: ' . $filePath);
            }
            
            $fileSize = filesize($filePath);
            Log::info("File size: $fileSize bytes");
            
            // Get file extension
            $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            Log::info("File extension: $extension");
            
            // Extract text based on file type
            if ($extension === 'docx') {
                $text = $this->extractFromDocxWindows($filePath);
            } elseif ($extension === 'doc') {
                $text = $this->extractFromDoc($filePath);
            } elseif ($extension === 'txt') {
                $text = file_get_contents($filePath);
            } else {
                throw new \Exception('Unsupported file format: ' . $extension);
            }
            
            if (empty(trim($text))) {
                throw new \Exception('The document appears to be empty or could not be read.');
            }
            
            Log::info('Extracted text length: ' . strlen($text) . ' characters');
            Log::debug('First 500 chars: ' . substr($text, 0, 500));
            
            // Parse the extracted text
            return $this->parseText($text);
            
        } catch (\Exception $e) {
            Log::error('WindowsCompatibleDocxParser error: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            throw $e;
        }
    }
    
    /**
     * Extract text from DOCX file - Windows compatible
     */
    private function extractFromDocxWindows($filePath)
    {
        Log::info('Attempting DOCX extraction on Windows...');
        
        // Method 1: Try PHP's ZipArchive (most reliable on Windows)
        if (class_exists('ZipArchive')) {
            Log::info('Trying ZipArchive class method...');
            $text = $this->extractUsingZipArchive($filePath);
            if (!empty($text)) {
                Log::info('Successfully extracted using ZipArchive');
                return $text;
            }
        } else {
            Log::warning('ZipArchive class not available');
        }
        
        // Method 2: Try Windows-specific unzip (if 7-Zip or WinRAR is installed)
        Log::info('Trying Windows unzip command...');
        $text = $this->extractUsingWindowsUnzip($filePath);
        if (!empty($text)) {
            Log::info('Successfully extracted using Windows unzip');
            return $text;
        }
        
        // Method 3: Try reading raw binary as last resort
        Log::info('Trying binary parsing method...');
        $text = $this->extractFromBinary($filePath);
        if (!empty($text)) {
            Log::info('Successfully extracted using binary parsing');
            return $text;
        }
        
        throw new \Exception('Failed to extract text from DOCX file. Please save as .txt file instead.');
    }
    
    /**
     * Extract using PHP's ZipArchive class - IMPROVED WITH LINE BREAKS
     */
    private function extractUsingZipArchive($filePath)
    {
        try {
            $zip = new \ZipArchive();
            $result = $zip->open($filePath);
            
            if ($result !== true) {
                Log::error("ZipArchive open failed with error code: $result");
                return '';
            }
            
            Log::info('ZipArchive opened successfully, looking for word/document.xml...');
            
            // Try to read document.xml
            $xml = $zip->getFromName('word/document.xml');
            
            if ($xml === false) {
                Log::error('Could not read word/document.xml from archive');
                $zip->close();
                return '';
            }
            
            $zip->close();
            
            Log::info('Successfully read word/document.xml, length: ' . strlen($xml));
            
            return $this->extractTextFromXmlImproved($xml);
            
        } catch (\Exception $e) {
            Log::error('ZipArchive method failed: ' . $e->getMessage());
            return '';
        }
    }
    
    /**
     * Extract using Windows unzip commands (7-Zip or WinRAR) - IMPROVED
     */
    private function extractUsingWindowsUnzip($filePath)
    {
        try {
            // Create a temporary directory
            $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'docx_parse_' . uniqid();
            
            if (!mkdir($tempDir, 0755, true)) {
                Log::error('Failed to create temp directory: ' . $tempDir);
                return '';
            }
            
            Log::info('Created temp directory: ' . $tempDir);
            
            // Try 7-Zip first (more common on Windows)
            $sevenZipPaths = [
                'C:\\Program Files\\7-Zip\\7z.exe',
                'C:\\Program Files (x86)\\7-Zip\\7z.exe',
                '7z' // If in PATH
            ];
            
            foreach ($sevenZipPaths as $sevenZip) {
                if (file_exists($sevenZip) || $sevenZip === '7z') {
                    $command = "\"$sevenZip\" x " . escapeshellarg($filePath) . " -o" . escapeshellarg($tempDir) . " -y 2>&1";
                    Log::info('Trying command: ' . $command);
                    
                    $output = shell_exec($command);
                    Log::info('Command output: ' . substr($output ?? '', 0, 200));
                    
                    $xmlPath = $tempDir . DIRECTORY_SEPARATOR . 'word' . DIRECTORY_SEPARATOR . 'document.xml';
                    
                    if (file_exists($xmlPath)) {
                        Log::info('Found document.xml at: ' . $xmlPath);
                        $xmlContent = file_get_contents($xmlPath);
                        $text = $this->extractTextFromXmlImproved($xmlContent);
                        
                        // Clean up
                        $this->deleteDirectory($tempDir);
                        
                        return $text;
                    }
                }
            }
            
            // Clean up if failed
            $this->deleteDirectory($tempDir);
            
        } catch (\Exception $e) {
            Log::error('Windows unzip method failed: ' . $e->getMessage());
        }
        
        return '';
    }
    
    /**
     * Extract by reading raw binary data (most aggressive fallback)
     */
    private function extractFromBinary($filePath)
    {
        try {
            Log::info('Reading file as binary...');
            $content = file_get_contents($filePath);
            $contentLength = strlen($content);
            Log::info("Binary content length: $contentLength bytes");
            
            // Try to extract and parse XML from binary
            $xmlStart = strpos($content, '<?xml');
            if ($xmlStart !== false) {
                Log::info('Found XML start at position: ' . $xmlStart);
                $xmlEnd = strpos($content, '</w:document>', $xmlStart);
                if ($xmlEnd !== false) {
                    Log::info('Found XML end at position: ' . $xmlEnd);
                    $xmlContent = substr($content, $xmlStart, $xmlEnd - $xmlStart + 13);
                    Log::info('Extracted XML length: ' . strlen($xmlContent));
                    return $this->extractTextFromXmlImproved($xmlContent);
                }
            }
            
        } catch (\Exception $e) {
            Log::error('Binary parsing method failed: ' . $e->getMessage());
        }
        
        return '';
    }
    
    /**
     * Extract text from .doc files (older Word format)
     */
    private function extractFromDoc($filePath)
    {
        try {
            // Fallback: Try reading as binary and extract readable text
            $content = file_get_contents($filePath);
            
            // Remove null bytes and control characters
            $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x80-\x9F]/u', '', $content);
            
            // Extract only readable ASCII/UTF-8 text
            $text = preg_replace('/[^\x20-\x7E\n\r\t\xA0-\xFF]/u', ' ', $text);
            
            return $text;
            
        } catch (\Exception $e) {
            Log::warning('DOC parsing failed: ' . $e->getMessage());
            throw new \Exception('Failed to parse .doc file. Please save as .docx or .txt format.');
        }
    }
    
    /**
     * IMPROVED: Extract text from Word XML with proper line breaks
     */
    private function extractTextFromXmlImproved($xmlContent)
    {
        $text = '';
        
        try {
            Log::info('Parsing XML content with improved method, length: ' . strlen($xmlContent));
            
            // Load XML properly using DOMDocument for better parsing
            $dom = new \DOMDocument();
            
            // Suppress warnings for malformed XML
            libxml_use_internal_errors(true);
            $dom->loadXML($xmlContent);
            libxml_clear_errors();
            
            // Get all paragraph elements (w:p)
            $paragraphs = $dom->getElementsByTagNameNS('*', 'p');
            
            if ($paragraphs->length === 0) {
                // Fallback to searching without namespace
                $paragraphs = $dom->getElementsByTagName('p');
            }
            
            Log::info('Found ' . $paragraphs->length . ' paragraphs');
            
            $textLines = [];
            
            foreach ($paragraphs as $paragraph) {
                $paragraphText = '';
                
                // Get all text elements (w:t) within this paragraph
                $textNodes = $paragraph->getElementsByTagNameNS('*', 't');
                
                if ($textNodes->length === 0) {
                    $textNodes = $paragraph->getElementsByTagName('t');
                }
                
                foreach ($textNodes as $textNode) {
                    $paragraphText .= $textNode->textContent;
                }
                
                $paragraphText = trim($paragraphText);
                
                // Only add non-empty paragraphs
                if (!empty($paragraphText)) {
                    $textLines[] = $paragraphText;
                }
            }
            
            // Join paragraphs with newlines
            $text = implode("\n", $textLines);
            
            Log::info('Extracted text with ' . count($textLines) . ' lines');
            
            // Decode HTML entities
            $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
            
            Log::info('Extracted final text length: ' . strlen(trim($text)));
            
        } catch (\Exception $e) {
            Log::error('Improved XML parsing failed: ' . $e->getMessage());
            
            // Fallback to old method
            Log::info('Falling back to basic XML parsing...');
            return $this->extractTextFromXml($xmlContent);
        }
        
        return trim($text);
    }
    
    /**
     * LEGACY: Original XML extraction (kept as fallback)
     */
    private function extractTextFromXml($xmlContent)
    {
        $text = '';
        
        try {
            Log::info('Parsing XML content (legacy method), length: ' . strlen($xmlContent));
            
            // Remove namespaces for easier parsing
            $xmlContent = preg_replace('/xmlns:[^=]*="[^"]*"/i', '', $xmlContent);
            $xmlContent = preg_replace('/w:/i', '', $xmlContent);
            
            // Extract all text from <t> tags
            if (preg_match_all('/<t[^>]*>([^<]*)<\/t>/si', $xmlContent, $matches)) {
                Log::info('Found ' . count($matches[1]) . ' text elements');
                $text = implode(' ', $matches[1]);
            }
            
            // Decode HTML entities
            $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
            
            // Clean up excessive whitespace but preserve line breaks
            $text = preg_replace('/[ \t]+/', ' ', $text);
            $text = preg_replace('/\n\s*\n+/', "\n\n", $text);
            
            Log::info('Extracted final text length: ' . strlen(trim($text)));
            
        } catch (\Exception $e) {
            Log::error('XML parsing failed: ' . $e->getMessage());
        }
        
        return trim($text);
    }
    
    /**
     * IMPROVED: Parse extracted text into structured exam data
     * Now handles both line-separated AND inline formats
     */
    private function parseText($text)
    {
        // Normalize line endings
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        
        // Check if we have proper line breaks or everything is on one line
        $lines = explode("\n", $text);
        $hasProperLineBreaks = count($lines) > 3;
        
        Log::info('Total lines to parse: ' . count($lines));
        Log::info('Has proper line breaks: ' . ($hasProperLineBreaks ? 'YES' : 'NO'));
        
        if ($hasProperLineBreaks) {
            // Use line-based parsing
            return $this->parseTextByLines($lines);
        } else {
            // Use inline parsing for documents without line breaks
            return $this->parseTextInline($text);
        }
    }
    
    /**
     * Parse text that has proper line breaks (original method)
     */
    private function parseTextByLines($lines)
    {
        $subjects = [];
        $currentSubject = null;
        $currentQuestion = null;
        $questionNumber = 0;
        $subjectOrder = 0;
        
        foreach ($lines as $lineNum => $line) {
            $line = trim($line);
            
            if (empty($line)) {
                continue;
            }
            
            // Debug log for first few lines
            if ($lineNum < 30) {
                Log::debug("Line $lineNum: " . substr($line, 0, 100));
            }
            
            // Check for SUBJECT: pattern
            if (preg_match('/^SUBJECT:\s*(.+)$/i', $line, $matches)) {
                if ($currentQuestion && $currentSubject) {
                    $currentSubject['questions'][] = $currentQuestion;
                    $currentQuestion = null;
                }
                
                if ($currentSubject && !empty($currentSubject['questions'])) {
                    $subjects[] = $currentSubject;
                }
                
                $subjectOrder++;
                $subjectName = trim($matches[1]);
                
                $currentSubject = [
                    'name' => $subjectName,
                    'order' => $subjectOrder,
                    'questions' => []
                ];
                $questionNumber = 0;
                
                Log::info("Found subject: $subjectName");
                continue;
            }
            
            // Check for Question pattern
            if (preg_match('/^(?:Question\s*\d+|Q\.?\s*\d+|\d+\.|\d+\))\s*[:\.]?\s*(.+)$/i', $line, $matches)) {
                if ($currentQuestion && $currentSubject) {
                    $currentSubject['questions'][] = $currentQuestion;
                }
                
                if (!$currentSubject) {
                    $currentSubject = [
                        'name' => 'General',
                        'order' => 1,
                        'questions' => []
                    ];
                }
                
                $questionNumber++;
                $questionText = trim($matches[1]);
                
                $currentQuestion = [
                    'text' => $questionText,
                    'order' => $questionNumber,
                    'marks' => 1,
                    'options' => []
                ];
                
                Log::info("Found question #$questionNumber: " . substr($questionText, 0, 50));
                continue;
            }
            
            // Check for options
            if (preg_match('/^([A-D])[\)\.]\s*(.+)$/i', $line, $matches)) {
                if ($currentQuestion) {
                    $optionLetter = strtoupper($matches[1]);
                    $optionText = trim($matches[2]);
                    $isCorrect = false;
                    
                    $correctMarkers = ['✓', '√', '*', '[CORRECT]', '(correct)'];
                    foreach ($correctMarkers as $marker) {
                        if (stripos($optionText, $marker) !== false) {
                            $isCorrect = true;
                            $optionText = str_ireplace($correctMarkers, '', $optionText);
                            $optionText = trim($optionText);
                            break;
                        }
                    }
                    
                    $currentQuestion['options'][] = [
                        'text' => $optionText,
                        'is_correct' => $isCorrect,
                        'option_letter' => $optionLetter
                    ];
                    
                    Log::debug("Found option $optionLetter" . ($isCorrect ? ' (CORRECT)' : ''));
                }
                continue;
            }
            
            if ($currentQuestion && empty($currentQuestion['options'])) {
                $currentQuestion['text'] .= ' ' . $line;
            }
        }
        
        // Add the last question and subject
        if ($currentQuestion && $currentSubject) {
            $currentSubject['questions'][] = $currentQuestion;
        }
        
        if ($currentSubject && !empty($currentSubject['questions'])) {
            $subjects[] = $currentSubject;
        }
        
        return $this->validateAndCleanup($subjects);
    }
    
    /**
     * NEW: Parse text that's all on one line (inline format)
     */
    private function parseTextInline($text)
    {
        Log::info('Using inline parsing method...');
        
        $subjects = [];
        $subjectOrder = 0;
        
        // Split by "SUBJECT:" to get different subjects
        $subjectParts = preg_split('/(SUBJECT:\s*[^Q]+)/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        
        for ($i = 1; $i < count($subjectParts); $i += 2) {
            $subjectHeader = $subjectParts[$i] ?? '';
            $subjectContent = $subjectParts[$i + 1] ?? '';
            
            // Extract subject name
            if (preg_match('/SUBJECT:\s*([^\n]+?)(?=Question|$)/i', $subjectHeader, $matches)) {
                $subjectName = trim($matches[1]);
                
                $subjectOrder++;
                $currentSubject = [
                    'name' => $subjectName,
                    'order' => $subjectOrder,
                    'questions' => []
                ];
                
                Log::info("Found subject: $subjectName");
                
                // Split by "Question" keyword
                $questionParts = preg_split('/(Question\s+\d+\s*:)/i', $subjectContent, -1, PREG_SPLIT_DELIM_CAPTURE);
                
                $questionNumber = 0;
                
                for ($j = 1; $j < count($questionParts); $j += 2) {
                    $questionHeader = $questionParts[$j] ?? '';
                    $questionContent = $questionParts[$j + 1] ?? '';
                    
                    $questionNumber++;
                    
                    // Extract question text (everything before first option)
                    if (preg_match('/^(.*?)(?=\s*[A-D]\))/s', $questionContent, $textMatch)) {
                        $questionText = trim($textMatch[1]);
                    } else {
                        $questionText = trim($questionContent);
                    }
                    
                    $question = [
                        'text' => $questionText,
                        'order' => $questionNumber,
                        'marks' => 1,
                        'options' => []
                    ];
                    
                    Log::info("Found question #$questionNumber: " . substr($questionText, 0, 50));
                    
                    // Extract all options with regex
                    preg_match_all('/([A-D])\)\s*([^✓A-D]+?)\s*(✓)?(?=\s*[A-D]\)|$)/i', $questionContent, $optionMatches, PREG_SET_ORDER);
                    
                    foreach ($optionMatches as $match) {
                        $optionLetter = strtoupper($match[1]);
                        $optionText = trim($match[2]);
                        $isCorrect = isset($match[3]) && $match[3] === '✓';
                        
                        $question['options'][] = [
                            'text' => $optionText,
                            'is_correct' => $isCorrect,
                            'option_letter' => $optionLetter
                        ];
                        
                        Log::debug("Found option $optionLetter" . ($isCorrect ? ' (CORRECT)' : '') . ": " . substr($optionText, 0, 30));
                    }
                    
                    if (!empty($question['options'])) {
                        $currentSubject['questions'][] = $question;
                    }
                }
                
                if (!empty($currentSubject['questions'])) {
                    $subjects[] = $currentSubject;
                }
            }
        }
        
        return $this->validateAndCleanup($subjects);
    }
    
    /**
     * Validate and cleanup parsed subjects
     */
    private function validateAndCleanup($subjects)
    {
        if (empty($subjects)) {
            Log::error('No subjects or questions found in parsed text');
            throw new \Exception('No subjects or questions found. Please check your document format. Make sure it has "SUBJECT: " headers and numbered questions.');
        }
        
        // Ensure all questions have 4 options
        foreach ($subjects as $subIndex => &$subject) {
            if (empty($subject['questions'])) {
                Log::warning("Subject '{$subject['name']}' has no questions, skipping");
                unset($subjects[$subIndex]);
                continue;
            }
            
            foreach ($subject['questions'] as &$question) {
                $optionCount = count($question['options']);
                
                if ($optionCount === 0) {
                    Log::warning("Question has no options, adding defaults: " . substr($question['text'], 0, 50));
                    $question['options'] = [
                        ['text' => 'Option A', 'is_correct' => true, 'option_letter' => 'A'],
                        ['text' => 'Option B', 'is_correct' => false, 'option_letter' => 'B'],
                        ['text' => 'Option C', 'is_correct' => false, 'option_letter' => 'C'],
                        ['text' => 'Option D', 'is_correct' => false, 'option_letter' => 'D'],
                    ];
                } elseif ($optionCount < 4) {
                    $letters = ['A', 'B', 'C', 'D'];
                    $existingLetters = array_column($question['options'], 'option_letter');
                    $missingLetters = array_diff($letters, $existingLetters);
                    
                    foreach ($missingLetters as $letter) {
                        $question['options'][] = [
                            'text' => "Option $letter",
                            'is_correct' => false,
                            'option_letter' => $letter
                        ];
                    }
                }
                
                // Ensure at least one correct answer
                $hasCorrect = false;
                foreach ($question['options'] as $opt) {
                    if ($opt['is_correct']) {
                        $hasCorrect = true;
                        break;
                    }
                }
                
                if (!$hasCorrect) {
                    $question['options'][0]['is_correct'] = true;
                    Log::warning("No correct answer found, marking option A as correct");
                }
            }
        }
        
        $subjects = array_values($subjects);
        
        $totalQuestions = array_reduce($subjects, function($carry, $subject) {
            return $carry + count($subject['questions']);
        }, 0);
        
        Log::info("Parsing complete: " . count($subjects) . " subjects, $totalQuestions questions");
        
        return [
            'subjects' => $subjects,
            'duration' => max(60, $totalQuestions * 2),
            'total_questions' => $totalQuestions
        ];
    }
    
    /**
     * Recursively delete a directory
     */
    private function deleteDirectory($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}