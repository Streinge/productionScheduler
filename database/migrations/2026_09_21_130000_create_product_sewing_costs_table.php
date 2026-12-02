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
        Schema::create('product_sewing_costs', function (Blueprint $table) {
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
            CREATE UNIQUE INDEX product_sewing_costs_one_actual_per_product
            ON product_sewing_costs (product_id)
            WHERE is_actual = 1
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_sewing_costs');
    }
};
