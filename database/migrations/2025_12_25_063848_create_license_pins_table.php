<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('license_pins', function (Blueprint $table) {
            $table->id();
            $table->string('pin')->unique();
            $table->integer('points')->default(100);
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('currency')->default('USD');
            $table->enum('status', ['active', 'used', 'expired', 'revoked'])->default('active');
            $table->foreignId('generated_by')->nullable()->constrained('users');
            $table->foreignId('used_by')->nullable()->constrained('institutions');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_pins');
    }
};