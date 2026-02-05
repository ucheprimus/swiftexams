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
   

        Schema::table('results', function (Blueprint $table) {
            $table->string('grade')->nullable()->after('percentage');
            $table->integer('position')->nullable()->after('grade');
            $table->integer('class_position')->nullable()->after('position');
            $table->boolean('is_published')->default(false)->after('class_position');
            $table->timestamp('published_at')->nullable()->after('is_published');
            $table->text('remarks')->nullable()->after('metadata');
            $table->json('performance_analysis')->nullable()->after('remarks');
            
            $table->index('grade');
            $table->index('position');
            $table->index(['exam_id', 'is_published']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {


         Schema::table('results', function (Blueprint $table) {
            $table->dropColumn([
                'grade', 
                'position', 
                'class_position', 
                'is_published', 
                'published_at',
                'remarks',
                'performance_analysis'
            ]);
            $table->dropIndex(['grade', 'position', 'exam_id_is_published']);
        });
    }
};
