<?php

namespace Tests\Feature;

use App\Enums\PlanningRelease;
use App\Enums\RoleCode;
use App\Models\PlanningSession;
use App\Models\User;
use App\Support\Planning\PlanningLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanningLockTest extends TestCase
{
    use RefreshDatabase;

    private PlanningLock $lock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lock = new PlanningLock();
    }

    public function testFreeModeIsTakenByTheFirstToAsk(): void
    {
        $head = User::factory()->planner()->create();

        $this->assertNull($this->lock->current());

        $session = $this->lock->start($head);

        $this->assertNotNull($session);
        $this->assertSame($head->id, $this->lock->current()->user_id);
    }

    public function testSecondPlannerIsRefused(): void
    {
        $head = User::factory()->planner()->create();
        $director = User::factory()->role(RoleCode::Director)->create();

        $this->lock->start($head);

        $this->assertNull($this->lock->start($director));
        $this->assertSame($head->id, $this->lock->current()->user_id);
    }

    /**
     * Перезагрузил страницу или открыл вторую вкладку — это не второй
     * планирующий, и отказывать себе самому незачем.
     */
    public function testSamePersonEntersAgainWithoutBreakingTheSession(): void
    {
        $head = User::factory()->planner()->create();

        $first = $this->lock->start($head);
        $second = $this->lock->start($head);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, PlanningSession::count());
    }

    public function testSilentSessionExpiresAndFreesTheMode(): void
    {
        config(['plan.planning_timeout_minutes' => 10]);

        $head = User::factory()->planner()->create();
        $session = $this->lock->start($head);

        $session->last_seen_at = now()->subMinutes(11);
        $session->save();

        $this->assertNull($this->lock->current());

        $session->refresh();

        $this->assertFalse($session->is_active);
        $this->assertSame(PlanningRelease::Timeout, PlanningRelease::from($session->release_reason));
    }

    public function testHeartbeatKeepsTheSessionAlive(): void
    {
        config(['plan.planning_timeout_minutes' => 10]);

        $head = User::factory()->planner()->create();
        $session = $this->lock->start($head);

        $session->last_seen_at = now()->subMinutes(9);
        $session->save();

        $this->lock->touch($session);

        $this->assertNotNull($this->lock->current());
    }

    public function testExpiredModeIsTakenByTheNextPlanner(): void
    {
        config(['plan.planning_timeout_minutes' => 10]);

        $head = User::factory()->planner()->create();
        $director = User::factory()->role(RoleCode::Director)->create();

        $session = $this->lock->start($head);
        $session->last_seen_at = now()->subMinutes(30);
        $session->save();

        $this->assertNotNull($this->lock->start($director));
        $this->assertSame($director->id, $this->lock->current()->user_id);
    }

    public function testOnlyTheOwnerReleasesTheMode(): void
    {
        $head = User::factory()->planner()->create();
        $other = User::factory()->planner()->create();

        $this->lock->start($head);

        $this->assertFalse($this->lock->release($other, PlanningRelease::Cancelled));
        $this->assertNotNull($this->lock->current());

        $this->assertTrue($this->lock->release($head, PlanningRelease::Cancelled));
        $this->assertNull($this->lock->current());
    }

    /** Закрытые сессии остаются: по ним видно, кто планировал и чем кончил. */
    public function testClosedSessionsAreKept(): void
    {
        $head = User::factory()->planner()->create();

        $this->lock->start($head);
        $this->lock->release($head, PlanningRelease::Saved);
        $this->lock->start($head);
        $this->lock->release($head, PlanningRelease::Cancelled);

        $this->assertSame(2, PlanningSession::count());
        $this->assertSame(
            ['saved', 'cancelled'],
            PlanningSession::orderBy('id')->pluck('release_reason')->all()
        );
    }

    /**
     * Последний рубеж — база: двух действующих сессий не должно быть
     * физически, даже если два запроса придут одновременно.
     */
    public function testDatabaseRefusesTwoActiveSessions(): void
    {
        $head = User::factory()->planner()->create();

        $this->lock->start($head);

        $this->expectException(UniqueConstraintViolationException::class);

        $second = new PlanningSession();
        $second->user_id = $head->id;
        $second->started_at = now();
        $second->last_seen_at = now();
        $second->is_active = true;
        $second->save();
    }
}
