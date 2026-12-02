<?php

namespace Tests\Feature;

use App\Enums\ProductivityMode;
use App\Enums\RoleCode;
use App\Models\User;
use App\Support\Planning\ProductivityModeSetting;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ProductivityModeScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    public function testAverageIsModeUntilSwitched(): void
    {
        $this->assertSame(ProductivityMode::Average, app(ProductivityModeSetting::class)->current());

        $this->actingAs(User::factory()->planner()->create());

        $this->get('/sections/productivity')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mode', 'average')
            ->has('modes', 2)
            ->where('modeChangedBy', null));
    }

    public function testPlannerSwitchesMode(): void
    {
        $planner = User::factory()->planner()->create(['name' => 'Козлова']);
        $this->actingAs($planner);

        $this->post('/sections/productivity/mode', ['mode' => 'seamstresses'])->assertSessionHasNoErrors();

        $this->assertSame(ProductivityMode::Seamstresses, app(ProductivityModeSetting::class)->current());
        $this->get('/sections/productivity')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mode', 'seamstresses')
            ->where('modeChangedBy', 'Козлова'));
    }

    public function testDirectorSwitchesModeBack(): void
    {
        app(ProductivityModeSetting::class)->set(ProductivityMode::Seamstresses, User::factory()->planner()->create());
        $this->actingAs(User::factory()->role(RoleCode::Director)->create());

        $this->post('/sections/productivity/mode', ['mode' => 'average'])->assertSessionHasNoErrors();

        $this->assertSame(ProductivityMode::Average, app(ProductivityModeSetting::class)->current());
    }

    public function testManagerCannotSwitch(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->post('/sections/productivity/mode', ['mode' => 'seamstresses'])->assertForbidden();
    }

    public function testUnknownModeIsRejected(): void
    {
        $this->actingAs(User::factory()->planner()->create());

        $this->post('/sections/productivity/mode', ['mode' => 'byMoon'])->assertSessionHasErrors(['mode']);
    }
}
