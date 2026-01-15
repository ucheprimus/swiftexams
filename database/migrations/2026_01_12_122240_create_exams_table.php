<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable(); // Simple column first
            $table->enum('exam_type', ['objective', 'theory', 'mixed'])->default('objective');
            $table->integer('duration'); // in minutes
            $table->integer('total_marks');
            $table->integer('passing_marks');
            $table->text('instructions')->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamp('scheduled_at');
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
            
            // Multi-subject support
            $table->boolean('is_multi_subject')->default(false);
            $table->string('exam_file_path')->nullable();
            $table->string('exam_file_name')->nullable();
            $table->enum('exam_file_type', ['zip', 'document'])->nullable();
            $table->enum('parsing_status', ['uploaded', 'parsing', 'parsed', 'failed'])->nullable();
            $table->text('parsing_error')->nullable();
            $table->json('file_analysis')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->index(['subject_id', 'is_published']);
            $table->index('scheduled_at');
            $table->index('exam_type');
            $table->index('created_by');
            $table->index('is_multi_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exams');
    }
};