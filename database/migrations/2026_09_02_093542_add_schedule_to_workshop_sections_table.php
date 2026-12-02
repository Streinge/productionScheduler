<?php

use App\Enums\WorkshopSectionSchedule;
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
        Schema::table('workshop_sections', function (Blueprint $table) {
            $table->string('schedule', 10)->after('short_name')->default(WorkshopSectionSchedule::Weekdays->value);
            $table->date('schedule_anchor_date')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('workshop_sections', function (Blueprint $table) {
            $table->dropColumn('schedule');
            $table->dropColumn('schedule_anchor_date');
        });
    }
};
