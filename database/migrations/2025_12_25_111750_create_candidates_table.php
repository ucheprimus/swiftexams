<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->onDelete('cascade');
            
            // Required fields
            $table->string('name'); // Student's full name
            $table->string('password', 6); // Login credential
            $table->string('class'); // Class/Program/Course
            
            // Optional fields
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->enum('gender', ['male', 'female', 'other'])->nullable();
            $table->date('date_of_birth')->nullable();
            
            $table->timestamps();
            
            // Indexes for faster queries
            $table->index(['institution_id']);
            $table->index(['password']); // Important for login lookups
            $table->index(['email']);
                        $table->boolean('is_active')->default(true);

            $table->index(['class']); // For filtering by class
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candidates');
    }
};