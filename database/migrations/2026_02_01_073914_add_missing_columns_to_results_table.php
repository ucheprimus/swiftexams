<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('results', function (Blueprint $table) {
            // Add missing columns if they don't exist
            if (!Schema::hasColumn('results', 'candidate_id')) {
                $table->unsignedBigInteger('candidate_id')->nullable()->after('user_id');
                $table->foreign('candidate_id')->references('id')->on('candidates')->onDelete('cascade');
            }
            
            if (!Schema::hasColumn('results', 'attempt_id')) {
                $table->unsignedBigInteger('attempt_id')->nullable()->after('exam_id');
                $table->foreign('attempt_id')->references('id')->on('exam_attempts')->onDelete('cascade');
            }
            
            if (!Schema::hasColumn('results', 'assignment_id')) {
                $table->unsignedBigInteger('assignment_id')->nullable()->after('exam_id');
                $table->foreign('assignment_id')->references('id')->on('exam_assignments')->onDelete('set null');
            }
        });
    }

    public function down(): void
    {
        Schema::table('results', function (Blueprint $table) {
            $table->dropForeign(['candidate_id']);
            $table->dropColumn('candidate_id');
            $table->dropForeign(['attempt_id']);
            $table->dropColumn('attempt_id');
            $table->dropForeign(['assignment_id']);
            $table->dropColumn('assignment_id');
        });
    }
};