<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionProductivityAdjustment;
use App\Support\DepartmentMap;
use App\Support\Planning\ProductivityAdjustments;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ProductivityAdjustmentsTest extends TestCase
{
    use RefreshDatabase;

    private ProductivityAdjustments $adjustments;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->adjustments = app(ProductivityAdjustments::class);
        $this->director = User::factory()->create();
    }

    public function testFactorTurnsPercentIntoMultiplier(): void
    {
        $this->assertSame(1.1, ProductivityAdjustments::factor(10));
        $this->assertSame(0.85, ProductivityAdjustments::factor(-15));
        $this->assertSame(1.0, ProductivityAdjustments::factor(0));
    }

    public function testNewValueReplacesActualAndKeepsHistory(): void
    {
        $section = $this->workingSection();

        $this->assertTrue($this->adjustments->set($section, 10, $this->director));
        $this->assertTrue($this->adjustments->set($section, -7.5, $this->director));

        $this->assertSame(-7.5, $this->adjustments->actualFor($section));
        $this->assertSame(2, WorkshopSectionProductivityAdjustment::query()->count());
        $this->assertSame(1, WorkshopSectionProductivityAdjustment::query()->where('is_actual', true)->count());

        $actual = WorkshopSectionProductivityAdjustment::query()->where('is_actual', true)->first();
        $this->assertSame($this->director->id, $actual->entered_by_id);
    }

    public function testSameValueIsNotWrittenAgain(): void
    {
        $section = $this->workingSection();

        $this->adjustments->set($section, 12.5, $this->director);

        $this->assertFalse($this->adjustments->set($section, 12.5, $this->director));
        $this->assertSame(1, WorkshopSectionProductivityAdjustment::query()->count());
    }

    public function testZeroWithoutAdjustmentIsNotWritten(): void
    {
        $this->assertFalse($this->adjustments->set($this->workingSection(), 0, $this->director));
        $this->assertSame(0, WorkshopSectionProductivityAdjustment::query()->count());
    }

    public function testLimitsAreInclusive(): void
    {
        $section = $this->workingSection();

        $this->adjustments->set($section, ProductivityAdjustments::MAX_PERCENT, $this->director);
        $this->adjustments->set($section, ProductivityAdjustments::MIN_PERCENT, $this->director);

        $this->assertSame(-50.0, $this->adjustments->actualFor($section));
    }

    public function testPercentAboveLimitIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->adjustments->set($this->workingSection(), 50.01, $this->director);
    }

    public function testPercentBelowLimitIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->adjustments->set($this->workingSection(), -50.01, $this->director);
    }

    public function testNonWorkingSectionIsRejected(): void
    {
        $working = (new DepartmentMap())->workingSections()->pluck('id');
        $idle = WorkshopSection::query()->whereNotIn('id', $working)->firstOrFail();

        $this->expectException(InvalidArgumentException::class);

        $this->adjustments->set($idle, 10, $this->director);
    }

    public function testSectionWithoutAdjustmentHasNone(): void
    {
        $this->assertNull($this->adjustments->actualFor($this->workingSection()));
        $this->assertSame([], $this->adjustments->actual());
    }

    private function workingSection(): WorkshopSection
    {
        return (new DepartmentMap())->workingSections()->first();
    }
}
