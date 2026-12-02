<?php

namespace Tests\Feature;

use App\Enums\OneCWriteStatus;
use App\Models\OneCDepartmentWrite;
use App\Models\PlanCoordinator;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Support\Maintenance\LoginHousekeeping;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrunePlanVersionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00'));
        $this->user = User::factory()->planner()->create();
    }

    public function testOnlyOldUnapprovedNotCurrentVersionsAreDeleted(): void
    {
        $old = $this->plan(monthsAgo: 4);
        $fresh = $this->plan(monthsAgo: 2);
        $approved = $this->plan(monthsAgo: 4, approved: true);
        $current = $this->plan(monthsAgo: 4, current: true);

        $this->artisan('plans:prune')->expectsOutput('Удалено версий плана: 1')->assertSuccessful();

        $this->assertNull(ProductionPlan::find($old->id));
        $this->assertNotNull(ProductionPlan::find($fresh->id));
        $this->assertNotNull(ProductionPlan::find($approved->id));
        $this->assertNotNull(ProductionPlan::find($current->id));
    }

    public function testChildrenAreRelinkedToGrandparent(): void
    {
        $root = $this->plan(monthsAgo: 6, approved: true);
        $middle = $this->plan(monthsAgo: 5, base: $root);
        $next = $this->plan(monthsAgo: 4, base: $middle);
        $child = $this->plan(monthsAgo: 1, base: $next);

        $this->artisan('plans:prune')->assertSuccessful();

        $this->assertNull(ProductionPlan::find($middle->id));
        $this->assertNull(ProductionPlan::find($next->id));
        $this->assertSame($root->id, $child->fresh()->base_plan_id);
    }

    public function testFirstVersionLeavesChildrenWithoutBase(): void
    {
        $first = $this->plan(monthsAgo: 5);
        $child = $this->plan(monthsAgo: 1, base: $first);

        $this->artisan('plans:prune')->assertSuccessful();

        $this->assertNull($child->fresh()->base_plan_id);
    }

    public function testCoordinatorMarksGoWithVersion(): void
    {
        $variant = $this->plan(monthsAgo: 4);
        $coordinator = new PlanCoordinator();
        $coordinator->production_plan_id = $variant->id;
        $coordinator->user_id = $this->user->id;
        $coordinator->save();

        $this->artisan('plans:prune')->assertSuccessful();

        $this->assertSame(0, PlanCoordinator::count());
    }

    public function testVersionIsDeletedWithOldOneCQueueRows(): void
    {
        $plan = $this->plan(monthsAgo: 4);
        $order = ProductionOrder::factory()->create();
        $write = new OneCDepartmentWrite();
        $write->production_order_id = $order->id;
        $write->production_plan_id = $plan->id;
        $write->created_by_id = $this->user->id;
        $write->workshop_section_id = $order->workshop_section_id;
        $write->status = OneCWriteStatus::Written;
        $write->save();

        $this->artisan('plans:prune')->expectsOutput('Удалено версий плана: 1')->assertSuccessful();

        $this->assertNull(ProductionPlan::find($plan->id));
        $this->assertSame(0, OneCDepartmentWrite::count());
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->plan(monthsAgo: 4);

        $this->artisan('plans:prune --dry-run')->expectsOutput('Удалилось бы версий плана: 1')->assertSuccessful();

        $this->assertSame(1, ProductionPlan::count());
    }

    public function testRetentionIsSettingAndOption(): void
    {
        $this->plan(monthsAgo: 2);

        config(['plan.versions_retention_months' => 1]);
        $this->artisan('plans:prune --dry-run')->expectsOutput('Удалилось бы версий плана: 1');
        $this->artisan('plans:prune --dry-run --months=6')->expectsOutput('Удалилось бы версий плана: 0');
    }

    public function testWrongRetentionStops(): void
    {
        $this->plan(monthsAgo: 4);
        config(['plan.versions_retention_months' => '']);

        $this->artisan('plans:prune')->assertFailed();

        $this->assertSame(1, ProductionPlan::count());
    }

    public function testPlannerLoginRunsHousekeeping(): void
    {
        $this->withoutVite();
        $this->withoutDefer();
        $this->seed(RoleSeeder::class);
        $this->seed(WorkshopSeeder::class);
        $old = $this->plan(monthsAgo: 4);
        $planner = User::factory()->planner()->create(['password' => Hash::make('secret-pass')]);

        $this->post('/login', ['login' => $planner->login, 'password' => 'secret-pass'])->assertRedirect();

        $this->assertNull(ProductionPlan::find($old->id));
    }

    public function testHousekeepingRunsOncePerDay(): void
    {
        $this->withoutVite();
        $this->withoutDefer();
        $this->seed(RoleSeeder::class);
        $this->seed(WorkshopSeeder::class);
        $planner = User::factory()->planner()->create(['password' => Hash::make('secret-pass')]);

        $this->post('/login', ['login' => $planner->login, 'password' => 'secret-pass']);
        $this->post('/logout');
        $old = $this->plan(monthsAgo: 4);
        $this->post('/login', ['login' => $planner->login, 'password' => 'secret-pass']);

        $this->assertNotNull(ProductionPlan::find($old->id));

        $this->post('/logout');
        $this->travel(1)->days();
        $this->post('/login', ['login' => $planner->login, 'password' => 'secret-pass']);

        $this->assertNull(ProductionPlan::find($old->id));
    }

    public function testManagerLoginDoesNotRunHousekeeping(): void
    {
        $this->withoutVite();
        $this->withoutDefer();
        $this->seed(RoleSeeder::class);
        $this->seed(WorkshopSeeder::class);
        $old = $this->plan(monthsAgo: 4);
        $manager = User::factory()->manager()->create(['password' => Hash::make('secret-pass')]);

        $this->post('/login', ['login' => $manager->login, 'password' => 'secret-pass'])->assertRedirect();

        $this->assertNotNull(ProductionPlan::find($old->id));
    }

    public function testFailingTaskDoesNotStopOthers(): void
    {
        Artisan::command('logs:prune', fn () => throw new \RuntimeException('диск'));
        $old = $this->plan(monthsAgo: 4);

        app(LoginHousekeeping::class)->run();

        $this->assertNull(ProductionPlan::find($old->id));
    }

    private function plan(int $monthsAgo, bool $approved = false, bool $current = false, ?ProductionPlan $base = null): ProductionPlan
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00')->subMonths($monthsAgo));

        $plan = new ProductionPlan(['contents_plan' => [], 'base_plan_id' => $base?->id]);
        $plan->user_id = $this->user->id;
        $plan->is_current = $current;
        $plan->approved_at = $approved ? now() : null;
        $plan->save();

        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00'));

        return $plan;
    }
}
