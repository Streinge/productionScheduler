<?php

namespace Tests\Feature;

use App\Enums\PlanningRelease;
use App\Enums\RoleCode;
use App\Models\PlanningSession;
use App\Models\User;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PlanningModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    public function testHeadOfProductionTakesTheMode(): void
    {
        $head = User::factory()->planner()->create(['name' => 'Иванов Пётр']);

        $this->actingAs($head)
            ->postJson('/planning/start')
            ->assertOk()
            ->assertJsonPath('planning.userName', 'Иванов Пётр')
            ->assertJsonPath('planning.isMine', true)
            ->assertJsonPath('timeoutMinutes', 10);

        $this->assertSame(1, PlanningSession::where('is_active', true)->count());
    }

    /** Блокировка не безымянная: второму говорят, кто именно планирует. */
    public function testSecondPlannerIsToldWhoIsPlanning(): void
    {
        $head = User::factory()->planner()->create(['name' => 'Иванов Пётр']);
        $director = User::factory()->role(RoleCode::Director)->create();

        $this->actingAs($head)->postJson('/planning/start')->assertOk();

        $this->actingAs($director)
            ->postJson('/planning/start')
            ->assertStatus(409)
            ->assertJsonPath('planning.userName', 'Иванов Пётр')
            ->assertJsonPath('planning.isMine', false)
            ->assertJson(fn ($json) => $json->where(
                'message',
                fn (string $message) => str_contains($message, 'Иванов Пётр')
            )->etc());
    }

    public function testManagerMayNotEnterTheMode(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/planning/start')
            ->assertForbidden();

        $this->assertSame(0, PlanningSession::count());
    }

    public function testHeartbeatKeepsTheModeAndExtendsIt(): void
    {
        $head = User::factory()->planner()->create();

        $this->actingAs($head)->postJson('/planning/start');

        $session = PlanningSession::firstOrFail();
        $session->last_seen_at = now()->subMinutes(5);
        $session->save();

        $this->actingAs($head)->postJson('/planning/heartbeat')->assertOk();

        $this->assertTrue($session->refresh()->last_seen_at->gt(now()->subMinute()));
    }

    /**
     * Сессия протухла, режим занял другой — прежний планирующий узнаёт об этом
     * на первом же признаке жизни, а не продолжает планировать вслепую.
     */
    public function testHeartbeatOfALostSessionIsRefused(): void
    {
        config(['plan.planning_timeout_minutes' => 10]);

        $head = User::factory()->planner()->create();
        $director = User::factory()->role(RoleCode::Director)->create(['name' => 'Директор']);

        $this->actingAs($head)->postJson('/planning/start');

        $session = PlanningSession::firstOrFail();
        $session->last_seen_at = now()->subMinutes(30);
        $session->save();

        $this->actingAs($director)->postJson('/planning/start')->assertOk();

        $this->actingAs($head)
            ->postJson('/planning/heartbeat')
            ->assertStatus(409)
            ->assertJsonPath('planning.userName', 'Директор');
    }

    public function testStopReleasesTheModeWithItsReason(): void
    {
        $head = User::factory()->planner()->create();

        $this->actingAs($head)->postJson('/planning/start');
        $this->actingAs($head)
            ->postJson('/planning/stop', ['reason' => 'saved'])
            ->assertOk()
            ->assertJsonPath('planning', null);

        $session = PlanningSession::firstOrFail();

        $this->assertFalse($session->is_active);
        $this->assertSame(PlanningRelease::Saved->value, $session->release_reason);
    }

    public function testStopWithoutReasonMeansLeavingWithoutSaving(): void
    {
        $head = User::factory()->planner()->create();

        $this->actingAs($head)->postJson('/planning/start');
        $this->actingAs($head)->postJson('/planning/stop')->assertOk();

        $this->assertSame(
            PlanningRelease::Cancelled->value,
            PlanningSession::firstOrFail()->release_reason
        );
    }

    public function testStrangerCannotReleaseSomeoneElsesMode(): void
    {
        $head = User::factory()->planner()->create();
        $director = User::factory()->role(RoleCode::Director)->create();

        $this->actingAs($head)->postJson('/planning/start');

        $this->actingAs($director)->postJson('/planning/stop')->assertStatus(409);

        $this->assertSame(1, PlanningSession::where('is_active', true)->count());
    }

    /**
     * Про занятый режим знают все экраны: менеджеру показывается
     * предупреждение о неактуальности данных.
     */
    public function testEveryScreenKnowsWhoIsPlanning(): void
    {
        $head = User::factory()->planner()->create(['name' => 'Иванов Пётр']);
        $manager = User::factory()->manager()->create();

        $this->actingAs($head)->postJson('/planning/start');

        $this->actingAs($manager)
            ->get('/basePlan')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('planning.userName', 'Иванов Пётр')
                ->where('planning.isMine', false)
                ->where('planning.startedAt', now()->format('H:i')));
    }

    public function testFreeModeIsSharedAsNothing(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->get('/basePlan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('planning', null));
    }

    /** Брошенная сессия не держит приложение: экран показывает режим свободным. */
    public function testExpiredSessionIsNotShownAsPlanning(): void
    {
        config(['plan.planning_timeout_minutes' => 10]);

        $head = User::factory()->planner()->create();

        $this->actingAs($head)->postJson('/planning/start');

        $session = PlanningSession::firstOrFail();
        $session->last_seen_at = now()->subMinutes(11);
        $session->save();

        $this->actingAs(User::factory()->manager()->create())
            ->get('/basePlan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('planning', null));

        $this->assertSame(PlanningRelease::Timeout->value, $session->refresh()->release_reason);
    }

    public function testPollTellsOthersWhoIsPlanning(): void
    {
        $head = User::factory()->planner()->create(['name' => 'Иванов Пётр']);

        $this->actingAs($head)->postJson('/planning/start');

        $this->actingAs(User::factory()->manager()->create())
            ->getJson('/planning/state')
            ->assertOk()
            ->assertJsonPath('planning.userName', 'Иванов Пётр')
            ->assertJsonPath('planning.isMine', false);
    }

    public function testPollTellsThePlannerTheModeIsHis(): void
    {
        $head = User::factory()->planner()->create();

        $this->actingAs($head)->postJson('/planning/start');

        $this->getJson('/planning/state')->assertJsonPath('planning.isMine', true);
    }

    public function testPollOfAFreeModeIsNothing(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->getJson('/planning/state')
            ->assertOk()
            ->assertJsonPath('planning', null);
    }

    /** Опрос остальных не должен держать режим занятым за ушедшего планирующего. */
    public function testPollDoesNotExtendTheSession(): void
    {
        $head = User::factory()->planner()->create();

        $this->actingAs($head)->postJson('/planning/start');

        $session = PlanningSession::firstOrFail();
        $session->last_seen_at = now()->subMinutes(5);
        $session->save();

        $this->actingAs(User::factory()->manager()->create())->getJson('/planning/state');

        $this->assertTrue($session->refresh()->last_seen_at->lte(now()->subMinutes(5)));
    }

    public function testPollNeedsARole(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/planning/state')
            ->assertForbidden();
    }
}
