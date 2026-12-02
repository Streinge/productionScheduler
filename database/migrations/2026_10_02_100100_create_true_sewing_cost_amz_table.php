<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Цены пошива потока спецодежды цеха АМЗ (`AmzCost.xlsx`): «Артикул
     * наш» и «Артикул АМЗ» — как записаны в ячейках, ищутся оба, приоритет
     * у нашего (решение пользователя 2026-10-02).
     */
    public function up(): void
    {
        Schema::create('true_sewing_cost_amz', function (Blueprint $table) {
            $table->id();
            $table->string('sku')->nullable();
            $table->string('amz_sku')->nullable();
            $table->string('name')->nullable();
            $table->decimal('sewing_cost', 10, 2);
            $table->boolean('is_actual')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('true_sewing_cost_amz');
    }
};
