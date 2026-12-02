<?php

namespace Tests\Feature;

use App\Enums\OneCWriteStatus;
use App\Models\OneCDepartmentWrite;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\OneC\DepartmentWriteQueue;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentWriteQueueTest extends TestCase
{
    use RefreshDatabase;

    private DepartmentWriteQueue $queue;

    private User $planner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->queue = app(DepartmentWriteQueue::class);
        $this->planner = User::factory()->planner()->create();
    }

    public function testFailedRowIsRewrittenWithFreshAttempts(): void
    {
        $order = ProductionOrder::factory()->for(WorkshopSection::query()->first())->create();
        $plan = ProductionPlan::factory()->create();

        $failed = $this->queue->enqueue($order, $plan, $this->planner);
        $failed->status = OneCWriteStatus::Failed;
        $failed->attempts = 5;
        $failed->last_error = 'Заказ открыт у менеджера';
        $failed->save();

        $rewritten = $this->queue->enqueue($order, $plan, $this->planner);

        $this->assertTrue($rewritten->is($failed));
        $this->assertSame(OneCWriteStatus::Pending, $rewritten->status);
        $this->assertSame(0, $rewritten->attempts);
        $this->assertNull($rewritten->last_error);
        $this->assertSame(1, OneCDepartmentWrite::query()->count());
    }

    public function testRewriteBumpsVersion(): void
    {
        $order = ProductionOrder::factory()->for(WorkshopSection::query()->first())->create();

        $first = $this->queue->enqueue($order, ProductionPlan::factory()->create(), $this->planner);
        $second = $this->queue->enqueue($order, ProductionPlan::factory()->create(), $this->planner);

        $this->assertSame(0, $first->version);
        $this->assertSame(1, $second->version);
        $this->assertTrue($second->is($first));
    }

    public function testRowClosedByWriterAfterReadIsNotReopened(): void
    {
        $order = ProductionOrder::factory()->for(WorkshopSection::query()->first())->create();
        $plan = ProductionPlan::factory()->create();

        $row = $this->queue->enqueue($order, $plan, $this->planner);

        // Писатель закрыл строку — новое решение НПР встаёт отдельной строкой,
        // а записанная остаётся историей, а не превращается обратно в pending.
        OneCDepartmentWrite::query()->whereKey($row->id)->update(['status' => OneCWriteStatus::Written]);

        $next = $this->queue->enqueue($order, $plan, $this->planner);

        $this->assertFalse($next->is($row));
        $this->assertSame(OneCWriteStatus::Written, $row->fresh()->status);
        $this->assertSame(OneCWriteStatus::Pending, $next->status);
    }

    public function testClosedRowStaysInHistory(): void
    {
        $order = ProductionOrder::factory()->for(WorkshopSection::query()->first())->create();
        $plan = ProductionPlan::factory()->create();

        $written = $this->queue->enqueue($order, $plan, $this->planner);
        $written->status = OneCWriteStatus::Written;
        $written->save();

        $next = $this->queue->enqueue($order, $plan, $this->planner);

        // Записанная строка — история: новое решение встаёт отдельной строкой.
        $this->assertFalse($next->is($written));
        $this->assertSame(OneCWriteStatus::Written, $written->fresh()->status);
        $this->assertSame(2, OneCDepartmentWrite::query()->count());
    }
}
