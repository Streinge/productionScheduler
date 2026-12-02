<?php

namespace Tests\Feature;

use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderArchive;
use App\Models\ProductionOrderItem;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSection;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClosedOrdersTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-30 12:00:00'));

        $this->seed(WorkshopSeeder::class);

        $this->planner = User::factory()->planner()->create();
        $this->actingAs($this->planner);
    }

    public function testClosedOrderInsideTheRangeComesWithoutTail(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $order = $this->closedOrder($section, '2026-09-20 09:00', '2026-09-22 15:30', $this->planner);

        $closed = $this->getJson('/plan/closed?from=2026-09-21&to=2026-09-23')
            ->assertOk()
            ->json('closed');

        $this->assertCount(1, $closed);
        $this->assertSame($order->id, $closed[0]['productionOrderId']);
        $this->assertTrue($closed[0]['isClosed']);
        $this->assertSame($section->id, $closed[0]['workshopSectionId']);
        $this->assertSame($section->name, $closed[0]['workshopSectionName']);
        $this->assertTrue(CarbonImmutable::parse('2026-09-20 09:00')->equalTo(CarbonImmutable::parse($closed[0]['sewingStartAt'])));
        $this->assertTrue(CarbonImmutable::parse('2026-09-22 15:30')->equalTo(CarbonImmutable::parse($closed[0]['sewingEndAt'])));
        $this->assertSame($closed[0]['sewingEndAt'], $closed[0]['closedAt']);
        $this->assertNull($closed[0]['readyAt']);
        $this->assertSame($this->planner->name, $closed[0]['closedByName']);
        $this->assertSame($order->order_number, $closed[0]['orderNumber']);
        $this->assertNotNull($closed[0]['item']['name']);
    }

    public function testClosedOrderOutsideTheRangeIsNotReturned(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $this->closedOrder($section, '2026-09-01 09:00', '2026-09-05 15:30', $this->planner);
        $this->closedOrder($section, '2026-09-25 09:00', '2026-09-26 15:30', $this->planner);

        $this->getJson('/plan/closed?from=2026-09-10&to=2026-09-20')
            ->assertOk()
            ->assertJsonCount(0, 'closed');
    }

    public function testClosedOrderCrossingTheRangeEdgesIsReturned(): void
    {
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $before = $this->closedOrder($section, '2026-09-08 09:00', '2026-09-10 00:00', $this->planner);
        $after = $this->closedOrder($section, '2026-09-20 23:00', '2026-09-22 10:00', $this->planner);

        $ids = collect($this->getJson('/plan/closed?from=2026-09-10&to=2026-09-20')->assertOk()->json('closed'))
            ->pluck('productionOrderId')
            ->all();

        $this->assertSame([$before->id, $after->id], $ids);
    }

    public function testOrderClosedBy1CHasNoCloser(): void
    {
        $this->closedOrder($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-20 09:00', '2026-09-22 15:30', null);

        $this->getJson('/plan/closed?from=2026-09-21&to=2026-09-21')
            ->assertOk()
            ->assertJsonPath('closed.0.closedByName', null);
    }

    public function testRangeIsValidated(): void
    {
        $this->getJson('/plan/closed?from=2026-09-21&to=2026-09-20')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->getJson('/plan/closed?from=21.09.2026&to=2026-09-22')
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');
    }

    public function testManagerSeesClosedOrdersToo(): void
    {
        $this->closedOrder($this->section('Цех ЧТЗ', 'Основной цех'), '2026-09-20 09:00', '2026-09-22 15:30', $this->planner);

        $this->actingAs(User::factory()->manager()->create())
            ->getJson('/plan/closed?from=2026-09-21&to=2026-09-21')
            ->assertOk()
            ->assertJsonCount(1, 'closed');
    }

    private function closedOrder(WorkshopSection $section, string $start, string $end, ?User $closer): ProductionOrder
    {
        $order = ProductionOrder::factory()->for($section)->create([
            'approved_by_manager_at' => $start,
            'closed_at' => $end
        ]);

        $product = Product::factory()->create(['nomenclature_id' => Nomenclature::factory()->create()->id]);

        ProductSewingCost::factory()->actual()->create([
            'product_id' => $product->id,
            'sewing_cost' => 1000.0
        ]);

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10
        ]);

        ProductionOrderArchive::create([
            'production_order_id' => $order->id,
            'workshop_section_id' => $section->id,
            'sewing_start_at' => $start,
            'sewing_end_at' => $end,
            'ready_at' => CarbonImmutable::parse($end)->addDay(),
            'closed_by_id' => $closer?->id
        ]);

        return $order;
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
