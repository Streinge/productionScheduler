<?php

namespace Tests\Feature;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SeamstressScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00'));
    }

    public function testScreenOffersSewingSectionsAndEmbroidery(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        Seamstress::factory()->create(['name' => 'Иванова Анна']);

        $this->get('/seamstresses')->assertInertia(function (AssertableInertia $page) {
            $page->component('Seamstresses')
                ->has('seamstresses', 1)
                ->where('seamstresses.0.name', 'Иванова Анна')
                ->has('sections', 10)
                ->where('embroiderySectionId', $this->embroidery()->id)
                ->has('schedules', 2);
        });
    }

    public function testManagerHasNoAccess(): void
    {
        $this->actingAs(User::factory()->manager()->create());

        $this->get('/seamstresses')->assertForbidden();
        $this->get('/timesheet')->assertForbidden();
    }

    public function testLoadButtonReadsOneC(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $this->employees->add(str_repeat('a', 32), 'Иванова Анна');

        $this->post('/seamstresses/load')->assertSessionHas('status', 'Загружено из 1С: новых 1, обновлено 0');
        $this->assertSame(1, Seamstress::count());
    }

    public function testDistributionFillsTimesheet(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $section = $this->sewingSection();
        $seamstress = Seamstress::factory()->create();

        $this->post("/seamstresses/{$seamstress->id}", [
            'sectionId' => $section->id,
            'monthlySalary' => '45000',
            'schedule' => 'twoByTwo',
            'anchor' => '2026-10-01'
        ])->assertSessionHasNoErrors();

        $seamstress->refresh();
        $this->assertSame($section->id, $seamstress->workshop_section_id);
        $this->assertSame(WorkshopSectionSchedule::TwoByTwo, $seamstress->schedule);
        $this->assertSame('3000.00', $seamstress->timesheetDays()->where('work_date', '2026-10-02')->value('amount'));
        $this->assertSame('0.00', $seamstress->timesheetDays()->where('work_date', '2026-10-03')->value('amount'));
    }

    public function testDistributionNeedsSalaryScheduleAndAnchor(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $seamstress = Seamstress::factory()->create();

        $this->post("/seamstresses/{$seamstress->id}", ['sectionId' => $this->sewingSection()->id])
            ->assertSessionHasErrors(['monthlySalary', 'schedule']);

        $this->post("/seamstresses/{$seamstress->id}", [
            'sectionId' => $this->sewingSection()->id,
            'monthlySalary' => '45000',
            'schedule' => 'twoByTwo'
        ])->assertSessionHasErrors(['anchor']);
    }

    public function testEmbroidererNeedsNoSalaryAndGetsShiftMarks(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $seamstress = Seamstress::factory()->create();

        $this->post("/seamstresses/{$seamstress->id}", [
            'sectionId' => $this->embroidery()->id,
            'monthlySalary' => '45000',
            'schedule' => 'twoByTwo',
            'anchor' => '2026-10-01'
        ])->assertSessionHasNoErrors();

        $seamstress->refresh();
        $this->assertNull($seamstress->monthly_salary);
        $this->assertSame('1.00', $seamstress->timesheetDays()->where('work_date', '2026-10-02')->value('amount'));
        $this->assertSame('0.00', $seamstress->timesheetDays()->where('work_date', '2026-10-03')->value('amount'));
    }

    public function testEmbroidererStillNeedsSchedule(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $seamstress = Seamstress::factory()->create();

        $this->post("/seamstresses/{$seamstress->id}", ['sectionId' => $this->embroidery()->id])
            ->assertSessionHasErrors(['schedule'])
            ->assertSessionDoesntHaveErrors(['monthlySalary']);
    }

    public function testLogoIsNotSeamstressSection(): void
    {
        config(['plan.logo_section_enabled' => true]);
        $this->actingAs(User::factory()->planner()->create());
        $seamstress = Seamstress::factory()->create();
        $logo = WorkshopSection::where('name', 'Участок нанесения логотипов')->first();

        $this->post("/seamstresses/{$seamstress->id}", [
            'sectionId' => $logo->id,
            'monthlySalary' => '45000',
            'schedule' => 'weekdays'
        ])->assertSessionHasErrors(['sectionId']);
    }

    private function embroidery(): WorkshopSection
    {
        return app(DepartmentMap::class)->sectionOf(DepartmentMap::EMBROIDERY_TARGET);
    }

    public function testSeamstressCanBeUndistributed(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $seamstress = Seamstress::factory()->for($this->sewingSection())->onWeekdays()->create();

        $this->post("/seamstresses/{$seamstress->id}", [
            'sectionId' => null,
            'monthlySalary' => null,
            'schedule' => null
        ])->assertSessionHasNoErrors();

        $this->assertNull($seamstress->fresh()->workshop_section_id);
    }

    private function sewingSection(): WorkshopSection
    {
        return app(DepartmentMap::class)->sewingSections()->first();
    }
}
