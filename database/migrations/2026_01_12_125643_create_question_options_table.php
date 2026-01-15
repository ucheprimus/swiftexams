<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('question_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained()->onDelete('cascade');
            $table->string('option_letter', 2); // A, B, C, D, etc.
            $table->text('option_text');
            $table->boolean('is_correct')->default(false);
            $table->integer('order')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
            
            $table->unique(['question_id', 'option_letter']);
            $table->index(['question_id', 'is_correct']);
            $table->index('order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_options');
    }
};