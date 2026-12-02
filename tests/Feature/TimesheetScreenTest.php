<?php

namespace Tests\Feature;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressSections;
use App\Support\Seamstresses\TimesheetFiller;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class TimesheetScreenTest extends TestCase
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

    public function testGridShowsSeamstressesOfSectionForHorizon(): void
    {
        $section = $this->sewingSection();
        Seamstress::factory()->for($section)->onWeekdays('42000')->create(['name' => 'Иванова Анна']);
        Seamstress::factory()->for(app(SeamstressSections::class)->all()->last())->onWeekdays()->create();

        $this->get("/timesheet?section={$section->id}")->assertInertia(function (AssertableInertia $page) use ($section) {
            $page->component('Timesheet')
                ->where('sectionId', $section->id)
                ->has('sections', 10)
                ->where('isEmbroidery', false)
                ->has('dates', 93)
                ->where('dates.0', '2026-10-01')
                ->has('seamstresses', 1)
                ->where('seamstresses.0.name', 'Иванова Анна')
                ->where('seamstresses.0.days.2026-10-02', '2000.00')
                ->where('seamstresses.0.days.2026-10-03', '0.00');
        });
    }

    public function testFirstSectionIsShownByDefault(): void
    {
        $this->get('/timesheet')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sectionId', $this->sewingSection()->id));
    }

    public function testEditedCellsAreSaved(): void
    {
        $seamstress = Seamstress::factory()->for($this->sewingSection())->onWeekdays('42000')->create();
        $this->get('/timesheet');

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-02', 'amount' => 0],
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-03', 'amount' => 1500.5]
        ]])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $seamstress->timesheetDays()->where('work_date', '2026-10-02')->value('amount'));
        $this->assertSame('1500.50', $seamstress->timesheetDays()->where('work_date', '2026-10-03')->value('amount'));
        $this->assertSame(1, $seamstress->timesheetDays()->where('work_date', '2026-10-02')->count());
    }

    public function testCellBeyondHorizonIsCreated(): void
    {
        $seamstress = Seamstress::factory()->for($this->sewingSection())->onWeekdays('42000')->create();

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2027-03-01', 'amount' => 100]
        ]])->assertSessionHasNoErrors();

        $this->assertSame('100.00', $seamstress->timesheetDays()->where('work_date', '2027-03-01')->value('amount'));
    }

    public function testNegativeAmountAndUndistributedSeamstressAreRejected(): void
    {
        $seamstress = Seamstress::factory()->for($this->sewingSection())->onWeekdays()->create();
        $free = Seamstress::factory()->create();

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-02', 'amount' => -1]
        ]])->assertSessionHasErrors(['cells.0.amount']);

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $free->id, 'date' => '2026-10-02', 'amount' => 1]
        ]])->assertSessionHasErrors(['cells.0.seamstressId']);
    }

    public function testPastDayIsNotEdited(): void
    {
        $seamstress = Seamstress::factory()->for($this->sewingSection())->onWeekdays('42000')->create();

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2026-09-30', 'amount' => 0]
        ]])->assertSessionHasErrors(['cells.0.date']);

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-01', 'amount' => 0]
        ]])->assertSessionHasNoErrors();
    }

    public function testEmbroideryGridShowsShiftMarks(): void
    {
        $embroidery = app(SeamstressSections::class)->embroidery();
        $seamstress = $this->embroiderer();

        $this->get("/timesheet?section={$embroidery->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isEmbroidery', true)
            ->where('seamstresses.0.id', $seamstress->id)
            ->where('seamstresses.0.days.2026-10-02', '1.00')
            ->where('seamstresses.0.days.2026-10-03', '0.00')
        );
    }

    public function testEmbroidererCellIsOnlyAShiftMark(): void
    {
        $seamstress = $this->embroiderer();

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-02', 'amount' => 2500]
        ]])->assertSessionHasErrors(['cells.0.amount' => 'У вышивальщицы в табеле только отметка смены']);

        $this->post('/timesheet', ['cells' => [
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-02', 'amount' => 0],
            ['seamstressId' => $seamstress->id, 'date' => '2026-10-03', 'amount' => 1]
        ]])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $seamstress->timesheetDays()->where('work_date', '2026-10-02')->value('amount'));
        $this->assertSame('1.00', $seamstress->timesheetDays()->where('work_date', '2026-10-03')->value('amount'));
    }

    private function embroiderer(): Seamstress
    {
        $seamstress = Seamstress::factory()->for(app(SeamstressSections::class)->embroidery())->create([
            'schedule' => WorkshopSectionSchedule::Weekdays
        ]);
        app(TimesheetFiller::class)->extend();

        return $seamstress;
    }

    private function sewingSection(): WorkshopSection
    {
        return app(SeamstressSections::class)->all()->first();
    }
}
