<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExamSession extends Model
{
    protected $fillable = [
        'candidate_id',
        'exam_id',
        'exam_assignment_id',
        'session_code',
        'started_at',
        'ended_at',
        'status',
        'time_spent_seconds',
        'answers',
        'total_score',
        'percentage',
        'grade',
        'is_passed',
        'detailed_results',
        'notes',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
        'answers' => 'array',
        'detailed_results' => 'array',
        'is_passed' => 'boolean',
    ];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Candidate::class);
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(ExamAssignment::class);
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($session) {
            if (empty($session->session_code)) {
                $session->session_code = self::generateSessionCode();
            }
        });
    }

    public static function generateSessionCode(): string
    {
        do {
            $code = 'SESS-' . strtoupper(substr(md5(uniqid()), 0, 10));
        } while (self::where('session_code', $code)->exists());

        return $code;
    }
}