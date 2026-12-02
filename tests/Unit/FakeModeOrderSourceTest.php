<?php

namespace Tests\Unit;

use App\Support\Import\FakeModeOrderSource;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class FakeModeOrderSourceTest extends TestCase
{
    public function testGivenShareArrivesWithoutAllocation(): void
    {
        $orders = $this->fake(0.2, $this->tenOrders())->openOrders(...$this->window());

        $unallocated = $orders->where('department', 'Распределение');

        $this->assertCount(10, $orders);
        $this->assertCount(2, $unallocated);
    }

    public function testZeroShareChangesNothing(): void
    {
        $orders = $this->fake(0.0, $this->tenOrders())->openOrders(...$this->window());

        $this->assertCount(0, $orders->where('department', 'Распределение'));
        $this->assertCount(10, $orders->where('department', 'Цех Ленинский'));
    }

    public function testWholeShareTakesEveryOrder(): void
    {
        $orders = $this->fake(1.0, $this->tenOrders())->openOrders(...$this->window());

        $this->assertCount(10, $orders->where('department', 'Распределение'));
    }

    public function testShareOutsideRangeIsClamped(): void
    {
        $orders = $this->fake(5.0, $this->tenOrders())->openOrders(...$this->window());

        $this->assertCount(10, $orders->where('department', 'Распределение'));
    }

    public function testOtherFieldsAreUntouched(): void
    {
        $orders = $this->fake(1.0, $this->tenOrders())->openOrders(...$this->window());
        $first = $orders->firstWhere('orderNumber', 'И0000000001');

        $this->assertSame('ООО «Ромашка»', $first->counterparty);
        $this->assertSame(2025, $first->orderYear);
        $this->assertSame('Распределение', $first->department);
    }

    public function testWindowGoesToTheWrappedSource(): void
    {
        $inner = $this->source($this->tenOrders());

        $this->fake(0.2, $this->tenOrders(), $inner)->openOrders(...$this->window());

        $this->assertSame('2025-04-01', $inner->from->format('Y-m-d'));
        $this->assertSame('2025-05-01', $inner->to->format('Y-m-d'));
    }

    /**
     * @param  Collection<int, SourceOrder>  $orders
     */
    private function fake(float $share, Collection $orders, ?object $inner = null): FakeModeOrderSource
    {
        return new FakeModeOrderSource($inner ?? $this->source($orders), $share);
    }

    /**
     * @param  Collection<int, SourceOrder>  $orders
     */
    private function source(Collection $orders): object
    {
        return new class($orders) implements ProductionOrderSource {
            public ?CarbonImmutable $from = null;

            public ?CarbonImmutable $to = null;

            public function __construct(private readonly Collection $orders) {}

            public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
            {
                $this->from = $from;
                $this->to = $to;

                return $this->orders;
            }

            public function ordersByKeys(array $keys): Collection
            {
                return $this->orders;
            }
        };
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(): array
    {
        return [
            CarbonImmutable::parse('2025-04-01'),
            CarbonImmutable::parse('2025-05-01')
        ];
    }

    /**
     * @return Collection<int, SourceOrder>
     */
    private function tenOrders(): Collection
    {
        $orders = new Collection();

        for ($number = 1; $number <= 10; $number++) {
            $orders->push(new SourceOrder(
                orderNumber: sprintf('И%010d', $number),
                orderYear: 2025,
                documentAt: CarbonImmutable::parse('2025-04-10 10:15:00'),
                department: 'Цех Ленинский',
                counterparty: 'ООО «Ромашка»',
                desiredReadyAt: null,
                approvedBySalesHead: true, approvedBySalesHeadAt: null,
                responsibleGuid: null,
                responsibleName: null,
                items: [],
                additionalWorks: []
            ));
        }

        return $orders;
    }
}
