<?php

namespace Tests\Feature;

use App\Models\Seamstress;
use App\Models\SeamstressTimesheetDay;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressShifts;
use App\Support\Seamstresses\TimesheetFiller;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TimesheetFillerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00'));
    }

    public function testShiftIsMonthlySalaryDividedByConstantShifts(): void
    {
        $weekdays = Seamstress::factory()->onWeekdays('42000')->make();
        $twoByTwo = Seamstress::factory()->onTwoByTwo('2026-10-01', '45000')->make();

        $this->assertSame('2000.00', SeamstressShifts::shiftAmount($weekdays));
        $this->assertSame('3000.00', SeamstressShifts::shiftAmount($twoByTwo));
    }

    public function testShiftDivisorsAreSettings(): void
    {
        config(['plan.timesheet.shifts_per_month.weekdays' => 20]);

        $this->assertSame('2100.00', SeamstressShifts::shiftAmount(Seamstress::factory()->onWeekdays('42000')->make()));
    }

    public function testWeekdaysSkipWeekend(): void
    {
        $seamstress = Seamstress::factory()->onWeekdays()->make();

        $this->assertTrue(SeamstressShifts::worksOn($seamstress, CarbonImmutable::parse('2026-10-02')));
        $this->assertFalse(SeamstressShifts::worksOn($seamstress, CarbonImmutable::parse('2026-10-03')));
        $this->assertFalse(SeamstressShifts::worksOn($seamstress, CarbonImmutable::parse('2026-10-04')));
    }

    public function testTwoByTwoStartsWorkingOnAnchor(): void
    {
        $seamstress = Seamstress::factory()->onTwoByTwo('2026-10-01')->make();

        $works = [];
        foreach (range(-4, 7) as $shift) {
            $works[] = SeamstressShifts::worksOn($seamstress, CarbonImmutable::parse('2026-10-01')->addDays($shift));
        }

        $this->assertSame(
            [true, true, false, false, true, true, false, false, true, true, false, false],
            $works
        );
    }

    public function testFillCoversHorizonFromTodayWithZerosOnDaysOff(): void
    {
        $seamstress = $this->seamstress('42000');

        app(TimesheetFiller::class)->extend();

        $days = $seamstress->timesheetDays()->orderBy('work_date')->get();

        $this->assertSame('2026-10-01', $days->first()->work_date);
        $this->assertSame('2027-01-01', $days->last()->work_date);
        $this->assertSame('2000.00', $days->firstWhere(fn ($day) => $day->work_date === '2026-10-02')->amount);
        $this->assertSame('0.00', $days->firstWhere(fn ($day) => $day->work_date === '2026-10-03')->amount);
    }

    public function testHorizonIsSetting(): void
    {
        config(['plan.timesheet.horizon_months' => 1]);
        $seamstress = $this->seamstress('42000');

        app(TimesheetFiller::class)->extend();

        $this->assertSame('2026-11-01', $seamstress->timesheetDays()->max('work_date'));
    }

    public function testExistingCellsAreKept(): void
    {
        $seamstress = $this->seamstress('42000');
        app(TimesheetFiller::class)->extend();
        $seamstress->timesheetDays()->where('work_date', '2026-10-02')->update(['amount' => 0]);

        $this->travelTo(CarbonImmutable::parse('2026-10-02 10:00'));
        $inserted = app(TimesheetFiller::class)->extend();

        $this->assertSame(1, $inserted);
        $this->assertSame('0.00', $seamstress->timesheetDays()->where('work_date', '2026-10-02')->first()->amount);
    }

    public function testNotDistributedOrIncompleteSeamstressesAreSkipped(): void
    {
        Seamstress::factory()->onWeekdays()->create();
        Seamstress::factory()->for(WorkshopSection::factory())->create();
        Seamstress::factory()->for(WorkshopSection::factory())->onTwoByTwo('2026-10-01')->create(['schedule_anchor_date' => null]);

        $this->assertSame(0, app(TimesheetFiller::class)->extend());
        $this->assertSame(0, SeamstressTimesheetDay::count());
    }

    public function testCommandPrintsAddedDays(): void
    {
        $this->seamstress('42000');

        $this->artisan('timesheet:extend')
            ->expectsOutput('Добавлено дней табеля: 93')
            ->assertSuccessful();
    }

    public function testCellSavedByModelCollidesWithFilledCell(): void
    {
        $seamstress = $this->seamstress('42000');
        $cell = new SeamstressTimesheetDay(['amount' => '0']);
        $cell->seamstress_id = $seamstress->id;
        $cell->work_date = '2026-10-02';
        $cell->save();

        app(TimesheetFiller::class)->extend();

        $this->assertSame(1, $seamstress->timesheetDays()->where('work_date', '2026-10-02')->count());
        $this->assertSame('0.00', $seamstress->timesheetDays()->where('work_date', '2026-10-02')->first()->amount);
    }

    private function seamstress(string $salary): Seamstress
    {
        return Seamstress::factory()->for(WorkshopSection::factory())->onWeekdays($salary)->create();
    }
}
