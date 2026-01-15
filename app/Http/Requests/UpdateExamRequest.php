<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExamRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Uses Spatie Permission package for role checking
     */
    public function authorize(): bool
    {
        $exam = $this->route('exam'); // Get exam from route parameter
        $user = auth()->user();

        if (!$user) {
            return false;
        }

        // Super admin, admin, or examiner can update any exam
        if ($user->hasAnyRole(['super-admin', 'admin', 'examiner'])) {
            return true;
        }

        // Owner can update their own exam if it's not published
        if ($exam && $exam->created_by === $user->id && !$exam->is_published) {
            return true;
        }

        return false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $exam = $this->route('exam');

        return [
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'subject_id' => [
                'nullable',
                Rule::exists('subjects', 'id')->where(function ($query) {
                    $query->where('is_active', true);
                })
            ],
            'exam_type' => 'sometimes|required|in:objective,theory,mixed',
            'duration' => 'sometimes|required|integer|min:1|max:720',
            'total_marks' => 'sometimes|required|integer|min:1|max:10000',
            'passing_marks' => [
                'sometimes',
                'required',
                'integer',
                'min:0',
                function ($attribute, $value, $fail) {
                    $totalMarks = $this->input('total_marks') ?? $this->route('exam')->total_marks;
                    if ($value > $totalMarks) {
                        $fail('Passing marks cannot exceed total marks.');
                    }
                },
            ],
            'instructions' => 'nullable|string|max:10000',
            'scheduled_at' => [
                'sometimes',
                'required',
                'date',
                function ($attribute, $value, $fail) use ($exam) {
                    // If exam is already published, don't allow changing to past date
                    if ($exam && $exam->is_published && strtotime($value) < time()) {
                        $fail('Cannot change schedule to a past date for published exam.');
                    } elseif (!$exam || !$exam->is_published) {
                        // For unpublished exams, must be in future
                        if (strtotime($value) < time()) {
                            $fail('Scheduled date must be in the future.');
                        }
                    }
                }
            ],
            'ends_at' => [
                'nullable',
                'date',
                function ($attribute, $value, $fail) {
                    $scheduledAt = $this->input('scheduled_at') ?? $this->route('exam')->scheduled_at;
                    if ($value && strtotime($value) <= strtotime($scheduledAt)) {
                        $fail('End date must be after the scheduled date.');
                    }
                }
            ],
            'is_published' => [
                'sometimes',
                'boolean',
                function ($attribute, $value, $fail) use ($exam) {
                    // Cannot publish exam that's still being parsed
                    if ($value && $exam && $exam->parsing_status !== 'parsed' && $exam->parsing_status !== null) {
                        $fail('Cannot publish exam that is still being parsed or has parsing errors.');
                    }
                    // Cannot publish exam with no questions
                    if ($value && $exam && $exam->questions()->count() === 0) {
                        $fail('Cannot publish exam with no questions.');
                    }
                }
            ],
            'is_multi_subject' => 'sometimes|boolean',
            
            // For multi-subject updates
            'subjects' => 'nullable|array',
            'subjects.*.id' => 'required_with:subjects|exists:subjects,id',
            'subjects.*.marks_per_question' => 'nullable|integer|min:1',
            'subjects.*.negative_marks' => 'nullable|integer|min:0',
        ];
    }

    /**
     * Get custom validation messages
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Exam title is required',
            'title.max' => 'Exam title cannot exceed 255 characters',
            'passing_marks.lte' => 'Passing marks cannot exceed total marks',
            'scheduled_at.after_or_equal' => 'Scheduled date must be in the future',
            'ends_at.after' => 'End date must be after the scheduled date',
            'subject_id.exists' => 'The selected subject does not exist or is inactive',
            'is_published.boolean' => 'Published status must be true or false',
        ];
    }

    /**
     * Get custom attributes for validator errors
     */
    public function attributes(): array
    {
        return [
            'scheduled_at' => 'schedule date',
            'ends_at' => 'end date',
            'total_marks' => 'total marks',
            'passing_marks' => 'passing marks',
            'subject_id' => 'subject',
            'is_published' => 'publish status',
        ];
    }

    /**
     * Handle a failed authorization attempt.
     */
    protected function failedAuthorization()
    {
        $exam = $this->route('exam');
        
        if (!auth()->check()) {
            throw new \Illuminate\Auth\AuthenticationException('You must be logged in to update exams.');
        }

        if ($exam && $exam->is_published && $exam->created_by === auth()->id()) {
            throw new \Illuminate\Auth\Access\AuthorizationException(
                'Cannot update published exams. Please unpublish first or contact an administrator.'
            );
        }

        throw new \Illuminate\Auth\Access\AuthorizationException(
            'You do not have permission to update this exam. Required roles: admin, examiner, or super-admin'
        );
    }

    /**
     * Prepare the data for validation
     */
    protected function prepareForValidation()
    {
        $exam = $this->route('exam');
        
        // Prevent certain fields from being updated if exam is published
        if ($exam && $exam->is_published) {
            // Remove fields that shouldn't be changed for published exams
            $protectedFields = ['exam_type', 'total_marks', 'passing_marks', 'duration'];
            foreach ($protectedFields as $field) {
                if ($this->has($field)) {
                    $this->request->remove($field);
                }
            }
        }
    }
}