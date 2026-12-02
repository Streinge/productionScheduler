<?php

namespace Tests\Feature;

use App\Models\Seamstress;
use App\Models\SeamstressTimesheetDay;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressCapacity;
use App\Support\Seamstresses\TimesheetFiller;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeamstressCapacityTest extends TestCase
{
    use RefreshDatabase;

    private WorkshopSection $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-01 10:00'));
        $this->section = WorkshopSection::factory()->create();
    }

    public function testDayCapacityIsSumOfSeamstressesOfSection(): void
    {
        $this->seamstress('42000');
        $this->seamstress('21000');
        $other = WorkshopSection::factory()->for($this->section->workshop)->create(['name' => 'Другой участок']);
        Seamstress::factory()->for($other)->onWeekdays('99000')->create();

        $capacity = $this->capacity();

        $this->assertSame(3000.0, $capacity->on($this->section->id, CarbonImmutable::parse('2026-10-02')));
        $this->assertSame(0.0, $capacity->on($this->section->id, CarbonImmutable::parse('2026-10-03')));
    }

    public function testEditedCellChangesCapacity(): void
    {
        $seamstress = $this->seamstress('42000');
        app(TimesheetFiller::class)->extend();
        $seamstress->timesheetDays()->where('work_date', '2026-10-02')->update(['amount' => 500]);

        $this->assertSame(500.0, $this->capacity()->on($this->section->id, CarbonImmutable::parse('2026-10-02')));
    }

    public function testDaysBeyondTimesheetAreCountedBySchedule(): void
    {
        $this->seamstress('42000');
        app(TimesheetFiller::class)->extend();

        $this->assertSame(0, SeamstressTimesheetDay::where('work_date', '2027-06-01')->count());
        $this->assertSame(2000.0, $this->capacity()->on($this->section->id, CarbonImmutable::parse('2027-06-01')));
    }

    public function testOrderEatsCostDayByDay(): void
    {
        $this->seamstress('42000');

        $result = $this->capacity()->sew($this->section->id, 5000, '2026-10-01T00:00:00+05:00');

        // Работа только в смену 08–20 (решение пользователя 2026-10-02):
        // четверг и пятница целиком, выходные пропущены, полсмены понедельника.
        $this->assertSame('2026-10-01T08:00:00+05:00', $result['start']);
        $this->assertSame('2026-10-05T14:00:00+05:00', $result['end']);
        $this->assertEqualsWithDelta(2.5, $result['shifts'], 0.0001);
    }

    public function testStartInsideDayUsesRestOfDay(): void
    {
        $this->seamstress('42000');

        $result = $this->capacity()->sew($this->section->id, 2000, '2026-10-01T12:00:00+05:00');

        $this->assertSame('2026-10-02T12:00:00+05:00', $result['end']);
        $this->assertEqualsWithDelta(1.0, $result['shifts'], 0.0001);
    }

    public function testZeroDayIsSkipped(): void
    {
        $seamstress = $this->seamstress('42000');
        app(TimesheetFiller::class)->extend();
        $seamstress->timesheetDays()->where('work_date', '2026-10-02')->update(['amount' => 0]);

        $result = $this->capacity()->sew($this->section->id, 4000, '2026-10-01T00:00:00+05:00');

        $this->assertSame('2026-10-05T20:00:00+05:00', $result['end']);
    }

    public function testZeroCostEndsAtStart(): void
    {
        $this->seamstress('42000');

        $this->assertSame(
            '2026-10-03T10:00:00+05:00',
            $this->capacity()->sew($this->section->id, 0, '2026-10-03T10:00:00+05:00')['end']
        );
    }

    public function testSectionWithoutSeamstressesCannotSew(): void
    {
        $capacity = $this->capacity();

        $this->assertFalse($capacity->hasSeamstresses($this->section->id));
        $this->expectException(\RuntimeException::class);

        $capacity->sew($this->section->id, 1000, '2026-10-01T00:00:00+05:00');
    }

    private function seamstress(string $salary): Seamstress
    {
        return Seamstress::factory()->for($this->section)->onWeekdays($salary)->create();
    }

    private function capacity(): SeamstressCapacity
    {
        return SeamstressCapacity::fromDatabase(CarbonImmutable::parse('2026-10-01'));
    }
}
