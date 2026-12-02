<?php

namespace Tests\Feature;

use App\Models\Seamstress;
use App\Models\User;
use App\Models\WorkshopSection;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Швея, которой нет в 1С, заводится вручную (решение пользователя 2026-10-03).
 */
class ManualSeamstressTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00'));
        $this->actingAs(User::factory()->planner()->create());
    }

    public function testSeamstressIsAddedWithoutOneC(): void
    {
        $this->post('/seamstresses', ['name' => '  Петрова Мария ', 'position' => 'Швея'])->assertSessionHasNoErrors();

        $seamstress = Seamstress::sole();

        $this->assertSame('Петрова Мария', $seamstress->name);
        $this->assertSame('Швея', $seamstress->position);
        $this->assertNull($seamstress->onec_ref);

        $this->get('/seamstresses')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('seamstresses.0.name', 'Петрова Мария')
            ->where('seamstresses.0.isManual', true));
    }

    public function testEmptyPositionIsAllowed(): void
    {
        $this->post('/seamstresses', ['name' => 'Петрова Мария'])->assertSessionHasNoErrors();

        $this->assertNull(Seamstress::sole()->position);
    }

    public function testPositionOutsideTheListIsRefused(): void
    {
        $this->post('/seamstresses', ['name' => 'Петрова Мария', 'position' => 'Бухгалтер'])
            ->assertSessionHasErrors('position');

        $this->assertSame(0, Seamstress::count());
    }

    public function testManualSeamstressIsRenamedAndDistributed(): void
    {
        $this->post('/seamstresses', ['name' => 'Петрова Мария']);
        $seamstress = Seamstress::sole();

        $this->post("/seamstresses/{$seamstress->id}", [
            'name' => 'Петрова Мария Ивановна',
            'sectionId' => $this->main()->id,
            'monthlySalary' => '42000',
            'schedule' => 'weekdays'
        ])->assertSessionHasNoErrors();

        $seamstress->refresh();

        $this->assertSame('Петрова Мария Ивановна', $seamstress->name);
        $this->assertSame($this->main()->id, $seamstress->workshop_section_id);
        $this->assertTrue($seamstress->timesheetDays()->exists());
    }

    public function testOneCSeamstressKeepsItsName(): void
    {
        $seamstress = Seamstress::factory()->create(['name' => 'Иванова Анна']);

        $this->post("/seamstresses/{$seamstress->id}", ['name' => 'Другое имя'])->assertSessionHasNoErrors();

        $this->assertSame('Иванова Анна', $seamstress->fresh()->name);
    }

    public function testManualSeamstressIsDeletedWithItsTimesheet(): void
    {
        $this->post('/seamstresses', ['name' => 'Петрова Мария']);
        $seamstress = Seamstress::sole();
        $this->post("/seamstresses/{$seamstress->id}", [
            'sectionId' => $this->main()->id,
            'monthlySalary' => '42000',
            'schedule' => 'weekdays'
        ]);

        $this->delete("/seamstresses/{$seamstress->id}")->assertSessionHasNoErrors();

        $this->assertSame(0, Seamstress::count());
        $this->assertDatabaseCount('seamstress_timesheet_days', 0);
    }

    public function testOneCSeamstressIsNotDeleted(): void
    {
        $seamstress = Seamstress::factory()->create();

        $this->delete("/seamstresses/{$seamstress->id}")->assertSessionHasErrors('delete');

        $this->assertSame(1, Seamstress::count());
    }

    /** Решение пользователя: появилась в 1С — заводится вторая, связывать не пытаемся. */
    public function testSameNameFromOneCMakesAnotherSeamstress(): void
    {
        $this->post('/seamstresses', ['name' => 'Иванова Анна']);
        $this->employees->add(str_repeat('a', 32), 'Иванова Анна');

        $this->post('/seamstresses/load');

        $this->assertSame(2, Seamstress::where('name', 'Иванова Анна')->count());
    }

    private function main(): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', 'Основной цех')
            ->whereHas('workshop', fn ($query) => $query->where('name', 'Цех Ленинский'))
            ->firstOrFail();
    }
}
