<?php

use App\Enums\WorkshopSectionSchedule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const WORKSHOP = 'Цех Ленинский';

    private const SECTION = 'Участок пошива легкой униформы';

    public function up(): void
    {
        $this->apply(WorkshopSectionSchedule::Weekdays);
    }

    public function down(): void
    {
        $this->apply(WorkshopSectionSchedule::TwoByTwo);
    }

    private function apply(WorkshopSectionSchedule $schedule): void
    {
        DB::table('workshop_sections')
            ->where('name', self::SECTION)
            ->whereIn('workshop_id', DB::table('workshops')->where('name', self::WORKSHOP)->pluck('id'))
            ->update(['schedule' => $schedule->value]);
    }
};
