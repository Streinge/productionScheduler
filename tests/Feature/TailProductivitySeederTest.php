<?php

namespace Tests\Feature;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Planning\SectionProductivity;
use Database\Seeders\TailProductivitySeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TailProductivitySeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
    }

    public function testEverySewingSectionGetsTenPercentTail(): void
    {
        $this->seed(TailProductivitySeeder::class);

        $rows = WorkshopSectionAverageProductivity::query()->where('is_actual', true)->get();

        // Девять пошивных участков по две операции хвоста; пошив не проставляется.
        $this->assertCount(18, $rows);
        $this->assertTrue($rows->every(fn ($row) => $row->productivity === 10));
        $this->assertTrue($rows->every(fn ($row) => $row->measure === ProductivityMeasure::Percent));
        $this->assertFalse($rows->contains(fn ($row) => $row->operation === ProductivityOperation::Sewing));
    }

    public function testRerunKeepsValuesSetByHand(): void
    {
        $section = app(DepartmentMap::class)->sewingSections()->first();
        app(SectionProductivity::class)->set($section, ProductivityOperation::Fittings, 15);

        $this->seed(TailProductivitySeeder::class);
        $this->seed(TailProductivitySeeder::class);

        $this->assertSame(18, WorkshopSectionAverageProductivity::query()->count());
        $this->assertSame(
            15,
            WorkshopSectionAverageProductivity::actualFor($section->id, ProductivityOperation::Fittings)->productivity
        );
    }
}
