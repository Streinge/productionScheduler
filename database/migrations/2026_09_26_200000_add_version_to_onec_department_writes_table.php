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
        // Оптимистичная блокировка строки очереди. Постановка в очередь
        // увеличивает счётчик при каждой перезаписи строки новым решением НПР;
        // писатель сохраняет результат только если счётчик тот же, что при
        // чтении. Иначе писатель затёр бы новое решение результатом старого.
        // updated_at для этого не годится: в SQLite он с точностью до секунды.
        Schema::table('onec_department_writes', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('onec_department_writes', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
