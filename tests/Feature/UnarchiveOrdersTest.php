<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\WorkshopSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnarchiveOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function testArchivedOrderIsReturned(): void
    {
        $order = $this->archivedOrder('И0000000348', 2023);

        $this->artisan('orders:unarchive', ['orders' => ['И0000000348/2023']])
            ->expectsOutputToContain('Возвращено из архива: 1')
            ->assertExitCode(0);

        $this->assertNull($order->fresh()->archived_at);
        $this->assertNull($order->fresh()->archived_by_id);
    }

    public function testOnlyListedOrdersAreReturned(): void
    {
        $section = WorkshopSection::factory()->create();
        $returned = $this->archivedOrder('И0000000348', 2023, $section);
        $kept = $this->archivedOrder('И0000000349', 2023, $section);

        $this->artisan('orders:unarchive', ['orders' => ['И0000000348/2023']])
            ->assertExitCode(0);

        $this->assertNull($returned->fresh()->archived_at);
        $this->assertNotNull($kept->fresh()->archived_at);
    }

    public function testOrderThatWasNotArchivedIsReported(): void
    {
        ProductionOrder::factory()->create([
            'order_number' => 'И0000000348',
            'order_year' => 2023
        ]);

        $this->artisan('orders:unarchive', ['orders' => ['И0000000348/2023']])
            ->expectsOutputToContain('Не были архивными: 1')
            ->assertExitCode(0);
    }

    public function testMissingOrderIsReported(): void
    {
        $this->artisan('orders:unarchive', ['orders' => ['И0000000999/2023']])
            ->expectsOutputToContain('Не найдено у нас: 1')
            ->assertExitCode(1);
    }

    public function testWrongKeyFormatStopsTheCommand(): void
    {
        $this->artisan('orders:unarchive', ['orders' => ['И0000000348-2023']])
            ->expectsOutputToContain('в виде «номер/год»')
            ->assertExitCode(1);
    }

    public function testDryRunChangesNothing(): void
    {
        $order = $this->archivedOrder('И0000000348', 2023);

        $this->artisan('orders:unarchive', [
            'orders' => ['И0000000348/2023'],
            '--dry-run' => true
        ])
            ->expectsOutputToContain('Будет возвращено: 1')
            ->assertExitCode(0);

        $this->assertNotNull($order->fresh()->archived_at);
    }

    private function archivedOrder(
        string $number,
        int $year,
        ?WorkshopSection $section = null
    ): ProductionOrder {
        $attributes = ['order_number' => $number, 'order_year' => $year];

        if ($section !== null) {
            $attributes['workshop_section_id'] = $section->id;
        }

        $order = ProductionOrder::factory()->create($attributes);

        $order->archived_at = now()->subDay();
        $order->archived_by_id = User::factory()->create()->id;
        $order->save();

        return $order;
    }
}
