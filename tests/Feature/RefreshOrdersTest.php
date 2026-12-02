<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class RefreshOrdersTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);

        $this->source = new FakeOrderSource();
        $this->app->instance(ProductionOrderSource::class, $this->source);
    }

    public function testWrongKeyIsRejected(): void
    {
        $this->artisan('orders:refresh', ['orders' => ['И0000000348']])
            ->expectsOutputToContain('номер/год')
            ->assertExitCode(1);
    }

    public function testOrderMissingInOneCIsReported(): void
    {
        $this->artisan('orders:refresh', ['orders' => ['И0000000348/2026']])
            ->expectsOutputToContain('в 1С не найден')
            ->assertExitCode(1);
    }

    public function testUnknownOrderIsCreated(): void
    {
        $this->source->orders = new Collection([$this->makeOrder()]);

        $this->artisan('orders:refresh', ['orders' => ['И0000000348/2026']])
            ->assertExitCode(0);

        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function testDryRunWritesNothing(): void
    {
        $this->source->orders = new Collection([$this->makeOrder()]);

        $this->artisan('orders:refresh', ['orders' => ['И0000000348/2026'], '--dry-run' => true])
            ->expectsOutputToContain('ничего не записано')
            ->assertExitCode(0);

        $this->assertSame(0, ProductionOrder::query()->count());
    }

    public function testChangedPriceIsApplied(): void
    {
        $this->source->orders = new Collection([$this->makeOrder()]);
        $this->artisan('orders:refresh', ['orders' => ['И0000000348/2026']])->assertExitCode(0);

        $this->source->orders = new Collection([
            $this->makeOrder(items: [$this->makeItem(sewingCost: 693.0)])
        ]);
        $this->artisan('orders:refresh', ['orders' => ['И0000000348/2026']])->assertExitCode(0);

        $product = ProductionOrder::query()->first()->items()->first()->product;

        $this->assertSame(693.0, (float) $product->actualSewingCost()->first()->sewing_cost);
        $this->assertSame(2, $product->sewingCosts()->count());
    }

    public function testOnlyNamedOrdersAreAskedFromTheSource(): void
    {
        $this->source->orders = new Collection([$this->makeOrder()]);

        $this->artisan('orders:refresh', ['orders' => ['И0000000348/2026', 'И0000000349/2025']])
            ->assertExitCode(1);

        $this->assertSame([['И0000000348', 2026], ['И0000000349', 2025]], $this->source->keys);
    }

    /**
     * @param  SourceOrderItem[]  $items
     */
    private function makeOrder(array $items = []): SourceOrder
    {
        return new SourceOrder(
            orderNumber: 'И0000000348',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: 'Цех Ленинский',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: $items === [] ? [$this->makeItem()] : $items,
            additionalWorks: []
        );
    }

    private function makeItem(?float $sewingCost = 630.0): SourceOrderItem
    {
        return new SourceOrderItem(
            nomenclatureName: 'Китель парадный «Кадет» р.44/164',
            sku: 'КУР319',
            characteristicName: 'тёмно-синий/красный',
            quantity: 12.0,
            sewingCost: $sewingCost
        );
    }
}
