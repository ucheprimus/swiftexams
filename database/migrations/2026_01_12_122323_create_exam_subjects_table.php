<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exam_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exam_id')->constrained()->onDelete('cascade');
            $table->foreignId('subject_id')->constrained()->onDelete('cascade');
            $table->integer('subject_order')->default(0);
            $table->integer('marks_per_question')->default(1);
            $table->integer('negative_marks')->default(0);
            $table->timestamps();
            
            $table->unique(['exam_id', 'subject_id']);
            $table->index('subject_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_subjects');
    }
};