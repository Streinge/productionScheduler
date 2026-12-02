<?php

namespace Tests\Feature;

use App\Models\PlanCoordinator;
use App\Models\ProductionPlan;
use App\Models\User;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PlanHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $head;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);

        $this->head = User::factory()->planner()->create(['name' => 'Сидоров']);
    }

    public function testApprovedVariantIsInTheHistoryWithWhoAgreedAndApproved(): void
    {
        $author = User::factory()->manager()->create(['name' => 'Петров']);
        $variant = $this->plan($author, approved: true);
        $this->coordinator($variant, $author, agreed: true);

        $this->actingAs(User::factory()->manager()->create())
            ->get('/plan/history')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('PlanHistory')
                ->has('variants', 1)
                ->where('variants.0.id', $variant->id)
                ->where('variants.0.authorName', 'Петров')
                ->where('variants.0.approverName', 'Сидоров')
                ->where('variants.0.coordinators.0.name', 'Петров')
                ->where('variants.0.url', route('plan.variant.show', $variant)));
    }

    /** Сохранение плана начальником производства — не согласование. */
    public function testPlanSavedByHeadIsNotInTheHistory(): void
    {
        $this->plan($this->head, approved: true);

        $this->actingAs($this->head)
            ->get('/plan/history')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('variants', 0));
    }

    public function testVariantNotYetApprovedIsNotInTheHistory(): void
    {
        $author = User::factory()->manager()->create();
        $variant = $this->plan($author, approved: false);
        $this->coordinator($variant, $author, agreed: true);

        $this->actingAs($author)
            ->get('/plan/history')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('variants', 0));
    }

    public function testNewestApprovalComesFirst(): void
    {
        $author = User::factory()->manager()->create();

        $older = $this->plan($author, approved: true);
        $this->coordinator($older, $author, agreed: true);

        $this->travel(1)->hours();

        $newer = $this->plan($author, approved: true);
        $this->coordinator($newer, $author, agreed: true);

        $this->actingAs($author)
            ->get('/plan/history')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('variants.0.id', $newer->id)
                ->where('variants.1.id', $older->id));
    }

    public function testHistoryNeedsARole(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/plan/history')
            ->assertForbidden();
    }

    private function plan(User $author, bool $approved): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Вариант',
            'contents_plan' => []
        ]);

        $plan->user_id = $author->id;
        $plan->is_current = false;

        if ($approved) {
            $plan->approved_at = now();
            $plan->approved_by_id = $this->head->id;
        }

        $plan->save();

        return $plan;
    }

    private function coordinator(ProductionPlan $plan, User $user, bool $agreed): void
    {
        PlanCoordinator::create([
            'production_plan_id' => $plan->id,
            'user_id' => $user->id,
            'approved_at' => $agreed ? now() : null
        ]);
    }
}
