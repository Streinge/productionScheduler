<?php

namespace Tests\Feature;

use App\Enums\PlanningRelease;
use App\Models\PlanningSession;
use App\Models\User;
use App\Support\Planning\PlanningLock;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        // Экран плана строится по справочнику участков: без него он падает
        // ещё до всякой авторизации.
        $this->seed(WorkshopSeeder::class);
        RateLimiter::clear('npr@example.com|127.0.0.1');
    }

    public function testGuestIsSentToTheLoginScreen(): void
    {
        $this->get('/basePlan')->assertRedirect('/login');
    }

    public function testRootLeadsToThePlan(): void
    {
        $this->get('/')->assertRedirect('/basePlan');
    }

    public function testLoginScreenIsShownWithoutTheAppLayout(): void
    {
        $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->component('Login'));
    }

    public function testRightPasswordLetsThePlannerIn(): void
    {
        $user = $this->planner();

        $this->post('/login', [
            'login' => $user->login,
            'password' => 'Sekret123'
        ])->assertRedirect('/orders/loading');

        $this->assertAuthenticatedAs($user);
    }

    public function testWrongPasswordIsRejected(): void
    {
        $user = $this->planner();

        $this->from('/login')->post('/login', [
            'login' => $user->login,
            'password' => 'чужой'
        ])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function testSixthAttemptIsThrottled(): void
    {
        $user = $this->planner();

        foreach (range(1, 5) as $ignored) {
            $this->post('/login', ['login' => $user->login, 'password' => 'чужой']);
        }

        $this->from('/login')->post('/login', [
            'login' => $user->login,
            'password' => 'Sekret123'
        ])->assertSessionHasErrors('login');

        $this->assertGuest();
    }

    public function testCurrentUserIsSharedWithEveryScreen(): void
    {
        $this->actingAs($this->planner());

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.name', 'Иванов Пётр')
            ->where('auth.user.initials', 'ИП')
            ->where('auth.user.role', 'Начальник производства')
            ->where('auth.user.isPlanner', true)
            ->where('auth.user.isSales', false)
        );
    }

    public function testLogoutEndsTheSession(): void
    {
        $this->actingAs($this->planner());

        $this->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
    }

    public function testIdleLogoutEndsRememberedLoginAndReleasesPlanning(): void
    {
        $user = $this->planner();
        $this->post('/login', ['login' => $user->login, 'password' => 'Sekret123', 'remember' => true]);
        app(PlanningLock::class)->start($user);
        $oldToken = $user->fresh()->remember_token;

        $this->post('/logout?idle=1')->assertRedirect('/login?inactive=1');

        $this->assertGuest();
        $this->assertNotSame($oldToken, $user->fresh()->remember_token);
        $this->assertNull(app(PlanningLock::class)->current());
        $this->get('/login?inactive=1')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Login')->where('idleLogout', true));
    }

    public function testFreshLogoutTokenRequiresAuthenticationAndCannotBeCached(): void
    {
        $this->getJson('/session/csrf-token')->assertUnauthorized();
        $this->actingAs($this->planner())->getJson('/session/csrf-token')
            ->assertOk()->assertJsonStructure(['token'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function testLogoutReleasesThePlanningModeWithoutSaving(): void
    {
        $planner = $this->planner();
        app(PlanningLock::class)->start($planner);

        $this->actingAs($planner)->post('/logout')->assertRedirect('/login');

        $session = PlanningSession::sole();

        $this->assertFalse($session->is_active);
        $this->assertSame(PlanningRelease::Cancelled, PlanningRelease::from($session->release_reason));
        $this->assertNull(app(PlanningLock::class)->current());
    }

    public function testLogoutKeepsSomeoneElsesPlanningMode(): void
    {
        $planner = $this->planner();
        app(PlanningLock::class)->start($planner);

        $this->actingAs(User::factory()->manager()->create())->post('/logout');

        $this->assertSame($planner->id, app(PlanningLock::class)->current()?->user_id);
    }

    public function testPlanPreviewIsClosedForGuests(): void
    {
        $this->postJson('/plan/preview', ['moves' => []])->assertStatus(401);
    }

    private function planner(): User
    {
        return User::factory()->planner()->create([
            'name' => 'Иванов Пётр',
            'login' => 'ivanov',
            'password' => Hash::make('Sekret123')
        ]);
    }
}
