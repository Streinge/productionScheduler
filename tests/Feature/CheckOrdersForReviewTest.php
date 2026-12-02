<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\WorkshopSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CheckOrdersForReviewTest extends TestCase
{
    use RefreshDatabase;

    public function testCleanBaseReportsNothing(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->items()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 12
        ]);

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('Заказов, ждущих разбора НПР, нет')
            ->assertExitCode(0);
    }

    public function testOrdersWaitingForReviewAreListed(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->manualReviews()->create(['reason' => ManualReviewReason::ServiceWithoutSku]);

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('Ждут разбора НПР: 1')
            ->expectsOutputToContain($order->order_number)
            ->assertExitCode(0);
    }

    public function testOrderWithoutItemsAndWithoutReasonIsReportedAsFailure(): void
    {
        ProductionOrder::factory()->create();

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('сбой импорта')
            ->assertExitCode(1);
    }

    public function testArchivedOrdersAreNotReported(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->archived_at = Carbon::parse('2026-09-21 12:00:00');
        $order->save();

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('Заказов, ждущих разбора НПР, нет')
            ->assertExitCode(0);
    }

    public function testStaleOpenOrdersAreListed(): void
    {
        config(['import.stale_months' => 3]);

        $order = ProductionOrder::factory()->create([
            'approved_by_manager_at' => now()->subMonths(8)
        ]);
        $order->items()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 12
        ]);

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('Старые незакрытые заказы (старше 3 мес.): 1')
            ->assertExitCode(0);
    }

    public function testArchivedStaleOrderIsNotListed(): void
    {
        config(['import.stale_months' => 3]);

        $order = ProductionOrder::factory()->create([
            'approved_by_manager_at' => now()->subMonths(8)
        ]);
        $order->items()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 12
        ]);
        $order->archived_at = now();
        $order->save();

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('Заказов, ждущих разбора НПР, нет')
            ->assertExitCode(0);
    }

    public function testFreshOrderIsNotStale(): void
    {
        config(['import.stale_months' => 3]);

        $order = ProductionOrder::factory()->create([
            'approved_by_manager_at' => now()->subDays(10)
        ]);
        $order->items()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 12
        ]);

        $this->artisan('orders:check-review')
            ->doesntExpectOutputToContain('Старые незакрытые заказы')
            ->assertExitCode(0);
    }

    public function testWaitingAndBrokenOrdersAreCountedSeparately(): void
    {
        $section = WorkshopSection::factory()->create();

        $waiting = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);
        $waiting->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);

        ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);

        $this->artisan('orders:check-review')
            ->expectsOutputToContain('Ждут разбора НПР: 1')
            ->expectsOutputToContain('сбой импорта): 1')
            ->assertExitCode(1);
    }
}
