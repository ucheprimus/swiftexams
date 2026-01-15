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
    /**
     * Import candidates from CSV file
     */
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
        ];

        DB::beginTransaction();

        try {
            $handle = fopen($filePath, 'r');
            if ($handle === false) {
                throw new \Exception('Cannot open file for reading');
            }

            // Skip header row
            fgetcsv($handle);
            
            $rowNumber = 1;

            while (($row = fgetcsv($handle)) !== false) {
                $rowNumber++;
                $results['total_rows']++;

                // Skip empty rows
                if (empty(array_filter($row))) {
                    continue;
                }

                $candidateData = $this->mapRowToCandidateData($row, $institution->id);

                // Validate candidate data
                $validator = Validator::make($candidateData, [
                    'name' => 'required|string|max:200',
                    'email' => 'nullable|email|max:100|unique:candidates,email',
                    'password' => 'nullable|string|size:6|regex:/^[A-Z0-9]*$/',
                    'phone' => 'nullable|string|max:20',
                    'gender' => 'nullable|in:male,female,other',
                    'date_of_birth' => 'nullable|date',
                    'class' => 'required|string|max:100',
                ]);

                if ($validator->fails()) {
                    $results['failed']++;
                    $results['errors'][] = [
                        'row' => $rowNumber,
                        'errors' => $validator->errors()->all(),
                        'data' => $candidateData,
                    ];
                    continue;
                }

                // Generate password if not provided or invalid
                if (empty($candidateData['password']) || strlen($candidateData['password']) !== 6) {
                    $candidateData['password'] = Candidate::generatePassword();
                    $results['generated_passwords'][] = [
                        'name' => $candidateData['name'],
                        'password' => $candidateData['password']
                    ];
                }

                // Store password as plain text (uppercase for consistency)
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
                    'class' => $candidate->class,
                    'password' => $candidate->password,
                ];
            }

            fclose($handle);
            DB::commit();

            // Clean up temp file
            Storage::delete($path);

            return $results;

        } catch (\Exception $e) {
            DB::rollBack();
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            if (Storage::exists($path)) {
                Storage::delete($path);
            }
            throw new \Exception('Import failed: ' . $e->getMessage());
        }
    }

    /**
     * Map CSV row to candidate data
     */
    private function mapRowToCandidateData(array $row, int $institutionId): array
    {
        // Trim all values
        $row = array_map('trim', $row);
        
        // Handle empty gender - set to null if empty string
        $gender = !empty($row[3]) ? strtolower($row[3]) : null;
        
        // Only accept valid gender values
        if (!in_array($gender, ['male', 'female', 'other'])) {
            $gender = null;
        }
        
        return [
            'institution_id' => $institutionId,
            'name' => $row[0] ?? '',           // Column A: Full Name
            'email' => !empty($row[1]) ? $row[1] : null,        // Column B: Email
            'phone' => !empty($row[2]) ? $row[2] : null,        // Column C: Phone
            'gender' => $gender,                                // Column D: Gender
            'date_of_birth' => $this->parseDate($row[4] ?? null), // Column E: Date of Birth
            'class' => $row[5] ?? '',          // Column F: Class (required)
            'password' => !empty($row[6]) ? strtoupper($row[6]) : null, // Column G: Password (optional)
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
     * Download CSV template
     */
// In app/Services/ExcelImportService.php

public function downloadTemplate(): StreamedResponse
{
    try {
        $this->info('Generating template download...'); // Debug log
        
        return response()->streamDownload(function () {
            $this->info('Starting stream download...'); // Debug log
            
            // Headers - Updated for new format
            $headers = [
                'Full Name',           // A (required)
                'Email',               // B (optional)
                'Phone',               // C (optional)
                'Gender',              // D (optional: male/female/other or leave empty)
                'Date of Birth',       // E (optional: YYYY-MM-DD or leave empty)
                'Class',               // F (required)
                'Password (6 chars)',  // G (optional - leave empty to auto-generate)
            ];

            $sampleData = [
                [
                    'John Doe',
                    'john.doe@example.com',
                    '+1234567890',
                    'male',
                    '2005-03-15',
                    'Computer Science',
                    'ABC123',
                ],
                [
                    'Jane Smith',
                    'jane.smith@example.com',
                    '+1234567891',
                    'female',
                    '2004-06-20',
                    'Medicine',
                    '',  // Empty - will be auto-generated
                ],
                [
                    'Alex Johnson',
                    '',
                    '',
                    '',  // Empty gender
                    '',  // Empty date
                    'Grade 10',
                    '',  // Will be auto-generated
                ],
            ];

            // Output headers
            echo "\xEF\xBB\xBF"; // UTF-8 BOM for Excel
            $output = fopen('php://output', 'w');
            
            if ($output === false) {
                throw new \Exception('Could not open output stream');
            }
            
            fputcsv($output, $headers);
            
            foreach ($sampleData as $row) {
                fputcsv($output, $row);
            }
            
            fclose($output);
            
        }, 'candidate-import-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Template generation error: ' . $e->getMessage());
        throw $e;
    }
}
}