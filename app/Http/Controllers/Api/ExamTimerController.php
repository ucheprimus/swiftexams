<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamAttempt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ExamTimerController extends Controller
{
    /**
     * Get current timer status for an exam attempt
     */
    public function getTimerStatus($attemptId)
    {
        try {
            $attempt = ExamAttempt::with(['assignment', 'exam'])
                ->findOrFail($attemptId);

            // Verify ownership
            $candidate = auth()->guard('candidate')->user();
            if ($attempt->candidate_id !== $candidate->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Check if time expired and auto-submit if needed
            if ($attempt->autoSubmitIfExpired()) {
                return response()->json([
                    'success' => true,
                    'time_expired' => true,
                    'message' => 'Time has expired. Exam auto-submitted.',
                    'data' => [
                        'status' => 'completed',
                        'time_remaining_seconds' => 0,
                        'time_remaining_formatted' => '00:00'
                    ]
                ]);
            }

            // Update last activity
            $attempt->recordActivity();

            return response()->json([
                'success' => true,
                'time_expired' => false,
                'data' => [
                    'attempt_id' => $attempt->id,
                    'status' => $attempt->status,
                    'started_at' => $attempt->started_at,
                    'time_remaining_seconds' => $attempt->getTimeRemainingSeconds(),
                    'time_remaining_formatted' => $attempt->getTimeRemainingFormatted(),
                    'time_spent_seconds' => $attempt->time_spent_seconds,
                    'total_duration_seconds' => $attempt->total_duration_seconds,
                    'is_paused' => $attempt->paused_at !== null,
                    'last_activity_at' => $attempt->last_activity_at
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Timer status error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get timer status'
            ], 500);
        }
    }

    /**
     * Record activity heartbeat (call this every 30 seconds from frontend)
     */
    public function recordHeartbeat(Request $request, $attemptId)
    {
        try {
            $attempt = ExamAttempt::findOrFail($attemptId);

            // Verify ownership
            $candidate = auth()->guard('candidate')->user();
            if ($attempt->candidate_id !== $candidate->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Check if time expired
            if ($attempt->autoSubmitIfExpired()) {
                return response()->json([
                    'success' => true,
                    'time_expired' => true,
                    'should_submit' => true
                ]);
            }

            // Update activity
            $attempt->recordActivity();

            return response()->json([
                'success' => true,
                'time_expired' => false,
                'time_remaining_seconds' => $attempt->getTimeRemainingSeconds()
            ]);

        } catch (\Exception $e) {
            Log::error('Heartbeat error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to record heartbeat'
            ], 500);
        }
    }

    /**
     * Pause timer (called on logout)
     */
    public function pauseTimer($attemptId)
    {
        try {
            $attempt = ExamAttempt::findOrFail($attemptId);

            $candidate = auth()->guard('candidate')->user();
            if ($attempt->candidate_id !== $candidate->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            $attempt->pauseTimer();

            return response()->json([
                'success' => true,
                'message' => 'Timer paused',
                'time_spent_seconds' => $attempt->time_spent_seconds
            ]);

        } catch (\Exception $e) {
            Log::error('Pause timer error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to pause timer'
            ], 500);
        }
    }

    /**
     * Resume timer (called on login)
     */
    public function resumeTimer($attemptId)
    {
        try {
            $attempt = ExamAttempt::findOrFail($attemptId);

            $candidate = auth()->guard('candidate')->user();
            if ($attempt->candidate_id !== $candidate->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized'
                ], 403);
            }

            // Check if time expired
            if ($attempt->autoSubmitIfExpired()) {
                return response()->json([
                    'success' => false,
                    'time_expired' => true,
                    'message' => 'Exam time has expired'
                ]);
            }

            $attempt->resumeTimer();

            return response()->json([
                'success' => true,
                'message' => 'Timer resumed',
                'time_remaining_seconds' => $attempt->getTimeRemainingSeconds(),
                'time_remaining_formatted' => $attempt->getTimeRemainingFormatted()
            ]);

        } catch (\Exception $e) {
            Log::error('Resume timer error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to resume timer'
            ], 500);
        }
    }
}