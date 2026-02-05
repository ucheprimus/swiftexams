<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            // Add registration number column
            $table->string('registration_number', 50)->nullable()->unique()->after('email');
            
            // Add index for faster lookups
            $table->index(['registration_number', 'institution_id', 'class']);
            
            // Optional: Make password field nullable since we'll use registration number
            // Or keep it as backup/secondary authentication
            $table->string('password', 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('candidates', function (Blueprint $table) {
            $table->dropColumn('registration_number');
            $table->dropIndex(['registration_number', 'institution_id', 'class']);
            $table->string('password', 6)->nullable(false)->change();
        });
    }
};