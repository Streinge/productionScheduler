<?php

namespace Tests\Feature;

use App\Enums\ProductivityOperation;
use App\Enums\RoleCode;
use App\Models\Nomenclature;
use App\Models\PlanCoordinator;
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
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PlanVariantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->setProductivity();
    }

    public function testManagerSavesHisOwnVariantAsALink(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $current = $this->currentPlan();

        $manager = User::factory()->manager()->create(['name' => 'Петров']);

        $response = $this->actingAs($manager)->postJson('/plan/variant', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ]);

        $response->assertOk();

        $variant = ProductionPlan::findOrFail($response->json('planId'));

        $this->assertFalse($variant->is_current);
        $this->assertNull($variant->approved_at);
        $this->assertSame($current->id, $variant->base_plan_id);
        $this->assertSame($manager->id, $variant->user_id);
        $this->assertStringContainsString('Петров', $variant->plan_title);
        $this->assertSame(
            $target->id,
            $variant->contents_plan[(string) $order->id]['workshopSectionId']
        );
    }

    /** Действующий план от варианта не меняется: это предложение, а не план. */
    public function testCurrentPlanIsUntouched(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $current = $this->currentPlan();

        $this->actingAs(User::factory()->manager()->create())->postJson('/plan/variant', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ])->assertOk();

        $this->assertTrue($current->refresh()->is_current);
        $this->assertSame(
            $order->workshop_section_id,
            $order->refresh()->workshop_section_id,
            'Перенос варианта не записывается самим заказам'
        );
        $this->assertSame(1, ProductionPlan::where('is_current', true)->count());
    }

    /**
     * Список согласующих — снимок состава на момент сохранения: менеджеры и
     * начальник отдела продаж. Начальник производства в него не входит — его
     * решение это утверждение плана целиком, а не отметка.
     */
    public function testCoordinatorsAreSnapshottedFromSalesRoles(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create(['name' => 'Петров']);
        $other = User::factory()->manager()->create(['name' => 'Сидоров']);
        $salesHead = User::factory()->role(RoleCode::SalesHead)->create(['name' => 'Козлов']);
        $head = User::factory()->planner()->create(['name' => 'Иванов']);

        $response = $this->actingAs($author)->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []]);

        $variant = ProductionPlan::findOrFail($response->json('planId'));
        $rows = $variant->coordinators()->with('coordinator')->get();

        $this->assertEqualsCanonicalizing(
            [$author->id, $other->id, $salesHead->id],
            $rows->pluck('user_id')->all()
        );
        $this->assertNotContains($head->id, $rows->pluck('user_id')->all());

        // Автор отмечен сразу: вариант его, спрашивать его согласия не у кого.
        $this->assertNotNull($rows->firstWhere('user_id', $author->id)->approved_at);
        $this->assertNull($rows->firstWhere('user_id', $other->id)->approved_at);
    }

    public function testVariantOpensByItsLink(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $manager = User::factory()->manager()->create(['name' => 'Петров']);
        $url = $this->actingAs($manager)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('url');

        $this->actingAs(User::factory()->planner()->create())
            ->get($url)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('BasePlan')
                ->where('variant.authorName', 'Петров')
                ->where('variant.isCurrent', false)
                ->has('variant.coordinators', 1)
                ->has('orders', 1));
    }

    public function testManagerMarksHimselfAsAgreed(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create(['name' => 'Петров']);
        $other = User::factory()->manager()->create(['name' => 'Сидоров']);

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs($other)
            ->post("/plan/variant/{$variantId}/agree")
            ->assertRedirect();

        $rows = PlanCoordinator::where('production_plan_id', $variantId)->get();

        $this->assertNotNull($rows->firstWhere('user_id', $other->id)->approved_at);
    }

    /** НОП подменяет менеджера: отметка за него, и видно, кто её поставил. */
    public function testSalesHeadMarksForAManager(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create(['name' => 'Петров']);
        $absent = User::factory()->manager()->create(['name' => 'Сидоров']);
        $salesHead = User::factory()->salesHead()->create(['name' => 'Иванова']);

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs($salesHead)
            ->post("/plan/variant/{$variantId}/agree-for/{$absent->id}")
            ->assertRedirect();

        $row = PlanCoordinator::where('production_plan_id', $variantId)->where('user_id', $absent->id)->firstOrFail();

        $this->assertNotNull($row->approved_at);
        $this->assertSame($salesHead->id, $row->marked_by_id);

        $this->actingAs($salesHead)->get("/plan/variant/{$variantId}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canAgreeFor', true)
            ->where('variant.coordinators', fn ($people) => collect($people)->firstWhere('name', 'Сидоров')['markedByName'] === 'Иванова'
                && collect($people)->firstWhere('name', 'Петров')['markedByName'] === null)
        );
    }

    /** НОП за всех отметился — начальник производства утверждает. */
    public function testVariantMarkedBySalesHeadCanBeApproved(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();
        $absent = User::factory()->manager()->create();
        $salesHead = User::factory()->salesHead()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs($salesHead)->post("/plan/variant/{$variantId}/agree-for/{$absent->id}");
        $this->actingAs($salesHead)->post("/plan/variant/{$variantId}/agree");

        $this->actingAs(User::factory()->planner()->create())
            ->post("/plan/variant/{$variantId}/approve")
            ->assertRedirect('/basePlan');

        $this->assertTrue(ProductionPlan::findOrFail($variantId)->is_current);
    }

    public function testManagerCannotMarkForAnother(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();
        $other = User::factory()->manager()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs($author)
            ->post("/plan/variant/{$variantId}/agree-for/{$other->id}")
            ->assertForbidden();

        $this->assertNull(PlanCoordinator::where('production_plan_id', $variantId)->where('user_id', $other->id)->value('approved_at'));
    }

    public function testOwnMarkRecordsItsAuthor(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->assertSame(
            $author->id,
            PlanCoordinator::where('production_plan_id', $variantId)->where('user_id', $author->id)->value('marked_by_id')
        );
    }

    /** Время первой отметки — факт, и переписывать его нечем. */
    public function testSecondAgreementKeepsTheFirstTime(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();
        $other = User::factory()->manager()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs($other)->post("/plan/variant/{$variantId}/agree");

        $first = PlanCoordinator::where('production_plan_id', $variantId)
            ->where('user_id', $other->id)
            ->value('approved_at');

        $this->travel(2)->minutes();

        $this->actingAs($other)->post("/plan/variant/{$variantId}/agree");

        $this->assertEquals(
            $first,
            PlanCoordinator::where('production_plan_id', $variantId)
                ->where('user_id', $other->id)
                ->value('approved_at')
        );
    }

    /**
     * Начальник производства не согласующий: его решение — утверждение плана
     * целиком, а не отметка в списке.
     */
    public function testOutsiderCannotAgree(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $variantId = $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs(User::factory()->planner()->create())
            ->post("/plan/variant/{$variantId}/agree")
            ->assertForbidden();
    }

    public function testScreenTellsWhetherICanAgree(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();
        $other = User::factory()->manager()->create();

        $url = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('url');

        // Автор уже отмечен при сохранении варианта.
        $this->actingAs($author)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canAgree', false)
            ->where('variant.iAgreed', true)
            ->where('variant.agreedCount', 1));

        $this->actingAs($other)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canAgree', true)
            ->where('variant.iAgreed', false));

        $this->actingAs($other)->post("/plan/variant/" . ProductionPlan::latest('id')->value('id') . "/agree");

        $this->actingAs($other)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canAgree', false)
            ->where('variant.iAgreed', true)
            ->where('variant.agreedCount', 2));
    }

    public function testHeadApprovesTheVariantWhenEveryoneAgrees(): void
    {
        $order = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $target = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $current = $this->currentPlan();

        $author = User::factory()->manager()->create();
        $head = User::factory()->planner()->create();

        $variantId = $this->actingAs($author)->postJson('/plan/variant', [
            'basePlanId' => $this->currentPlanId(),
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]
        ])->json('planId');

        $this->actingAs($head)
            ->post("/plan/variant/{$variantId}/approve")
            ->assertRedirect('/basePlan');

        $variant = ProductionPlan::findOrFail($variantId);

        $this->assertTrue($variant->is_current);
        $this->assertNotNull($variant->approved_at);
        $this->assertSame($head->id, $variant->approved_by_id);
        $this->assertFalse($current->refresh()->is_current);

        // Раскладка варианта переехала на сам заказ: без этого она потерялась
        // бы при первой же пересборке плана.
        $this->assertSame($target->id, $order->refresh()->workshop_section_id);
        $this->assertNotNull($order->queue_position);

        // Перенос из варианта сразу пишется в 1С (п. 8 задания).
        $this->assertSame([[$order->order_number, $target->id]], $this->departmentSync->written);
    }

    /** Несогласие в том и состоит, что отметку не ставят. */
    public function testVariantIsNotApprovedWhileSomeoneIsSilent(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $current = $this->currentPlan();

        $author = User::factory()->manager()->create();
        User::factory()->manager()->create(['name' => 'Молчаливый Сидоров']);

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs(User::factory()->planner()->create())
            ->post("/plan/variant/{$variantId}/approve")
            ->assertSessionHasErrors('variant');

        $this->assertFalse(ProductionPlan::findOrFail($variantId)->is_current);
        $this->assertTrue($current->refresh()->is_current);
    }

    public function testManagerMayNotApproveAVariant(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('planId');

        $this->actingAs($author)
            ->post("/plan/variant/{$variantId}/approve")
            ->assertForbidden();

        $this->assertFalse(ProductionPlan::findOrFail($variantId)->is_current);
    }

    public function testScreenShowsTheApproveButtonOnlyToPlannersAndOnlyWhenReady(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $this->currentPlan();

        $author = User::factory()->manager()->create();
        $silent = User::factory()->manager()->create();
        $head = User::factory()->planner()->create();

        $url = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->json('url');

        // Согласны не все — кнопки нет даже у начальника производства.
        $this->actingAs($head)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canApprove', false));

        $this->actingAs($silent)->post('/plan/variant/' . ProductionPlan::latest('id')->value('id') . '/agree');

        $this->actingAs($head)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canApprove', true));

        $this->actingAs($author)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('variant.canApprove', false));
    }

    /** Обычный экран плана вариантом не притворяется. */
    public function testCurrentPlanScreenHasNoVariantHeader(): void
    {
        $this->currentPlan();

        $this->actingAs(User::factory()->manager()->create())
            ->get('/basePlan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('variant', null));
    }

    public function testVariantWithoutACurrentPlanIsRefused(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(422);

        $this->assertSame(0, ProductionPlan::count());
    }

    public function testStrangerWithoutARoleSeesNothing(): void
    {
        $this->currentPlan();

        $this->actingAs(User::factory()->create())
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertForbidden();

        $this->assertSame(0, PlanCoordinator::count());
    }

    public function testScreenKnowsWhichPlanItShows(): void
    {
        $plan = $this->currentPlan();

        $this->actingAs(User::factory()->manager()->create())
            ->get('/basePlan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('currentPlanId', $plan->id));
    }

    public function testMoveWithoutThePlanOfTheScreenIsRejected(): void
    {
        $this->currentPlan();

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/preview', ['moves' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('basePlanId');
    }

    /** Экран открыт до того, как план сменили: двигать по нему нечего. */
    public function testMoveOnAReplacedPlanIsRefused(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $old = $this->currentPlan();
        $this->replacePlan($old);

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/preview', ['basePlanId' => $old->id, 'moves' => []])
            ->assertStatus(409)
            ->assertJsonPath('stale', true);
    }

    public function testVariantOfAReplacedPlanIsNotSaved(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $old = $this->currentPlan();
        $this->replacePlan($old);

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', ['basePlanId' => $old->id, 'moves' => []])
            ->assertStatus(409);

        $this->assertSame(2, ProductionPlan::count());
    }

    public function testHeadCannotSaveOverAReplacedPlan(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $old = $this->currentPlan();
        $new = $this->replacePlan($old);

        $head = User::factory()->planner()->create();
        app(PlanningLock::class)->start($head);

        $this->actingAs($head)
            ->postJson('/plan/save', ['basePlanId' => $old->id, 'moves' => []])
            ->assertStatus(409);

        $this->assertTrue($new->fresh()->is_current);
        $this->assertSame(2, ProductionPlan::count());
    }

    /**
     * Вариант снят с плана, который потом сменили: утвердить его — затереть
     * то, что сохранили после. Отменяет «забудь про протух» от 2026-09-09.
     */
    public function testStaleVariantCannotBeApproved(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $old = $this->currentPlan();

        $variantId = $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', ['basePlanId' => $old->id, 'moves' => []])
            ->json('planId');

        $new = $this->replacePlan($old);

        $this->actingAs(User::factory()->planner()->create())
            ->from("/plan/variant/{$variantId}")
            ->post("/plan/variant/{$variantId}/approve")
            ->assertSessionHasErrors(['variant' => 'Вариант устарел: план изменился после его сохранения']);

        $this->assertFalse(ProductionPlan::findOrFail($variantId)->is_current);
        $this->assertTrue($new->fresh()->is_current);
    }

    public function testVariantCannotRestoreAnOrderWhoseSalesApprovalWasRemoved(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $current = $this->currentPlan();
        $variantId = $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', ['basePlanId' => $current->id, 'moves' => []])
            ->assertOk()->json('planId');
        $order->update(['approved_by_sales_head' => false]);

        $this->actingAs(User::factory()->planner()->create())
            ->from("/plan/variant/{$variantId}")->post("/plan/variant/{$variantId}/approve")
            ->assertSessionHasErrors(['variant' => 'В варианте есть заказы без утверждения начальником отдела продаж. Пересоберите план.']);
        $this->assertTrue($current->fresh()->is_current);
        $this->assertFalse(ProductionPlan::findOrFail($variantId)->is_current);
    }

    public function testStaleVariantCannotBeAgreed(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $old = $this->currentPlan();

        $author = User::factory()->manager()->create();
        $other = User::factory()->manager()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $old->id, 'moves' => []])
            ->json('planId');

        $this->replacePlan($old);

        $this->actingAs($other)
            ->from("/plan/variant/{$variantId}")
            ->post("/plan/variant/{$variantId}/agree")
            ->assertSessionHasErrors('variant');

        $this->assertNull(
            PlanCoordinator::where('production_plan_id', $variantId)
                ->where('user_id', $other->id)
                ->value('approved_at')
        );
    }

    public function testStaleVariantScreenSaysSoAndHidesTheButtons(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));
        $old = $this->currentPlan();

        $author = User::factory()->manager()->create();
        $other = User::factory()->manager()->create();

        $variantId = $this->actingAs($author)
            ->postJson('/plan/variant', ['basePlanId' => $old->id, 'moves' => []])
            ->json('planId');

        $this->actingAs($other)
            ->get("/plan/variant/{$variantId}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('variant.isStale', false)
                ->where('variant.canAgree', true));

        $this->replacePlan($old);

        $this->actingAs($other)
            ->get("/plan/variant/{$variantId}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('variant.isStale', true)
                ->where('variant.canAgree', false)
                ->where('variant.canApprove', false));
    }

    /**
     * Пометки лежат в самой раскладке варианта: перенесённый — `movedByAuthor`,
     * подвинутый чужим переносом — `shiftedFromBase`, остальные — ни то ни другое.
     */
    public function testVariantMarksMovedAndShiftedOrders(): void
    {
        $amz = $this->section('Цех АМЗ', 'Поток пошива спецодежды');
        $standing = $this->movableOrder($amz);
        $moving = $this->movableOrder($this->section('Цех ЧТЗ', 'Основной цех'));
        $untouched = $this->order($this->section('Цех Ленинский', 'Основной цех'));
        $base = $this->currentPlan();

        // Основу сохранили утром, вариант — днём: очереди начинаются от
        // текущего момента, и нетронутые заказы всё равно не должны считаться
        // сдвинутыми.
        $this->travel(3)->hours();

        $variantId = $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', [
                'basePlanId' => $base->id,
                'moves' => [
                    // Место 1 — сразу за запущенным в работу заказом.
                    ['productionOrderId' => $moving->id, 'workshopSectionId' => $amz->id, 'position' => 1]
                ]
            ])
            ->assertOk()
            ->json('planId');

        $contents = ProductionPlan::findOrFail($variantId)->contents_plan;

        $this->assertTrue($contents[(string) $moving->id]['movedByAuthor']);
        $this->assertFalse($contents[(string) $moving->id]['shiftedFromBase']);

        $this->assertFalse($contents[(string) $standing->id]['movedByAuthor']);
        $this->assertTrue($contents[(string) $standing->id]['shiftedFromBase']);

        $this->assertFalse($contents[(string) $untouched->id]['movedByAuthor']);
        $this->assertFalse($contents[(string) $untouched->id]['shiftedFromBase']);
    }

    /** Действующий план пометок не носит: они — свойство предложения. */
    public function testSavedPlanHasNoMarks(): void
    {
        $this->order($this->section('Цех ЧТЗ', 'Основной цех'));

        $this->assertArrayNotHasKey(
            'movedByAuthor',
            collect($this->currentPlan()->contents_plan)->first()
        );
    }

    private function replacePlan(ProductionPlan $old): ProductionPlan
    {
        $old->is_current = false;
        $old->save();

        return $this->currentPlan();
    }

    private function currentPlan(): ProductionPlan
    {
        $contents = app(ProductionPlanBuilder::class)->build(ProductionOrder::all());

        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => $contents
        ]);

        $plan->user_id = User::factory()->planner()->create()->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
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
     * @param  int  $shifts  сколько смен шьётся заказ: 1000 ₽ × 10 шт. — одна смена при производительности 10 000
     */
    private function order(WorkshopSection $section, int $shifts = 1): ProductionOrder
    {
        $order = ProductionOrder::factory()->for($section)->create();

        $product = Product::factory()->create([
            'nomenclature_id' => Nomenclature::factory()->create()->id
        ]);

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

    private function currentPlanId(): ?int
    {
        return ProductionPlan::where('is_current', true)->value('id');
    }
}
