<?php

use App\Enums\ProductivityUnit;
use App\Support\DepartmentMap;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workshop_sections', function (Blueprint $table) {
            $table->string('productivity_unit')
                ->default(ProductivityUnit::Rubles->value)
                ->after('schedule_anchor_date');
        });

        // Сидер существующие строки не обновляет (firstOrCreate), поэтому
        // вышивальному участку единица проставляется здесь: без этого на уже
        // накаченной базе он остался бы в рублях, и расчёт поделил бы
        // стоимость заказа на стежки.
        [$workshopName, $sectionName] = DepartmentMap::EMBROIDERY_TARGET;

        DB::table('workshop_sections')
            ->where('name', $sectionName)
            ->whereIn('workshop_id', DB::table('workshops')->where('name', $workshopName)->pluck('id'))
            ->update(['productivity_unit' => ProductivityUnit::Stitches->value]);
    }

    public function down(): void
    {
        Schema::table('workshop_sections', function (Blueprint $table) {
            $table->dropColumn('productivity_unit');
        });
    }
};
