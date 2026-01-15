<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExamAttempt extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'exam_id',
        'student_id',
        'assignment_id',
        'score',
        'status',
        'started_at',
        'submitted_at',
        'time_spent',
        'answers',
        'graded_by',
        'graded_at',
        'feedback',
        'questions_shuffled',
        'options_shuffled',
        'question_order',
        'option_order_mapping',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'started_at' => 'datetime',
        'submitted_at' => 'datetime',
        'graded_at' => 'datetime',
        'score' => 'float',
        'time_spent' => 'integer',
        'answers' => 'array',
        'questions_shuffled' => 'boolean',
        'options_shuffled' => 'boolean',
        'question_order' => 'array',
        'option_order_mapping' => 'array',
    ];

    /**
     * Default attribute values.
     *
     * @var array
     */
    protected $attributes = [
        'questions_shuffled' => false,
        'options_shuffled' => false,
        'status' => 'in_progress',
        'score' => 0,
        'time_spent' => 0,
    ];

    /**
     * Get the exam associated with this attempt.
     */
    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    /**
     * Get the student who made this attempt.
     */
    public function student()
    {
        return $this->belongsTo(Candidate::class, 'student_id');
    }

    /**
     * Get the assignment associated with this attempt.
     */
    public function assignment()
    {
        return $this->belongsTo(ExamAssignment::class, 'assignment_id');
    }

    /**
     * Get the grader who graded this attempt.
     */
    public function grader()
    {
        return $this->belongsTo(User::class, 'graded_by');
    }

    /**
     * Check if the exam was completed.
     */
    public function isCompleted(): bool
    {
        return $this->status === 'completed' || $this->status === 'graded';
    }

    /**
     * Check if the exam is still in progress.
     */
    public function isInProgress(): bool
    {
        return $this->status === 'in_progress';
    }

    /**
     * Check if the exam is graded.
     */
    public function isGraded(): bool
    {
        return $this->status === 'graded';
    }

    /**
     * Get the percentage score.
     */
    public function getPercentageAttribute(): float
    {
        $totalMarks = $this->exam->total_marks ?? 100;
        return $totalMarks > 0 ? ($this->score / $totalMarks) * 100 : 0;
    }

    /**
     * Check if the student passed.
     */
    public function getPassedAttribute(): bool
    {
        $passingMarks = $this->exam->passing_marks ?? 50;
        return $this->score >= $passingMarks;
    }

    /**
     * Get the time remaining for the exam.
     */
    public function getTimeRemainingAttribute(): ?int
    {
        if (!$this->started_at || $this->isCompleted()) {
            return null;
        }

        $duration = $this->assignment->duration_minutes ?? $this->exam->duration ?? 60;
        $elapsedMinutes = now()->diffInMinutes($this->started_at);
        $remaining = $duration - $elapsedMinutes;

        return max(0, $remaining);
    }

    /**
     * Get the question order as an array of IDs.
     */
    public function getQuestionOrderArray(): array
    {
        return $this->question_order ?? [];
    }

    /**
     * Get the option order mapping for a specific question.
     */
    public function getOptionOrderMapping($questionId): array
    {
        $mapping = $this->option_order_mapping ?? [];
        return $mapping[$questionId] ?? [];
    }

    /**
     * Record shuffle information for this attempt.
     */
    public function recordShuffleInfo(bool $questionsShuffled, bool $optionsShuffled, array $questionOrder = [], array $optionMapping = []): void
    {
        $this->update([
            'questions_shuffled' => $questionsShuffled,
            'options_shuffled' => $optionsShuffled,
            'question_order' => $questionOrder,
            'option_order_mapping' => $optionMapping,
        ]);
    }

    /**
     * Get the original question order (before shuffling).
     */
    public function getOriginalQuestionOrder(): array
    {
        if (empty($this->question_order) || !$this->questions_shuffled) {
            return [];
        }

        // Get the inverse mapping to restore original order
        $originalOrder = [];
        foreach ($this->question_order as $position => $questionId) {
            $originalOrder[$questionId] = $position;
        }

        ksort($originalOrder);
        return array_keys($originalOrder);
    }
}