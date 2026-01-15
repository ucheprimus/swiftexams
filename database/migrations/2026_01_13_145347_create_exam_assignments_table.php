<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
    
        // Update your create_exam_assignments_table migration

Schema::create('exam_assignments', function (Blueprint $table) {
    $table->id();
    $table->foreignId('exam_id')->constrained()->onDelete('cascade');
    $table->string('class_name'); // The class from candidates table
    $table->foreignId('institution_id')->constrained()->onDelete('cascade');
    $table->dateTime('start_date');
    $table->dateTime('end_date');
    $table->integer('duration_minutes');
    $table->enum('status', ['draft', 'scheduled', 'active', 'completed', 'cancelled'])->default('draft');
    
    // Shuffle options
    $table->boolean('shuffle_questions')->default(false);
    $table->boolean('shuffle_options')->default(false);
    $table->boolean('randomize_question_order')->default(false);
    $table->json('shuffle_settings')->nullable(); // For advanced shuffle rules
    
    // Licensing columns
    $table->integer('subject_count')->default(1);
    $table->integer('candidate_count');
    $table->integer('pin_required');
    $table->integer('pins_consumed')->default(0);
    $table->boolean('is_published')->default(false);
    $table->boolean('is_licensed')->default(false);
    
    // Tracking
    $table->timestamp('published_at')->nullable();
    $table->foreignId('published_by')->nullable()->constrained('users');
    
    $table->timestamps();
    
    $table->unique(['exam_id', 'class_name', 'institution_id']);
    $table->index(['class_name', 'institution_id']);
    $table->index('status');
    $table->index('is_published');
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('exam_assignments');
    }
};
