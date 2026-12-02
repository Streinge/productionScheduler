<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ProductionOrderArchiveFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function testNewOrderIsNotArchived(): void
    {
        $order = ProductionOrder::factory()->create();

        $this->assertNull($order->fresh()->archived_at);
        $this->assertNull($order->fresh()->archived_by_id);
    }

    public function testArchivedAtIsReadAsDateTime(): void
    {
        $order = ProductionOrder::factory()->create();
        $moment = Carbon::parse('2026-09-21 14:30:00');

        $order->archived_at = $moment;
        $order->save();

        $archivedAt = $order->fresh()->archived_at;

        $this->assertInstanceOf(Carbon::class, $archivedAt);
        $this->assertSame('2026-09-21 14:30:00', $archivedAt->format('Y-m-d H:i:s'));
    }

    public function testArchivedByPointsToTheUserWhoArchivedTheOrder(): void
    {
        $user = User::factory()->create();
        $order = ProductionOrder::factory()->create();

        $order->archived_by_id = $user->id;
        $order->save();

        $this->assertSame($user->id, $order->fresh()->archivedBy->id);
    }

    public function testArchiveFieldsAreNotMassAssignable(): void
    {
        $order = ProductionOrder::factory()->create();

        $order->fill([
            'archived_at' => Carbon::parse('2026-09-21 14:30:00'),
            'archived_by_id' => User::factory()->create()->id
        ]);

        $this->assertNull($order->archived_at);
        $this->assertNull($order->archived_by_id);
    }

    public function testUnknownUserCannotBeStoredAsArchivedBy(): void
    {
        $order = ProductionOrder::factory()->create();

        $this->expectException(QueryException::class);

        $order->archived_by_id = 999999;
        $order->save();
    }
}
