<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Цены пошива из файла калькуляций (`CostCalculations…xlsx`), строка в
     * строку: артикул — как записан в ячейке, без разбора (решение
     * пользователя 2026-10-02).
     */
    public function up(): void
    {
        Schema::create('true_sewing_cost_common', function (Blueprint $table) {
            $table->id();
            $table->string('sku');
            $table->string('name')->nullable();
            $table->decimal('sewing_cost', 10, 2);
            $table->boolean('is_actual')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('true_sewing_cost_common');
    }
};
