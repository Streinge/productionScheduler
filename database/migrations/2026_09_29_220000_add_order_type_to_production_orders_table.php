<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->string('order_type')->nullable();
        });

        // Уже загруженные заказы: вышивка и логотипы — по участку, где стоят,
        // остальное — спецодежда. Новые получают тип при импорте.
        $sections = fn (string $name) => DB::table('workshop_sections')->where('name', $name)->pluck('id');

        DB::table('production_orders')
            ->whereIn('workshop_section_id', $sections('Участок вышивки'))
            ->update(['order_type' => 'embroidery']);

        DB::table('production_orders')
            ->whereIn('workshop_section_id', $sections('Участок нанесения логотипов'))
            ->update(['order_type' => 'logo']);

        DB::table('production_orders')
            ->whereNull('order_type')
            ->update(['order_type' => 'workwear']);
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dropColumn('order_type');
        });
    }
};
