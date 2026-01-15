<?php



namespace App\Services;

use App\Models\Exam;
use App\Models\ExamAssignment;
use App\Models\Question;
use Illuminate\Support\Facades\Cache;

class ExamShuffleService
{
    /**
     * Get shuffled exam questions for a specific candidate
     */
    public function getShuffledExam(Exam $exam, ExamAssignment $assignment, $candidateId)
    {
        $cacheKey = "exam_{$exam->id}_assignment_{$assignment->id}_candidate_{$candidateId}_questions";
        
        // Check if we already have shuffled questions cached
        $shuffledQuestions = Cache::get($cacheKey);
        
        if (!$shuffledQuestions) {
            // Get all questions for this exam
            $questions = Question::where('exam_id', $exam->id)
                ->with(['options' => function($query) {
                    $query->orderBy('position');
                }])
                ->orderBy('position')
                ->get();
            
            $shuffledQuestions = $this->applyShuffleRules($questions, $assignment, $candidateId);
            
            // Cache for the duration of the exam
            $cacheDuration = $assignment->duration_minutes * 60; // seconds
            Cache::put($cacheKey, $shuffledQuestions, $cacheDuration);
        }
        
        return $shuffledQuestions;
    }
    
    /**
     * Apply shuffle rules based on assignment settings
     */
    private function applyShuffleRules($questions, $assignment, $candidateId)
    {
        $shuffledQuestions = $questions->toArray();
        
        // Shuffle questions if enabled
        if ($assignment->shuffle_questions) {
            $shuffledQuestions = $this->shuffleArray($shuffledQuestions, $candidateId);
        }
        
        // Shuffle options within each question if enabled
        if ($assignment->shuffle_options) {
            foreach ($shuffledQuestions as &$question) {
                if (isset($question['options']) && is_array($question['options'])) {
                    $question['options'] = $this->shuffleArray($question['options'], $candidateId . '_' . $question['id']);
                    
                    // Mark correct option after shuffling
                    foreach ($question['options'] as &$option) {
                        // We need to preserve which option is correct
                        $option['is_correct_after_shuffle'] = $option['is_correct'] ?? false;
                    }
                }
            }
        }
        
        return $shuffledQuestions;
    }
    
    /**
     * Deterministic shuffle based on candidate ID and question ID
     * Ensures each candidate gets the same shuffle every time
     */
    private function shuffleArray($array, $seed)
    {
        // Convert to array if it's a collection
        if (is_object($array) && method_exists($array, 'toArray')) {
            $array = $array->toArray();
        }
        
        // Use seed for deterministic shuffling
        mt_srand(crc32($seed));
        
        // Fisher-Yates shuffle
        for ($i = count($array) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            $temp = $array[$i];
            $array[$i] = $array[$j];
            $array[$j] = $temp;
        }
        
        mt_srand(); // Reset random seed
        
        return $array;
    }
    
    /**
     * Get the correct answer mapping after shuffling
     */
    public function getCorrectAnswerMapping($questions, $assignment)
    {
        $mapping = [];
        
        foreach ($questions as $question) {
            if (isset($question['options']) && is_array($question['options'])) {
                $correctOptionIndex = null;
                foreach ($question['options'] as $index => $option) {
                    if ($option['is_correct_after_shuffle'] ?? $option['is_correct'] ?? false) {
                        $correctOptionIndex = $index;
                        break;
                    }
                }
                
                $mapping[$question['id']] = [
                    'question_id' => $question['id'],
                    'correct_option_id' => $question['options'][$correctOptionIndex]['id'] ?? null,
                    'correct_option_index' => $correctOptionIndex,
                ];
            }
        }
        
        return $mapping;
    }
}