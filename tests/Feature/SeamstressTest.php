<?php

namespace Tests\Feature;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Models\SeamstressTimesheetDay;
use App\Models\WorkshopSection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeamstressTest extends TestCase
{
    use RefreshDatabase;

    public function testSeamstressFromOneCIsNotYetDistributed(): void
    {
        $seamstress = Seamstress::factory()->create();

        $this->assertNull($seamstress->workshop_section_id);
        $this->assertNull($seamstress->monthly_salary);
        $this->assertNull($seamstress->schedule);
    }

    public function testDistributionIsReadBackWithTypes(): void
    {
        $section = WorkshopSection::factory()->create();
        $seamstress = Seamstress::factory()
            ->for($section)
            ->onTwoByTwo('2026-10-01', '45000.50')
            ->create()
            ->fresh();

        $this->assertSame(WorkshopSectionSchedule::TwoByTwo, $seamstress->schedule);
        $this->assertSame('2026-10-01', $seamstress->schedule_anchor_date->format('Y-m-d'));
        $this->assertSame('45000.50', $seamstress->monthly_salary);
        $this->assertTrue($section->seamstresses->contains($seamstress));
    }

    public function testOneCRefIsUnique(): void
    {
        Seamstress::factory()->create(['onec_ref' => str_repeat('a', 32)]);

        $this->expectException(UniqueConstraintViolationException::class);

        Seamstress::factory()->create(['onec_ref' => str_repeat('a', 32)]);
    }

    public function testOneDayOfOneSeamstressIsOneCell(): void
    {
        $seamstress = Seamstress::factory()->create();
        $this->day($seamstress, '2026-10-01', '2000.00');

        $this->expectException(UniqueConstraintViolationException::class);

        $this->day($seamstress, '2026-10-01', '0.00');
    }

    public function testCellsLeaveWithTheSeamstress(): void
    {
        $seamstress = Seamstress::factory()->create();
        $this->day($seamstress, '2026-10-01', '2000.00');
        $this->day($seamstress, '2026-10-02', '0.00');

        $seamstress->delete();

        $this->assertSame(0, SeamstressTimesheetDay::count());
    }

    public function testCellIsReadBackWithTypes(): void
    {
        $seamstress = Seamstress::factory()->create();
        $this->day($seamstress, '2026-10-01', '2000');

        $cell = $seamstress->timesheetDays()->first();

        $this->assertSame('2026-10-01', $cell->work_date);
        $this->assertSame('2000.00', $cell->amount);
        $this->assertTrue($cell->seamstress->is($seamstress));
    }

    private function day(Seamstress $seamstress, string $date, string $amount): SeamstressTimesheetDay
    {
        $cell = new SeamstressTimesheetDay(['amount' => $amount]);
        $cell->work_date = $date;
        $cell->seamstress()->associate($seamstress);
        $cell->save();

        return $cell;
    }
}
