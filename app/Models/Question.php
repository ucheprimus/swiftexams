<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    use HasFactory;

    protected $fillable = [
        'exam_id',
        'subject_id',
        'question_type',
        'question_text',
        'marks',
        'difficulty_level',
        'order',
        'explanation',
        'metadata'
    ];

    protected $casts = [
        'metadata' => 'array'
    ];

    // Relationships
    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function options()
    {
        return $this->hasMany(QuestionOption::class);
    }

    // Methods
    public function isMcq()
    {
        return $this->question_type === 'mcq';
    }

    public function isTheory()
    {
        return $this->question_type === 'theory';
    }

    public function hasOptions()
    {
        return $this->isMcq() || $this->question_type === 'true_false';
    }
}