<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('workshop_section_productivity_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workshop_section_id')->constrained()->restrictOnDelete();
            // Поправка директора в процентах к расчётной производительности
            // пошива: +10.00 — на десятую быстрее, -15.50 — медленнее.
            $table->decimal('percent', 5, 2);
            $table->boolean('is_actual')->default(false);
            $table->foreignId('entered_by_id')->constrained('users');
            $table->timestamps();
        });

        // Действующий коэффициент у участка ровно один; история — сколько угодно
        // строк с is_actual = 0. Тот же приём, что у производительности участка.
        DB::statement('
            CREATE UNIQUE INDEX wspa_one_actual_per_section
            ON workshop_section_productivity_adjustments (workshop_section_id)
            WHERE is_actual = 1
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Индекс уходит вместе с таблицей, отдельный DROP INDEX не нужен.
        Schema::dropIfExists('workshop_section_productivity_adjustments');
    }
};
