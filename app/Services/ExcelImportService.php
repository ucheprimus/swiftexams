<?php

namespace App\Services;

use App\Models\Candidate;
use App\Models\Institution;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExcelImportService
{
    public function importCandidates($file, Institution $institution): array
    {
        $path = $file->store('temp/imports');
        $filePath = Storage::path($path);
        
        $results = [
            'total_rows' => 0,
            'successful' => 0,
            'failed' => 0,
            'errors' => [],
            'candidates' => [],
            'generated_passwords' => [],
            'generated_registration_numbers' => [],
        ];

        DB::beginTransaction();

        try {
            // Detect file type
            $extension = strtolower($file->getClientOriginalExtension());
            
            if (in_array($extension, ['xlsx', 'xls'])) {
                // Handle Excel files
                $data = $this->readExcelFile($filePath);
            } else {
                // Handle CSV files
                $data = $this->readCsvFile($filePath);
            }

            $rowNumber = 1; // Start from 1 for header

            foreach ($data as $row) {
                $rowNumber++;
                
                // Additional safety check - skip if name is empty
                $name = trim((string)($row[0] ?? ''));
                if (empty($name)) {
                    continue; // Don't count this row
                }
                
                $results['total_rows']++;

                $candidateData = $this->mapRowToCandidateData($row, $institution->id);

                // Validate candidate data - UPDATED WITH REGISTRATION NUMBER
                $validator = Validator::make($candidateData, [
                    'name' => 'required|string|max:200',
                    'registration_number' => 'nullable|string|max:50|unique:candidates,registration_number',
                    'email' => 'nullable|email|max:100|unique:candidates,email',
                    'password' => 'nullable|string|size:6|regex:/^[A-Z0-9]{6}$/',
                    'phone' => 'nullable|string|max:20',
                    'gender' => 'nullable|in:male,female,other',
                    'date_of_birth' => 'nullable|date',
                    'class' => 'required|string|max:100',
                ]);

                if ($validator->fails()) {
                    $results['failed']++;
                    
                    // Build a detailed, user-friendly error message
                    $errorDetails = [
                        'row' => $rowNumber,
                        'name' => $candidateData['name'] ?? 'N/A',
                        'registration_number' => $candidateData['registration_number'] ?? '', // ADDED
                        'email' => $candidateData['email'] ?? '',
                        'phone' => $candidateData['phone'] ?? '',
                        'gender' => $candidateData['gender'] ?? '',
                        'date_of_birth' => $candidateData['date_of_birth'] ?? '',
                        'class' => $candidateData['class'] ?? 'MISSING',
                        'password' => $candidateData['password'] ?? '',
                        'errors' => $validator->errors()->all(),
                        'error_summary' => $this->buildErrorSummary($validator->errors()->all()),
                    ];
                    
                    $results['errors'][] = $errorDetails;
                    continue;
                }

                // Generate registration number if not provided
                if (empty($candidateData['registration_number'])) {
                    $candidateData['registration_number'] = $this->generateImportRegistrationNumber($institution);
                    $results['generated_registration_numbers'][] = [
                        'name' => $candidateData['name'],
                        'registration_number' => $candidateData['registration_number']
                    ];
                }

                // Generate password if not provided or invalid
                if (empty($candidateData['password']) || strlen($candidateData['password']) !== 6) {
                    $candidateData['password'] = Candidate::generatePassword();
                    $results['generated_passwords'][] = [
                        'name' => $candidateData['name'],
                        'registration_number' => $candidateData['registration_number'], // ADDED
                        'password' => $candidateData['password']
                    ];
                }

                // Store password in uppercase
                $candidateData['password'] = strtoupper($candidateData['password']);
                
                // Ensure gender is either null or one of the enum values
                if (!in_array($candidateData['gender'], ['male', 'female', 'other'])) {
                    $candidateData['gender'] = null;
                }
                
                // Ensure date_of_birth is either null or valid date
                if (!empty($candidateData['date_of_birth'])) {
                    try {
                        $date = \DateTime::createFromFormat('Y-m-d', $candidateData['date_of_birth']);
                        if (!$date) {
                            $candidateData['date_of_birth'] = null;
                        }
                    } catch (\Exception $e) {
                        $candidateData['date_of_birth'] = null;
                    }
                } else {
                    $candidateData['date_of_birth'] = null;
                }
                
                // Add is_active field
                $candidateData['is_active'] = true;

                // Create candidate
                $candidate = Candidate::create($candidateData);
                $results['successful']++;
                $results['candidates'][] = [
                    'id' => $candidate->id,
                    'name' => $candidate->name,
                    'registration_number' => $candidate->registration_number, // ADDED
                    'class' => $candidate->class,
                    'password' => $candidate->password,
                ];
            }

            DB::commit();

            // Clean up temp file
            Storage::delete($path);

            return $results;

        } catch (\Exception $e) {
            DB::rollBack();
            if (Storage::exists($path)) {
                Storage::delete($path);
            }
            throw new \Exception('Import failed: ' . $e->getMessage());
        }
    }

    /**
     * Build a user-friendly error summary - UPDATED
     */
    private function buildErrorSummary(array $errors): string
    {
        $summary = [];
        
        foreach ($errors as $error) {
            if (stripos($error, 'name') !== false && stripos($error, 'required') !== false) {
                $summary[] = 'Name is missing';
            } elseif (stripos($error, 'class') !== false && stripos($error, 'required') !== false) {
                $summary[] = 'Class is missing';
            } elseif (stripos($error, 'registration_number') !== false) {
                $summary[] = 'Duplicate registration number';
            } elseif (stripos($error, 'email') !== false) {
                $summary[] = 'Invalid or duplicate email';
            } elseif (stripos($error, 'password') !== false) {
                $summary[] = 'Invalid password (must be 6 uppercase letters/numbers)';
            } elseif (stripos($error, 'gender') !== false) {
                $summary[] = 'Invalid gender (must be: male, female, or other)';
            } elseif (stripos($error, 'date') !== false) {
                $summary[] = 'Invalid date format';
            } else {
                $summary[] = $error;
            }
        }
        
        return implode(', ', $summary);
    }

    /**
     * Generate registration number for import
     */
    private function generateImportRegistrationNumber(Institution $institution): string
    {
        // Get institution code or use default
        $institutionCode = $institution->code ?? 'INST';
        
        // Format: INST-{timestamp}-{random}
        $timestamp = time();
        $random = strtoupper(substr(md5(uniqid()), 0, 4));
        
        // Check for uniqueness
        $baseNumber = $institutionCode . '-' . $timestamp . '-' . $random;
        $registrationNumber = $baseNumber;
        $counter = 1;
        
        // Ensure uniqueness
        while (Candidate::where('registration_number', $registrationNumber)->exists()) {
            $registrationNumber = $baseNumber . '-' . $counter;
            $counter++;
        }
        
        return $registrationNumber;
    }

    /**
     * Read Excel file and return array of rows - UPDATED FOR 8 COLUMNS
     */
    private function readExcelFile(string $filePath): array
    {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
        $worksheet = $spreadsheet->getActiveSheet();
        $rows = [];
        
        $highestRow = $worksheet->getHighestRow();
        
        // Start from row 2 (skip header row 1)
        for ($row = 2; $row <= $highestRow; $row++) {
            // FIRST: Check column A (name) - this is the PRIMARY requirement
            $nameCell = $worksheet->getCell('A' . $row)->getValue();
            $name = trim((string)$nameCell);
            
            // Skip rows without a name in column A - IGNORE ENTIRE ROW
            if (empty($name)) {
                continue; // Skip to next row immediately
            }
            
            // Skip instruction/template rows by checking name patterns
            if (preg_match('/^\d+\./', $name) ||                    // Starts with "1.", "2.", etc.
                stripos($name, 'INSTRUCTION') !== false ||          // Contains "INSTRUCTION"
                stripos($name, 'REQUIRED') !== false ||             // Contains "REQUIRED"
                stripos($name, 'DELETE') !== false ||               // Contains "DELETE"
                stripos($name, 'SAMPLE') !== false ||               // Contains "SAMPLE"
                stripos($name, 'EXAMPLE') !== false ||              // Contains "EXAMPLE"
                stripos($name, '⚠') !== false) {                    // Contains warning emoji
                continue; // Skip instruction/sample rows
            }
            
            // Only NOW read other columns since we have a valid name
            $rowData = [];
            
            // Read columns A through H (8 columns total with registration number)
            for ($col = 'A'; $col <= 'H'; $col++) {
                // Use getCalculatedValue() instead of getValue() for better results
                $cellValue = $worksheet->getCell($col . $row)->getCalculatedValue();
                
                // Handle date values specially for column E (Date of Birth)
                if ($col === 'E' && !empty($cellValue)) {
                    try {
                        if (is_numeric($cellValue)) {
                            // Excel date value
                            $date = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($cellValue);
                            $rowData[] = $date->format('Y-m-d');
                        } else {
                            $rowData[] = $cellValue;
                        }
                    } catch (\Exception $e) {
                        $rowData[] = null; // Set to null for invalid dates
                    }
                } else {
                    // Convert to string first, then clean
                    $cleanValue = is_string($cellValue) ? $cellValue : (string)$cellValue;
                    $cleanValue = trim($cleanValue);
                    
                    // For password field (column H), do EXTRA aggressive cleaning
                    if ($col === 'H' && !empty($cleanValue)) {
                        // Remove ALL types of whitespace including non-breaking spaces
                        $cleanValue = preg_replace('/\s+/u', '', $cleanValue);
                        // Remove zero-width characters and invisible Unicode
                        $cleanValue = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $cleanValue);
                        // Remove any control characters
                        $cleanValue = preg_replace('/[\x00-\x1F\x7F]/u', '', $cleanValue);
                    }
                    
                    // Convert empty strings to null for consistency
                    $rowData[] = (empty($cleanValue) && $cleanValue !== '0') ? null : $cleanValue;
                }
            }
            
            // Add this valid row to our collection
            $rows[] = $rowData;
        }
        
        return $rows;
    }

    /**
     * Read CSV file and return array of rows
     * FIXED: Better handling of empty cells
     */
    private function readCsvFile(string $filePath): array
    {
        $rows = [];
        $handle = fopen($filePath, 'r');
        
        if ($handle === false) {
            throw new \Exception('Cannot open file for reading');
        }
        
        // Skip header row
        fgetcsv($handle);
        
        while (($row = fgetcsv($handle)) !== false) {
            // FIRST: Get name from column A (first column)
            $name = isset($row[0]) ? trim((string)$row[0]) : '';
            
            // Skip rows without a name in column A - IGNORE ENTIRE ROW
            if (empty($name)) {
                continue; // Skip to next row immediately
            }
            
            // Skip instruction/template rows
            if (preg_match('/^\d+\./', $name) ||
                stripos($name, 'INSTRUCTION') !== false ||
                stripos($name, 'REQUIRED') !== false ||
                stripos($name, 'DELETE') !== false ||
                stripos($name, 'SAMPLE') !== false ||
                stripos($name, 'EXAMPLE') !== false ||
                stripos($name, '⚠') !== false) {
                continue; // Skip instruction/sample rows
            }
            
            // Convert empty strings to null in the row
            $row = array_map(function($value) {
                return (empty($value) && $value !== '0') ? null : $value;
            }, $row);
            
            // Only add rows with valid names
            $rows[] = $row;
        }
        
        fclose($handle);
        
        return $rows;
    }

    /**
     * Map CSV/Excel row to candidate data - UPDATED WITH REGISTRATION NUMBER
     */
    private function mapRowToCandidateData(array $row, int $institutionId): array
    {
        // Helper function to get value or null
        $getValue = function($index) use ($row) {
            $value = $row[$index] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            return trim($value);
        };
        
        // Handle gender specifically
        $gender = $getValue(3); // Column 4 (D)
        if ($gender !== null) {
            $gender = strtolower($gender);
            if (!in_array($gender, ['male', 'female', 'other'])) {
                $gender = null;
            }
        }
        
        // Handle registration number specifically - NEW FIELD
        $registrationNumber = $getValue(6); // Column 7 (G)
        if ($registrationNumber !== null && $registrationNumber !== '') {
            // Remove any whitespace
            $registrationNumber = preg_replace('/\s+/', '', $registrationNumber);
        } else {
            // Will be auto-generated later
            $registrationNumber = null;
        }
        
        // Handle password specifically - NOW column 8 (H)
        $password = $getValue(7); // Changed from 6 to 7
        if ($password !== null && $password !== '') {
            // Remove any whitespace
            $password = preg_replace('/\s+/', '', $password);
            // Convert to uppercase
            $password = strtoupper($password);
            // Validate it's exactly 6 alphanumeric characters
            if (strlen($password) !== 6 || !preg_match('/^[A-Z0-9]{6}$/', $password)) {
                // Invalid password - set to null to trigger auto-generation
                $password = null;
            }
        } else {
            $password = null;
        }
        
        return [
            'institution_id' => $institutionId,
            'name' => $row[0] ?? '', // Required - column 1 (A)
            'email' => $getValue(1), // column 2 (B)
            'phone' => $getValue(2), // column 3 (C)
            'gender' => $gender, // column 4 (D)
            'date_of_birth' => $this->parseDate($getValue(4)), // column 5 (E)
            'class' => $getValue(5), // column 6 (F)
            'registration_number' => $registrationNumber, // NEW - column 7 (G)
            'password' => $password, // NOW column 8 (H)
        ];
    }

    /**
     * Parse date from string - returns null for invalid dates
     */
    private function parseDate($value): ?string
    {
        if (empty($value)) {
            return null;
        }

        try {
            // Trim and clean the date string
            $value = trim($value);
            
            // Try various date formats
            $formats = ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'm-d-Y'];
            
            foreach ($formats as $format) {
                $date = \DateTime::createFromFormat($format, $value);
                if ($date !== false) {
                    return $date->format('Y-m-d');
                }
            }
            
            // Try standard parsing
            $timestamp = strtotime($value);
            if ($timestamp !== false) {
                return date('Y-m-d', $timestamp);
            }
            
            return null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Download Excel template - UPDATED WITH REGISTRATION NUMBER
     */
    public function downloadTemplate(): StreamedResponse
    {
        try {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            
            // Set column widths - NOW 8 COLUMNS
            $sheet->getColumnDimension('A')->setWidth(20); // Name
            $sheet->getColumnDimension('B')->setWidth(25); // Email
            $sheet->getColumnDimension('C')->setWidth(15); // Phone
            $sheet->getColumnDimension('D')->setWidth(10); // Gender
            $sheet->getColumnDimension('E')->setWidth(15); // Date of Birth
            $sheet->getColumnDimension('F')->setWidth(20); // Class
            $sheet->getColumnDimension('G')->setWidth(25); // Registration Number (NEW)
            $sheet->getColumnDimension('H')->setWidth(12); // Password
            
            // Headers with styling - UPDATED FOR REGISTRATION NUMBER
            $headers = ['Full Name', 'Email', 'Phone', 'Gender', 'Date of Birth', 'Class', 'Registration Number', 'Password'];
            $sheet->fromArray($headers, null, 'A1');
            
            $headerStyle = [
                'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '4472C4']
                ],
            ];
            $sheet->getStyle('A1:H1')->applyFromArray($headerStyle); // UPDATED TO H
            
            // Sample data - UPDATED WITH REGISTRATION NUMBER
            $sampleData = [
                ['John Doe', 'john.doe@example.com', '1234567890', 'male', '2005-03-15', 'Computer Science', 'STU-2024-001', 'ABC123'],
                ['Jane Smith', 'jane.smith@example.com', '0987654321', 'female', '2004-06-20', 'Medicine', 'STU-2024-002', ''],
                ['Alex Johnson', '', '', '', '', 'Grade 10', 'STU-2024-003', ''],
            ];
            
            $sheet->fromArray($sampleData, null, 'A2');
            
            // Format phone as text
            $sheet->getStyle('C2:C4')->getNumberFormat()
                  ->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
            
            // Format date
            $sheet->getStyle('E2:E4')->getNumberFormat()
                  ->setFormatCode('yyyy-mm-dd');
            
            // Instructions - UPDATED
            $instructionRow = 6;
            $instructions = [
                ['INSTRUCTIONS:'],
                ['1. REQUIRED: Full Name and Class must be filled'],
                ['2. Registration Number: Unique student ID (leave empty to auto-generate)'],
                ['3. Password: 6 uppercase letters/numbers (leave empty to auto-generate)'],
                ['4. Date format: YYYY-MM-DD (e.g., 2005-03-15)'],
                ['5. Gender: male, female, or other (lowercase)'],
                ['6. Delete these instruction rows before importing'],
                ['7. Do NOT change column order or headers'],
            ];
            
            foreach ($instructions as $index => $instruction) {
                $sheet->setCellValue('A' . ($instructionRow + $index), $instruction[0]);
            }
            
            $sheet->getStyle('A6:A13')->getFont()->setItalic(true)->setSize(10); // UPDATED TO A13
            $sheet->getStyle('A6:A13')->getFont()->getColor()->setRGB('666666');
            
            // Create Excel writer
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            
            $filename = 'candidate-import-template.xlsx';
            
            return response()->streamDownload(function() use ($writer) {
                $writer->save('php://output');
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Template generation error: ' . $e->getMessage());
            throw $e;
        }
    }
}