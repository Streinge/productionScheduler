<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\ProductivityOperation;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BuildPlanTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTIVITY = 10000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
    }

    public function testPlanIsStoredAsSnapshot(): void
    {
        $this->setProductivity();
        $author = User::factory()->create();
        $order = $this->order();

        $this->artisan('plan:build', ['--user' => $author->id])->assertExitCode(0);

        $plan = ProductionPlan::sole();

        $this->assertFalse($plan->is_current);
        $this->assertNull($plan->approved_at);
        $this->assertSame($author->id, $plan->user_id);
        $this->assertArrayHasKey((string) $order->id, $plan->contents_plan);
        $this->assertSame(1, $plan->contents_plan[(string) $order->id]['position']);
    }

    public function testSnapshotRemembersTheCurrentPlanItWasTakenFrom(): void
    {
        $this->setProductivity();
        $author = User::factory()->create();
        $this->order();

        $current = ProductionPlan::factory()->current()->create();

        $this->artisan('plan:build', ['--user' => $author->login])->assertExitCode(0);

        $this->assertSame(
            $current->id,
            ProductionPlan::where('is_current', false)->sole()->base_plan_id
        );
    }

    public function testDryRunStoresNothing(): void
    {
        $this->setProductivity();
        $author = User::factory()->create();
        $this->order();

        $this->artisan('plan:build', ['--user' => $author->id, '--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    public function testArchivedOrdersStayOutOfThePlan(): void
    {
        $this->setProductivity();
        $author = User::factory()->create();

        $archived = $this->order();
        $archived->archived_at = now();
        $archived->archived_by_id = $author->id;
        $archived->save();

        $alive = $this->order();

        $this->artisan('plan:build', ['--user' => $author->id])->assertExitCode(0);

        $contents = ProductionPlan::sole()->contents_plan;

        $this->assertArrayHasKey((string) $alive->id, $contents);
        $this->assertArrayNotHasKey((string) $archived->id, $contents);
    }

    public function testOrderWaitingForManualReviewStopsTheBuild(): void
    {
        $this->setProductivity();
        $author = User::factory()->create();

        $order = $this->order();
        $order->manualReviews()->create([
            'reason' => ManualReviewReason::MissingPrice,
            'details' => 'Не найдена стоимость пошива'
        ]);

        $this->artisan('plan:build', ['--user' => $author->id])->assertExitCode(1);

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    public function testOrderWithoutItemsStopsTheBuild(): void
    {
        $this->setProductivity();
        $author = User::factory()->create();

        ProductionOrder::factory()
            ->for($this->section('Цех ЧТЗ', 'Основной цех'))
            ->create();

        $this->artisan('plan:build', ['--user' => $author->id])->assertExitCode(1);

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    public function testMissingProductivityStopsTheBuild(): void
    {
        $author = User::factory()->create();
        $this->order();

        $this->artisan('plan:build', ['--user' => $author->id])->assertExitCode(1);

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    public function testUnknownUserStopsTheBuild(): void
    {
        $this->setProductivity();
        $this->order();

        $this->artisan('plan:build', ['--user' => 'никто@example.com'])->assertExitCode(1);

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    private function setProductivity(): void
    {
        $departments = new DepartmentMap();
        $sewingSections = $departments->sewingSections()->keyBy('id');

        foreach ($departments->workingSections() as $section) {
            $operations = $sewingSections->has($section->id)
                ? ProductivityOperation::cases()
                : [ProductivityOperation::Sewing];

            foreach ($operations as $operation) {
                WorkshopSectionAverageProductivity::factory()
                    ->for($section)
                    ->actual()
                    ->operation($operation)
                    ->create([
                        'productivity' => $operation === ProductivityOperation::Sewing
                            ? self::PRODUCTIVITY
                            : 10
                    ]);
            }
        }
    }

    private function order(): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for($this->section('Цех ЧТЗ', 'Основной цех'))
            ->create();

        $nomenclature = Nomenclature::factory()->create();

        $product = Product::factory()->create(['nomenclature_id' => $nomenclature->id]);

        ProductSewingCost::factory()->actual()->create([
            'product_id' => $product->id,
            'sewing_cost' => 1000.0
        ]);

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10
        ]);

        return $order->refresh();
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
