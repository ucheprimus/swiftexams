<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->onDelete('cascade');
            $table->foreignId('subject_id')->nullable()->constrained()->onDelete('set null');
            $table->enum('question_type', ['mcq', 'theory', 'true_false'])->default('mcq');
            $table->text('question_text');
            $table->integer('marks')->default(1);
            $table->enum('difficulty_level', ['easy', 'medium', 'hard'])->default('medium');
            $table->integer('order')->default(0);
            $table->text('explanation')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            
            $table->index(['exam_id', 'subject_id']);
            $table->index('question_type');
            $table->index('difficulty_level');
            $table->index('order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};