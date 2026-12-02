<?php

namespace Tests\Feature;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Models\WorkshopSection;
use Database\Seeders\DemoSeamstressSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoSeamstressSeederTest extends TestCase
{
    use RefreshDatabase;

    public function testSeamstressesAreCreatedNotDistributed(): void
    {
        $this->seed(DemoSeamstressSeeder::class);

        $this->assertSame(DemoSeamstressSeeder::COUNT + 1, Seamstress::count());
        $this->assertSame(0, Seamstress::whereNotNull('workshop_section_id')->count());
        $this->assertSame(DemoSeamstressSeeder::COUNT + 1, Seamstress::distinct()->count('name'));
    }

    public function testOneEmbroidererIsCreatedWithoutSection(): void
    {
        $this->seed(DemoSeamstressSeeder::class);

        $embroiderers = Seamstress::where('position', DemoSeamstressSeeder::EMBROIDERER_POSITION)->get();

        $this->assertCount(1, $embroiderers);
        $this->assertNull($embroiderers->first()->workshop_section_id);
    }

    public function testSecondRunAddsNothing(): void
    {
        $this->seed(DemoSeamstressSeeder::class);
        $this->seed(DemoSeamstressSeeder::class);

        $this->assertSame(DemoSeamstressSeeder::COUNT + 1, Seamstress::count());
    }

    public function testMedicineSectionWorksWeekdays(): void
    {
        $this->seed(WorkshopSeeder::class);

        $medicine = WorkshopSection::query()
            ->where('name', 'Участок пошива легкой униформы')
            ->whereHas('workshop', fn ($query) => $query->where('name', 'Цех Ленинский'))
            ->first();

        $this->assertSame(WorkshopSectionSchedule::Weekdays, $medicine->schedule);
    }
}
