<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\ExamAssignment;
use App\Models\Exam;

class ClassesController extends Controller
{
    /**
     * Get all unique classes from the institution's exam assignments
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        
        if (!$user->institution_id) {
            return response()->json([
                'success' => false,
                'message' => 'No institution found for this user'
            ], 400);
        }
        
        try {
            // Method 1: Get classes from exam assignments (most reliable)
            $classes = ExamAssignment::whereHas('exam', function ($query) use ($user) {
                    $query->where('institution_id', $user->institution_id);
                })
                ->whereNotNull('class_name')
                ->where('class_name', '!=', '')
                ->select('class_name')
                ->distinct()
                ->orderBy('class_name')
                ->get()
                ->pluck('class_name')
                ->filter()
                ->values()
                ->toArray();
            
            // If no classes found in assignments, try Method 2: Get from users
            if (empty($classes)) {
                $classes = \App\Models\User::where('institution_id', $user->institution_id)
                    ->whereNotNull('class')
                    ->where('class', '!=', '')
                    ->select('class')
                    ->distinct()
                    ->orderBy('class')
                    ->get()
                    ->pluck('class')
                    ->filter()
                    ->values()
                    ->toArray();
            }
            
            // If still no classes, return common grade levels
            if (empty($classes)) {
                $classes = $this->getDefaultClasses();
            }
            
            // Format the response with proper structure
            $formattedClasses = array_map(function ($class, $index) {
                return [
                    'id' => $index + 1,
                    'name' => $class,
                    'code' => strtoupper(substr(preg_replace('/[^A-Z]/i', '', $class), 0, 3))
                ];
            }, $classes, array_keys($classes));
            
            return response()->json([
                'success' => true,
                'data' => $formattedClasses,
                'count' => count($formattedClasses)
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error fetching classes: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'institution_id' => $user->institution_id,
                'trace' => $e->getTraceAsString()
            ]);
            
            // Return default classes as fallback
            $defaultClasses = $this->getDefaultClasses();
            $formattedDefaultClasses = array_map(function ($class, $index) {
                return [
                    'id' => $index + 1,
                    'name' => $class,
                    'code' => strtoupper(substr(preg_replace('/[^A-Z]/i', '', $class), 0, 3))
                ];
            }, $defaultClasses, array_keys($defaultClasses));
            
            return response()->json([
                'success' => true,
                'data' => $formattedDefaultClasses,
                'count' => count($formattedDefaultClasses),
                'note' => 'Using default class list due to database error'
            ]);
        }
    }
    
    /**
     * Get default class list
     */
    private function getDefaultClasses()
    {
        return [
            'Grade 1',
            'Grade 2', 
            'Grade 3',
            'Grade 4',
            'Grade 5',
            'Grade 6',
            'Grade 7',
            'Grade 8',
            'Grade 9',
            'Grade 10',
            'Grade 11',
            'Grade 12',
            'Form 1',
            'Form 2',
            'Form 3',
            'Form 4',
            'Form 5',
            'Form 6',
            'Year 1',
            'Year 2',
            'Year 3',
            'Year 4',
            'Year 5',
            'Year 6'
        ];
    }
    
    /**
     * Get students by class
     */
    public function getStudentsByClass($className)
    {
        $user = Auth::user();
        
        if (!$user->institution_id) {
            return response()->json([
                'success' => false,
                'message' => 'No institution found for this user'
            ], 400);
        }
        
        try {
            // Get students from the institution who have this class
            $students = \App\Models\User::where('institution_id', $user->institution_id)
                ->where(function ($query) use ($className) {
                    $query->where('class', $className)
                          ->orWhere('class_name', $className);
                })
                ->where('role', 'student')
                ->select('id', 'name', 'email', 'student_id', 'registration_number', 'class')
                ->orderBy('name')
                ->get();
            
            return response()->json([
                'success' => true,
                'data' => $students,
                'count' => $students->count()
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error fetching students by class: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch students',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}