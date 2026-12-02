<?php

namespace Tests\Feature;

use App\Enums\RoleCode;
use App\Models\ProductionPlan;
use App\Models\User;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PlanAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    public function testManagerSeesTheDiagram(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/basePlan')->assertOk();
    }

    public function testManagerMayRecalculateHisOwnLayout(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        // Действующего плана нет, поэтому 422 — но это ответ приложения, а не
        // отказ в доступе: менеджеру пересчёт разрешён.
        $this->postJson('/plan/preview', ['basePlanId' => $this->currentPlanId(), 'moves' => []])->assertStatus(422);
    }

    public function testSalesHeadSeesTheDiagram(): void
    {
        $this->actingAs(User::factory()->role(RoleCode::SalesHead)->create());

        $this->get('/basePlan')->assertOk();
    }

    public function testDirectorPlansLikeTheHeadOfProduction(): void
    {
        $director = User::factory()->role(RoleCode::Director)->create();

        $this->actingAs($director);

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.isPlanner', true)
        );
    }

    public function testManagerIsNotAPlanner(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.isPlanner', false)
            ->where('auth.user.isSales', true)
        );
    }

    public function testUserWithoutRoleIsTurnedAway(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/basePlan')->assertForbidden();
        $this->postJson('/plan/preview', ['basePlanId' => $this->currentPlanId(), 'moves' => []])->assertForbidden();
    }

    private function currentPlanId(): ?int
    {
        return ProductionPlan::where('is_current', true)->value('id');
    }
}
