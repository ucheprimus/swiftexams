<?php

namespace App\Exports;

use App\Models\Result;
use App\Models\Exam;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ResultsExport implements FromCollection, WithHeadings, WithMapping, WithStyles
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
        return [
            'Student ID',
            'Student Name',
            'Class',
            'Total Marks',
            'Obtained Marks',
            'Percentage',
            'Grade',
            'Position',
            'Class Position',
            'Status',
            'Time Taken',
            'Submitted At'
        ];
    }

    public function map($result): array
    {
        return [
            $result->user->student_id ?? 'N/A',
            $result->user->name,
            $result->user->class->name ?? 'N/A',
            $result->total_marks,
            $result->obtained_marks,
            $result->percentage . '%',
            $result->grade,
            $result->position,
            $result->class_position,
            ucfirst($result->status),
            $result->getFormattedTimeTaken(),
            $result->submitted_at ? $result->submitted_at->format('Y-m-d H:i:s') : 'N/A'
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
            'A' => ['width' => 15],
            'B' => ['width' => 25],
            'C' => ['width' => 15],
            'D' => ['width' => 12],
            'E' => ['width' => 12],
            'F' => ['width' => 12],
            'G' => ['width' => 8],
            'H' => ['width' => 10],
            'I' => ['width' => 10],
            'J' => ['width' => 10],
            'K' => ['width' => 12],
            'L' => ['width' => 20]
        ];
    }
}
