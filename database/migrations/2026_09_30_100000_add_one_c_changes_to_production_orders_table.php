<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Заказ, изменённый в 1С (этап 4, решения пользователя 2026-09-30).
 *
 * `onec_department` — подразделение из 1С, каким оно пришло при последней
 * записи заказа: без него не понять, сменили ли его в 1С, и ручная раскладка
 * НПР терялась бы при каждом обновлении. У заказов, загруженных до этой
 * миграции, пусто — заполнится при следующей записи.
 *
 * `onec_changed_at` и `onec_changes` — пометка «изменён в 1С»: заказ из
 * действующего плана при импорте не обновляется, а ждёт НПР; текст — что
 * именно изменилось, для окна при входе.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->string('onec_department')->nullable();
            $table->dateTime('onec_changed_at')->nullable();
            $table->text('onec_changes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropColumn(['onec_department', 'onec_changed_at', 'onec_changes']);
        });
    }
};
