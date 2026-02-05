<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Exam extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'institution_id',  // ADDED THIS
        'title',
        'description',
        'subject_id',
        'exam_type',
        'duration',
        'total_marks',
        'passing_marks',
        'instructions',
        'is_published',
        'scheduled_at',
        'ends_at',
        'created_by',
        'is_multi_subject',
        'exam_file_path',
        'exam_file_name',
        'exam_file_type',
        'parsing_status',
        'parsing_error',
        'file_analysis'
    ];

    protected $casts = [
        'is_published' => 'boolean',
        'is_multi_subject' => 'boolean',
        'scheduled_at' => 'datetime',
        'ends_at' => 'datetime',
        'file_analysis' => 'array'
    ];

    // Appends computed attributes
    protected $appends = [
        'passing_percentage',
        'exam_file_url',
        'subjects_count',
        'questions_count',
        'summary',
        'upload_info',
        'is_active',
        'can_edit',
        'is_ready_for_publishing'
    ];

    // Relationships
    public function institution()
    {
        return $this->belongsTo(Institution::class);
    }

    public function subject()
    {
        return $this->belongsTo(Subject::class);
    }



    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions()
    {
        return $this->hasMany(Question::class);
    }

    public function results()
    {
        return $this->hasMany(Result::class);
    }

    // Scopes
    public function scopePublished($query)
    {
        return $query->where('is_published', true)
            ->where('scheduled_at', '<=', now());
    }

    public function scopeBySubject($query, $subjectId)
    {
        return $query->where('subject_id', $subjectId);
    }

    public function scopeByType($query, $type)
    {
        return $query->where('exam_type', $type);
    }

    public function scopeSearch($query, $search)
    {
        return $query->where(function ($q) use ($search) {
            $q->where('title', 'LIKE', "%{$search}%")
                ->orWhere('description', 'LIKE', "%{$search}%");
        });
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('created_by', $userId)
                ->orWhere('is_published', true);
        });
    }

    public function scopeMultiSubject($query)
    {
        return $query->where('is_multi_subject', true);
    }

    public function scopeSingleSubject($query)
    {
        return $query->where('is_multi_subject', false);
    }

    // Computed Attributes
    public function getPassingPercentageAttribute()
    {
        if ($this->total_marks > 0) {
            return round(($this->passing_marks / $this->total_marks) * 100, 2);
        }
        return 0;
    }

    public function getIsActiveAttribute()
    {
        if (!$this->is_published) {
            return false;
        }

        $now = now();
        if ($now < $this->scheduled_at) {
            return false; // Not started yet
        }

        if ($this->ends_at && $now > $this->ends_at) {
            return false; // Ended
        }

        return true;
    }

    public function getExamFileUrlAttribute()
    {
        if ($this->exam_file_path) {
            return asset('storage/' . $this->exam_file_path);
        }
        return null;
    }

    public function getSubjectsCountAttribute()
    {
        if ($this->is_multi_subject) {
            return $this->subjects()->count();
        }
        return $this->subject_id ? 1 : 0;
    }

    public function getQuestionsCountAttribute()
    {
        return $this->questions()->count();
    }

    public function getCanEditAttribute()
    {
        // Cannot edit if exam is published or if parsing is in progress
        return !$this->is_published && $this->parsing_status !== 'parsing';
    }

    public function getIsReadyForPublishingAttribute()
    {
        return $this->parsing_status === 'parsed' &&
            $this->questions()->count() > 0 &&
            !$this->is_published;
    }


    // In Exam model
    public function getSummaryAttribute()
    {
        if ($this->is_multi_subject) {
            $subjectCount = $this->subjects()->count();
            $questionCount = $this->questions()->count();
            return "{$subjectCount} subjects, {$questionCount} questions";
        }

        // Return subject name if available
        return $this->subject ? $this->subject->name : 'No subject';
    }

    // Add this method to get a display subject name
    public function getDisplaySubjectAttribute()
    {
        if ($this->is_multi_subject) {
            $count = $this->subjects()->count();
            if ($count === 0) return 'No Subjects';

            // Get first subject name
            $firstSubject = $this->subjects()->first();
            if ($count === 1) return $firstSubject->name;

            return $firstSubject->name . ' + ' . ($count - 1) . ' more';
        }

        return $this->subject ? $this->subject->name : 'No Subject';
    }

    public function getUploadInfoAttribute()
    {
        if (!$this->exam_file_name) {
            return null;
        }

        return [
            'file_name' => $this->exam_file_name,
            'file_size' => $this->file_analysis['file_size'] ?? 0,
            'uploaded_at' => $this->file_analysis['uploaded_at'] ?? null,
            'parsing_status' => $this->parsing_status,
            'has_error' => $this->parsing_status === 'failed',
            'error' => $this->parsing_error
        ];
    }

    // Methods for authorization (using Spatie Permission)
    public function canView($user)
    {
        // Owner can view
        if ($this->created_by === $user->id) {
            return true;
        }

        // Admin/examiner can view
        if ($user->hasAnyRole(['admin', 'examiner', 'super-admin'])) {
            return true;
        }

        // Others can view if published
        return $this->is_published;
    }

    public function canEdit($user)
    {
        // Owner can edit if not published
        if ($this->created_by === $user->id && !$this->is_published) {
            return true;
        }

        // Admin/examiner can edit
        return $user->hasAnyRole(['admin', 'examiner', 'super-admin']);
    }

    public function canDelete($user)
    {
        // Same as edit permissions
        return $this->canEdit($user);
    }

    public function canPublish($user)
    {
        // Must be ready for publishing
        if (!$this->getIsReadyForPublishingAttribute()) {
            return false;
        }

        // Owner or admin/examiner can publish
        return $this->created_by === $user->id ||
            $user->hasAnyRole(['admin', 'examiner', 'super-admin']);
    }

    // Add this to your Exam model
    public function attempts()
    {
        return $this->hasMany(ExamAttempt::class);
    }




    // Many-to-Many: All subjects in this exam (for multi-subject exams)
    public function subjects()
    {
        return $this->belongsToMany(
            Subject::class,
            'exam_subjects',
            'exam_id',
            'subject_id'
        )->withPivot('subject_order', 'marks_per_question', 'negative_marks')
         ->withTimestamps()
         ->orderBy('exam_subjects.subject_order');
    }


    // Has many assignments
    public function assignments()
    {
        return $this->hasMany(ExamAssignment::class);
    }
}
