<?php

namespace Tests\Feature;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeamstressLoaderTest extends TestCase
{
    use RefreshDatabase;

    public function testEveryEmployeeIsLoadedWithPosition(): void
    {
        $this->employees->add(str_repeat('a', 32), 'Иванова Анна', 'Швея');
        $this->employees->add(str_repeat('b', 32), 'Петров Пётр', 'Водитель');
        $this->employees->add(str_repeat('c', 32), 'Сидорова Ольга', null);

        $result = app(SeamstressLoader::class)->load();

        $this->assertSame(['created' => 3, 'updated' => 0], $result);
        $this->assertSame('Водитель', Seamstress::where('onec_ref', str_repeat('b', 32))->value('position'));
        $this->assertNull(Seamstress::where('onec_ref', str_repeat('c', 32))->value('position'));
    }

    public function testSecondLoadKeepsDistributionAndUpdatesOnlyChanged(): void
    {
        $section = WorkshopSection::factory()->create();
        $this->employees->add(str_repeat('a', 32), 'Иванова Анна');
        $this->employees->add(str_repeat('b', 32), 'Петрова Мария');
        app(SeamstressLoader::class)->load();

        $anna = Seamstress::where('onec_ref', str_repeat('a', 32))->first();
        $anna->fill([
            'workshop_section_id' => $section->id,
            'monthly_salary' => '42000',
            'schedule' => WorkshopSectionSchedule::Weekdays,
        ])->save();

        $this->employees->employees = [];
        $this->employees->add(str_repeat('a', 32), 'Иванова-Смирнова Анна');
        $this->employees->add(str_repeat('b', 32), 'Петрова Мария');

        $result = app(SeamstressLoader::class)->load();

        $this->assertSame(['created' => 0, 'updated' => 1], $result);
        $anna->refresh();
        $this->assertSame('Иванова-Смирнова Анна', $anna->name);
        $this->assertSame($section->id, $anna->workshop_section_id);
        $this->assertSame('42000.00', $anna->monthly_salary);
    }

    public function testEmployeeMissingInOneCStays(): void
    {
        $this->employees->add(str_repeat('a', 32), 'Иванова Анна');
        app(SeamstressLoader::class)->load();

        $this->employees->employees = [];
        app(SeamstressLoader::class)->load();

        $this->assertSame(1, Seamstress::count());
    }

    public function testCommandPrintsCounts(): void
    {
        $this->employees->add(str_repeat('a', 32), 'Иванова Анна');

        $this->artisan('seamstresses:load')
            ->expectsOutput('Новых: 1, обновлено: 0')
            ->assertSuccessful();
    }
}
