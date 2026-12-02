<?php

namespace Database\Seeders;

use App\Models\ProductionPlan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Демо-план для разработки без базы 1С.
 *
 * Заказы, номенклатура, цены и производительность участков выдумываются
 * фабрикой, а раскладка считается тем же `ProductionPlanBuilder`, что и на
 * боевых данных. Требует засеянных цехов — `WorkshopSeeder`.
 */
class DemoPlanSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            // Действующий план ровно один — это физически запрещено частичным
            // уникальным индексом, поэтому сначала гасим прежний.
            ProductionPlan::where('is_current', true)->update(['is_current' => false]);

            ProductionPlan::factory()->current()->create();
        });
    }
}
