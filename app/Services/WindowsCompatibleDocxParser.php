<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

class WindowsCompatibleDocxParser
{
    public function parse($filePath)
    {
        Log::info('WindowsCompatibleDocxParser: Starting to parse file: ' . $filePath);
        
        try {
            if (!file_exists($filePath)) {
                throw new \Exception('File not found: ' . $filePath);
            }
            
            $fileSize = filesize($filePath);
            Log::info("File size: $fileSize bytes");
            
            $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            Log::info("File extension: $extension");
            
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
            
            return $this->parseText($text);
            
        } catch (\Exception $e) {
            Log::error('WindowsCompatibleDocxParser error: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
            throw $e;
        }
    }
    
    private function extractFromDocxWindows($filePath)
    {
        Log::info('Attempting DOCX extraction on Windows...');
        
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
        
        Log::info('Trying Windows unzip command...');
        $text = $this->extractUsingWindowsUnzip($filePath);
        if (!empty($text)) {
            Log::info('Successfully extracted using Windows unzip');
            return $text;
        }
        
        Log::info('Trying binary parsing method...');
        $text = $this->extractFromBinary($filePath);
        if (!empty($text)) {
            Log::info('Successfully extracted using binary parsing');
            return $text;
        }
        
        throw new \Exception('Failed to extract text from DOCX file. Please save as .txt file instead.');
    }
    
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
    
    private function extractUsingWindowsUnzip($filePath)
    {
        try {
            $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'docx_parse_' . uniqid();
            
            if (!mkdir($tempDir, 0755, true)) {
                Log::error('Failed to create temp directory: ' . $tempDir);
                return '';
            }
            
            Log::info('Created temp directory: ' . $tempDir);
            
            $sevenZipPaths = [
                'C:\\Program Files\\7-Zip\\7z.exe',
                'C:\\Program Files (x86)\\7-Zip\\7z.exe',
                '7z'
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
                        
                        $this->deleteDirectory($tempDir);
                        
                        return $text;
                    }
                }
            }
            
            $this->deleteDirectory($tempDir);
            
        } catch (\Exception $e) {
            Log::error('Windows unzip method failed: ' . $e->getMessage());
        }
        
