<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Result;
use App\Models\Exam;
use App\Models\User;
use App\Services\ResultService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Csv as CsvWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

class ResultController extends Controller
{
    protected $resultService;

    public function __construct(ResultService $resultService)
    {
        $this->resultService = $resultService;
    }

    /**
     * Get paginated results with enhanced filtering
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'exam_id'      => 'nullable|exists:exams,id',
            'class_id'     => 'nullable|string|max:255',
            'user_id'      => 'nullable|exists:users,id',
            'grade'        => 'nullable|string|in:A+,A,B+,B,C+,C,F',
            'status'       => 'nullable|in:passed,failed,pending',
            'date_from'    => 'nullable|date',
            'date_to'      => 'nullable|date|after_or_equal:date_from',
            'is_published' => 'nullable|boolean',
            'per_page'     => 'nullable|integer|min:1|max:100',
            'sort_by'      => 'nullable|in:percentage,obtained_marks,submitted_at,user_name,position',
            'sort_dir'     => 'nullable|in:asc,desc',
            'search'       => 'nullable|string|max:255',
        ]);

        $user = Auth::user();

        // ── Main query (with eager loads, sorting, pagination) ──
        $query = $this->applyFilters(
            Result::with([
                'user' => fn ($q) => $q->select('id', 'name', 'email', 'student_id', 'registration_number', 'class'),
                'exam' => fn ($q) => $q->select('id', 'institution_id', 'title'),
                'exam.subjects',
                'subjectResults.subject'
            ]),
            $request,
            $user
        );

        // ── Sorting ──
        $sortBy  = $request->get('sort_by', 'submitted_at');
        $sortDir = $request->get('sort_dir', 'desc');

        if ($sortBy === 'user_name') {
            $query->leftJoin('users', 'results.user_id', '=', 'users.id')
                  ->orderBy('users.name', $sortDir)
                  ->select('results.*');
        } else {
            $query->orderBy($sortBy, $sortDir);
        }

        $perPage = $request->get('per_page', 15);
        $results = $query->paginate($perPage);

        // Fill in missing user objects
        $results->getCollection()->transform(function ($result) {
            if (!$result->user) {
                $result->user = (object) [
                    'id'                  => $result->user_id,
                    'name'                => 'Unknown',
                    'email'               => 'N/A',
                    'student_id'          => 'N/A',
                    'registration_number' => 'N/A',
                    'class'               => null
                ];
            }
            return $result;
        });

        // ── Summary: built on its OWN clean query, not a clone ──
        $summary = $this->getSummaryStatistics($request, $user);

        return response()->json([
            'success' => true,
            'data'    => $results->items(),
            'meta'    => [
                'current_page' => $results->currentPage(),
                'last_page'    => $results->lastPage(),
                'per_page'     => $results->perPage(),
                'total'        => $results->total(),
                'from'         => $results->firstItem(),
                'to'           => $results->lastItem(),
                'summary'      => $summary
            ]
        ]);
    }

    // ──────────────────────────────────────────────────────────────
    //  Shared filter builder — used by BOTH index() and
    //  getSummaryStatistics() so the WHERE clauses stay in sync
    //  without cloning a query that already has orderBy / joins.
    // ──────────────────────────────────────────────────────────────
    private function applyFilters(\Illuminate\Database\Eloquent\Builder $query, Request $request, $user): \Illuminate\Database\Eloquent\Builder
    {
        // Institution scope
        if ($user->institution_id) {
            $query->whereHas('exam', fn ($q) => $q->where('institution_id', $user->institution_id));
        }

        if ($request->filled('exam_id')) {
            $query->where('exam_id', $request->exam_id);
        }

        if ($request->filled('class_id')) {
            $query->whereHas('user', fn ($q) => $q->where('class', $request->class_id));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('grade')) {
            $query->where('grade', $request->grade);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('is_published')) {
            $query->where('is_published', $request->boolean('is_published'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('submitted_at', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('submitted_at', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($uq) use ($search) {
                    $uq->where('name', 'like', "%{$search}%")
                       ->orWhere('email', 'like', "%{$search}%")
                       ->orWhere('student_id', 'like', "%{$search}%")
                       ->orWhere('registration_number', 'like', "%{$search}%");
                })->orWhere('id', 'like', "%{$search}%");
            });
        }

        // Students see only their own
        if ($user->hasRole('student')) {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    /**
     * Aggregate stats across ALL rows matching the current filters.
     *
     * Starts from a FRESH Result query (no eager loads, no orderBy, no joins)
     * so the selectRaw aggregates work cleanly on MySQL strict mode.
     */
    private function getSummaryStatistics(Request $request, $user): array
    {
        // Fresh base — no with(), no orderBy, no joins
        $base = $this->applyFilters(Result::query(), $request, $user);

        // ── Single aggregate query ──
        $agg = $base->selectRaw('
            COUNT(*)                                                    AS total_students,
            ROUND(AVG(percentage), 2)                                   AS average_percentage,
            ROUND(MAX(percentage), 2)                                   AS highest_percentage,
            ROUND(MIN(percentage), 2)                                   AS lowest_percentage,
            SUM(CASE WHEN status = ? THEN 1 ELSE 0 END)               AS passed_count
        ', ['passed'])->first();

        $total       = (int) ($agg->total_students ?? 0);
        $passedCount = (int) ($agg->passed_count   ?? 0);

        if ($total === 0) {
            return [
                'total_students'     => 0,
                'average_percentage' => 0,
                'highest_percentage' => 0,
                'lowest_percentage'  => 0,
                'pass_rate'          => 0,
                'grade_distribution' => [],
            ];
        }

        // ── Grade distribution — its own fresh query ──
        $gradeDistribution = $this->applyFilters(Result::query(), $request, $user)
            ->select('grade')
            ->selectRaw('COUNT(*) AS cnt')
            ->whereNotNull('grade')
            ->groupBy('grade')
            ->orderBy('grade')
            ->pluck('cnt', 'grade')
            ->toArray();

        return [
            'total_students'     => $total,
            'average_percentage' => (float) ($agg->average_percentage ?? 0),
            'highest_percentage' => (float) ($agg->highest_percentage ?? 0),
            'lowest_percentage'  => (float) ($agg->lowest_percentage  ?? 0),
            'pass_rate'          => round(($passedCount / $total) * 100, 2),
            'grade_distribution' => $gradeDistribution,
        ];
    }

    /**
     * Show single result with full details
     */
    public function show(Result $result): JsonResponse
    {
        $user = Auth::user();

        $result->load([
            'exam' => function ($query) {
                $query->select('id', 'institution_id', 'title');
            },
            'user' => function ($query) {
                $query->select('id', 'name', 'email', 'student_id', 'registration_number', 'class');
            },
            'exam.subjects',
            'subjectResults.subject'
        ]);

        // Institution boundary check
        if ($user->institution_id && $result->exam && $result->exam->institution_id !== $user->institution_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        // Students can only see their own result
        if ($user->hasRole('student') && $result->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        if (!$result->user) {
            $result->user = (object) [
                'id'                  => $result->user_id,
                'name'                => 'Unknown',
                'email'               => 'N/A',
                'student_id'          => 'N/A',
                'registration_number' => 'N/A',
                'class'               => null
            ];
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    /**
     * Publish a single result
     */
    public function publish(Result $result): JsonResponse
    {
        $result->update([
            'is_published' => true,
            'published_at' => now()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Result published successfully',
            'data'    => $result
        ]);
    }

    /**
     * Publish every result for a given exam
     */
    public function publishExamResults(Exam $exam): JsonResponse
    {
        $count = Result::where('exam_id', $exam->id)
            ->where('status', '!=', 'pending')
            ->update([
                'is_published' => true,
                'published_at' => now()
            ]);

        return response()->json([
            'success'        => true,
            'message'        => "Published {$count} results",
            'published_count' => $count
        ]);
    }

    /**
     * Export results — PDF, Excel, or CSV
     */
    public function export(Request $request)
    {
        // Strip empty-string params
        $request->merge(
            collect($request->all())
                ->reject(fn ($v) => $v === '' || $v === null)
                ->toArray()
        );

        $request->validate([
            'format'           => 'required|in:pdf,excel,csv',
            'exam_id'          => 'required|exists:exams,id',
            'include_subjects' => 'nullable|boolean',
            'include_details'  => 'nullable|boolean'
        ]);

        $exam = Exam::with('subjects')->findOrFail($request->exam_id);

        // Students must not export
        if (Auth::user()->hasRole('student')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized access'], 403);
        }

        $results = Result::with([
            'user' => function ($query) {
                $query->select('id', 'name', 'email', 'student_id', 'registration_number');
            },
            'exam',
            'subjectResults.subject'
        ])
        ->where('exam_id', $exam->id)
        ->orderBy('position')
        ->get();

        // Patch missing users
        $results->each(function ($result) {
            if (!$result->user) {
                $result->user = (object) [
                    'name'                => 'Unknown',
                    'email'               => 'N/A',
                    'student_id'          => 'N/A',
                    'registration_number' => 'N/A'
                ];
            }
        });

        return match ($request->format) {
            'pdf'   => $this->exportPdf($exam, $results),
            'excel' => $this->exportExcel($exam, $results),
            'csv'   => $this->exportCsv($exam, $results),
        };
    }

    /**
     * Export as PDF
     */
    private function exportPdf($exam, $results)
    {
        $viewName = 'exports.results-pdf';

        if (!View::exists($viewName)) {
            return response()->json([
                'success' => false,
                'message' => "PDF template [{$viewName}] not found. Please create the Blade view."
            ], 500);
        }

        $data = [
            'exam'         => $exam,
            'results'      => $results,
            'generated_at' => now()->format('d/m/Y H:i:s'),
            'stats'        => $this->calculateStats($results),
            'institution'  => Auth::user()->institution ?? null
        ];

        $pdf      = Pdf::loadView($viewName, $data);
        $pdf->setPaper('A4', 'landscape');

        return $pdf->download($this->generateFileName($exam, 'pdf'));
    }

    /**
     * Export as Excel with formatting and subject breakdown
     */
    private function exportExcel($exam, $results)
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();
        $examTitle   = $this->getExamTitle($exam);

        // Document meta
        $spreadsheet->getProperties()
            ->setCreator('SwiftExamz')
            ->setTitle("Exam Results - {$examTitle}")
            ->setSubject('Examination Results')
            ->setDescription('Detailed examination results with subject breakdown');

        // ── Title row ──
        $sheet->mergeCells('A1:N1');
        $sheet->setCellValue('A1', "EXAMINATION RESULTS - {$examTitle}");
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4472C4');
        $sheet->getStyle('A1')->getFont()->getColor()->setRGB('FFFFFF');
        $sheet->getRowDimension('1')->setRowHeight(30);

        // ── Info row ──
        $sheet->setCellValue('A2', 'Exam Code: ' . ($exam->code ?? $exam->exam_code ?? 'N/A'));
        $sheet->setCellValue('F2', 'Generated: ' . now()->format('d/m/Y H:i:s'));
        $sheet->setCellValue('J2', 'Total Candidates: ' . $results->count());
        $sheet->getStyle('A2:N2')->getFont()->setBold(true);

        $sheet->getRowDimension('3')->setRowHeight(5); // spacing

        // ── Header row (row 4) ──
        $headers = [
            'S/N', 'Student Name', 'Registration Number', 'Student ID', 'Email',
            'Total Score', 'Percentage', 'Grade', 'Position', 'Class Position',
            'Status', 'Correct Answers', 'Time Taken', 'Submitted At'
        ];

        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col . '4', $header);
            $sheet->getStyle($col . '4')->getFont()->setBold(true)->setSize(11);
            $sheet->getStyle($col . '4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9E1F2');
            $sheet->getStyle($col . '4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $col++;
        }
        $sheet->getStyle('A4:N4')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        // ── Data rows ──
        $row = 5;
        $sn  = 1;

        foreach ($results as $result) {
            $userName  = $result->user->name ?? 'Unknown';
            $regNumber = $result->user->registration_number ?? 'N/A';
            $studentId = $result->user->student_id ?? 'N/A';
            $email     = $result->user->email ?? 'N/A';

            $sheet->setCellValue('A' . $row, $sn++);
            $sheet->setCellValue('B' . $row, $userName);
            $sheet->setCellValue('C' . $row, $regNumber);
            $sheet->setCellValue('D' . $row, $studentId);
            $sheet->setCellValue('E' . $row, $email);
            $sheet->setCellValue('F' . $row, $result->obtained_marks . '/' . $result->total_marks);
            $sheet->setCellValue('G' . $row, number_format($result->percentage, 2) . '%');
            $sheet->setCellValue('H' . $row, $result->grade ?? 'N/A');
            $sheet->setCellValue('I' . $row, '#' . ($result->position ?? 'N/A'));
            $sheet->setCellValue('J' . $row, $result->class_position ? '#' . $result->class_position : 'N/A');
            $sheet->setCellValue('K' . $row, ucfirst($result->status ?? 'pending'));
            $sheet->setCellValue('L' . $row, $this->getCorrectAnswersCount($result));
            $sheet->setCellValue('M' . $row, $this->formatTimeTaken($result->time_taken));
            $sheet->setCellValue('N' . $row, $result->submitted_at ? $result->submitted_at->format('d/m/Y H:i') : 'N/A');

            // Status cell colour
            $statusColor = match ($result->status) {
                'passed' => 'C6EFCE',
                'failed' => 'FFC7CE',
                default  => 'FFEB9C',
            };
            $sheet->getStyle('K' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($statusColor);

            // Alignment
            $sheet->getStyle('A' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('G' . $row . ':K' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $row++;

            // ── Subject breakdown (indented sub-rows) ──
            if ($result->subjectResults && $result->subjectResults->count() > 0) {
                foreach ($result->subjectResults as $subjectResult) {
                    $sheet->setCellValue('B' . $row, '  ↳ ' . ($subjectResult->subject->name ?? $subjectResult->subject->subject_name ?? 'Unknown Subject'));
                    $sheet->setCellValue('F' . $row, $subjectResult->obtained_marks . '/' . $subjectResult->total_marks);
                    $sheet->setCellValue('G' . $row, number_format($subjectResult->percentage, 2) . '%');
                    $sheet->setCellValue('H' . $row, $this->calculateGrade($subjectResult->percentage));
                    $sheet->setCellValue('L' . $row, ($subjectResult->correct_answers ?? 0) . '/' . ($subjectResult->total_questions ?? 0));

                    $sheet->getStyle('A' . $row . ':N' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
                    $sheet->getStyle('B' . $row)->getFont()->setItalic(true);

                    $row++;
                }
            }
        }

        // ── Statistics section ──
        $row += 2;
        $stats = $this->calculateStats($results);

        $sheet->mergeCells('A' . $row . ':B' . $row);
        $sheet->setCellValue('A' . $row, 'PERFORMANCE STATISTICS');
        $sheet->getStyle('A' . $row)->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A' . $row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('4472C4');
        $sheet->getStyle('A' . $row)->getFont()->getColor()->setRGB('FFFFFF');
        $row++;

        $statsData = [
            ['Total Candidates:',  $stats['total']],
            ['Passed:',            $stats['passed']],
            ['Failed:',            $stats['failed']],
            ['Pass Rate:',         number_format($stats['pass_rate'], 2) . '%'],
            ['Average Score:',     number_format($stats['average_score'], 2) . '%'],
            ['Highest Score:',     number_format($stats['highest_score'], 2) . '%'],
            ['Lowest Score:',      number_format($stats['lowest_score'], 2) . '%'],
        ];

        foreach ($statsData as [$label, $value]) {
            $sheet->setCellValue('A' . $row, $label);
            $sheet->setCellValue('B' . $row, $value);
            $sheet->getStyle('A' . $row)->getFont()->setBold(true);
            $row++;
        }

        // Auto-size columns A–N
        foreach (range('A', 'N') as $c) {
            $sheet->getColumnDimension($c)->setAutoSize(true);
        }

        // ── Write to temp file & stream back ──
        $writer   = new Xlsx($spreadsheet);
        $fileName = $this->generateFileName($exam, 'xlsx');
        $tempDir  = storage_path('app/temp');

        if (!file_exists($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $tempFile = $tempDir . '/' . $fileName;
        $writer->save($tempFile);

        return response()->download($tempFile, $fileName)->deleteFileAfterSend(true);
    }

    /**
     * Export as CSV
     */
    private function exportCsv($exam, $results)
    {
        $spreadsheet = new Spreadsheet();
        $sheet       = $spreadsheet->getActiveSheet();

        $headers = [
            'S/N', 'Student Name', 'Registration Number', 'Student ID', 'Email',
            'Total Score', 'Percentage', 'Grade', 'Position', 'Class Position',
            'Status', 'Correct Answers', 'Time Taken', 'Submitted At',
            'Subject Name', 'Subject Score', 'Subject Percentage', 'Subject Grade'
        ];

        $col = 'A';
        foreach ($headers as $header) {
            $sheet->setCellValue($col . '1', $header);
            $col++;
        }

        $row = 2;
        $sn  = 1;

        foreach ($results as $result) {
            $userName  = $result->user->name ?? 'Unknown';
            $regNumber = $result->user->registration_number ?? 'N/A';
            $studentId = $result->user->student_id ?? 'N/A';
            $email     = $result->user->email ?? 'N/A';

            $this->addCsvRow($sheet, $row, [
                $sn++,
                $userName,
                $regNumber,
                $studentId,
                $email,
                $result->obtained_marks . '/' . $result->total_marks,
                number_format($result->percentage, 2),
                $result->grade ?? 'N/A',
                $result->position ?? 'N/A',
                $result->class_position ?? 'N/A',
                ucfirst($result->status ?? 'pending'),
                $this->getCorrectAnswersCount($result),
                $this->formatTimeTaken($result->time_taken),
                $result->submitted_at ? $result->submitted_at->format('d/m/Y H:i') : 'N/A',
                '', '', '', ''
            ]);
            $row++;

            if ($result->subjectResults && $result->subjectResults->count() > 0) {
                foreach ($result->subjectResults as $subjectResult) {
                    $this->addCsvRow($sheet, $row, [
                        '', '', '', '', '', '', '', '', '', '', '', '', '', '',
                        $subjectResult->subject->name ?? $subjectResult->subject->subject_name ?? 'Unknown',
                        $subjectResult->obtained_marks . '/' . $subjectResult->total_marks,
                        number_format($subjectResult->percentage, 2),
                        $this->calculateGrade($subjectResult->percentage)
                    ]);
                    $row++;
                }
            }
        }

        $writer   = new CsvWriter($spreadsheet);
        $fileName = $this->generateFileName($exam, 'csv');
        $tempDir  = storage_path('app/temp');

        if (!file_exists($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $tempFile = $tempDir . '/' . $fileName;
        $writer->save($tempFile);

        return response()->download($tempFile, $fileName)->deleteFileAfterSend(true);
    }

    /**
     * Download a single student's result as PDF
     */
    public function downloadIndividual(Result $result)
    {
        if (Auth::user()->hasRole('student') && $result->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access');
        }

        $result->load([
            'user' => function ($query) {
                $query->select('id', 'name', 'email', 'student_id', 'registration_number');
            },
            'exam',
            'subjectResults.subject'
        ]);

        if (!$result->user) {
            $result->user = (object) [
                'name'                => 'Unknown',
                'student_id'          => 'N/A',
                'registration_number' => 'N/A'
            ];
        }

        $viewName = 'exports.results.individual-pdf';

        if (!View::exists($viewName)) {
            return response()->json([
                'success' => false,
                'message' => "PDF template [{$viewName}] not found."
            ], 500);
        }

        $pdf = Pdf::loadView($viewName, [
            'result'      => $result,
            'institution' => Auth::user()->institution
        ]);

        $filename = "result_{$result->user->student_id}_{$this->getExamTitle($result->exam)}.pdf";

        return $pdf->download($filename);
    }

    /**
     * Recalculate a single result via the service layer
     */
    public function recalculate(Result $result): JsonResponse
    {
        $updatedResult = $this->resultService->calculateAndStoreResult($result);

        return response()->json([
            'success' => true,
            'message' => 'Result recalculated successfully',
            'data'    => $updatedResult
        ]);
    }

    // ──────────────────────────────────────────────
    //  HELPERS
    // ──────────────────────────────────────────────

    /**
     * Get the human-readable exam title from whatever column exists.
     */
    private function getExamTitle($exam)
    {
        return $exam->title ?? $exam->name ?? 'Unknown Exam';
    }

    /**
     * Write one row of CSV data starting at column A.
     */
    private function addCsvRow($sheet, $row, array $data)
    {
        $col = 'A';
        foreach ($data as $value) {
            $sheet->setCellValue($col . $row, $value);
            $col++;
        }
    }

    /**
     * Aggregate stats from a Laravel Collection of Result models.
     * Used by the export methods (PDF / Excel) which already have a
     * fully-loaded Collection in memory — no DB query needed.
     */
    private function calculateStats($results)
    {
        $total = $results->count();

        if ($total === 0) {
            return [
                'total'         => 0,
                'passed'        => 0,
                'failed'        => 0,
                'pass_rate'     => 0,
                'average_score' => 0,
                'highest_score' => 0,
                'lowest_score'  => 0,
            ];
        }

        $passed      = $results->where('status', 'passed')->count();
        $failed      = $results->where('status', 'failed')->count();
        $percentages = $results->pluck('percentage')->map(fn ($v) => (float) $v);

        return [
            'total'         => $total,
            'passed'        => $passed,
            'failed'        => $failed,
            'pass_rate'     => ($passed / $total) * 100,
            'average_score' => $percentages->avg() ?? 0,
            'highest_score' => $percentages->max() ?? 0,
            'lowest_score'  => $percentages->min() ?? 0,
        ];
    }

    /**
     * Map a numeric percentage to a letter grade.
     */
    private function calculateGrade(float $percentage): string
    {
        return match (true) {
            $percentage >= 90 => 'A+',
            $percentage >= 80 => 'A',
            $percentage >= 70 => 'B+',
            $percentage >= 60 => 'B',
            $percentage >= 50 => 'C+',
            $percentage >= 40 => 'C',
            default           => 'F',
        };
    }

    /**
     * Count correct answers from metadata, raw answers array,
     * or subject-result sums — whichever is available.
     */
    private function getCorrectAnswersCount($result): string|int
    {
        if (isset($result->metadata['correct_answers'])) {
            return $result->metadata['correct_answers'];
        }

        if (isset($result->answers) && is_array($result->answers)) {
            return collect($result->answers)->where('is_correct', true)->count();
        }

        if ($result->subjectResults && $result->subjectResults->count() > 0) {
            return $result->subjectResults->sum('correct_answers');
        }

        return 'N/A';
    }

    /**
     * Pretty-print raw seconds into "Xh Ym Zs".
     */
    private function formatTimeTaken(?int $seconds): string
    {
        if (!$seconds) return 'N/A';

        $hours   = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs    = $seconds % 60;

        return $hours > 0
            ? sprintf('%dh %dm %ds', $hours, $minutes, $secs)
            : sprintf('%dm %ds', $minutes, $secs);
    }

    /**
     * Build a safe filename from the exam title + timestamp.
     */
    private function generateFileName($exam, string $extension): string
    {
        $examName  = preg_replace('/[^A-Za-z0-9_\-]/', '_', $this->getExamTitle($exam));
        $timestamp = now()->format('Y-m-d_His');
        return "{$examName}_Results_{$timestamp}.{$extension}";
    }
}