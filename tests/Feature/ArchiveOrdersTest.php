<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\WorkshopSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchiveOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function testOrdersFromTheListAreArchived(): void
    {
        $admin = User::factory()->create();
        $section = WorkshopSection::factory()->create();

        $first = ProductionOrder::factory()->create([
            'workshop_section_id' => $section->id,
            'order_number' => 'И0000000348',
            'order_year' => 2023
        ]);
        $second = ProductionOrder::factory()->create([
            'workshop_section_id' => $section->id,
            'order_number' => 'И0000000349',
            'order_year' => 2023
        ]);
        $untouched = ProductionOrder::factory()->create([
            'workshop_section_id' => $section->id,
            'order_number' => 'И0000000350',
            'order_year' => 2023
        ]);

        $this->artisan('orders:archive', [
            'orders' => ['И0000000348/2023', 'И0000000349/2023'],
            '--user' => $admin->id
        ])
            ->expectsOutputToContain('Заархивировано: 2')
            ->assertExitCode(0);

        $this->assertNotNull($first->fresh()->archived_at);
        $this->assertSame($admin->id, $first->fresh()->archived_by_id);
        $this->assertNotNull($second->fresh()->archived_at);
        $this->assertNull($untouched->fresh()->archived_at);
    }

    public function testAdminIsFoundByLogin(): void
    {
        $admin = User::factory()->create(['login' => 'admin']);
        $order = ProductionOrder::factory()->create([
            'order_number' => 'И0000000348',
            'order_year' => 2023
        ]);

        $this->artisan('orders:archive', [
            'orders' => ['И0000000348/2023'],
            '--user' => 'admin'
        ])->assertExitCode(0);

        $this->assertSame($admin->id, $order->fresh()->archived_by_id);
    }

    public function testUserIsRequired(): void
    {
        ProductionOrder::factory()->create(['order_number' => 'И0000000348', 'order_year' => 2023]);

        $this->artisan('orders:archive', ['orders' => ['И0000000348/2023']])
            ->expectsOutputToContain('Укажите, кто архивирует')
            ->assertExitCode(1);
    }

    public function testUnknownUserStopsTheCommand(): void
    {
        $order = ProductionOrder::factory()->create([
            'order_number' => 'И0000000348',
            'order_year' => 2023
        ]);

        $this->artisan('orders:archive', [
            'orders' => ['И0000000348/2023'],
            '--user' => 'nobody@example.com'
        ])
            ->expectsOutputToContain('Пользователь не найден')
            ->assertExitCode(1);

        $this->assertNull($order->fresh()->archived_at);
    }

    public function testWrongKeyFormatStopsTheCommand(): void
    {
        $this->artisan('orders:archive', [
            'orders' => ['И0000000348-2023'],
            '--user' => User::factory()->create()->id
        ])
            ->expectsOutputToContain('в виде «номер/год»')
            ->assertExitCode(1);
    }

    public function testMissingOrderIsReported(): void
    {
        $this->artisan('orders:archive', [
            'orders' => ['И0000000999/2023'],
            '--user' => User::factory()->create()->id
        ])
            ->expectsOutputToContain('Не найдено у нас: 1')
            ->assertExitCode(1);
    }

    public function testAlreadyArchivedOrderIsNotTouchedTwice(): void
    {
        $admin = User::factory()->create();
        $another = User::factory()->create();

        $order = ProductionOrder::factory()->create([
            'order_number' => 'И0000000348',
            'order_year' => 2023
        ]);
        $order->archived_at = now()->subDay();
        $order->archived_by_id = $admin->id;
        $order->save();

        $this->artisan('orders:archive', [
            'orders' => ['И0000000348/2023'],
            '--user' => $another->id
        ])
            ->expectsOutputToContain('Уже были архивными: 1')
            ->assertExitCode(0);

        $this->assertSame($admin->id, $order->fresh()->archived_by_id);
    }

    public function testDryRunChangesNothing(): void
    {
        $order = ProductionOrder::factory()->create([
            'order_number' => 'И0000000348',
            'order_year' => 2023
        ]);

        $this->artisan('orders:archive', [
            'orders' => ['И0000000348/2023'],
            '--dry-run' => true
        ])
            ->expectsOutputToContain('Будет заархивировано: 1')
            ->assertExitCode(0);

        $this->assertNull($order->fresh()->archived_at);
    }
}
