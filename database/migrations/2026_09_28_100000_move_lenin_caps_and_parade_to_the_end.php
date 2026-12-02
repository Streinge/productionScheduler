<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const WORKSHOP = 'Цех Ленинский';

    private const UP = [
        'Участок пошива головных уборов' => 130,
        'Участок пошива парадной формы' => 140
    ];

    private const DOWN = [
        'Участок пошива головных уборов' => 60,
        'Участок пошива парадной формы' => 50
    ];

    public function up(): void
    {
        $this->apply(self::UP);
    }

    public function down(): void
    {
        $this->apply(self::DOWN);
    }

    private function apply(array $orders): void
    {
        $workshopIds = DB::table('workshops')->where('name', self::WORKSHOP)->pluck('id');

        foreach ($orders as $section => $sortOrder) {
            DB::table('workshop_sections')
                ->where('name', $section)
                ->whereIn('workshop_id', $workshopIds)
                ->update(['sort_order' => $sortOrder]);
        }
    }
};
