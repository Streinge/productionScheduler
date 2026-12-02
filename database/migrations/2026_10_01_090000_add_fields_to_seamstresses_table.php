<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seamstresses', function (Blueprint $table) {
            $table->string('onec_ref', 32)->unique();
            $table->string('name');
            $table->foreignId('workshop_section_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('monthly_salary', 10, 2)->nullable();
            $table->string('schedule')->nullable();
            $table->date('schedule_anchor_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seamstresses', function (Blueprint $table) {
            $table->dropForeign(['workshop_section_id']);
            $table->dropUnique(['onec_ref']);
            $table->dropColumn([
                'onec_ref',
                'name',
                'workshop_section_id',
                'monthly_salary',
                'schedule',
                'schedule_anchor_date',
            ]);
        });
    }
};
