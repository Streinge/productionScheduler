<?php

namespace Tests\Feature;

use App\Models\Seamstress;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressCapacity;
use App\Support\Seamstresses\TimesheetFiller;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Перевод швеи с даты на другой участок своего цеха — с Основного на Парадку
 * и обратно (решение пользователя 2026-10-03).
 */
class SeamstressTransferTest extends TestCase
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

    public function testTransferMovesTheDayAndAllFollowingDays(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create();

        $this->transfer($seamstress, '2026-10-10', $this->parade())->assertSessionHasNoErrors();

        $this->assertNull($this->sectionOn($seamstress, '2026-10-09'));
        $this->assertSame($this->parade()->id, $this->sectionOn($seamstress, '2026-10-10'));
        $this->assertSame($this->parade()->id, $this->sectionOn($seamstress, '2026-12-31'));
    }

    public function testTransferBackHomeClearsTheSection(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create();

        $this->transfer($seamstress, '2026-10-10', $this->parade());
        $this->transfer($seamstress, '2026-10-20', $this->main());

        $this->assertSame($this->parade()->id, $this->sectionOn($seamstress, '2026-10-19'));
        $this->assertNull($this->sectionOn($seamstress, '2026-10-20'), 'Пусто — на базовом участке');
    }

    public function testTransferOutsideTheWorkshopIsRefused(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create();

        $this->transfer($seamstress, '2026-10-10', $this->section('Цех ЧТЗ', 'Основной цех'))
            ->assertSessionHasErrors('transfer');

        $this->assertNull($this->sectionOn($seamstress, '2026-10-10'));
    }

    public function testTransferToThePastIsRefused(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create();

        $this->transfer($seamstress, '2026-09-30', $this->parade())->assertSessionHasErrors('date');
    }

    public function testNewDaysKeepTheLastSection(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create();
        $this->transfer($seamstress, '2026-10-10', $this->parade());

        $this->travel(10)->days();
        app(TimesheetFiller::class)->extend();

        $last = $seamstress->timesheetDays()->orderByDesc('work_date')->first();

        $this->assertGreaterThan('2027-01-01', $last->work_date);
        $this->assertSame($this->parade()->id, $last->workshop_section_id);
    }

    public function testCapacityFollowsTheTransfer(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create();
        $this->transfer($seamstress, '2026-10-12', $this->parade());

        $capacity = SeamstressCapacity::fromDatabase(CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(2000.0, $capacity->on($this->main()->id, CarbonImmutable::parse('2026-10-09')));
        $this->assertSame(0.0, $capacity->on($this->parade()->id, CarbonImmutable::parse('2026-10-09')));
        $this->assertSame(0.0, $capacity->on($this->main()->id, CarbonImmutable::parse('2026-10-12')));
        $this->assertSame(2000.0, $capacity->on($this->parade()->id, CarbonImmutable::parse('2026-10-12')));
        // Дальше табеля — там, куда поставили последней.
        $this->assertSame(2000.0, $capacity->on($this->parade()->id, CarbonImmutable::parse('2027-03-01')));
    }

    public function testTimesheetOfTheExtraShowsTheTransferredSeamstress(): void
    {
        $seamstress = Seamstress::factory()->for($this->main())->onWeekdays('42000')->create(['name' => 'Иванова Анна']);
        $this->transfer($seamstress, '2026-10-12', $this->parade());

        $this->get("/timesheet?section={$this->parade()->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->has('seamstresses', 1)
            ->where('seamstresses.0.name', 'Иванова Анна')
            ->where('seamstresses.0.days.2026-10-12', '2000.00')
            ->missing('seamstresses.0.days.2026-10-09')
            ->where('seamstresses.0.away.2026-10-09', $this->main()->short_name)
            ->has('transferSections', 4));

        $this->get("/timesheet?section={$this->main()->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('seamstresses.0.days.2026-10-09', '2000.00')
            ->where('seamstresses.0.away.2026-10-12', $this->parade()->short_name));
    }

    public function testListShowsOnlySeamstressesAndEmbroiderers(): void
    {
        Seamstress::factory()->create(['name' => 'Швея Анна', 'position' => 'Швея-мотористка']);
        Seamstress::factory()->create(['name' => 'Без должности', 'position' => null]);
        Seamstress::factory()->create(['name' => 'Вышивальщица Вера', 'position' => 'Вышивальщица']);
        Seamstress::factory()->create(['name' => 'Бухгалтер Ольга', 'position' => 'Бухгалтер']);

        $this->get('/seamstresses')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('seamstresses', 3)
            ->where('seamstresses', fn ($list) => ! collect($list)->contains('name', 'Бухгалтер Ольга')));
    }

    private function transfer(Seamstress $seamstress, string $date, WorkshopSection $section)
    {
        return $this->post('/timesheet/transfer', [
            'seamstressId' => $seamstress->id,
            'date' => $date,
            'sectionId' => $section->id
        ]);
    }

    private function sectionOn(Seamstress $seamstress, string $date): ?int
    {
        return $seamstress->timesheetDays()->where('work_date', $date)->value('workshop_section_id');
    }

    private function main(): WorkshopSection
    {
        return $this->section('Цех Ленинский', 'Основной цех');
    }

    private function parade(): WorkshopSection
    {
        return $this->section('Цех Ленинский', 'Участок пошива парадной формы');
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
