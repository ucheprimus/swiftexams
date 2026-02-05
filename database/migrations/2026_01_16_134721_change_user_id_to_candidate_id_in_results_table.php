<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // First, add candidate_id column
        Schema::table('results', function (Blueprint $table) {
            $table->foreignId('candidate_id')->nullable()->after('user_id');
        });
        
        // Copy existing user_id values to candidate_id
        // (Assuming user_id and candidate_id are the same for now)
        DB::statement('UPDATE results SET candidate_id = user_id');
        
        // Make candidate_id not nullable after copying data
        Schema::table('results', function (Blueprint $table) {
            $table->foreignId('candidate_id')->nullable(false)->change();
        });
        
        // Add foreign key constraint for candidate_id
        Schema::table('results', function (Blueprint $table) {
            $table->foreign('candidate_id')->references('id')->on('candidates')->onDelete('cascade');
        });
        
        // Remove the unique constraint that uses user_id
        Schema::table('results', function (Blueprint $table) {
            $table->dropUnique(['exam_id', 'user_id']);
        });
        
        // Add new unique constraint with candidate_id
        Schema::table('results', function (Blueprint $table) {
            $table->unique(['exam_id', 'candidate_id']);
        });
        
        // Drop the old user_id foreign key and column
        Schema::table('results', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropColumn('user_id');
        });
    }

    public function down(): void
    {
        // Reverse the changes if needed
        Schema::table('results', function (Blueprint $table) {
            // Add user_id back
            $table->foreignId('user_id')->nullable()->after('candidate_id');
        });
        
        // Copy data back
        DB::statement('UPDATE results SET user_id = candidate_id');
        
        // Make user_id not nullable
        Schema::table('results', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
        });
        
        // Add foreign key for user_id
        Schema::table('results', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
        
        // Remove unique constraint with candidate_id
        Schema::table('results', function (Blueprint $table) {
            $table->dropUnique(['exam_id', 'candidate_id']);
        });
        
        // Add unique constraint with user_id
        Schema::table('results', function (Blueprint $table) {
            $table->unique(['exam_id', 'user_id']);
        });
        
        // Drop candidate_id
        Schema::table('results', function (Blueprint $table) {
            $table->dropForeign(['candidate_id']);
            $table->dropColumn('candidate_id');
        });
    }
};