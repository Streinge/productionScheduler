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
        Schema::table('workshop_section_average_productivities', function (Blueprint $table) {
            $table->string('operation')->default('sewing')->after('workshop_section_id');
            $table->string('measure')->default('cost')->after('operation');
        });

        // Действующая строка теперь одна на пару «участок + операция»: рядом с
        // пошивом на том же участке обязаны уживаться фурнитура и упаковка.
        DB::statement('DROP INDEX wsap_one_actual_per_section');

        DB::statement('
            CREATE UNIQUE INDEX wsap_one_actual_per_section
            ON workshop_section_average_productivities (workshop_section_id, operation)
            WHERE is_actual = 1
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Индекс снимается первым: он ссылается на колонку, которую удаляем.
        DB::statement('DROP INDEX wsap_one_actual_per_section');

        Schema::table('workshop_section_average_productivities', function (Blueprint $table) {
            $table->dropColumn(['operation', 'measure']);
        });

        DB::statement('
            CREATE UNIQUE INDEX wsap_one_actual_per_section
            ON workshop_section_average_productivities (workshop_section_id)
            WHERE is_actual = 1
        ');
    }
};
