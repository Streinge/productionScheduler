<?php

namespace Tests\Feature;

use App\Enums\OneCWriteStatus;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Support\DepartmentMap;
use App\Support\Import\ProductionOrderSource;
use App\Support\OneC\DepartmentWriteQueue;
use App\Support\OneC\OneCDepartmentSession;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class WriteDepartmentsToOneCTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);

        $this->app->instance(ProductionOrderSource::class, new FakeOrderSource());

        // Ни один сценарий этого файла до записи в 1С не доходит.
        $this->app->instance(OneCDepartmentSession::class, new class implements OneCDepartmentSession
        {
            public function setDepartment(string $orderNumber, int $orderYear, string $department): void
            {
                throw new \LogicException('Сессия записи не должна вызываться');
            }
        });
    }

    public function testEmptyQueueSaysSoAndSucceeds(): void
    {
        $this->artisan('onec:write-departments')
            ->expectsOutput('Очередь записи в 1С пуста')
            ->assertSuccessful();
    }

    public function testFinalFailureMakesCommandFail(): void
    {
        $order = ProductionOrder::factory()
            ->for(app(DepartmentMap::class)->resolve('Цех ЧТЗ'))
            ->create(['order_number' => 'И0000000348', 'order_year' => 2026]);

        $row = app(DepartmentWriteQueue::class)->enqueue(
            $order,
            ProductionPlan::factory()->create(),
            User::factory()->planner()->create()
        );

        // Источник пуст — заказ «не найден в 1С», это окончательная неудача.
        $this->artisan('onec:write-departments')->assertFailed();

        $this->assertSame(OneCWriteStatus::Failed, $row->fresh()->status);
    }

    /**
     * Решение пользователя 2026-09-27: в 1С пишет само сохранение плана,
     * очередь не используется — писателя в расписании нет.
     */
    public function testWriterIsNotScheduled(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => str_contains($event->command, 'onec:write-departments'));

        $this->assertNull($event);
    }
}
