<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class ExamAttempt extends Model
{
    use HasFactory;

    // Status Constants - ADDED THESE
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED = 'completed';
    const STATUS_SUBMITTED = 'submitted';
    const STATUS_ABANDONED = 'abandoned';
    const STATUS_EXPIRED = 'expired';
    const STATUS_PAUSED = 'paused';

    protected $fillable = [
        'candidate_id',
        'exam_id',
        'assignment_id',
        'subject_id',
        'current_subject_id',
        'status',
        'score',
        'total_marks',
        'passing_marks',
        'started_at',
        'completed_at',
        'last_activity_at',
        'time_spent_seconds',
        'total_duration_seconds',
        'paused_at',
        'pause_count',
        'answers',
        'current_question_index',
        'ip_address',
        'user_agent',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'paused_at' => 'datetime',
        'answers' => 'array',
        'time_spent_seconds' => 'integer',
        'total_duration_seconds' => 'integer',
        'pause_count' => 'integer',
    ];

    // Relationships
    public function candidate()
    {
        return $this->belongsTo(Candidate::class);
    }

    public function exam()
    {
        return $this->belongsTo(Exam::class);
    }

    public function assignment()
    {
        return $this->belongsTo(ExamAssignment::class, 'assignment_id');
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }

    public function currentSubject()
    {
        return $this->belongsTo(Subject::class, 'current_subject_id');
    }

    public function responses()
    {
        return $this->hasMany(ExamResponse::class, 'attempt_id');
    }

    /**
     * Start the exam attempt timer
     */
    public function startTimer()
    {
        if (!$this->started_at) {
            $this->update([
                'started_at' => now(),
                'last_activity_at' => now(),
                'status' => self::STATUS_IN_PROGRESS // UPDATED to use constant
            ]);
        }
    }

    /**
     * Update last activity timestamp (call this on every action)
     */
    public function recordActivity()
    {
        $this->update([
            'last_activity_at' => now()
        ]);
    }

    /**
     * Calculate time remaining in seconds
     * This accounts for time already spent
     */
    public function getTimeRemainingSeconds()
    {
        if (!$this->started_at || $this->status === self::STATUS_COMPLETED) { // UPDATED to use constant
            return 0;
        }

        // Get total duration from assignment
        $totalDuration = $this->total_duration_seconds ?? ($this->assignment->duration_minutes * 60);
        
        // Calculate actual time spent
        $timeSpent = $this->calculateActualTimeSpent();
        
        // Time remaining = total duration - time spent
        $remaining = max(0, $totalDuration - $timeSpent);
        
        return $remaining;
    }

    /**
     * Calculate actual time spent (excluding pauses/inactivity)
     */
    public function calculateActualTimeSpent()
    {
        if (!$this->started_at) {
            return 0;
        }

        // If exam is completed, use the recorded time
        if ($this->status === self::STATUS_COMPLETED && $this->completed_at) { // UPDATED to use constant
            return $this->time_spent_seconds;
        }

        // Calculate time from start to last activity
        $startTime = $this->started_at;
        $endTime = $this->last_activity_at ?? now();
        
        $timeSpent = $startTime->diffInSeconds($endTime);
        
        // Update the stored time_spent_seconds
        $this->updateQuietly(['time_spent_seconds' => $timeSpent]);
        
        return $timeSpent;
    }

    /**
     * Check if time has expired
     */
    public function hasTimeExpired()
    {
        return $this->getTimeRemainingSeconds() <= 0;
    }

    /**
     * Auto-submit if time expired
     */
    public function autoSubmitIfExpired()
    {
        if ($this->hasTimeExpired() && $this->status === self::STATUS_IN_PROGRESS) { // UPDATED to use constant
            $this->update([
                'status' => self::STATUS_COMPLETED, // UPDATED to use constant
                'completed_at' => now(),
                'time_spent_seconds' => $this->total_duration_seconds ?? ($this->assignment->duration_minutes * 60)
            ]);
            
            return true;
        }
        
        return false;
    }

    /**
     * Get time remaining in human-readable format
     */
    public function getTimeRemainingFormatted()
    {
        $seconds = $this->getTimeRemainingSeconds();
        
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $secs = $seconds % 60;
        
        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $secs);
        }
        
        return sprintf('%02d:%02d', $minutes, $secs);
    }

    /**
     * Initialize time tracking when attempt is created
     */
    protected static function booted()
    {
        static::creating(function ($attempt) {
            if ($attempt->assignment) {
                $attempt->total_duration_seconds = $attempt->assignment->duration_minutes * 60;
            }
        });
    }

    /**
     * Pause tracking (for logout or inactivity)
     */
    public function pauseTimer()
    {
        if ($this->status === self::STATUS_IN_PROGRESS && !$this->paused_at) { // UPDATED to use constant
            $this->update([
                'paused_at' => now(),
                'pause_count' => $this->pause_count + 1,
                'time_spent_seconds' => $this->calculateActualTimeSpent()
            ]);
        }
    }

    /**
     * Resume tracking (for login)
     */
    public function resumeTimer()
    {
        if ($this->paused_at) {
            $this->update([
                'paused_at' => null,
                'last_activity_at' => now()
            ]);
        }
    }

    /**
     * Get all available statuses (optional helper method)
     */
    public static function getStatuses()
    {
        return [
            self::STATUS_IN_PROGRESS => 'In Progress',
            self::STATUS_COMPLETED => 'Completed',
            self::STATUS_SUBMITTED => 'Submitted',
            self::STATUS_ABANDONED => 'Abandoned',
            self::STATUS_EXPIRED => 'Expired',
            self::STATUS_PAUSED => 'Paused',
        ];
    }


    /**
 * Calculate time remaining (alias for getTimeRemainingSeconds for backward compatibility)
 */
public function calculateTimeRemaining()
{
    return $this->getTimeRemainingSeconds();
}
}