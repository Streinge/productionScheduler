<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('workshop_section_average_productivities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workshop_section_id')->constrained();
            $table->boolean('is_actual')->default(false);
            $table->date('updated_head_production_at');
            $table->unsignedInteger('productivity');
            $table->timestamps();
        });

        DB::statement('
            CREATE UNIQUE INDEX wsap_one_actual_per_section
            ON workshop_section_average_productivities (workshop_section_id)
            WHERE is_actual = 1
        ');


    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workshop_section_average_productivities');
    }
};
