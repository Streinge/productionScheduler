<?php

namespace Tests\Feature;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkshopSectionAverageProductivityTest extends TestCase
{
    use RefreshDatabase;

    public function testRowIsSewingByCostUnlessSaidOtherwise(): void
    {
        $row = WorkshopSectionAverageProductivity::factory()->create();

        $this->assertSame(ProductivityOperation::Sewing, $row->operation);
        $this->assertSame(ProductivityMeasure::Cost, $row->measure);
    }

    public function testTailOperationsLiveNextToSewing(): void
    {
        $section = WorkshopSection::factory()->create();

        foreach (ProductivityOperation::cases() as $operation) {
            WorkshopSectionAverageProductivity::factory()
                ->for($section)
                ->actual()
                ->operation($operation)
                ->create();
        }

        $this->assertSame(3, $section->averageProductivities()->where('is_actual', true)->count());
    }

    public function testSecondActualRowOfOneOperationIsRejected(): void
    {
        $section = WorkshopSection::factory()->create();

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->actual()
            ->operation(ProductivityOperation::Fittings)
            ->create();

        $this->expectException(UniqueConstraintViolationException::class);

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->actual()
            ->operation(ProductivityOperation::Fittings)
            ->create();
    }

    public function testHistoryOfOneOperationIsNotLimited(): void
    {
        $section = WorkshopSection::factory()->create();

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->operation(ProductivityOperation::Packaging)
            ->count(3)
            ->create();

        $this->assertSame(3, $section->averageProductivities()->count());
    }

    public function testActualRowIsFoundByItsOperation(): void
    {
        $section = WorkshopSection::factory()->create();

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->actual()
            ->create(["productivity" => 8000]);

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->actual()
            ->percent(ProductivityOperation::Fittings, 10)
            ->create();

        $this->assertSame(8000, WorkshopSectionAverageProductivity::getProductivityBySectionId($section->id));

        $fittings = WorkshopSectionAverageProductivity::actualFor($section->id, ProductivityOperation::Fittings);

        $this->assertSame(10, (int) $fittings->productivity);
        $this->assertSame(ProductivityMeasure::Percent, $fittings->measure);

        $this->assertNull(
            WorkshopSectionAverageProductivity::actualFor($section->id, ProductivityOperation::Packaging)
        );
    }
}
