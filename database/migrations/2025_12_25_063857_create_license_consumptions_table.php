<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('license_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->onDelete('cascade');
            $table->foreignId('license_pin_id')->nullable()->constrained();
            $table->string('transaction_type'); // 'purchase', 'exam', 'refund', 'adjustment'
            $table->integer('points');
            $table->integer('balance_before');
            $table->integer('balance_after');
            $table->string('reference'); // exam_id, purchase_id, etc
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('license_consumptions');
    }
};