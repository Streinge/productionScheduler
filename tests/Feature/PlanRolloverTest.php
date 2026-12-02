<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\Seamstress;
use App\Enums\ProductivityMode;
use App\Support\DepartmentMap;
use App\Support\Planning\PlanRollover;
use App\Support\Planning\ProductivityModeSetting;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PlanRolloverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));
    }

    private function lines(): array
    {
        $section = app(DepartmentMap::class)->resolve('Цех ЧТЗ');
        $lines = [];
        foreach ([['2026-10-05 08:00', '2026-10-05 12:00'], ['2026-10-05 12:00', '2026-10-05 18:00'], ['2026-10-05 18:00', '2026-10-06 12:00']] as $index => [$start, $end]) {
            $order = ProductionOrder::factory()->for($section)->create();
            $lines[$order->id] = [
                'productionOrderId' => $order->id,
                'workshopSectionId' => $section->id,
                'orderNumber' => $order->order_number,
                'position' => $index + 1,
                'sewingStartAt' => CarbonImmutable::parse($start)->toIso8601String(),
                'sewingEndAt' => CarbonImmutable::parse($end)->toIso8601String(),
                'readyAt' => CarbonImmutable::parse($end)->toIso8601String(),
                'item' => ['name' => 'Тестовое изделие'],
            ];
        }
        return $lines;
    }

    public function testOnlyFirstOpenOrderKeepsItsPastStartAndOccupiesToday(): void
    {
        $lines = $this->lines();
        [$first, $second, $third] = array_values(app(PlanRollover::class)->apply($lines));
        $this->assertSame(array_values($lines)[0]['sewingStartAt'], $first['sewingStartAt']);
        $this->assertSame('2026-11-17T20:00:00+05:00', $first['sewingEndAt']);
        $this->assertSame('2026-11-18T08:00:00+05:00', $second['sewingStartAt']);
        $this->assertSame('2026-11-18T14:00:00+05:00', $second['sewingEndAt']);
        $this->assertSame($second['sewingEndAt'], $third['sewingStartAt']);
        $this->assertSame('2026-11-18T20:00:00+05:00', $third['sewingEndAt']);
    }

    public function testWeekendUsesNextWorkingShiftAndTailDoesNotOccupyQueue(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00'));
        $lines = $this->lines();
        $key = array_key_first($lines);
        $lines[$key]['readyAt'] = '2026-10-05T14:00:00+05:00';
        [$first, $second] = array_values(app(PlanRollover::class)->apply($lines));
        $this->assertSame('2026-11-23T20:00:00+05:00', $first['sewingEndAt']);
        $this->assertSame('2026-11-24T10:00:00+05:00', $first['readyAt']);
        $this->assertSame('2026-11-24T08:00:00+05:00', $second['sewingStartAt']);
    }

    public function testFinishingDaysAreRecomputedWithoutStretchingTheTail(): void
    {
        $lines = $this->lines();
        $key = array_key_first($lines);
        $lines[$key]['finishingDays'] = 1;
        $actual = app(PlanRollover::class)->apply($lines);
        $this->assertSame('2026-11-18T17:00:00+05:00', $actual[$key]['readyAt']);
    }

    public function testRepeatedReadAndNextDayDoNotAccumulateExtraDuration(): void
    {
        $roller = app(PlanRollover::class);
        $first = $roller->apply($this->lines());
        $this->assertSame($first, $roller->apply($first));
        $this->travel(1)->days();
        $next = array_values($roller->apply($first));
        $this->assertSame('2026-11-18T20:00:00+05:00', $next[0]['sewingEndAt']);
        $this->assertSame('2026-11-19T14:00:00+05:00', $next[1]['sewingEndAt']);
    }

    public function testFutureQueueAndDistributionStayUnchanged(): void
    {
        $lines = $this->lines();
        foreach ($lines as &$line) {
            $line['sewingStartAt'] = '2026-12-01T08:00:00+05:00';
            $line['sewingEndAt'] = '2026-12-01T20:00:00+05:00';
            $line['readyAt'] = $line['sewingEndAt'];
        }
        unset($line);
        $lines = array_slice($lines, 0, 1, true);
        $this->assertSame($lines, app(PlanRollover::class)->apply($lines));
        $key = array_key_first($lines);
        $lines[$key]['workshopSectionId'] = app(DepartmentMap::class)->distributionSection()->id;
        $lines[$key]['sewingStartAt'] = '2026-10-01T08:00:00+05:00';
        $this->assertSame($lines, app(PlanRollover::class)->apply($lines));
    }

    public function testClosedOrderDoesNotHoldTheOpenQueue(): void
    {
        $lines = $this->lines();
        $key = array_key_first($lines);
        ProductionOrder::findOrFail($key)->update(['closed_at' => now()->subDay()]);
        $actual = app(PlanRollover::class)->apply($lines);
        $this->assertArrayNotHasKey($key, $actual);
        $this->assertSame('2026-11-17T20:00:00+05:00', array_values($actual)[0]['sewingEndAt']);
    }

    public function testOrderWhoseCalculatedEndIsInFutureIsNotShortened(): void
    {
        $lines = array_slice($this->lines(), 0, 1, true);
        $key = array_key_first($lines);
        $lines[$key]['sewingEndAt'] = '2026-11-25T20:00:00+05:00';
        $lines[$key]['readyAt'] = $lines[$key]['sewingEndAt'];
        $this->assertSame($lines, app(PlanRollover::class)->apply($lines));
    }

    public function testEachSectionHasItsOwnCurrentOrder(): void
    {
        $lines = $this->lines();
        $key = array_key_last($lines);
        $lines[$key]['workshopSectionId'] = app(DepartmentMap::class)->resolve('Цех Ленинский')->id;
        $lines[$key]['position'] = 1;
        $actual = array_values(app(PlanRollover::class)->apply($lines));
        $this->assertSame('2026-11-17T20:00:00+05:00', $actual[0]['sewingEndAt']);
        $this->assertSame('2026-11-17T20:00:00+05:00', $actual[2]['sewingEndAt']);
        $this->assertSame(array_values($lines)[2]['sewingStartAt'], $actual[2]['sewingStartAt']);
    }

    public function testDayOffInTimesheetIsSkippedEvenOnTuesday(): void
    {
        $lines = $this->lines();
        $section = app(DepartmentMap::class)->resolve('Цех ЧТЗ');
        $seamstress = Seamstress::factory()->for($section)->onWeekdays('42000')->create();
        $day = new \App\Models\SeamstressTimesheetDay();
        $day->forceFill(['seamstress_id' => $seamstress->id, 'work_date' => '2026-11-17', 'amount' => 0])->save();
        app(ProductivityModeSetting::class)->set(ProductivityMode::Seamstresses, User::factory()->create());
        $actual = array_values(app(PlanRollover::class)->apply($lines));
        $this->assertSame('2026-11-18T20:00:00+05:00', $actual[0]['sewingEndAt']);
        $this->assertSame('2026-11-19T08:00:00+05:00', $actual[1]['sewingStartAt']);
    }

    public function testExistingProductionSnapshotMovesOnFirstPageLoadWithoutDatabaseWrites(): void
    {
        $lines = $this->lines();
        $user = User::factory()->planner()->create();
        $plan = new ProductionPlan(['plan_title' => 'Тест', 'contents_plan' => $lines]);
        $plan->user_id = $user->id;
        $plan->is_current = true;
        $plan->save();
        $this->actingAs($user)->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('orders.0.sewingEndAt', '2026-11-17T20:00:00+05:00')
            ->where('orders.1.sewingStartAt', '2026-11-18T08:00:00+05:00')
            ->where('currentPlanId', $plan->id));
        $this->assertSame($lines, $plan->fresh()->contents_plan);
        $this->assertSame(1, ProductionPlan::count());
        $this->actingAs($user)->get('/plan/variant/' . $plan->id)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('orders.0.sewingEndAt', array_values($lines)[0]['sewingEndAt']));
    }
}
