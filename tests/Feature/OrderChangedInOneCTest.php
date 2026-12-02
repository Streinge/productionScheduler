<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\OrderChangeDetector;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\Planning\PlanningLock;
use App\Support\Planning\ProductionPlanBuilder;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

/**
 * Этап 4: заказ, изменённый в 1С (решения пользователя 2026-09-30).
 */
class OrderChangedInOneCTest extends TestCase
{
    use RefreshDatabase;

    private User $planner;

    private FakeOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-09-29 12:00:00'));

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();

        $this->source = new FakeOrderSource();
        $this->app->instance(ProductionOrderSource::class, $this->source);

        $this->planner = User::factory()->planner()->create();
    }

    public function testImportMarksOrderInPlanAndLeavesItOld(): void
    {
        [$first] = $this->planWithTwoOrders();

        $stored = $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));

        $this->assertSame(10, $stored->items()->sum('quantity'));
        $this->assertNotNull($stored->onec_changed_at);
        $this->assertSame('Костюм рабочий (КОС001): количество 10 → 30', $stored->onec_changes);
        $this->assertSame($first->id, $stored->id);
    }

    public function testDesiredDateAloneIsAcceptedSilently(): void
    {
        $this->planWithTwoOrders();

        $stored = $this->importChanged($this->sourceOrder('И0000000001', desiredReadyAt: '2026-11-20'));

        $this->assertNull($stored->onec_changed_at);
        $this->assertSame('2026-11-20', $stored->desired_ready_at->format('Y-m-d'));
    }

    public function testMixedChangeWaitsAsAWhole(): void
    {
        $this->planWithTwoOrders();

        $stored = $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0, desiredReadyAt: '2026-11-20'));

        $this->assertNotNull($stored->onec_changed_at);
        $this->assertSame('2026-10-15', $stored->desired_ready_at->format('Y-m-d'));
        $this->assertStringContainsString('желаемая дата: 15.10.2026 → 20.11.2026', $stored->onec_changes);
    }

    public function testOrderOutsideThePlanIsUpdatedAtOnce(): void
    {
        $stored = $this->importer()->importNew($this->sourceOrder('И0000000001'));

        $updated = $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));

        $this->assertSame($stored->id, $updated->id);
        $this->assertNull($updated->onec_changed_at);
        $this->assertSame(30, $updated->items()->sum('quantity'));
    }

    public function testRevertedChangeTakesTheMarkAway(): void
    {
        $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));

        $stored = $this->importChanged($this->sourceOrder('И0000000001'));

        $this->assertNull($stored->onec_changed_at);
    }

    public function testSectionChosenByTheHeadSurvivesTheUpdate(): void
    {
        $stored = $this->importer()->importNew($this->sourceOrder('И0000000001', department: 'Цех Ленинский'));
        $medicine = $this->section('Цех Ленинский', 'Участок пошива легкой униформы');
        $stored->workshop_section_id = $medicine->id;
        $stored->save();
        $this->currentPlan();

        $updated = $this->importer()->importChanged(
            $this->sourceOrder('И0000000001', department: 'Цех Ленинский', quantity: 30.0),
            $stored->fresh(),
            forcedByHead: true
        );

        $this->assertSame($medicine->id, $updated->workshop_section_id);
        $this->assertSame(30, $updated->items()->sum('quantity'));
    }

    public function testChangedDepartmentGoesToTheEndOfTheNewQueue(): void
    {
        [$first] = $this->planWithTwoOrders();
        $amz = $this->importer()->importNew($this->sourceOrder('И0000000003', department: 'Цех АМЗ'));
        $this->currentPlan();

        $marked = $this->importChanged($this->sourceOrder('И0000000001', department: 'Цех АМЗ'));
        $this->assertStringContainsString('подразделение: Цех ЧТЗ → Цех АМЗ', $marked->onec_changes);

        $updated = $this->importer()->importChanged(
            $this->sourceOrder('И0000000001', department: 'Цех АМЗ'),
            $first->fresh(),
            forcedByHead: true
        );

        $this->assertSame($amz->workshop_section_id, $updated->workshop_section_id);
        $this->assertGreaterThan($amz->fresh()->queue_position, $updated->queue_position);
    }

    public function testStitchesChangeMarksTheOrder(): void
    {
        $parent = $this->importer()->importNew($this->sourceOrder('И0000000001', stitches: 3589));
        $this->assertSame(1, $parent->internalOrders()->count());
        $this->currentPlan();

        $stored = $this->importChanged($this->sourceOrder('И0000000001', stitches: 18000));

        $this->assertNotNull($stored->onec_changed_at);
        $this->assertStringContainsString('вышивка: 35 890 → 180 000 стежков', $stored->onec_changes);
        $this->assertSame(35890.0, $parent->internalOrders()->first()->work_amount);
    }

    /**
     * Найдено на копии 1С 2026-09-30: у заказа с причиной разбора «выш» не
     * заводится, и ждать его трудоёмкость нельзя — иначе заказ «менялся» бы
     * в каждом импорте.
     */
    public function testOrderUnderReviewDoesNotExpectAnInternalOrder(): void
    {
        $order = $this->sourceOrder('И0000000001', stitches: 3589, sewingCost: null);
        $stored = $this->importer()->importNew($order);

        $this->assertSame(0, $stored->internalOrders()->count());
        $this->assertFalse(app(OrderChangeDetector::class)->hasChanged(
            $order,
            $stored->fresh()->load('items.product.nomenclature', 'additionalWorks.product.nomenclature', 'manualReviews', 'internalOrders')
        ));
    }

    public function testRefreshInPreviewShowsTheNewLayoutWithoutWriting(): void
    {
        [$first, $second] = $this->planWithTwoOrders();
        $plan = ProductionPlan::where('is_current', true)->firstOrFail();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->startPlanning();

        $response = $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id]]
        ])->assertOk();

        $this->assertSame($first->id, $response->json('refreshed.0.productionOrderId'));
        $this->assertNotEmpty($response->json('refreshed.0.signature'));
        $this->assertContains($second->id, array_column($response->json('shifted'), 'productionOrderId'));

        $this->assertSame(10, $first->items()->sum('quantity'));
        $this->assertNotNull($first->fresh()->onec_changed_at);
    }

    public function testSaveWritesTheRefreshTogetherWithThePlan(): void
    {
        [$first] = $this->planWithTwoOrders();
        $plan = ProductionPlan::where('is_current', true)->firstOrFail();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->startPlanning();

        $signature = $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id]]
        ])->json('refreshed.0.signature');

        $response = $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id, 'signature' => $signature]]
        ])->assertOk();

        $first->refresh();
        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertSame(30, $first->items()->sum('quantity'));
        $this->assertNull($first->onec_changed_at);
        $this->assertSame(30, $saved->contents_plan[(string) $first->id]['item']['quantity']);
        $this->assertSame([], $response->json('changedOrderIds'));
    }

    public function testLoginLoadStartsPlanningAndOpensChangesInsteadOfReview(): void
    {
        [$first] = $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->actingAs($this->planner)->postJson('/orders/load')
            ->assertOk()->assertJsonPath('url', route('plan.show'));

        $this->assertSame($this->planner->id, app(PlanningLock::class)->current()->user_id);
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('planning.isMine', true)
            ->where('changedOrders.0.id', $first->id)
            ->where('changedOrders.0.lines.0', 'Костюм рабочий (КОС001): количество 10 → 30')
            ->where('planOutdated', true));
    }

    public function testLoginLoadKeepsOtherPlannersLockAndStillShowsChanges(): void
    {
        [$first] = $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $other = User::factory()->planner()->create();
        app(PlanningLock::class)->start($other);

        $this->actingAs($this->planner)->postJson('/orders/load')
            ->assertOk()->assertJsonPath('url', route('plan.show'));
        $this->assertSame($other->id, app(PlanningLock::class)->current()->user_id);
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('planning.isMine', false)
            ->where('planning.userName', $other->name)
            ->where('changedOrders.0.id', $first->id));
        $this->postJson('/plan/preview', ['moves' => [], 'refreshes' => [['productionOrderId' => $first->id]]])
            ->assertStatus(423);
    }

    public function testSaveWithPartialRefreshKeepsOtherOrderOldAndOutdated(): void
    {
        [$first, $second] = $this->planWithTwoOrders();
        $plan = ProductionPlan::where('is_current', true)->firstOrFail();
        $one = $this->sourceOrder('И0000000001', quantity: 30.0);
        $two = $this->sourceOrder('И0000000002', quantity: 40.0, documentAt: '2026-09-02 10:00');
        $this->importChanged($one);
        $this->importChanged($two);
        $this->source->orders = collect([$one, $two]);
        $this->startPlanning();

        $signature = $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id, 'moves' => [], 'refreshes' => [['productionOrderId' => $first->id]]
        ])->assertOk()->json('refreshed.0.signature');
        $response = $this->postJson('/plan/save', [
            'basePlanId' => $plan->id, 'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id, 'signature' => $signature]]
        ])->assertOk()->assertJsonCount(1, 'changedOrders')->assertJsonPath('changedOrders.0.id', $second->id);

        $saved = ProductionPlan::findOrFail($response->json('planId'));
        $this->assertSame(30, $first->items()->sum('quantity'));
        $this->assertNull($first->fresh()->onec_changed_at);
        $this->assertSame(10, $second->items()->sum('quantity'));
        $this->assertNotNull($second->fresh()->onec_changed_at);
        $this->assertSame(10, $saved->contents_plan[(string) $second->id]['item']['quantity']);
        $this->post('/orders/onec-changes/seen')->assertRedirect();
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('planOutdated', true)->where('changedOrders.0.id', $second->id));
        $this->post('/logout')->assertRedirect();
        $this->actingAs($this->planner)->postJson('/orders/load')->assertOk();
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('planning.isMine', true)->where('changedOrders.0.id', $second->id));
    }

    public function testSaveWithoutRefreshingKeepsAllChangesPending(): void
    {
        [$first] = $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->startPlanning();
        $this->postJson('/plan/save', ['basePlanId' => ProductionPlan::where('is_current', true)->firstOrFail()->id, 'moves' => []])
            ->assertOk()->assertJsonPath('changedOrders.0.id', $first->id);
        $this->assertSame(10, $first->items()->sum('quantity'));
        $this->assertNotNull($first->fresh()->onec_changed_at);
    }

    public function testSaveIsRefusedWhenOneCChangedAgain(): void
    {
        [$first] = $this->planWithTwoOrders();
        $plan = ProductionPlan::where('is_current', true)->firstOrFail();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->startPlanning();

        $signature = $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id]]
        ])->json('refreshed.0.signature');

        $this->source->orders = collect([$this->sourceOrder('И0000000001', quantity: 40.0)]);

        $this->postJson('/plan/save', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id, 'signature' => $signature]]
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'План не сохранён: заказ снова изменён в 1С — обновите его ещё раз: И0000000001/2026');

        $this->assertSame(10, $first->items()->sum('quantity'));
        $this->assertTrue($plan->fresh()->is_current);
    }

    public function testRefreshNeedsThePlanningMode(): void
    {
        [$first] = $this->planWithTwoOrders();
        $plan = ProductionPlan::where('is_current', true)->firstOrFail();
        $this->actingAs($this->planner);

        $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id,
            'moves' => [],
            'refreshes' => [['productionOrderId' => $first->id]]
        ])->assertForbidden();
    }

    public function testFinishingTheReviewIsBlockedWhileOrdersAreChanged(): void
    {
        $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->actingAs($this->planner);

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canFinish', false)
            ->where('changedInOneC.0.key', 'И0000000001/2026')
        );

        $this->post('/orders/review/finish')->assertSessionHasErrors('finish');
    }

    public function testHeadSeesTheWindowUntilAcknowledged(): void
    {
        [$first] = $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->actingAs($this->planner);

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('oneCChanges.0.key', 'И0000000001/2026')
            ->where('oneCChanges.0.lines.0', 'Костюм рабочий (КОС001): количество 10 → 30')
            ->where('changedOrderIds', [$first->id])
        );

        $this->post('/orders/onec-changes/seen')->assertRedirect();

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page->where('oneCChanges', null));

        // Изменился текст — окно снова.
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 40.0));

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('oneCChanges.0.lines.0', 'Костюм рабочий (КОС001): количество 10 → 40')
        );
    }

    public function testManagerDoesNotSeeTheWindow(): void
    {
        $this->planWithTwoOrders();
        $this->importChanged($this->sourceOrder('И0000000001', quantity: 30.0));
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page->where('oneCChanges', null));
    }

    /**
     * @return array{0: ProductionOrder, 1: ProductionOrder}
     */
    private function planWithTwoOrders(): array
    {
        $first = $this->importer()->importNew($this->sourceOrder('И0000000001'));
        $second = $this->importer()->importNew($this->sourceOrder('И0000000002', documentAt: '2026-09-02 10:00'));

        $this->currentPlan();

        return [$first, $second];
    }

    private function importChanged(SourceOrder $order): ProductionOrder
    {
        $this->source->orders = collect([$order]);

        $stored = ProductionOrder::query()
            ->where('order_number', $order->orderNumber)
            ->where('order_year', $order->orderYear)
            ->with(['items.product.nomenclature', 'additionalWorks.product.nomenclature', 'manualReviews', 'internalOrders'])
            ->firstOrFail();

        return $this->importer()->importChanged($order, $stored)->fresh();
    }

    private function startPlanning(): void
    {
        $this->actingAs($this->planner);
        app(PlanningLock::class)->start($this->planner);
    }

    private function currentPlan(): ProductionPlan
    {
        ProductionPlan::query()->update(['is_current' => false]);

        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::query()->inWork()->get())
        ]);

        $plan->user_id = $this->planner->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
    }

    private function importer(): ProductionOrderImporter
    {
        return app(ProductionOrderImporter::class);
    }

    private function sourceOrder(
        string $number,
        string $department = 'Цех ЧТЗ',
        float $quantity = 10.0,
        string $desiredReadyAt = '2026-10-15',
        string $documentAt = '2026-09-01 10:00',
        ?int $stitches = null,
        ?float $sewingCost = 1000.0
    ): SourceOrder {
        $works = $stitches === null ? [] : [new SourceOrderItem(
            nomenclatureName: 'Вышивка',
            sku: null,
            characteristicName: null,
            quantity: $quantity,
            sewingCost: 2.0,
            isService: true,
            specificationName: 'Герб на груди',
            stitches: $stitches
        )];

        return new SourceOrder(
            orderNumber: $number,
            orderYear: 2026,
            documentAt: CarbonImmutable::parse($documentAt),
            department: $department,
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse($desiredReadyAt),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: [new SourceOrderItem(
                nomenclatureName: 'Костюм рабочий',
                sku: 'КОС001',
                characteristicName: null,
                quantity: $quantity,
                sewingCost: $sewingCost
            )],
            additionalWorks: $works
        );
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
                        'productivity' => $operation === ProductivityOperation::Sewing ? 10000 : 10
                    ]);
            }
        }
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
