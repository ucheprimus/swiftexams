<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExamAssignment extends Model
{
    use HasFactory;

    protected $fillable = [
        'exam_id',
        'class_name',
        'institution_id',
        'start_date',
        'end_date',
        'duration_minutes',
        'shuffle_questions',
        'shuffle_options',
        'randomize_question_order',
        'status',
        'subject_count',
        'candidate_count',
        'pin_required',
        'pins_consumed',
        'is_published',
        'is_licensed',
        'published_at',
        'published_by'
    ];

    protected $casts = [
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'published_at' => 'datetime',
        'is_published' => 'boolean',
        'is_licensed' => 'boolean',
        'shuffle_questions' => 'boolean',
        'shuffle_options' => 'boolean',
        'randomize_question_order' => 'boolean',
        'shuffle_settings' => 'array',
    ];

    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public function publisher()
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function attempts()
    {
        return $this->hasMany(ExamAttempt::class, 'assignment_id');
    }

    /**
     * NEW: Get the specific subjects assigned to this exam assignment
     * This allows selecting which subjects from a multi-subject exam 
     * are assigned to a particular class
     */
    public function subjects()
    {
        return $this->belongsToMany(
            Subject::class,
            'exam_assignment_subjects', // Pivot table name
            'exam_assignment_id',
            'subject_id'
        )->withPivot('subject_order')
         ->withTimestamps()
         ->orderBy('exam_assignment_subjects.subject_order');
    }

    // Calculate if assignment is currently active
    public function getIsActiveAttribute()
    {
        $now = now();
        return $this->is_published && 
               $this->status === 'active' &&
               $this->start_date <= $now && 
               $this->end_date >= $now;
    }

    // Check if exam is available for a candidate
    public function isAvailableForCandidate($candidateId)
    {
        return $this->is_published && 
               $this->is_licensed && 
               $this->status === 'active' &&
               now()->between($this->start_date, $this->end_date);
    }
}