        return '';
    }
    
    private function extractFromBinary($filePath)
    {
        try {
            Log::info('Reading file as binary...');
            $content = file_get_contents($filePath);
            $contentLength = strlen($content);
            Log::info("Binary content length: $contentLength bytes");
            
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
    
    private function extractFromDoc($filePath)
    {
        try {
            $content = file_get_contents($filePath);
            
            $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x80-\x9F]/u', '', $content);
            
            $text = preg_replace('/[^\x20-\x7E\n\r\t\xA0-\xFF]/u', ' ', $text);
            
            return $text;
            
        } catch (\Exception $e) {
            Log::warning('DOC parsing failed: ' . $e->getMessage());
            throw new \Exception('Failed to parse .doc file. Please save as .docx or .txt format.');
        }
    }
    
    private function extractTextFromXmlImproved($xmlContent)
    {
        $text = '';
        
        try {
            Log::info('Parsing XML content with improved method, length: ' . strlen($xmlContent));
            
            $dom = new \DOMDocument();
            
            libxml_use_internal_errors(true);
            $dom->loadXML($xmlContent);
            libxml_clear_errors();
            
            $paragraphs = $dom->getElementsByTagNameNS('*', 'p');
            
            if ($paragraphs->length === 0) {
                $paragraphs = $dom->getElementsByTagName('p');
            }
            
            Log::info('Found ' . $paragraphs->length . ' paragraphs');
            
            $textLines = [];
            
            foreach ($paragraphs as $paragraph) {
                $paragraphText = '';
                
                $textNodes = $paragraph->getElementsByTagNameNS('*', 't');
                
                if ($textNodes->length === 0) {
                    $textNodes = $paragraph->getElementsByTagName('t');
                }
                
                foreach ($textNodes as $textNode) {
                    $paragraphText .= $textNode->textContent;
                }
                
                $paragraphText = trim($paragraphText);
                
                if (!empty($paragraphText)) {
                    $textLines[] = $paragraphText;
                }
            }
            
            $text = implode("\n", $textLines);
            
            Log::info('Extracted text with ' . count($textLines) . ' lines');
            
            $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
            
            Log::info('Extracted final text length: ' . strlen(trim($text)));
            
        } catch (\Exception $e) {
            Log::error('Improved XML parsing failed: ' . $e->getMessage());
            
            Log::info('Falling back to basic XML parsing...');
            return $this->extractTextFromXml($xmlContent);
        }
        
        return trim($text);
    }
    
    private function extractTextFromXml($xmlContent)
    {
        $text = '';
        
        try {
            Log::info('Parsing XML content (legacy method), length: ' . strlen($xmlContent));
            
            $xmlContent = preg_replace('/xmlns:[^=]*="[^"]*"/i', '', $xmlContent);
            $xmlContent = preg_replace('/w:/i', '', $xmlContent);
            
            if (preg_match_all('/<t[^>]*>([^<]*)<\/t>/si', $xmlContent, $matches)) {
                Log::info('Found ' . count($matches[1]) . ' text elements');
                $text = implode(' ', $matches[1]);
            }
            
            $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
            
            $text = preg_replace('/[ \t]+/', ' ', $text);
            $text = preg_replace('/\n\s*\n+/', "\n\n", $text);
            
            Log::info('Extracted final text length: ' . strlen(trim($text)));
            
        } catch (\Exception $e) {
            Log::error('XML parsing failed: ' . $e->getMessage());
        }
        
        return trim($text);
    }
    
    /**
     * FIXED: Main parse method with improved logging
     */
    private function parseText($text)
    {
        // Log raw text for debugging
        Log::info('=== RAW EXTRACTED TEXT (first 1000 chars) ===');
        Log::info(substr($text, 0, 1000));
        Log::info('=== END RAW TEXT ===');
        
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        
        $lines = explode("\n", $text);
        
        // Debug: Show first 20 lines
        Log::info('First 20 lines of document:');
        foreach (array_slice($lines, 0, 20) as $i => $line) {
            Log::info("Line $i: " . json_encode(trim($line)));
        }
        
        return $this->parseTextByLines($lines);
    }
    
    /**
     * FIXED: Correctly parse 6 subjects from template
     */
    private function parseTextByLines($lines)
    {
        $subjects = [];
        $currentSubject = null;
        $currentQuestion = null;
        $questionNumber = 0;
        $subjectOrder = 0;
        
        foreach ($lines as $lineNum => $line) {
            $originalLine = $line;
            $line = trim($line);
            
            if (empty($line)) {
                continue;
            }
            
            // Debug first 30 lines
            if ($lineNum < 30) {
                Log::debug("Line $lineNum: " . substr($line, 0, 100));
            }
            
            // FIXED: Better SUBJECT detection with more flexible regex
            if (preg_match('/^SUBJECT\s*[:\-]\s*(.+)$/i', $line, $matches)) {
                // Save previous question if exists
                if ($currentQuestion && $currentSubject) {
                    $currentSubject['questions'][] = $currentQuestion;
                    $currentQuestion = null;
                }
                
                // Save previous subject if exists
                if ($currentSubject && !empty($currentSubject['questions'])) {
                    $subjects[] = $currentSubject;
                }
                
                $subjectOrder++;
                $subjectName = trim($matches[1]);
                
                Log::info("=== FOUND SUBJECT #$subjectOrder: $subjectName ===");
                
                $currentSubject = [
                    'name' => $subjectName,
                    'order' => $subjectOrder,
                    'questions' => []
                ];
                $questionNumber = 0;
                
                continue;
            }
            
            // FIXED: Better Question detection - handles "Question 1:", "Question 2 (Message-based):"
            if (preg_match('/^(?:Question\s*\d+|Q\.?\s*\d+|\d+\.|\d+\))[^:]*[:\.]?\s*(.+)$/i', $line, $matches)) {
                // Save previous question
                if ($currentQuestion && $currentSubject) {
                    $currentSubject['questions'][] = $currentQuestion;
                }
                
                // Create default subject if none exists
                if (!$currentSubject) {
                    $subjectOrder++;
                    $currentSubject = [
                        'name' => 'General',
                        'order' => $subjectOrder,
                        'questions' => []
                    ];
                    Log::warning("No subject found before question, created 'General' subject");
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
            
            // FIXED: Handle multi-line questions (if question text continues on next line)
            if ($currentQuestion && empty($currentQuestion['options'])) {
                // Check if this line might be the start of options
                if (preg_match('/^([A-D])[\)\.]\s*/i', $line)) {
                    // It's an option, handle it below
                } else {
                    // It's continuation of question text
                    $currentQuestion['text'] .= ' ' . $line;
                    continue;
                }
            }
            
            // FIXED: Option detection with better error handling
            if (preg_match('/^([A-D])[\)\.]\s*(.+)$/i', $line, $matches)) {
                if ($currentQuestion) {
                    $optionLetter = strtoupper($matches[1]);
                    $optionText = trim($matches[2]);
                    $isCorrect = false;
                    
                    // Check for correct answer markers
                    $correctMarkers = ['✓', '√', '*', '[CORRECT]', '(correct)', '✔'];
                    foreach ($correctMarkers as $marker) {
                        if (stripos($optionText, $marker) !== false) {
                            $isCorrect = true;
                            // Remove marker from option text
                            $optionText = str_replace($marker, '', $optionText);
                            $optionText = trim($optionText);
                            break;
                        }
                    }
                    
                    $currentQuestion['options'][] = [
                        'text' => $optionText,
                        'is_correct' => $isCorrect,
                        'option_letter' => $optionLetter
                    ];
                    
                    Log::debug("Found option $optionLetter: " . substr($optionText, 0, 30) . ($isCorrect ? ' (CORRECT)' : ''));
                }
                continue;
            }
        }
        
        // Add the last question and subject
        if ($currentQuestion && $currentSubject) {
            $currentSubject['questions'][] = $currentQuestion;
        }
        
        if ($currentSubject && !empty($currentSubject['questions'])) {
            $subjects[] = $currentSubject;
        }
        
        Log::info("=== PARSING COMPLETE ===");
        Log::info("Total subjects found: " . count($subjects));
        foreach ($subjects as $index => $subject) {
            Log::info("Subject {$subject['name']} has " . count($subject['questions']) . " questions");
        }
        
        return $this->validateAndCleanup($subjects);
    }
    
    private function parseTextInline($text)
    {
        Log::info('Using inline parsing method...');
        
        $subjects = [];
        $subjectOrder = 0;
        
        $subjectParts = preg_split('/(SUBJECT:\s*[^Q]+)/i', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        
        for ($i = 1; $i < count($subjectParts); $i += 2) {
            $subjectHeader = $subjectParts[$i] ?? '';
            $subjectContent = $subjectParts[$i + 1] ?? '';
            
            if (preg_match('/SUBJECT:\s*([^\n]+?)(?=Question|$)/i', $subjectHeader, $matches)) {
                $subjectName = trim($matches[1]);
                
                $subjectOrder++;
                $currentSubject = [
                    'name' => $subjectName,
                    'order' => $subjectOrder,
                    'questions' => []
                ];
                
                Log::info("Found subject: $subjectName");
                
                $questionParts = preg_split('/(Question\s+\d+\s*:)/i', $subjectContent, -1, PREG_SPLIT_DELIM_CAPTURE);
                
                $questionNumber = 0;
                
                for ($j = 1; $j < count($questionParts); $j += 2) {
                    $questionHeader = $questionParts[$j] ?? '';
                    $questionContent = $questionParts[$j + 1] ?? '';
                    
                    $questionNumber++;
                    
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
        
        Log::info("=== FINAL PARSING RESULT ===");
        Log::info("Total subjects: " . count($subjects));
        Log::info("Total questions: $totalQuestions");
        
        foreach ($subjects as $subject) {
            Log::info("Subject: {$subject['name']} - Questions: " . count($subject['questions']));
        }
        
        return [
            'subjects' => $subjects,
            'duration' => max(60, $totalQuestions * 2),
            'total_questions' => $totalQuestions
        ];
    }
    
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