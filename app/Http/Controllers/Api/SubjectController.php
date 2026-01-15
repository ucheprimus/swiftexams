<?php

namespace App\Http\Controllers\Api;



use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SubjectController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    public function index(Request $request)
    {
        try {
            $subjects = Subject::query();
            
            // Filter by active status if requested
            if ($request->has('active_only') && $request->boolean('active_only')) {
                $subjects->active();
            }
            
            // Search functionality
            if ($request->has('search')) {
                $subjects->search($request->search);
            }
            
            $subjects = $subjects->orderBy('name')->get();
            
            return response()->json([
                'success' => true,
                'data' => $subjects
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch subjects',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:subjects,name',
            'code' => 'required|string|max:50|unique:subjects,code',
            'description' => 'nullable|string',
            'color' => 'nullable|string|max:7'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Check user permissions (admin or teacher)
            if (!in_array(auth()->user()->role, ['admin', 'teacher'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to create subjects'
                ], 403);
            }

            $subject = Subject::create([
                'name' => $request->name,
                'code' => strtoupper($request->code),
                'description' => $request->description,
                'color' => $request->color ?? '#3B82F6',
                'is_active' => true
            ]);

            return response()->json([
                'success' => true,
                'data' => $subject,
                'message' => 'Subject created successfully'
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to create subject',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function show($id)
    {
        try {
            $subject = Subject::findOrFail($id);
            
            return response()->json([
                'success' => true,
                'data' => $subject
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Subject not found'
            ], 404);
        }
    }

    public function update(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:subjects,name,' . $id,
            'code' => 'required|string|max:50|unique:subjects,code,' . $id,
            'description' => 'nullable|string',
            'color' => 'nullable|string|max:7',
            'is_active' => 'boolean'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            // Check user permissions
            if (!in_array(auth()->user()->role, ['admin', 'teacher'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to update subjects'
                ], 403);
            }

            $subject = Subject::findOrFail($id);
            
            $subject->update([
                'name' => $request->name,
                'code' => strtoupper($request->code),
                'description' => $request->description,
                'color' => $request->color ?? $subject->color,
                'is_active' => $request->has('is_active') ? $request->is_active : $subject->is_active
            ]);

            return response()->json([
                'success' => true,
                'data' => $subject,
                'message' => 'Subject updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update subject',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function destroy($id)
    {
        try {
            // Check user permissions (admin only for deletion)
            if (auth()->user()->role !== 'admin') {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to delete subjects'
                ], 403);
            }

            $subject = Subject::findOrFail($id);
            
            // Check if subject has exams
            if ($subject->exams()->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete subject that has exams. Delete exams first.'
                ], 400);
            }

            $subject->delete();

            return response()->json([
                'success' => true,
                'message' => 'Subject deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete subject'
            ], 500);
        }
    }

    public function toggleStatus($id)
    {
        try {
            // Check user permissions
            if (!in_array(auth()->user()->role, ['admin', 'teacher'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to modify subject status'
                ], 403);
            }

            $subject = Subject::findOrFail($id);
            $subject->update([
                'is_active' => !$subject->is_active
            ]);

            return response()->json([
                'success' => true,
                'data' => $subject,
                'message' => 'Subject ' . ($subject->is_active ? 'activated' : 'deactivated') . ' successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update subject status'
            ], 500);
        }
    }

    public function activeSubjects()
    {
        try {
            $subjects = Subject::active()->orderBy('name')->get();
            
            return response()->json([
                'success' => true,
                'data' => $subjects
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch active subjects'
            ], 500);
        }
    }
}