<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SubjectResult extends Model
{
    use HasFactory;

    protected $fillable = [
        'result_id',
        'subject_id',
        'total_marks',
        'obtained_marks',
        'percentage',
        'correct_answers',
        'total_questions',
        'breakdown'
    ];

    protected $casts = [
        'breakdown' => 'array'
    ];

    // Relationships
    public function result()
    {
        return $this->belongsTo(Result::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    // Helper methods
    public function getGrade()
    {
        if ($this->percentage >= 90) return 'A+';
        if ($this->percentage >= 80) return 'A';
        if ($this->percentage >= 70) return 'B+';
        if ($this->percentage >= 60) return 'B';
        if ($this->percentage >= 50) return 'C+';
        if ($this->percentage >= 40) return 'C';
        return 'F';
    }

    public function getPerformanceStatus()
    {
        if ($this->percentage >= 75) return 'excellent';
        if ($this->percentage >= 60) return 'good';
        if ($this->percentage >= 50) return 'average';
        return 'poor';
    }
}