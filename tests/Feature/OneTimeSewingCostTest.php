<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\ProductivityOperation;
use App\Enums\SewingCostSource;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Import\ServiceSku;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class OneTimeSewingCostTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    public function testScreenOffersTheFormWithQuantityFromOneC(): void
    {
        $order = $this->order('И0000000348', quantity: 12);
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $other = $this->order('И0000000349');
        $this->addReason($other, ManualReviewReason::FractionalQuantity);

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('waiting.0.orderNumber', 'И0000000348')
            ->where('waiting.0.oneTimeCost.quantity', 12)
            ->where('waiting.1.orderNumber', 'И0000000349')
            ->where('waiting.1.oneTimeCost', null)
        );
    }

    public function testCostClosesItsReasonsAndKeepsTheOthers(): void
    {
        $order = $this->order('И0000000348');
        $this->addReason($order, ManualReviewReason::ServiceWithoutSku);
        $this->addReason($order, ManualReviewReason::MissingPrice);
        $this->addReason($order, ManualReviewReason::SewingWithExtraWorks);
        $this->addReason($order, ManualReviewReason::FractionalQuantity);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => '450.50', 'quantity' => 20])
            ->assertSessionHas('status', 'Стоимость пошива заказа И0000000348/2026 сохранена, но у него остались другие причины разбора');

        $order->refresh();

        $this->assertSame(450.5, $order->one_time_sewing_cost);
        $this->assertSame(20, $order->one_time_quantity);
        $this->assertEquals(
            [ManualReviewReason::FractionalQuantity],
            $order->manualReviews()->pluck('reason')->all()
        );
    }

    public function testOrderWithoutOtherReasonsIsReadyForThePlan(): void
    {
        $order = $this->order('И0000000348');
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 300, 'quantity' => 10])
            ->assertSessionHas('status', 'Стоимость пошива заказа И0000000348/2026 сохранена: причин разбора не осталось');

        $this->assertSame(0, $order->manualReviews()->count());
    }

    public function testCostIsNotAcceptedWithoutAReasonItCloses(): void
    {
        $order = $this->order('И0000000348');
        $this->addReason($order, ManualReviewReason::MixedProducts);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 300, 'quantity' => 10])
            ->assertSessionHasErrors('oneTimeCost');

        $this->assertNull($order->refresh()->one_time_sewing_cost);
    }

    public function testCostAndQuantityAreValidated(): void
    {
        $order = $this->order('И0000000348');
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 0, 'quantity' => 0])
            ->assertSessionHasErrors(['sewing_cost', 'quantity']);

        $this->assertSame(1, $order->manualReviews()->count());
    }

    public function testManagerMayNotSetTheCost(): void
    {
        $order = $this->order('И0000000348');
        $this->addReason($order, ManualReviewReason::MissingPrice);

        $this->actingAs(User::factory()->manager()->create())
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 300, 'quantity' => 10])
            ->assertForbidden();
    }

    public function testPlanUsesTheOneTimeCostAndQuantity(): void
    {
        $this->setProductivity();

        $order = $this->order('И0000000348', quantity: 1);
        $this->addReason($order, ManualReviewReason::MissingPrice);
        $head = User::factory()->planner()->create();

        $this->actingAs($head)
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 450, 'quantity' => 30]);

        $this->actingAs($head)
            ->post('/orders/review/finish')
            ->assertRedirect('/basePlan');

        $item = ProductionPlan::where('is_current', true)->firstOrFail()
            ->contents_plan[(string) $order->id]['item'];

        $this->assertSame(30, $item['quantity']);
        $this->assertEquals(450, $item['sewingCost']);
    }

    public function testPriceFromOneCWinsOverTheOneTimeCost(): void
    {
        $this->setProductivity();

        $order = $this->order('И0000000348', quantity: 10, withPrice: true);
        $order->one_time_sewing_cost = 450;
        $order->one_time_quantity = 30;
        $order->save();

        $this->actingAs(User::factory()->planner()->create())
            ->post('/orders/review/finish')
            ->assertRedirect('/basePlan');

        $item = ProductionPlan::where('is_current', true)->firstOrFail()
            ->contents_plan[(string) $order->id]['item'];

        $this->assertSame(10, $item['quantity']);
        $this->assertEquals(1000, $item['sewingCost']);
    }

    public function testUnpricedServiceGetsTheCost(): void
    {
        $order = $this->serviceOrder('И0000000348');
        $head = User::factory()->planner()->create();

        $this->actingAs($head)
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 450, 'quantity' => 30]);

        $cost = $order->items()->first()->product->actualSewingCost;

        $this->assertSame(450.0, $cost->sewing_cost);
        $this->assertSame(SewingCostSource::HeadProduction, $cost->source);
        $this->assertSame($head->id, $cost->entered_by_id);
    }

    public function testServiceWithTheSameCostGetsTheSameSku(): void
    {
        $head = User::factory()->planner()->create();

        $first = $this->serviceOrder('И0000000348');
        $this->actingAs($head)
            ->post("/orders/{$first->id}/one-time-cost", ['sewing_cost' => 450, 'quantity' => 30]);

        $same = $this->serviceOrder('И0000000349');
        $other = $this->serviceOrder('И0000000350');

        $this->assertNotSame($first->items()->first()->product_id, $same->items()->first()->product_id);

        $this->actingAs($head)
            ->post("/orders/{$same->id}/one-time-cost", ['sewing_cost' => 450, 'quantity' => 12]);
        $this->actingAs($head)
            ->post("/orders/{$other->id}/one-time-cost", ['sewing_cost' => 600, 'quantity' => 12]);

        $this->assertSame($first->items()->first()->product_id, $same->items()->first()->product_id);
        $this->assertNotSame($first->items()->first()->product_id, $other->items()->first()->product_id);
    }

    public function testOrdersSharingAnUnpricedServiceSplitByCost(): void
    {
        $head = User::factory()->planner()->create();

        $first = $this->serviceOrder('И0000000348');
        $second = $this->serviceOrder('И0000000349');

        $this->assertSame($first->items()->first()->product_id, $second->items()->first()->product_id);

        $this->actingAs($head)
            ->post("/orders/{$first->id}/one-time-cost", ['sewing_cost' => 450, 'quantity' => 30]);
        $this->actingAs($head)
            ->post("/orders/{$second->id}/one-time-cost", ['sewing_cost' => 600, 'quantity' => 12]);

        $firstProduct = $first->items()->first()->product;
        $secondProduct = $second->items()->first()->product;

        $this->assertNotSame($firstProduct->id, $secondProduct->id);
        $this->assertSame(450.0, $firstProduct->actualSewingCost->sewing_cost);
        $this->assertSame(600.0, $secondProduct->actualSewingCost->sewing_cost);
        $this->assertNotSame($firstProduct->nomenclature->sku, $secondProduct->nomenclature->sku);
    }

    public function testPlanOfAServiceOrderUsesTheEnteredQuantity(): void
    {
        $this->setProductivity();

        $order = $this->serviceOrder('И0000000348');
        $head = User::factory()->planner()->create();

        $this->actingAs($head)
            ->post("/orders/{$order->id}/one-time-cost", ['sewing_cost' => 450, 'quantity' => 30]);

        $this->actingAs($head)
            ->post('/orders/review/finish')
            ->assertRedirect('/basePlan');

        $item = ProductionPlan::where('is_current', true)->firstOrFail()
            ->contents_plan[(string) $order->id]['item'];

        $this->assertSame(30, $item['quantity']);
        $this->assertEquals(450, $item['sewingCost']);
        $this->assertStringStartsWith(ServiceSku::PREFIX, $item['sku']);
    }

    /** Заказ с «Услугами по пошиву» без артикула — так его кладёт импорт. */
    private function serviceOrder(string $number): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for((new DepartmentMap())->distributionSection())
            ->create([
                'order_number' => $number,
                'order_year' => 2026,
                'approved_by_manager_at' => now()->subDays(2)
            ]);

        $product = app(ServiceSku::class)->productFor('Услуги по пошиву', 'Базовая', null);

        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1
        ]);

        $this->addReason($order, ManualReviewReason::ServiceWithoutSku);
        $this->addReason($order, ManualReviewReason::MissingPrice);

        return $order;
    }

    private function order(string $number, int $quantity = 10, bool $withPrice = false): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for((new DepartmentMap())->distributionSection())
            ->create([
                'order_number' => $number,
                'order_year' => 2026,
                'approved_by_manager_at' => now()->subDays(2)
            ]);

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
            'quantity' => $quantity
        ]);

        return $order;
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

    private function addReason(ProductionOrder $order, ManualReviewReason $reason): void
    {
        $order->manualReviews()->create(['reason' => $reason]);
    }
}
