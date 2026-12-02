<?php

namespace Tests\Feature;

use App\Models\ProductionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InspectPlanHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function testListsOrdinarySavedPlanWithoutChangingIt(): void
    {
        $plan = new ProductionPlan(['plan_title' => 'Test', 'contents_plan' => [
            '1' => ['productionOrderId' => 1, 'sewingStartAt' => '2026-10-04T08:00:00+05:00', 'sewingEndAt' => '2026-10-05T17:00:00+05:00']
        ]]);
        $plan->user_id = User::factory()->planner()->create()->id;
        $plan->is_current = true;
        $plan->approved_at = '2026-10-03 12:00:00';
        $plan->created_at = '2026-10-03 12:00:00';
        $plan->save();
        $before = $plan->fresh()->getAttributes();

        $this->artisan('plans:inspect-history', ['--from' => '2026-10-03', '--to' => '2026-10-05'])
            ->expectsOutputToContain('Saved plans in range: 1')
            ->expectsOutputToContain('Current rows intersecting range: 1')
            ->expectsOutputToContain('Closed facts intersecting range: 0')->assertExitCode(0);
        $this->assertSame($before, $plan->fresh()->getAttributes());
        $this->assertSame(1, ProductionPlan::query()->count());
    }

    public function testRejectsReversedDates(): void
    {
        $this->artisan('plans:inspect-history', ['--from' => '2026-10-05', '--to' => '2026-10-03'])->assertExitCode(1);
    }
}
