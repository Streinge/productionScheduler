<?php

namespace Tests\Feature;

use App\Enums\OrderType;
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
use App\Support\Planning\PlanningLock;
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\Planning\StartFreeze;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

class PlanSaveTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTIVITY = 10000;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();

        $this->planner = User::factory()->planner()->create();
        $this->actingAs($this->planner);

        app(PlanningLock::class)->start($this->planner);
    }

    public function testSavedPlanBecomesTheCurrentOne(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $before = $this->currentPlan();

        $response = $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ]);

        $response->assertOk();

        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertTrue($saved->is_current);
        $this->assertFalse($before->fresh()->is_current);
        $this->assertSame($before->id, $saved->base_plan_id);
        $this->assertSame(2, ProductionPlan::query()->count());
    }

    public function testAuditConnectsRequestedMoveDecisionAndCommittedPlan(): void
    {
        config(['logging.diagnostics_enabled' => true]);
        config(['logging.channels.operations' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('operations');
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $before = $this->currentPlan();
        $response = $this->postJson('/plan/save', [
            'basePlanId' => $before->id,
            'moves' => [['productionOrderId' => $order->id, 'workshopSectionId' => $target->id,
                'private_extra' => 'MUST-NOT-BE-LOGGED']],
        ])->assertOk();

        $records = Log::channel('operations')->getLogger()->getHandlers()[0]->getRecords();
        $events = array_column(array_map(fn ($record) => ['event' => $record->message], $records), 'event');
        $this->assertContains('plan.save.validated', $events);
        $this->assertContains('plan.database.committed', $events);
        $this->assertContains('plan.saved', $events);
        $saved = array_values(array_filter($records, fn ($record) => $record->message === 'plan.saved'))[0];
        $this->assertSame($before->id, $saved->context['previous_plan_id']);
        $this->assertSame($response->json('planId'), $saved->context['plan_id']);
        $this->assertSame($response->headers->get('X-Operation-ID'), $saved->context['operation_id']);
        $decision = array_values(array_filter($records, fn ($record) => $record->message === 'plan.order.decision'))[0];
        $this->assertSame('write_required', $decision->context['reason']);
        $this->assertStringNotContainsString('MUST-NOT-BE-LOGGED', json_encode($records));
    }

    public function testFailedApplicationCommitIsLoggedAfterOneCAcceptedTheMove(): void
    {
        config(['logging.channels.operations' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('operations');
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $originalSection = $order->workshop_section_id;
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $before = $this->currentPlan();
        DB::listen(function ($event) {
            if (str_starts_with($event->sql, 'insert into "production_plans"')) {
                throw new \RuntimeException('Test database write failure');
            }
        });
        $this->postJson('/plan/save', [
            'basePlanId' => $before->id,
            'moves' => [['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]],
        ])->assertStatus(500);

        $this->assertSame([[$order->order_number, $target->id]], $this->departmentSync->written);
        $this->assertTrue($before->fresh()->is_current);
        $this->assertSame(1, ProductionPlan::count());
        $this->assertSame($originalSection, $order->fresh()->workshop_section_id);
        $records = Log::channel('operations')->getLogger()->getHandlers()[0]->getRecords();
        $rollback = array_values(array_filter($records, fn ($record) => $record->message === 'plan.database.rolled_back'));
        $this->assertCount(1, $rollback);
        $this->assertTrue($rollback[0]->context['onec_may_have_changes']);
        $this->assertSame($before->id, $rollback[0]->context['previous_plan_id']);
        $this->assertCount(0, array_filter($records, fn ($record) => in_array($record->message,
            ['plan.database.committed', 'plan.saved'], true)));
    }

    public function testSavingIsTheApproval(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $response = $this->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []]);

        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertNotNull($saved->approved_at);
        $this->assertSame($this->planner->id, $saved->approved_by_id);
        $this->assertSame($this->planner->id, $saved->user_id);
    }

    public function testMoveIsWrittenToTheOrder(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ])->assertOk();

        $this->assertSame($target->id, $order->fresh()->workshop_section_id);
    }

    public function testMovedOrderIsWrittenTo1CBeforeSaving(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ])->assertOk();

        $this->assertSame([[$order->order_number, $target->id]], $this->departmentSync->written);
    }

    public function testInternalOrderMovedInItsQueueIsNotWrittenTo1C(): void
    {
        $embroidery = $this->section('Цех Ленинский', 'Участок вышивки');
        $parent = $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->order($embroidery)->update(['order_type' => OrderType::Embroidery]);
        $internal = $this->order($embroidery);
        $internal->order_number = $parent->order_number . 'выш';
        $internal->parent_order_id = $parent->id;
        $internal->order_type = OrderType::Embroidery;
        $internal->save();

        $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $internal->id, 'workshopSectionId' => $embroidery->id, 'position' => 0]
            ]
        ])->assertOk();

        $this->assertSame([], $this->departmentSync->written);
        $this->assertSame($embroidery->id, $internal->fresh()->workshop_section_id);
    }

    /** Основной цех и Парадка в 1С — одно подразделение «Цех Ленинский». */
    public function testMoveBetweenMainAndExtraSectionIsNotWrittenTo1C(): void
    {
        $order = $this->movableOrder($this->section('Цех Ленинский', 'Основной цех'));
        $parade = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $this->currentPlan();

        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $parade->id]
            ]
        ])->assertOk();

        $this->assertSame([], $this->departmentSync->written);
        $this->assertSame($parade->id, $order->fresh()->workshop_section_id);
    }

    public function testUnmovedOrderIsNotWrittenTo1C(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $this->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []])->assertOk();

        $this->assertSame([], $this->departmentSync->written);
    }

    /** Решение пользователя 2026-09-27: 1С отказала — план не сохраняется. */
    public function testRefusalOf1CKeepsThePlanUnsaved(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $plan = $this->currentPlan();
        $this->departmentSync->refusals = ['И0000000348/2026: Объект заблокирован пользователем Петров'];

        $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ])
            ->assertStatus(422)
            ->assertJsonPath('refusals', ['И0000000348/2026: Объект заблокирован пользователем Петров']);

        $this->assertTrue($plan->refresh()->is_current);
        $this->assertSame(1, ProductionPlan::count());
        $this->assertNotSame($target->id, $order->fresh()->workshop_section_id);
    }

    public function testSavedDocumentCarriesTheNewSection(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $this->currentPlan();

        $response = $this->postJson('/plan/save', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ]);

        $saved = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertSame($target->id, $saved->contents_plan[(string) $order->id]['workshopSectionId']);
        $this->assertSame(
            $target->id,
            collect($response->json('orders'))->firstWhere('productionOrderId', $order->id)['workshopSectionId']
        );
    }

    public function testManagerCannotSave(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $this->actingAs(User::factory()->manager()->create());

        $this->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []])->assertForbidden();

        $this->assertSame(1, ProductionPlan::query()->count());
    }

    public function testSavingWithoutACurrentPlanIsRejected(): void
    {
        $this->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'сохранять нечего'));
    }

    public function testSavingAnOldPlanKeepsOnlyFirstOrderInThePastAndDoesNotDriftOnResave(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-01 12:00:00'));
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $first = $this->order($section);
        $second = $this->order($section);
        $first->update(['approved_by_manager_at' => now()->subDays(2)]);
        $second->update(['approved_by_manager_at' => now()->subDay()]);
        $plan = $this->currentPlan();
        $old = $plan->contents_plan;
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-17 12:00:00'));
        app(PlanningLock::class)->start($this->planner);

        $this->postJson('/plan/preview', ['basePlanId' => $plan->id, 'moves' => []])
            ->assertOk()
            ->assertJsonPath('orders.0.sewingEndAt', '2026-11-17T20:00:00+05:00')
            ->assertJsonPath('orders.1.sewingStartAt', '2026-11-18T08:00:00+05:00');
        $response = $this->postJson('/plan/save', ['basePlanId' => $plan->id, 'moves' => []])->assertOk();
        $saved = ProductionPlan::findOrFail($response->json('planId'));
        $this->assertSame($old[$first->id]['sewingStartAt'], $saved->contents_plan[$first->id]['sewingStartAt']);
        $this->assertSame('2026-11-17T20:00:00+05:00', $saved->contents_plan[$first->id]['sewingEndAt']);
        $this->assertSame('2026-11-18T08:00:00+05:00', $saved->contents_plan[$second->id]['sewingStartAt']);
        $this->assertSame($old, $plan->fresh()->contents_plan);
        $response = $this->postJson('/plan/save', ['basePlanId' => $saved->id, 'moves' => []])->assertOk();
        $this->assertSame($saved->contents_plan, ProductionPlan::findOrFail($response->json('planId'))->contents_plan);
    }

    private function currentPlan(): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())
        ]);

        $plan->user_id = $this->planner->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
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

    /**
     * Заказ, который по правилам можно переносить в любой день недели: перед
     * ним на участке стоит уже запущенный в работу — создан раньше всех и
     * шьётся ровно МЭСЗ смен, — и этот заказ лежит дальше МЭСЗ.
     */
    private function movableOrder(WorkshopSection $section): ProductionOrder
    {
        $this->order($section, app(StartFreeze::class)->shifts())
            ->update(['approved_by_manager_at' => now()->subMonth()]);

        return $this->order($section);
    }

    /**
     * @param  int  $shifts  сколько смен шьётся заказ: 1000 ₽ × 10 шт. — одна смена при PRODUCTIVITY
     */
    private function order(WorkshopSection $section, int $shifts = 1): ProductionOrder
    {
        $order = ProductionOrder::factory()->for($section)->create();

        $nomenclature = Nomenclature::factory()->create();
        $product = Product::factory()->create(['nomenclature_id' => $nomenclature->id]);

        ProductSewingCost::factory()->actual()->create([
            'product_id' => $product->id,
            'sewing_cost' => 1000.0
        ]);

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10 * $shifts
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

    private function currentPlanId(): ?int
    {
        return ProductionPlan::where('is_current', true)->value('id');
    }
}
