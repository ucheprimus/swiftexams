<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('exam_attempts', function (Blueprint $table) {
            // Check and add missing columns
            if (!Schema::hasColumn('exam_attempts', 'last_activity_at')) {
                $table->timestamp('last_activity_at')->nullable()->after('started_at');
            }
            
            // Add time_spent_seconds if it doesn't exist
            // Note: You already have 'time_spent' - you might want to rename or use it
            if (!Schema::hasColumn('exam_attempts', 'time_spent_seconds')) {
                $table->integer('time_spent_seconds')->default(0)->after('last_activity_at');
            }
            
            if (!Schema::hasColumn('exam_attempts', 'total_duration_seconds')) {
                $table->integer('total_duration_seconds')->nullable();
            }
            
            if (!Schema::hasColumn('exam_attempts', 'paused_at')) {
                $table->timestamp('paused_at')->nullable();
            }
            
            if (!Schema::hasColumn('exam_attempts', 'pause_count')) {
                $table->integer('pause_count')->default(0);
            }
        });
        
        // Populate total_duration_seconds from existing duration_minutes
        if (Schema::hasColumn('exam_attempts', 'duration_minutes') && 
            Schema::hasColumn('exam_attempts', 'total_duration_seconds')) {
            DB::statement("
                UPDATE exam_attempts 
                SET total_duration_seconds = duration_minutes * 60 
                WHERE total_duration_seconds IS NULL 
                AND duration_minutes IS NOT NULL
            ");
        }
        
        // If time_spent exists, copy its value to time_spent_seconds
        if (Schema::hasColumn('exam_attempts', 'time_spent') && 
            Schema::hasColumn('exam_attempts', 'time_spent_seconds')) {
            // You need to check the type of time_spent first
            // Assuming it's already in seconds or can be converted
            DB::statement("
                UPDATE exam_attempts 
                SET time_spent_seconds = COALESCE(time_spent, 0)
                WHERE time_spent_seconds = 0
            ");
        }
        
        // Set last_activity_at for active/completed attempts
        if (Schema::hasColumn('exam_attempts', 'last_activity_at')) {
            DB::statement("
                UPDATE exam_attempts 
                SET last_activity_at = COALESCE(updated_at, created_at)
                WHERE last_activity_at IS NULL 
                AND status IN ('in_progress', 'completed')
            ");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('exam_attempts', function (Blueprint $table) {
            // Only drop the columns we added
            $columns = [
                'last_activity_at', 
                'time_spent_seconds',
                'total_duration_seconds',
                'paused_at',
                'pause_count'
            ];
            
            foreach ($columns as $column) {
                if (Schema::hasColumn('exam_attempts', $column)) {
                    $table->dropColumn($column);
                }
            }
            
            // Don't drop started_at since it existed before
        });
    }
};