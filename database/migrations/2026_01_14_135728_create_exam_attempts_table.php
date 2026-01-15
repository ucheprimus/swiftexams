<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_attempts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('exam_id');
            $table->unsignedBigInteger('assignment_id')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->integer('duration_minutes')->default(60);
            $table->integer('total_questions')->default(0);
            $table->integer('questions_attempted')->default(0);
            $table->integer('correct_answers')->default(0);
            $table->decimal('score', 5, 2)->default(0);
            
            // SHUFFLE COLUMNS - Define them ONCE here
            $table->boolean('questions_shuffled')->default(false);
            $table->boolean('options_shuffled')->default(false);
            $table->json('question_order')->nullable();
            $table->json('option_order_mapping')->nullable();
            
            $table->enum('status', ['in_progress', 'completed', 'expired', 'abandoned'])->default('in_progress');
            $table->json('answers')->nullable();
            $table->timestamps();
            $table->softDeletes();

            // Foreign keys
            $table->foreign('candidate_id')->references('id')->on('candidates')->onDelete('cascade');
            $table->foreign('exam_id')->references('id')->on('exams')->onDelete('cascade');
            $table->foreign('assignment_id')->references('id')->on('exam_assignments')->onDelete('set null');
            
            // Indexes
            $table->index(['questions_shuffled', 'options_shuffled']);
            $table->index(['status', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_attempts');
    }
};