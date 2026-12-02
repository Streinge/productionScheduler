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
        Schema::create('production_order_archives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('workshop_section_id')->constrained()->restrictOnDelete();
            $table->dateTime('sewing_start_at');
            $table->dateTime('sewing_end_at');
            $table->dateTime('ready_at')->nullable();
            $table->foreignId('closed_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(["workshop_section_id", "sewing_end_at"]);
        });




    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('production_order_archives');
    }
};
