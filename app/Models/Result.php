<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class Result extends Model
{
    use HasFactory;

    protected $fillable = [
        'exam_id',
        'user_id',
        'candidate_id',      // ADDED
        'attempt_id',        // ADDED
        'assignment_id',     // ADDED
        'total_marks',
        'obtained_marks',
        'percentage',
        'grade',
        'position',
        'class_position',
        'status',
        'started_at',
        'submitted_at',
        'time_taken',
        'answers',
        'metadata',
        'is_published',
        'published_at',
        'remarks',
        'performance_analysis'
    ];

    protected $casts = [
        'answers' => 'array',
        'metadata' => 'array',
        'performance_analysis' => 'array',
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
        'published_at' => 'datetime',
        'is_published' => 'boolean'
    ];

    // Relationships
    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // ADDED - Relationship to Candidate
    public function candidate()
    {
        return $this->belongsTo(Candidate::class);
    }

    // ADDED - Relationship to ExamAttempt
    public function attempt()
    {
        return $this->belongsTo(ExamAttempt::class, 'attempt_id');
    }

    // ADDED - Relationship to ExamAssignment
    public function assignment()
    {
        return $this->belongsTo(ExamAssignment::class, 'assignment_id');
    }

    public function subjectResults()
    {
        return $this->hasMany(SubjectResult::class);
    }

    // Scopes
    public function scopePublished(Builder $query)
    {
        return $query->where('is_published', true);
    }

    public function scopeForExam(Builder $query, $examId)
    {
        return $query->where('exam_id', $examId);
    }

    public function scopeForUser(Builder $query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeWithFilters(Builder $query, array $filters)
    {
        return $query->when(isset($filters['exam_id']), function ($q) use ($filters) {
                $q->where('exam_id', $filters['exam_id']);
            })
            ->when(isset($filters['user_id']), function ($q) use ($filters) {
                $q->where('user_id', $filters['user_id']);
            })
            ->when(isset($filters['class_id']), function ($q) use ($filters) {
                $q->whereHas('user', function ($userQuery) use ($filters) {
                    $userQuery->where('class_id', $filters['class_id']);
                });
            })
            ->when(isset($filters['subject_id']), function ($q) use ($filters) {
                $q->whereHas('subjectResults', function ($srQuery) use ($filters) {
                    $srQuery->where('subject_id', $filters['subject_id']);
                });
            })
            ->when(isset($filters['grade']), function ($q) use ($filters) {
                $q->where('grade', $filters['grade']);
            })
            ->when(isset($filters['status']), function ($q) use ($filters) {
                $q->where('status', $filters['status']);
            })
            ->when(isset($filters['date_from']), function ($q) use ($filters) {
                $q->whereDate('submitted_at', '>=', $filters['date_from']);
            })
            ->when(isset($filters['date_to']), function ($q) use ($filters) {
                $q->whereDate('submitted_at', '<=', $filters['date_to']);
            })
            ->when(isset($filters['is_published']), function ($q) use ($filters) {
                $q->where('is_published', $filters['is_published']);
            });
    }

    public function scopeWithSorting(Builder $query, string $sortBy = 'percentage', string $sortDir = 'desc')
    {
        if ($sortBy === 'user_name') {
            return $query->join('users', 'results.user_id', '=', 'users.id')
                ->orderBy('users.name', $sortDir)
                ->select('results.*');
        }

        if ($sortBy === 'submitted_at') {
            return $query->orderBy('submitted_at', $sortDir);
        }

        return $query->orderBy($sortBy, $sortDir);
    }

    // Helper methods
    public function calculateGrade()
    {
        $percentage = $this->percentage;
        
        if ($percentage >= 90) return 'A+';
        if ($percentage >= 80) return 'A';
        if ($percentage >= 70) return 'B+';
        if ($percentage >= 60) return 'B';
        if ($percentage >= 50) return 'C+';
        if ($percentage >= 40) return 'C';
        return 'F';
    }

    public function getFormattedTimeTaken()
    {
        if (!$this->time_taken) return null;
        
        $hours = floor($this->time_taken / 3600);
        $minutes = floor(($this->time_taken % 3600) / 60);
        $seconds = $this->time_taken % 60;
        
        if ($hours > 0) {
            return sprintf('%dh %dm %ds', $hours, $minutes, $seconds);
        }
        
        return sprintf('%dm %ds', $minutes, $seconds);
    }

    public function getPerformanceAnalysis()
    {
        if (!$this->performance_analysis) {
            return [
                'strengths' => [],
                'weaknesses' => [],
                'recommendations' => []
            ];
        }
        
        return $this->performance_analysis;
    }

    // STATUS CONSTANTS - Match your exam workflow
    const STATUS_PENDING = 'pending';
    const STATUS_PASSED = 'passed';
    const STATUS_FAILED = 'failed';
    const STATUS_GRADING = 'grading';
}