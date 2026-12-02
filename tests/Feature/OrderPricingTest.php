<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\SewingCostSource;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\TrueSewingCostAmz;
use App\Models\TrueSewingCostCommon;
use App\Support\DepartmentMap;
use App\Support\Import\OrderChangeDetector;
use App\Support\Import\OrderPricing;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Цена пошива по файлам цен (решения пользователя 2026-10-02).
 */
class OrderPricingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        config(['import.sewing_cost_check_since' => '2025-08-01']);
    }

    public function testPricesFromOneCAreLeftAlone(): void
    {
        $this->common('КУР319', 900);

        $order = $this->price($this->order([$this->item(630.0), $this->item(693.0, size: 52)]));

        $this->assertSame([], $order->costProblems);
        $this->assertSame([630.0, 693.0], $this->stored($order));
        $this->assertNull($order->items[0]->resolvedSource);
    }

    public function testSizeWithoutPriceTakesTheLowestPriceOfTheSkuInOneC(): void
    {
        $this->sewingHistory->minCosts['КУР319'] = 610.0;

        $order = $this->price($this->order([$this->item(693.0), $this->item(null, size: 52)]));

        $this->assertSame([693.0, 610.0], $this->stored($order));
        $this->assertSame(SewingCostSource::OneC, $order->items[1]->resolvedSource);
    }

    public function testNoPriceInOneCTakesTheOnlyRowOfTheCommonFile(): void
    {
        $this->common('КОС850 (КУР274)', 1200);

        $order = $this->price($this->order([$this->item(null, 'КОС850')]));

        $this->assertSame([], $order->costProblems);
        $this->assertSame([1200.0], $this->stored($order));
        $this->assertSame(SewingCostSource::File, $order->items[0]->resolvedSource);
    }

    public function testNoPriceAnywhereGoesToReview(): void
    {
        $order = $this->price($this->order([$this->item(null)]));

        $this->assertSame([['sku' => 'КУР319', 'table' => 'common', 'line' => 'КУР319 (общий файл): не найден']], $order->costProblems);
        $this->assertSame([null], $this->stored($order));
    }

    public function testSeveralRowsInTheFileGoToReviewWithEveryVariant(): void
    {
        $this->common('КОС623', 1597, 'Костюм «Охрана»');
        $this->common('КОС623 КУР100', 1026);

        $order = $this->price($this->order([$this->item(null, 'КОС623')]));

        $this->assertSame(
            'КОС623 (общий файл): КОС623 «Костюм «Охрана»» — 1597; КОС623 КУР100 — 1026',
            $order->costProblems[0]['line']
        );
    }

    public function testRowWithoutPriceInOneCAndSizesWithItAreAllPricedOnce(): void
    {
        $this->common('КУР319', 700);

        $order = $this->price($this->order([$this->item(null), $this->item(null, size: 52)]));

        $this->assertSame([700.0, 700.0], $this->stored($order));
    }

    public function testLongNotSewnTakesTheFilePriceWhenItIsHigher(): void
    {
        $this->sewingHistory->lastExecuted['КУР319'] = '2024-03-12 10:00:00';
        $this->common('КУР319', 693);

        $order = $this->price($this->order([$this->item(630.0), $this->item(726.0, size: 52)]));

        $this->assertSame([693.0, 726.0], $this->stored($order));
        $this->assertSame(SewingCostSource::File, $order->items[0]->resolvedSource);
        $this->assertNull($order->items[1]->resolvedSource);
    }

    public function testLongNotSewnKeepsOneCWhenTheFileIsCheaper(): void
    {
        $this->sewingHistory->lastExecuted['КУР319'] = '2024-03-12 10:00:00';
        $this->common('КУР319', 500);

        $order = $this->price($this->order([$this->item(630.0)]));

        $this->assertSame([630.0], $this->stored($order));
    }

    public function testLongNotSewnWithoutTheFileGoesToReview(): void
    {
        $this->sewingHistory->lastExecuted['КУР319'] = '2024-03-12 10:00:00';

        $order = $this->price($this->order([$this->item(630.0)]));

        $this->assertSame('common', $order->costProblems[0]['table']);
    }

    public function testKnownSkuIsNotLongNotSewn(): void
    {
        $this->sewingHistory->lastExecuted['КУР319'] = '2024-03-12 10:00:00';
        Nomenclature::factory()->create(['sku' => 'КУР319']);

        $order = $this->price($this->order([$this->item(630.0)]));

        $this->assertSame([], $order->costProblems);
    }

    public function testAmzFlowTakesThePriceOfTheAmzFile(): void
    {
        $this->amz('РУБ058', 'М1026', 226.39);

        $order = $this->price($this->order([$this->item(158.0, 'РУБ058')], 'Цех АМЗ'));

        $this->assertSame(['РУБ058' => 226.39], $order->amzCosts);
        $this->assertSame([], $order->costProblems);
    }

    public function testAmzFileIsSearchedByOurSkuFirst(): void
    {
        $this->amz(null, 'РУБ058', 100);
        $this->amz('РУБ058', 'М1026', 226.39);

        $order = $this->price($this->order([$this->item(158.0, 'РУБ058')], 'Цех АМЗ'));

        $this->assertSame(['РУБ058' => 226.39], $order->amzCosts);
    }

    public function testNotInTheAmzFileMeansTheCommonPrice(): void
    {
        $order = $this->price($this->order([$this->item(158.0, 'РУБ058')], 'Цех АМЗ'));

        $this->assertSame([], $order->amzCosts);
        $this->assertSame([], $order->costProblems);
    }

    public function testSeveralRowsInTheAmzFileGoToReview(): void
    {
        $this->amz('РУБ058', null, 226.39);
        $this->amz('РУБ058 РУБ059', null, 230);

        $order = $this->price($this->order([$this->item(158.0, 'РУБ058')], 'Цех АМЗ'));

        $this->assertSame('amz', $order->costProblems[0]['table']);
        $this->assertSame([], $order->amzCosts);
    }

    public function testAmzFileIsNotAskedOutsideTheAmzFlow(): void
    {
        $this->amz('РУБ058', null, 226.39);

        $order = $this->price($this->order([$this->item(158.0, 'РУБ058')], 'Трикотаж АМЗ'));

        $this->assertSame([], $order->amzCosts);
    }

    public function testServicesAndLogoOrdersAreNotPriced(): void
    {
        $service = new SourceOrderItem('Услуги по пошиву', null, null, 12.0, null, isService: true);

        $this->assertSame([], $this->price($this->order([$service]))->costProblems);
        $this->assertSame([], $this->price($this->order([$this->item(null)], DepartmentMap::LOGO_DEPARTMENT))->costProblems);
    }

    public function testDetailsAreReadBack(): void
    {
        $this->assertSame(
            [['table' => 'common', 'sku' => 'КУР319'], ['table' => 'amz', 'sku' => 'РУБ058']],
            OrderPricing::parse("КУР319 (общий файл): не найден\nРУБ058 (файл АМЗ): РУБ058 — 226,39; РУБ058 РУБ059 — 230")
        );
    }

    public function testUnresolvedPriceIsAReviewReasonAndItemsAreNotWritten(): void
    {
        $stored = app(ProductionOrderImporter::class)->importNew($this->price($this->order([$this->item(null)])));

        $review = $stored->manualReviews()->sole();
        $this->assertSame(ManualReviewReason::FileSewingCostUnresolved, $review->reason);
        $this->assertSame('КУР319 (общий файл): не найден', $review->details);
        $this->assertSame(0, $stored->items()->count());
    }

    public function testFilePriceIsStoredAndTheOrderIsNotChangedOnTheNextImport(): void
    {
        $this->sewingHistory->lastExecuted['КУР319'] = '2024-03-12 10:00:00';
        $this->common('КУР319', 693);
        $order = $this->price($this->order([$this->item(630.0)]));

        $stored = app(ProductionOrderImporter::class)->importNew($order);

        $product = Product::sole();
        $this->assertSame(693.0, $product->actualSewingCost->sewing_cost);
        $this->assertSame(SewingCostSource::File, $product->actualSewingCost->source);
        $this->assertSame(630.0, $product->latestOneCSewingCost->sewing_cost);

        $again = $this->price($this->order([$this->item(630.0)]));
        $this->assertFalse(app(OrderChangeDetector::class)->hasChanged($again, $stored->fresh()));
    }

    public function testAmzPriceIsStoredAsTheSecondPrice(): void
    {
        $this->amz('РУБ058', null, 226.39);

        app(ProductionOrderImporter::class)
            ->importNew($this->price($this->order([$this->item(158.0, 'РУБ058')], 'Цех АМЗ')));

        $product = Product::sole();
        $this->assertSame(158.0, $product->actualSewingCost->sewing_cost);
        $this->assertSame(226.39, $product->actualAmzSewingCost->sewing_cost);
        $this->assertSame(SewingCostSource::File, $product->actualAmzSewingCost->source);
    }

    private function price(SourceOrder $order): SourceOrder
    {
        return app(OrderPricing::class)->price($order);
    }

    /**
     * @return array<int, float|null>
     */
    private function stored(SourceOrder $order): array
    {
        return array_map(fn (SourceOrderItem $item) => $item->storedCost(), $order->items);
    }

    private function common(string $sku, float $cost, ?string $name = null): void
    {
        TrueSewingCostCommon::create(['sku' => $sku, 'name' => $name, 'sewing_cost' => $cost, 'is_actual' => true]);
    }

    private function amz(?string $sku, ?string $amzSku, float $cost): void
    {
        TrueSewingCostAmz::create(['sku' => $sku, 'amz_sku' => $amzSku, 'sewing_cost' => $cost, 'is_actual' => true]);
    }

    private function item(?float $cost, string $sku = 'КУР319', int $size = 44): SourceOrderItem
    {
        return new SourceOrderItem("Изделие {$sku} р.{$size}/164", $sku, 'тёмно-синий', 12.0, $cost);
    }

    /**
     * @param  SourceOrderItem[]  $items
     */
    private function order(array $items, string $department = 'Цех Ленинский'): SourceOrder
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
            items: $items,
            additionalWorks: []
        );
    }
}
