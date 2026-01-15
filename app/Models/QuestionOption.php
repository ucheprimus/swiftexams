<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QuestionOption extends Model
{
    use HasFactory;

    protected $fillable = [
        'question_id',
        'option_letter',
        'option_text',
        'is_correct',
        'order',
        'metadata'
    ];

    protected $casts = [
        'is_correct' => 'boolean',
        'metadata' => 'array'
    ];

    // Relationships
    public function question()
    {
        return $this->belongsTo(Question::class);
    }

    // Scopes
    public function scopeCorrect($query)
    {
        return $query->where('is_correct', true);
    }
}