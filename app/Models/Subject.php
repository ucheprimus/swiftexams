<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Subject extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'code',
        'description',
        'color',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean'
    ];


    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function($q) use ($search) {
            $q->where('name', 'LIKE', "%{$search}%")
              ->orWhere('code', 'LIKE', "%{$search}%");
        });
    }



    // Many-to-Many: Exams that include this subject
    public function exams()
    {
        return $this->belongsToMany(
            Exam::class,
            'exam_subjects',
            'subject_id',
            'exam_id'
        )->withPivot('subject_order', 'marks_per_question', 'negative_marks')
         ->withTimestamps();
    }

    // Many-to-Many: Exam assignments that include this subject
    // This is the NEW relationship!
    public function examAssignments()
    {
        return $this->belongsToMany(
            ExamAssignment::class,
            'exam_assignment_subjects',
            'subject_id',
            'exam_assignment_id'
        )->withPivot('subject_order')
         ->withTimestamps();
    }

    // Has many questions
    public function questions()
    {
        return $this->hasMany(Question::class);
    }

}