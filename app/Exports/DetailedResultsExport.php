<?php

namespace App\Exports;

use App\Models\Result;
use App\Models\Exam;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DetailedResultsExport implements WithMultipleSheets
{
    protected $results;
    protected $exam;

    public function __construct($results, Exam $exam)
    {
        $this->results = $results;
        $this->exam = $exam;
    }

    public function sheets(): array
    {
        $sheets = [];
        
        // Summary sheet
        $sheets[] = new ResultsSummarySheet($this->results, $this->exam);
        
        // Detailed sheet
        $sheets[] = new ResultsDetailedSheet($this->results, $this->exam);
        
        // Subject-wise sheet
        $sheets[] = new SubjectWiseSheet($this->results, $this->exam);
        
        return $sheets;
    }
}

class ResultsSummarySheet extends ResultsExport
{
    // Inherits from ResultsExport for summary sheet
}

class ResultsDetailedSheet implements FromCollection, WithHeadings, WithMapping, WithStyles
{
    protected $results;
    protected $exam;

    public function __construct($results, Exam $exam)
    {
        $this->results = $results;
        $this->exam = $exam;
    }

    public function collection()
    {
        return $this->results;
    }

    public function headings(): array
    {
        $headings = [
            'Student ID',
            'Student Name',
            'Class'
        ];
        
        // Add subject columns
        foreach ($this->exam->subjects as $subject) {
            $headings[] = $subject->name . ' Marks';
            $headings[] = $subject->name . ' %';
            $headings[] = $subject->name . ' Grade';
        }
        
        $headings = array_merge($headings, [
            'Total Marks',
            'Obtained Marks',
            'Percentage',
            'Overall Grade',
            'Position'
        ]);
        
        return $headings;
    }

    public function map($result): array
    {
        $row = [
            $result->user->student_id ?? 'N/A',
            $result->user->name,
            $result->user->class->name ?? 'N/A'
        ];
        
        // Add subject-wise data
        foreach ($this->exam->subjects as $subject) {
            $subjectResult = $result->subjectResults
                ->firstWhere('subject_id', $subject->id);
            
            if ($subjectResult) {
                $row[] = $subjectResult->obtained_marks . '/' . $subjectResult->total_marks;
                $row[] = $subjectResult->percentage . '%';
                $row[] = $subjectResult->getGrade();
            } else {
                $row[] = '0/0';
                $row[] = '0%';
                $row[] = 'N/A';
            }
        }
        
        $row = array_merge($row, [
            $result->total_marks,
            $result->obtained_marks,
            $result->percentage . '%',
            $result->grade,
            $result->position
        ]);
        
        return $row;
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]]
        ];
    }
}

class SubjectWiseSheet implements FromCollection, WithHeadings, WithMapping, WithStyles
{
    protected $results;
    protected $exam;

    public function __construct($results, Exam $exam)
    {
        $this->results = $results;
        $this->exam = $exam;
    }

    public function collection()
    {
        $data = collect();
        
        foreach ($this->exam->subjects as $subject) {
            $subjectData = [
                'subject' => $subject->name,
                'total_students' => 0,
                'average_percentage' => 0,
                'highest_percentage' => 0,
                'lowest_percentage' => 100,
                'pass_count' => 0
            ];
            
            $percentages = [];
            
            foreach ($this->results as $result) {
                $subjectResult = $result->subjectResults
                    ->firstWhere('subject_id', $subject->id);
                
                if ($subjectResult) {
                    $subjectData['total_students']++;
                    $percentages[] = $subjectResult->percentage;
                    
                    if ($subjectResult->percentage >= 40) {
                        $subjectData['pass_count']++;
                    }
                }
            }
            
            if (!empty($percentages)) {
                $subjectData['average_percentage'] = round(array_sum($percentages) / count($percentages), 2);
                $subjectData['highest_percentage'] = max($percentages);
                $subjectData['lowest_percentage'] = min($percentages);
            }
            
            $data->push($subjectData);
        }
        
        return $data;
    }

    public function headings(): array
    {
        return [
            'Subject',
            'Total Students',
            'Average Percentage',
            'Highest Percentage',
            'Lowest Percentage',
            'Pass Count',
            'Pass Rate'
        ];
    }

    public function map($data): array
    {
        $passRate = $data['total_students'] > 0 ? 
            round(($data['pass_count'] / $data['total_students']) * 100, 2) : 0;
        
        return [
            $data['subject'],
            $data['total_students'],
            $data['average_percentage'] . '%',
            $data['highest_percentage'] . '%',
            $data['lowest_percentage'] . '%',
            $data['pass_count'],
            $passRate . '%'
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
            'A' => ['width' => 25],
            'B' => ['width' => 15],
            'C' => ['width' => 20],
            'D' => ['width' => 20],
            'E' => ['width' => 20],
            'F' => ['width' => 15],
            'G' => ['width' => 15]
        ];
    }
}