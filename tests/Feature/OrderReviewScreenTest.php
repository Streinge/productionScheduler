<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\ProductivityOperation;
use App\Enums\RoleCode;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\TrueSewingCostCommon;
use App\Models\User;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class OrderReviewScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    public function testOrdersWaitingForReviewReachTheScreen(): void
    {
        $order = $this->order('И0000000348');
        $order->product_name = 'Китель парадный «Кадет»';
        $order->save();
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('OrderReview')
            ->has('waiting', 1)
            ->where('waiting.0.orderNumber', 'И0000000348')
            ->where('waiting.0.productName', 'Китель парадный «Кадет»')
            ->where('waiting.0.reasons.0.code', 'missingPrice')
            ->where('waiting.0.reasons.0.label', ManualReviewReason::MissingPrice->label())
        );
    }

    public function testMissingWorkSkuDetailsReachTheScreen(): void
    {
        $order = $this->order('TEST001');
        $order->manualReviews()->create([
            'reason' => ManualReviewReason::AdditionalWorkMissingSku,
            'details' => 'Дополнительная обработка'
        ]);
        $this->actingAs(User::factory()->planner()->create());
        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('waiting.0.reasons.0.code', 'additionalWorkMissingSku')
            ->where('waiting.0.reasons.0.label', 'У дополнительной работы нет артикула')
            ->where('waiting.0.reasons.0.details', 'Дополнительная обработка'));
    }

    public function testSewingCostCheckReachesTheScreen(): void
    {
        TrueSewingCostCommon::create(['sku' => 'КОС623', 'name' => 'Костюм', 'sewing_cost' => 1597, 'is_actual' => true]);
        TrueSewingCostCommon::create(['sku' => 'КОС623 КУР100', 'sewing_cost' => 1026, 'is_actual' => true]);

        $order = $this->order('И0000000348');
        $order->manualReviews()->create([
            'reason' => ManualReviewReason::FileSewingCostUnresolved,
            'details' => "КУР319 (общий файл): не найден
КОС623 (общий файл): КОС623 «Костюм» — 1597; КОС623 КУР100 — 1026"
        ]);
        $other = $this->order('И0000000349');
        $this->addReason($other, ManualReviewReason::MissingPrice);

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('waiting.0.sewingCostCheck', [
                ['table' => 'common', 'tableLabel' => 'общий файл', 'sku' => 'КУР319', 'variants' => []],
                [
                    'table' => 'common',
                    'tableLabel' => 'общий файл',
                    'sku' => 'КОС623',
                    'variants' => ['КОС623 «Костюм» — 1597', 'КОС623 КУР100 — 1026']
                ]
            ])
            ->where('waiting.1.sewingCostCheck', null)
        );
    }

    public function testOrderWithoutReasonsIsNotOnTheScreen(): void
    {
        $this->order('И0000000348');

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('waiting', 0)
            ->has('broken', 0)
        );
    }

    /**
     * Ни причины, ни позиций — это сбой импорта, а не решение начальника
     * производства: считать по такому заказу нечего, и план из-за него не
     * соберётся.
     */
    public function testOrderWithoutItemsAndReasonsGoesToTheBrokenList(): void
    {
        $this->order('И0000000349', withItem: false);

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('broken', 1)
            ->where('broken.0.orderNumber', 'И0000000349')
            ->where('broken.0.itemsCount', 0)
        );
    }

    public function testStaleOrdersAreListedSeparately(): void
    {
        config(['import.stale_months' => 3]);

        $this->order('И0000000350', createdAt: now()->subMonths(4));
        $this->order('И0000000351', createdAt: now()->subDays(3));

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('stale', 1)
            ->where('stale.0.orderNumber', 'И0000000350')
            ->where('staleMonths', 3)
        );
    }

    public function testArchivedOrdersAreShownApartAndNotAmongTheWaiting(): void
    {
        $order = $this->order('И0000000352');
        $this->addReason($order, ManualReviewReason::MixedProducts);

        $admin = User::factory()->planner()->create();

        $order->archived_at = now();
        $order->archived_by_id = $admin->id;
        $order->save();

        $this->actingAs($admin);

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('waiting', 0)
            ->has('archived', 1)
            ->where('archived.0.orderNumber', 'И0000000352')
            ->where('archived.0.archivedByName', $admin->name)
        );
    }

    public function testPlanIsFinishableOnlyWhenNothingIsLeftToReview(): void
    {
        $order = $this->order('И0000000353');

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canFinish', true)
        );

        $this->addReason($order, ManualReviewReason::MissingSku);

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canFinish', false)
        );
    }

    public function testHeadOfProductionArchivesAnOrderFromTheScreen(): void
    {
        $order = $this->order('И0000000354');
        $this->addReason($order, ManualReviewReason::MixedProducts);

        $head = User::factory()->planner()->create();

        $this->actingAs($head)
            ->post("/orders/{$order->id}/archive")
            ->assertRedirect();

        $order->refresh();

        $this->assertNotNull($order->archived_at);
        $this->assertSame($head->id, $order->archived_by_id);
    }

    /**
     * Повторное решение не перетирает первого: след о том, кто убрал заказ,
     * терять нельзя.
     */
    public function testSecondArchivingKeepsTheFirstDecision(): void
    {
        $order = $this->order('И0000000355');

        $first = User::factory()->planner()->create();
        $second = User::factory()->planner()->create();

        $this->actingAs($first)->post("/orders/{$order->id}/archive");

        $archivedAt = $order->refresh()->archived_at;

        $this->actingAs($second)->post("/orders/{$order->id}/archive");

        $order->refresh();

        $this->assertSame($first->id, $order->archived_by_id);
        $this->assertEquals($archivedAt, $order->archived_at);
    }

    public function testArchivedOrderIsReturnedToWork(): void
    {
        $order = $this->order('И0000000356');
        $head = User::factory()->planner()->create();

        $this->actingAs($head)->post("/orders/{$order->id}/archive");
        $this->actingAs($head)->post("/orders/{$order->id}/return")->assertRedirect();

        $order->refresh();

        $this->assertNull($order->archived_at);
        $this->assertNull($order->archived_by_id);
    }

    public function testManagerMayNotArchiveAnOrder(): void
    {
        $order = $this->order('И0000000357');

        $this->actingAs(User::factory()->manager()->create())
            ->post("/orders/{$order->id}/archive")
            ->assertForbidden();

        $this->assertNull($order->refresh()->archived_at);
    }

    public function testRefreshingAnOrderTakesItsReasonAway(): void
    {
        $order = $this->order('И0000000370', withItem: false);
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->useSource(new Collection([$this->sourceOrder($order, 630.0)]));

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/refresh")
            ->assertRedirect();

        $this->assertSame(0, $order->manualReviews()->count());
        $this->assertSame(1, $order->items()->count());
        $this->assertStringContainsString('причин разбора не осталось', session('status'));
    }

    /**
     * Причина могла и остаться: в 1С поправили не то. Тогда экран говорит, чего
     * заказу не хватает сейчас, а не молча возвращает ту же строку.
     */
    public function testRefreshingSaysWhatStillWaits(): void
    {
        $order = $this->order('И0000000371', withItem: false);
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->useSource(new Collection([$this->sourceOrder($order, null)]));

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/refresh");

        $this->assertSame(1, $order->manualReviews()->count());
        $this->assertStringContainsString('ждёт разбора', session('status'));
    }

    public function testOrderMissingInOneCIsExplained(): void
    {
        $order = $this->order('И0000000372');

        $this->useSource(new Collection());

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/refresh")
            ->assertSessionHasErrors('refresh');
    }

    /**
     * База 1С живёт только на машине заказчика и на домашней копии: на любой
     * другой машине кнопка обязана объяснить это, а не показать пятисотую.
     */
    public function testUnreachableOneCIsExplained(): void
    {
        $order = $this->order('И0000000373');

        $this->app->instance(ProductionOrderSource::class, new UnreachableOrderSource());

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/refresh")
            ->assertSessionHasErrors('refresh');

        $message = session('errors')->first('refresh');

        $this->assertStringContainsString('could not find driver', $message);
        // Текст запроса драйвер дописывает к своей ошибке сам: в интерфейсе
        // ему делать нечего.
        $this->assertStringNotContainsString('select', $message);
    }

    public function testManagerMayNotRefreshAnOrder(): void
    {
        $order = $this->order('И0000000374');

        $this->actingAs(User::factory()->manager()->create())
            ->post("/orders/{$order->id}/refresh")
            ->assertForbidden();
    }

    public function testFinishingTheReviewMakesANewCurrentPlan(): void
    {
        $this->setProductivity();

        $order = $this->order('И0000000360', withItem: true, withPrice: true);
        $head = User::factory()->planner()->create();

        $previous = $this->currentPlan($head);

        $this->actingAs($head)
            ->post('/orders/review/finish')
            ->assertRedirect('/basePlan');

        $plan = ProductionPlan::where('is_current', true)->firstOrFail();

        $this->assertFalse($previous->refresh()->is_current);
        $this->assertSame($previous->id, $plan->base_plan_id);
        $this->assertNotNull($plan->approved_at);
        $this->assertSame($head->id, $plan->approved_by_id);
        $this->assertArrayHasKey((string) $order->id, $plan->contents_plan);
    }

    /**
     * Пока причина разбора жива, план собирать нельзя: именно это и держит
     * заказы последнего прихода невидимыми.
     */
    public function testFinishingIsRefusedWhileAnOrderWaitsForReview(): void
    {
        $this->setProductivity();

        $order = $this->order('И0000000361', withItem: true, withPrice: true);
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->actingAs(User::factory()->planner()->create())
            ->post('/orders/review/finish')
            ->assertRedirect()
            ->assertSessionHasErrors('finish');

        $this->assertNull(ProductionPlan::where('is_current', true)->first());
    }

    public function testFinishingWithoutProductivityPointsToItsScreen(): void
    {
        $this->order('И0000000361', withItem: true, withPrice: true);

        $this->actingAs(User::factory()->planner()->create())
            ->post('/orders/review/finish')
            ->assertSessionHasErrors([
                'productivity' => 'Не задана производительность — без неё не посчитать, сколько длится заказ. '
                    . 'Не хватает: Цех Ленинский, Основной цех — пошив, фурнитура, упаковка; '
                    . 'Цех Ленинский, Участок пошива легкой униформы — пошив, фурнитура, упаковка; '
                    . 'Цех Ленинский, Участок вышивки — пошив; '
                    . 'Цех Ленинский, Участок пошива головных уборов — пошив, фурнитура, упаковка; '
                    . 'Цех Ленинский, Участок пошива парадной формы — пошив, фурнитура, упаковка; '
                    . 'Цех ЧТЗ, Основной цех — пошив, фурнитура, упаковка; '
                    . 'Цех АМЗ, Участок пошива трикотажных изделий — пошив, фурнитура, упаковка; '
                    . 'Цех АМЗ, Поток пошива спецодежды — пошив, фурнитура, упаковка; '
                    . 'Цех Коркино, Участок пошива трикотажных изделий — пошив, фурнитура, упаковка; '
                    . 'Цех Коркино, Поток пошива спецодежды — пошив, фурнитура, упаковка. '
                    . 'Заполните пустые поля на экране «Производительность участков».',
            ]);

        $this->assertSame(0, ProductionPlan::count());
    }

    public function testFinishingWithoutOrdersExplainsItself(): void
    {
        $this->actingAs(User::factory()->planner()->create())
            ->post('/orders/review/finish')
            ->assertSessionHasErrors('finish');

        $this->assertSame(0, ProductionPlan::count());
    }

    public function testManagerMayNotFinishTheReview(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->post('/orders/review/finish')
            ->assertForbidden();

        $this->assertSame(0, ProductionPlan::count());
    }

    public function testManagerDoesNotSeeTheScreen(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/orders/review')->assertForbidden();
    }

    public function testSalesHeadDoesNotSeeTheScreen(): void
    {
        $this->actingAs(User::factory()->role(RoleCode::SalesHead)->create());

        $this->get('/orders/review')->assertForbidden();
    }

    public function testDirectorSeesTheScreen(): void
    {
        $this->actingAs(User::factory()->role(RoleCode::Director)->create());

        $this->get('/orders/review')->assertOk();
    }

    public function testGuestIsSentToLogin(): void
    {
        $this->get('/orders/review')->assertRedirect('/login');
    }

    private function order(
        string $number,
        bool $withItem = true,
        ?\DateTimeInterface $createdAt = null,
        bool $withPrice = false
    ): ProductionOrder {
        $order = ProductionOrder::factory()
            ->for((new DepartmentMap())->distributionSection())
            ->create([
                'order_number' => $number,
                'approved_by_manager_at' => $createdAt ?? now()->subDays(2)
            ]);

        if (! $withItem) {
            return $order;
        }

        $product = Product::factory()->create([
            'nomenclature_id' => Nomenclature::factory()->create()->id
        ]);

        if ($withPrice) {
            ProductSewingCost::factory()->actual()->create([
                'product_id' => $product->id,
                'sewing_cost' => 1000.0
            ]);
        }

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10
        ]);

        return $order;
    }

    /**
     * Производительность всех рабочих участков: без неё билдер отказывается
     * собирать план, и проверялся бы не разбор, а её отсутствие.
     */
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

    /**
     * @param  Collection<int, SourceOrder>  $orders
     */
    private function useSource(Collection $orders): void
    {
        $source = new FakeOrderSource();
        $source->orders = $orders;

        $this->app->instance(ProductionOrderSource::class, $source);
    }

    /** Тот же заказ, каким он лежит в 1С: ключ обязан совпадать с нашим. */
    private function sourceOrder(ProductionOrder $order, ?float $sewingCost): SourceOrder
    {
        return new SourceOrder(
            orderNumber: $order->order_number,
            orderYear: $order->order_year,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: 'Цех Ленинский',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: [new SourceOrderItem(
                nomenclatureName: 'Китель парадный «Кадет» р.44/164',
                sku: 'КУР319',
                characteristicName: 'тёмно-синий/красный',
                quantity: 12.0,
                sewingCost: $sewingCost
            )],
            additionalWorks: []
        );
    }

    private function currentPlan(User $author): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Прежний',
            'contents_plan' => []
        ]);

        $plan->user_id = $author->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
    }

    private function addReason(ProductionOrder $order, ManualReviewReason $reason): void
    {
        $order->manualReviews()->create(['reason' => $reason]);
    }
}

/** База 1С недоступна — так это и выглядит: исключение на первом же запросе. */
class UnreachableOrderSource implements ProductionOrderSource
{
    public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        throw new \RuntimeException('could not find driver');
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $keys
     */
    public function ordersByKeys(array $keys): Collection
    {
        throw new \RuntimeException(
            'could not find driver (Connection: onec, SQL: select doc._IDRRef from _Document503 doc)'
        );
    }
}
