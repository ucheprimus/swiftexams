<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_attempts', function (Blueprint $table) {
            // Add timer tracking columns if they don't exist
            if (!Schema::hasColumn('exam_attempts', 'last_activity_at')) {
                $table->timestamp('last_activity_at')->nullable()->after('completed_at');
            }
            
            if (!Schema::hasColumn('exam_attempts', 'time_spent_seconds')) {
                $table->integer('time_spent_seconds')->default(0)->after('duration_minutes');
            }
            
            if (!Schema::hasColumn('exam_attempts', 'total_duration_seconds')) {
                $table->integer('total_duration_seconds')->nullable()->after('time_spent_seconds');
            }
            
            if (!Schema::hasColumn('exam_attempts', 'paused_at')) {
                $table->timestamp('paused_at')->nullable()->after('completed_at');
            }
            
            if (!Schema::hasColumn('exam_attempts', 'pause_count')) {
                $table->integer('pause_count')->default(0)->after('paused_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('exam_attempts', function (Blueprint $table) {
            $table->dropColumn([
                'last_activity_at',
                'time_spent_seconds',
                'total_duration_seconds',
                'paused_at',
                'pause_count'
            ]);
        });
    }
};