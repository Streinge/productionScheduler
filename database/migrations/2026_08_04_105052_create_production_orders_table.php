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
        Schema::create('production_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number');
            $table->string('counterparty');
            $table->unsignedSmallInteger('order_year');
            $table->foreignId('workshop_section_id')->constrained()->restrictOnDelete();
            $table->date('desired_ready_at');
            $table->date('approved_by_sales_head_at')->nullable();
            $table->date('planned_production_at')->nullable();
            $table->unique(['order_number', 'order_year']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_orders');
    }
};
