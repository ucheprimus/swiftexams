<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreExamRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Uses Spatie Permission package for role checking
     */
    public function authorize()
    {
        // Check if user has one of the required roles using Spatie
        return auth()->check() && 
               auth()->user()->hasAnyRole(['admin', 'examiner', 'super-admin']);
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules()
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'subject_id' => 'nullable|exists:subjects,id', // nullable for multi-subject exams
            'exam_type' => 'required|in:objective,theory,mixed',
            'duration' => 'required|integer|min:1|max:720', // Max 12 hours
            'total_marks' => 'required|integer|min:1|max:10000',
            'passing_marks' => 'required|integer|min:0|lte:total_marks',
            'instructions' => 'nullable|string|max:10000',
            'scheduled_at' => 'required|date|after_or_equal:now',
            'ends_at' => 'nullable|date|after:scheduled_at',
            'is_multi_subject' => 'nullable|boolean',
            
            // For file upload (when using import)
            'file' => 'nullable|file|mimes:docx,doc|max:20480', // 20MB max
            
            // For multi-subject exams
            'subjects' => 'nullable|array',
            'subjects.*.id' => 'required_with:subjects|exists:subjects,id',
            'subjects.*.marks_per_question' => 'nullable|integer|min:1',
            'subjects.*.negative_marks' => 'nullable|integer|min:0',
        ];
    }

    /**
     * Get custom validation messages
     */
    public function messages()
    {
        return [
            'title.required' => 'Exam title is required',
            'title.max' => 'Exam title cannot exceed 255 characters',
            'passing_marks.lte' => 'Passing marks cannot exceed total marks',
            'scheduled_at.after_or_equal' => 'Scheduled date must be in the future or today',
            'ends_at.after' => 'End date must be after the scheduled date',
            'file.mimes' => 'Only Word documents (.docx, .doc) are allowed',
            'file.max' => 'File size cannot exceed 20MB',
            'subject_id.exists' => 'The selected subject does not exist',
            'subjects.*.id.exists' => 'One or more selected subjects do not exist',
        ];
    }

    /**
     * Get custom attributes for validator errors
     */
    public function attributes()
    {
        return [
            'scheduled_at' => 'schedule date',
            'ends_at' => 'end date',
            'total_marks' => 'total marks',
            'passing_marks' => 'passing marks',
            'subject_id' => 'subject',
        ];
    }

    /**
     * Prepare the data for validation
     */
    protected function prepareForValidation()
    {
        // Set default values
        $data = [];

        // If file is uploaded, mark as multi-subject by default
        if ($this->hasFile('file')) {
            $data['is_multi_subject'] = true;
        }

        // Set defaults for optional fields
        if (!$this->has('is_multi_subject')) {
            $data['is_multi_subject'] = false;
        }

        if (count($data) > 0) {
            $this->merge($data);
        }
    }

    /**
     * Get validated data with additional processing
     */
    public function validated($key = null, $default = null)
    {
        $validated = parent::validated($key, $default);

        // Add created_by automatically
        $validated['created_by'] = auth()->id();

        // Set default values
        if (!isset($validated['is_published'])) {
            $validated['is_published'] = false;
        }

        return $validated;
    }
}