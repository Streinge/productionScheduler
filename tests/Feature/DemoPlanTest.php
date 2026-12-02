<?php

namespace Tests\Feature;

use App\Enums\OrderType;
use App\Enums\ProductivityOperation;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use Database\Factories\ProductionPlanFactory;
use Database\Seeders\DemoPlanSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
    }

    public function testFactoryLaysOrdersOutWithTheBuilder(): void
    {
        $plan = ProductionPlan::factory()->create();

        $expected = ProductionPlanFactory::ORDERS_COUNT + ProductionPlanFactory::DISTRIBUTION_ORDERS_COUNT;

        $this->assertCount($expected, $plan->contents_plan);

        foreach ($plan->contents_plan as $line) {
            $this->assertNotNull($line['position']);
            $this->assertNotNull($line['sewingStartAt']);
            $this->assertNotNull($line['readyAt']);
            // У вышивки артикул не выводится (решение пользователя 2026-10-02).
            if ($line['orderType'] !== OrderType::Embroidery->value) {
                $this->assertNotNull($line['item']['sku']);
            }
            $this->assertGreaterThan(0, $line['item']['quantity']);
        }
    }

    public function testDemoOrdersOfEmbroideryAndLogosHaveTheirTypes(): void
    {
        ProductionPlan::factory()->create();

        $departments = new DepartmentMap();
        $embroidery = $departments->sectionOf(DepartmentMap::EMBROIDERY_TARGET);
        $logo = $departments->sectionOf(DepartmentMap::LOGO_TARGET);

        foreach (ProductionOrder::all() as $order) {
            $expected = match ($order->workshop_section_id) {
                $embroidery->id => OrderType::Embroidery,
                $logo->id => OrderType::Logo,
                default => OrderType::Workwear
            };

            $this->assertSame($expected, $order->order_type, $order->order_number);
        }
    }

    public function testPlanIsLedByAHandfulOfManagers(): void
    {
        $plan = ProductionPlan::factory()->create();

        $managers = collect($plan->contents_plan)->pluck('managerName')->unique();

        $this->assertLessThanOrEqual(ProductionPlanFactory::MANAGERS_COUNT, $managers->count());
        $this->assertGreaterThan(1, $managers->count());
    }

    public function testFactoryFillsProductivityOfEveryWorkingSection(): void
    {
        ProductionPlan::factory()->create();

        $departments = new DepartmentMap();
        $sewingSections = $departments->sewingSections()->keyBy('id');

        foreach ($departments->workingSections() as $section) {
            $this->assertNotNull(
                WorkshopSectionAverageProductivity::actualFor($section->id),
                "Пошив не задан: {$section->name}"
            );

            if (! $sewingSections->has($section->id)) {
                continue;
            }

            foreach (ProductivityOperation::tail() as $operation) {
                $this->assertNotNull(
                    WorkshopSectionAverageProductivity::actualFor($section->id, $operation),
                    "{$operation->label()} не задана: {$section->name}"
                );
            }
        }
    }

    public function testSeederLeavesExactlyOneCurrentPlan(): void
    {
        $this->seed(DemoPlanSeeder::class);
        $this->seed(DemoPlanSeeder::class);

        $this->assertSame(2, ProductionPlan::query()->count());
        $this->assertSame(1, ProductionPlan::where('is_current', true)->count());
    }
}
