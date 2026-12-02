<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Вторая цена изделия — для потока спецодежды цеха АМЗ (решение
     * пользователя 2026-10-02). Устроена как `product_sewing_costs`: история
     * строками, действующая одна на изделие.
     */
    public function up(): void
    {
        Schema::create('product_amz_sewing_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('sewing_cost', 10, 2);
            $table->date('effective_at');
            $table->string('source');
            $table->foreignId('entered_by_id')->nullable()->constrained('users');
            $table->boolean('is_actual')->default(false);
            $table->timestamps();
        });

        DB::statement('
            CREATE UNIQUE INDEX product_amz_sewing_costs_one_actual_per_product
            ON product_amz_sewing_costs (product_id)
            WHERE is_actual = 1
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_amz_sewing_costs');
    }
};
