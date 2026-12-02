<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            // Старые заказы допускаются в новую сборку только после чтения галочки из 1С.
            $table->boolean('approved_by_sales_head')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', fn (Blueprint $table) => $table->dropColumn('approved_by_sales_head'));
    }
};
