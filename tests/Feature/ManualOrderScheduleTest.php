<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\Planning\PlanningLock;
use App\Support\Planning\PlanRollover;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualOrderScheduleTest extends TestCase
{
    use RefreshDatabase;
    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-16 12:00:00'));
        $this->seed(WorkshopSeeder::class);
        $departments = app(DepartmentMap::class);
        foreach ($departments->workingSections() as $section) {
            $operations = $departments->sewingSections()->contains('id', $section->id) ? ProductivityOperation::cases() : [ProductivityOperation::Sewing];
            foreach ($operations as $operation) {
                WorkshopSectionAverageProductivity::factory()->for($section)->actual()->operation($operation)
                    ->create(['productivity' => $operation === ProductivityOperation::Sewing ? 10000 : 10]);
            }
        }
        $this->planner = User::factory()->planner()->create();
        $this->actingAs($this->planner);
        app(PlanningLock::class)->start($this->planner);
    }

    private function source(string $number = 'TEST1', float $quantity = 10, ?string $desired = null, string $counterparty = 'Тест'): SourceOrder
    {
        return new SourceOrder(orderNumber: $number, orderYear: 2026,
            documentAt: CarbonImmutable::parse($number === 'TEST1' ? '2026-10-01 08:00' : '2026-10-02 08:00'),
            department: 'Цех ЧТЗ', counterparty: $counterparty, desiredReadyAt: $desired ? CarbonImmutable::parse($desired) : null,
            approvedBySalesHead: true, approvedBySalesHeadAt: null, responsibleGuid: '00000000000000000000000000000001', responsibleName: 'Тестовый менеджер', additionalWorks: [],
            items: [new SourceOrderItem(nomenclatureName: 'Тестовое изделие', sku: 'ТСТ001', characteristicName: '', quantity: $quantity, sewingCost: 1000, isService: false)]);
    }

    private function plan(int $count = 2): array
    {
        $orders = [];
        for ($index = 1; $index <= $count; $index++) {
            $orders[] = app(ProductionOrderImporter::class)->importNew($this->source('TEST' . $index));
        }
        $plan = new ProductionPlan(['plan_title' => 'Тест', 'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())]);
        $plan->user_id = $this->planner->id;
        $plan->is_current = true;
        $plan->save();
        return [$plan, ...$orders];
    }

    private function edit(ProductionOrder $order, ?string $start = '2026-11-17T09:15:00+05:00', ?string $end = '2026-11-17T11:45:00+05:00'): array
    {
        return ['productionOrderId' => $order->id, 'version' => (int) $order->fresh()->manual_schedule_version, 'startAt' => $start, 'endAt' => $end];
    }

    private function payload(ProductionPlan $plan, array $edits): array
    {
        return ['basePlanId' => $plan->id, 'moves' => [], 'manualSchedules' => $edits];
    }

    public function testPreviewIsTemporaryAndSavePersistsExactDatesOnlyForSelectedOrder(): void
    {
        [$plan, $first, $second] = $this->plan();
        $edit = $this->edit($first);
        $response = $this->postJson('/plan/preview', $this->payload($plan, [$edit]))->assertOk();
        $response->assertJsonPath('orders.0.sewingStartAt', $edit['startAt'])->assertJsonPath('orders.0.sewingEndAt', $edit['endAt']);
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertSame(1, ProductionPlan::count());
        $saved = $this->postJson('/plan/save', $this->payload($plan, [$edit]))->assertOk();
        $this->assertSame($edit['startAt'], $first->fresh()->manual_start_at->toIso8601String());
        $this->assertNull($second->fresh()->manual_start_at);
        $this->assertSame($edit['endAt'], $saved->json('orders.0.sewingEndAt'));
    }

    public function testGapBeforeManualOrderIsAllowedAndOverlapWithPreviousIsRejected(): void
    {
        [$plan, $first, $second] = $this->plan();
        $gap = $this->edit($second, '2026-11-20T10:00:00+05:00', '2026-11-20T15:00:00+05:00');
        $this->postJson('/plan/preview', $this->payload($plan, [$gap]))->assertOk()->assertJsonPath('orders.1.sewingStartAt', $gap['startAt']);
        $overlap = $this->edit($second, '2026-11-17T10:00:00+05:00', '2026-11-17T15:00:00+05:00');
        $this->postJson('/plan/preview', $this->payload($plan, [$overlap]))->assertStatus(422)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'Сначала измените окончание предыдущего заказа'));
        $this->postJson('/plan/save', $this->payload($plan, [$overlap]))->assertStatus(422);
        $this->assertNull($second->fresh()->manual_start_at);
    }

    public function testManualReadinessCanBeBeforeSewingAndIsIndependentOfCalculatedDates(): void
    {
        [$plan, $first, $second] = $this->plan();
        $date = '2026-11-01T03:20:00+05:00';
        $edit = ['productionOrderId' => $first->id, 'version' => 0, 'readyAt' => $date];
        $baseline = $this->postJson('/plan/preview', $this->payload($plan, []))->assertOk()->json('orders');
        $preview = $this->postJson('/plan/preview', $this->payload($plan, [$edit]))->assertOk()
            ->assertJsonPath('orders.0.manualReadyAt', $date)
            ->assertJsonPath('orders.0.manualSchedule', null);
        $this->assertNull($first->fresh()->manual_ready_at);
        foreach (['sewingStartAt', 'sewingEndAt', 'readyAt'] as $field) {
            $preview->assertJsonPath("orders.0.{$field}", $baseline[0][$field]);
            $preview->assertJsonPath("orders.1.{$field}", $baseline[1][$field]);
        }
        $saved = $this->postJson('/plan/save', $this->payload($plan, [$edit]))->assertOk()
            ->assertJsonPath('orders.0.manualReadyAt', $date);
        $this->assertSame($date, $first->fresh()->manual_ready_at->toIso8601String());
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertNull($second->fresh()->manual_ready_at);
        $this->assertSame($date, app(ProductionPlanBuilder::class)->build(ProductionOrder::all())[$first->id]['manualReadyAt']);
        $edit['readyAt'] = null;
        $plan = ProductionPlan::findOrFail($saved->json('planId'));
        $this->postJson('/plan/save', $this->payload($plan, [$edit]))->assertOk()
            ->assertJsonPath('orders.0.manualReadyAt', null);
        $this->assertNull($first->fresh()->manual_ready_at);
    }

    public function testManualEndCannotOverlapNextOrder(): void
    {
        [$plan, $first] = $this->plan();
        $this->postJson('/plan/preview', $this->payload($plan, [$this->edit($first, '2026-11-17T09:00:00+05:00', '2026-11-18T09:00:00+05:00')]))
            ->assertStatus(422)->assertJsonPath('message', fn ($message) => str_contains($message, 'следующим заказом'));
    }

    public function testManualDatesUseNeighbourRecalculatedByEarlierDraftEdit(): void
    {
        [$plan, $first, $second, $third] = $this->plan(3);
        $shortenFirst = $this->edit($first);
        $draft = $this->postJson('/plan/preview', $this->payload($plan, [$shortenFirst]))->assertOk();
        $start = $draft->json('orders.2.sewingStartAt');
        $end = $draft->json('orders.2.sewingEndAt');
        $this->assertTrue(CarbonImmutable::parse($start)->lt(CarbonImmutable::parse($plan->contents_plan[$second->id]['sewingEndAt'])));

        $editThird = $this->edit($third, $start, $end);
        $payload = $this->payload($plan, [$shortenFirst, $editThird]);
        $this->postJson('/plan/preview', $payload)->assertOk()
            ->assertJsonPath('orders.2.manualSchedule.startAt', $start);
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertNull($third->fresh()->manual_start_at);
        $overlap = $this->edit($third, CarbonImmutable::parse($start)->subMinute()->toIso8601String(), $end);
        $this->postJson('/plan/preview', $this->payload($plan, [$shortenFirst, $overlap]))
            ->assertStatus(422)->assertJsonPath('message', fn ($message) => str_contains($message, 'TEST2 (окончание'));
        $this->postJson('/plan/save', $payload)->assertOk()
            ->assertJsonPath('orders.2.manualSchedule.startAt', $start);
    }

    public function testManualDatesOverrideRolloverAndResetReturnsToCalculation(): void
    {
        [$plan, $first] = $this->plan(1);
        $edit = $this->edit($first);
        $response = $this->postJson('/plan/save', $this->payload($plan, [$edit]))->assertOk();
        $saved = ProductionPlan::findOrFail($response->json('planId'));
        $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00'));
        $rolled = app(PlanRollover::class)->apply($saved->contents_plan);
        $this->assertSame($edit['startAt'], $rolled[$first->id]['sewingStartAt']);
        $this->assertSame($edit['endAt'], $rolled[$first->id]['sewingEndAt']);
        $this->assertSame($edit['endAt'], app(ProductionPlanBuilder::class)->build(ProductionOrder::all())[$first->id]['sewingEndAt']);
        app(PlanningLock::class)->start($this->planner);
        $reset = $this->postJson('/plan/save', $this->payload($saved, [$this->edit($first, null, null)]))->assertOk();
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertSame('2026-11-25T20:00:00+05:00', $reset->json('orders.0.sewingEndAt'));
    }

    public function testUnchangedOneCReadPreservesManualButChangedOrderClearsItImmediately(): void
    {
        [$plan, $first] = $this->plan(1);
        $response = $this->postJson('/plan/save', $this->payload($plan, [$this->edit($first)]))->assertOk();
        $saved = ProductionPlan::findOrFail($response->json('planId'));
        $importer = app(ProductionOrderImporter::class);
        $importer->importChanged($this->source(), $first->fresh(), forcedByHead: true);
        $this->assertNotNull($first->fresh()->manual_start_at);
        $stale = $this->edit($first);
        $importer->importChanged($this->source(quantity: 20), $first->fresh());
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertNotNull($first->fresh()->onec_changed_at);
        $this->assertGreaterThan($stale['version'], $first->fresh()->manual_schedule_version);
        $rolled = app(PlanRollover::class)->apply($saved->contents_plan);
        $this->assertNull($rolled[$first->id]['manualSchedule']);
        $this->postJson('/plan/save', $this->payload($saved, [$stale]))->assertStatus(422);
    }

    public function testDesiredDateChangeAlsoClearsManualAndOtherOrdersRemainManual(): void
    {
        [$plan, $first, $second] = $this->plan();
        $edits = [$this->edit($first), $this->edit($second, '2026-11-19T10:00:00+05:00', '2026-11-19T15:00:00+05:00')];
        $this->postJson('/plan/save', $this->payload($plan, $edits))->assertOk();
        app(ProductionOrderImporter::class)->importChanged($this->source(desired: '2026-12-01'), $first->fresh());
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertNotNull($second->fresh()->manual_start_at);
    }

    public function testManualEditNeedsPlanningLockAndValidInterval(): void
    {
        [$plan, $first] = $this->plan(1);
        $bad = $this->edit($first, '2026-11-17T12:00:00+05:00', '2026-11-17T11:00:00+05:00');
        $this->postJson('/plan/preview', $this->payload($plan, [$bad]))->assertStatus(422);
        app(PlanningLock::class)->release($this->planner, \App\Enums\PlanningRelease::Cancelled);
        $this->actingAs(User::factory()->manager()->create());
        $this->postJson('/plan/preview', $this->payload($plan, [$this->edit($first)]))->assertForbidden();
    }

    public function testMetadataChangeIsDetectedForManualOrderButFilePriceChangeDoesNotResetIt(): void
    {
        [$plan, $first] = $this->plan(1);
        $this->postJson('/plan/save', $this->payload($plan, [$this->edit($first)]))->assertOk();
        $source = $this->source();
        $priced = $source->withPricing([$source->items[0]->withResolvedCost(1200, \App\Enums\SewingCostSource::File)], [], []);
        $this->assertSame($source->manualScheduleSignature(), $priced->manualScheduleSignature());
        app(ProductionOrderImporter::class)->importChanged($priced, $first->fresh(), forcedByHead: true);
        $this->assertNotNull($first->fresh()->manual_start_at);
        $changed = $this->source(counterparty: 'Другой тестовый контрагент');
        $this->assertTrue(app(\App\Support\Import\OrderChangeDetector::class)->hasChanged($changed, $first->fresh()));
        app(ProductionOrderImporter::class)->importChanged($changed, $first->fresh());
        $this->assertNull($first->fresh()->manual_start_at);
    }

    public function testRefreshFromOneCDropsOldDraftAndPersistsResetOnlyWithPlan(): void
    {
        [$plan, $first] = $this->plan(1);
        $savedResponse = $this->postJson('/plan/save', $this->payload($plan, [$this->edit($first)]))->assertOk();
        $saved = ProductionPlan::findOrFail($savedResponse->json('planId'));
        $stale = $this->edit($first);
        $source = new \Tests\Support\FakeOrderSource();
        $source->orders = collect([$this->source(quantity: 20)]);
        $this->app->instance(\App\Support\Import\ProductionOrderSource::class, $source);
        $payload = $this->payload($saved, [$stale]) + ['refreshes' => [['productionOrderId' => $first->id, 'signature' => null]]];
        $preview = $this->postJson('/plan/preview', $payload)->assertOk()
            ->assertJsonPath('manualSchedules', [])->assertJsonPath('orders.0.manualSchedule', null);
        $this->assertNotNull($first->fresh()->manual_start_at);
        $payload['refreshes'] = $preview->json('refreshed');
        $this->postJson('/plan/save', $payload)->assertOk()->assertJsonPath('orders.0.manualSchedule', null);
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertSame(20, (int) $first->items()->sum('quantity'));
    }

    public function testFailedOneCMoveDoesNotSaveManualDates(): void
    {
        [$plan, $first] = $this->plan(1);
        $payload = $this->payload($plan, [$this->edit($first)]);
        $payload['moves'] = [['productionOrderId' => $first->id, 'workshopSectionId' => app(DepartmentMap::class)->resolve('Цех Ленинский')->id, 'position' => 0]];
        $this->departmentSync->refusals = ['Тестовый отказ'];
        $this->postJson('/plan/save', $payload)->assertStatus(422);
        $this->assertNull($first->fresh()->manual_start_at);
        $this->assertSame(1, ProductionPlan::count());
    }

    public function testRepeatedSaveAndMoveCannotShiftFixedIntervalOrIntroduceOverlap(): void
    {
        [$plan, $first, $second] = $this->plan();
        $gap = $this->edit($second, '2026-11-20T10:00:00+05:00', '2026-11-20T15:00:00+05:00');
        $saved = $this->postJson('/plan/save', $this->payload($plan, [$gap]))->assertOk();
        $id = $saved->json('planId');
        $saved = $this->postJson('/plan/save', ['basePlanId' => $id, 'moves' => []])->assertOk()
            ->assertJsonPath('orders.1.sewingStartAt', $gap['startAt'])->assertJsonPath('orders.1.sewingEndAt', $gap['endAt']);
        $this->postJson('/plan/preview', ['basePlanId' => $saved->json('planId'), 'moves' => [
            ['productionOrderId' => $first->id, 'workshopSectionId' => $first->workshop_section_id, 'position' => 1],
        ]])->assertOk()->assertJsonPath('orders.1.sewingStartAt', $gap['startAt']);
    }
}
