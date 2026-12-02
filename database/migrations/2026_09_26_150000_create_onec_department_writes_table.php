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
        // Журнал-очередь записи «Подразделения» в заказы 1С. Строки не
        // удаляются: по ним видно, что и когда ушло в 1С и чем кончилось.
        Schema::create('onec_department_writes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained()->restrictOnDelete();
            // Какое сохранение плана поставило запись в очередь и кто его сделал.
            $table->foreignId('production_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_id')->constrained('users');
            // Цель — наш участок, а не готовое значение 1С: что писать, решается
            // в момент записи по тому, что в 1С лежит тогда.
            $table->foreignId('workshop_section_id')->constrained()->restrictOnDelete();
            $table->string('status');
            $table->unsignedTinyInteger('attempts')->default(0);
            // Пусто — пробовать при ближайшем проходе. После неудачи —
            // через 1, 2, 3, 4, 5 минут.
            $table->dateTime('next_attempt_at')->nullable();
            // Что было в 1С перед записью и что записали: для разбора.
            $table->string('department_before')->nullable();
            $table->string('department_written')->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('processed_at')->nullable();
            $table->timestamps();

            // Выборка писателя: «ждущие, у которых подошло время».
            $table->index(['status', 'next_attempt_at']);
        });

        // Незакрытая строка у заказа одна: новое решение НПР переписывает её,
        // а не встаёт второй в очередь.
        DB::statement("
            CREATE UNIQUE INDEX onec_writes_one_open_per_order
            ON onec_department_writes (production_order_id)
            WHERE status IN ('pending', 'failed')
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('onec_department_writes');
    }
};
