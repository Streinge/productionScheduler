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
        Schema::table('production_orders', function (Blueprint $table) {
            // Место заказа в очереди своего участка, когда его поставил туда
            // человек. Пусто — заказ встаёт по дате создания в 1С, как и
            // раньше; так новые заказы сами уходят в конец очереди.
            $table->unsignedInteger('queue_position')->nullable()->after('workshop_section_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropColumn('queue_position');
        });
    }
};
