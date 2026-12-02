<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\SewingCostSource;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\TrueSewingCostAmz;
use App\Models\TrueSewingCostCommon;
use App\Models\User;
use App\Support\Import\OrderPricing;
use App\Support\Import\PricedOrderSource;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

/**
 * Цена пошива, которую не определили файлы цен, на экране разбора (решения
 * пользователя 2026-10-02): цена НПР ложится в таблицу своего файла.
 */
class SewingCostCheckTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);

        $this->source = new FakeOrderSource();
        $this->app->instance(
            ProductionOrderSource::class,
            new PricedOrderSource($this->source, app(OrderPricing::class))
        );
    }

    public function testPriceGoesToTheCommonFileAndTheOrderIsWritten(): void
    {
        $order = $this->imported();
        $head = User::factory()->planner()->create();

        $this->actingAs($head)
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 650]]])
            ->assertSessionHas('status', 'Цена пошива по заказу И0000000700/2026 сохранена: причин разбора не осталось');

        $this->assertSame(0, $order->manualReviews()->count());
        $this->assertSame(3, $order->items()->count());

        $row = TrueSewingCostCommon::sole();
        $this->assertSame(['КУР319', 650.0, true], [$row->sku, $row->sewing_cost, $row->is_actual]);

        foreach (Product::with('actualSewingCost')->get() as $product) {
            $this->assertSame(650.0, $product->actualSewingCost->sewing_cost);
            $this->assertSame(SewingCostSource::File, $product->actualSewingCost->source);
        }
    }

    public function testMatchedVariantsStopActingAndTheNewRowActs(): void
    {
        TrueSewingCostCommon::create(['sku' => 'КУР319', 'name' => 'Китель', 'sewing_cost' => 693, 'is_actual' => true]);
        TrueSewingCostCommon::create(['sku' => 'КУР319 БР008', 'sewing_cost' => 700, 'is_actual' => true]);
        $order = $this->imported();

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 680]]]);

        $this->assertSame(
            [['КУР319', 693.0, false], ['КУР319 БР008', 700.0, false], ['КУР319', 680.0, true]],
            TrueSewingCostCommon::orderBy('id')->get()
                ->map(fn (TrueSewingCostCommon $row) => [$row->sku, $row->sewing_cost, $row->is_actual])
                ->all()
        );
        $this->assertSame('Китель', TrueSewingCostCommon::where('is_actual', true)->sole()->name);
    }

    public function testAmzPriceGoesToTheAmzFile(): void
    {
        TrueSewingCostAmz::create(['sku' => 'РУБ058', 'sewing_cost' => 226.39, 'is_actual' => true]);
        TrueSewingCostAmz::create(['amz_sku' => 'РУБ058', 'sewing_cost' => 230, 'is_actual' => true]);
        TrueSewingCostAmz::create(['sku' => 'РУБ058 РУБ059', 'sewing_cost' => 240, 'is_actual' => true]);
        $order = $this->imported([$this->item('Рубашка р.44/164', 158.0, 'РУБ058')], 'Цех АМЗ');

        $this->assertSame(ManualReviewReason::FileSewingCostUnresolved, $order->manualReviews()->sole()->reason);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['amz' => ['РУБ058' => 235]]])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [[226.39, false], [230.0, true], [240.0, false], [235.0, true]],
            TrueSewingCostAmz::orderBy('id')->get()
                ->map(fn (TrueSewingCostAmz $row) => [$row->sewing_cost, $row->is_actual])
                ->all()
        );
        $this->assertSame(0, TrueSewingCostCommon::count());

        $product = Product::sole();
        $this->assertSame(158.0, $product->actualSewingCost->sewing_cost);
        $this->assertSame(235.0, $product->actualAmzSewingCost->sewing_cost);
    }

    public function testEverySkuOfTheReasonNeedsAPrice(): void
    {
        $order = $this->imported();

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['ГАЛ009' => 15]]])
            ->assertSessionHasErrors(['sewingCost' => 'Нужна цена по каждому артикулу: КУР319']);

        $this->assertSame(0, TrueSewingCostCommon::count());
    }

    public function testPriceOfTheWrongFileIsRefused(): void
    {
        $order = $this->imported();

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['amz' => ['КУР319' => 650]]])
            ->assertSessionHasErrors('sewingCost');
    }

    public function testPriceMustBePositive(): void
    {
        $order = $this->imported();

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 0]]])
            ->assertSessionHasErrors('costs.common.КУР319');
    }

    public function testOrderWithoutTheReasonIsRefused(): void
    {
        $order = $this->imported([$this->item('Китель р.44/164', 630.0)]);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 630]]])
            ->assertSessionHasErrors(['sewingCost' => 'У заказа нет цены пошива к уточнению']);
    }

    public function testOrderMissingInOneCRollsThePriceBack(): void
    {
        $order = $this->imported();
        $this->source->orders = collect();

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 650]]])
            ->assertSessionHasErrors('sewingCost');

        $this->assertSame(0, TrueSewingCostCommon::count());
        $this->assertSame(0, Product::count());
    }

    public function testOtherBlockingReasonsRollEverythingBack(): void
    {
        $order = $this->imported([
            $this->item('Китель р.44/164', null),
            $this->item('Брюки парадные р.44/164', 300.0, 'БР100')
        ]);

        $this->actingAs(User::factory()->planner()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 650]]])
            ->assertSessionHasErrors('sewingCost');

        $this->assertSame(0, TrueSewingCostCommon::count());
        $this->assertSame(0, Product::count());
        $this->assertTrue($order->manualReviews()->where('reason', ManualReviewReason::FileSewingCostUnresolved)->exists());
    }

    public function testManagerCannotSetPrices(): void
    {
        $order = $this->imported();

        $this->actingAs(User::factory()->manager()->create())
            ->post("/orders/{$order->id}/sewing-cost", ['costs' => ['common' => ['КУР319' => 650]]])
            ->assertForbidden();
    }

    /**
     * @param  SourceOrderItem[]|null  $items
     */
    private function imported(?array $items = null, string $department = 'Цех Ленинский'): ProductionOrder
    {
        $this->source->orders = collect([$this->order($items, $department)]);

        return app(ProductionOrderImporter::class)
            ->importNew(app(ProductionOrderSource::class)->ordersByKeys([['И0000000700', 2026]])->sole());
    }

    /**
     * @param  SourceOrderItem[]|null  $items
     */
    private function order(?array $items, string $department): SourceOrder
    {
        return new SourceOrder(
            orderNumber: 'И0000000700',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: $department,
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: CarbonImmutable::parse('2026-09-02'),
            responsibleGuid: null,
            responsibleName: null,
            items: $items ?? [
                $this->item('Китель парадный «Кадет» р.42/164', null),
                $this->item('Китель парадный «Кадет» р.44/164', null),
                $this->item('Китель парадный «Кадет» р.52/170', null)
            ],
            additionalWorks: []
        );
    }

    private function item(string $name, ?float $cost, string $sku = 'КУР319'): SourceOrderItem
    {
        return new SourceOrderItem($name, $sku, 'тёмно-синий/красный', 12.0, $cost);
    }
}
