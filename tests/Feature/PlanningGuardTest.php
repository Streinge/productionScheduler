<?php

namespace Tests\Feature;

use App\Enums\RoleCode;
use App\Models\PlanCoordinator;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Support\Planning\PlanningLock;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanningGuardTest extends TestCase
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

    public function testSaveOutsidePlanningModeIsRefused(): void
    {
        $this->actingAs($this->head)
            ->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(409)
            ->assertJson(['message' => 'Сначала войдите в режим планирования']);
    }

    public function testPlannerHoldingTheModeGetsToTheSave(): void
    {
        app(PlanningLock::class)->start($this->head);

        $this->actingAs($this->head)
            ->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(422)
            ->assertJson(['message' => 'Действующего плана нет — сохранять нечего']);
    }

    public function testDirectorCannotSaveWhileHeadPlans(): void
    {
        app(PlanningLock::class)->start($this->head);
        $director = User::factory()->role(RoleCode::Director)->create();

        $this->actingAs($director)
            ->postJson('/plan/save', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(423)
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'Сидоров'));
    }

    public function testPlannerHimselfMayPreview(): void
    {
        app(PlanningLock::class)->start($this->head);

        $this->actingAs($this->head)
            ->postJson('/plan/preview', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(422);
    }

    public function testManagerCannotPreviewWhileSomeonePlans(): void
    {
        app(PlanningLock::class)->start($this->head);

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/preview', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(423);
    }

    public function testManagerCannotSaveVariantWhileSomeonePlans(): void
    {
        app(PlanningLock::class)->start($this->head);

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/variant', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(423);

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    public function testManagerCannotAgreeWhileSomeonePlans(): void
    {
        $manager = User::factory()->manager()->create();
        $variant = $this->variant();
        $row = PlanCoordinator::create([
            'production_plan_id' => $variant->id,
            'user_id' => $manager->id
        ]);

        app(PlanningLock::class)->start($this->head);

        $this->actingAs($manager)
            ->from('/basePlan')
            ->post("/plan/variant/{$variant->id}/agree")
            ->assertRedirect('/basePlan')
            ->assertSessionHasErrors('planning');

        $this->assertNull($row->fresh()->approved_at);
    }

    public function testDirectorCannotApproveVariantWhileHeadPlans(): void
    {
        $variant = $this->variant();

        app(PlanningLock::class)->start($this->head);

        $this->actingAs(User::factory()->role(RoleCode::Director)->create())
            ->from('/basePlan')
            ->post("/plan/variant/{$variant->id}/approve")
            ->assertSessionHasErrors('planning');

        $this->assertFalse($variant->fresh()->is_current);
    }

    public function testDirectorCannotFinishReviewWhileHeadPlans(): void
    {
        app(PlanningLock::class)->start($this->head);

        $this->actingAs(User::factory()->role(RoleCode::Director)->create())
            ->from('/orders/review')
            ->post('/orders/review/finish')
            ->assertRedirect('/orders/review')
            ->assertSessionHasErrors('planning');

        $this->assertSame(0, ProductionPlan::query()->count());
    }

    public function testExpiredSessionBlocksNobody(): void
    {
        config(['plan.planning_timeout_minutes' => 10]);

        $session = app(PlanningLock::class)->start($this->head);
        $session->last_seen_at = now()->subMinutes(11);
        $session->save();

        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/plan/preview', ['basePlanId' => $this->currentPlanId(), 'moves' => []])
            ->assertStatus(422);
    }

    private function variant(): ProductionPlan
    {
        $variant = new ProductionPlan([
            'plan_title' => 'Вариант',
            'contents_plan' => []
        ]);

        $variant->user_id = $this->head->id;
        $variant->is_current = false;
        $variant->save();

        return $variant;
    }

    private function currentPlanId(): ?int
    {
        return ProductionPlan::where('is_current', true)->value('id');
    }
}
