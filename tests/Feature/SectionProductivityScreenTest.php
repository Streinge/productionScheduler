<?php

namespace Tests\Feature;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SectionProductivityScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    public function testScreenShowsWorkingSectionsWithTheirOperations(): void
    {
        $this->actingAs(User::factory()->planner()->create());

        $this->get('/sections/productivity')->assertInertia(function (AssertableInertia $page) {
            $page->component('SectionProductivity');

            $sections = collect($page->toArray()['props']['workshops'])->pluck('sections')->flatten(1);

            // Десять рабочих участков (логотипы выключены), 28 величин: пошив
            // у всех, хвост у девяти пошивных.
            $this->assertCount(10, $sections);
            $this->assertSame(28, $sections->sum(fn (array $section) => count($section['operations'])));
        });
    }

    public function testFinishingDaySettingIsSavedAndCanBeDisabledWithoutLosingPercentages(): void
    {
        $section = $this->section('Основной цех');
        $this->actingAs(User::factory()->planner()->create());
        $this->post('/sections/productivity', ['values' => [
            ['sectionId' => $section->id, 'operation' => 'packaging', 'value' => 15]
        ]])->assertSessionHasNoErrors();
        $this->post('/sections/productivity', [
            'values' => [['sectionId' => $section->id, 'operation' => 'packaging', 'value' => 99]],
            'finishing' => ['enabled' => true, 'days' => 0.5]
        ])->assertSessionHasNoErrors();
        $this->get('/sections/productivity')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('finishing.enabled', true)->where('finishing.days', 0.5));
        $this->assertSame(15, WorkshopSectionAverageProductivity::actualFor($section->id, ProductivityOperation::Packaging)->productivity);
        $this->post('/sections/productivity', ['values' => [], 'finishing' => ['enabled' => false, 'days' => 0.5]])
            ->assertSessionHasNoErrors();
        $this->assertFalse(app(\App\Support\Planning\FinishingOperationsSetting::class)->current()['enabled']);
        $this->assertSame(15, WorkshopSectionAverageProductivity::actualFor($section->id, ProductivityOperation::Packaging)->productivity);
    }

    public function testInvalidFinishingDaysDoNotChangeTheSetting(): void
    {
        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', ['values' => [], 'finishing' => ['enabled' => true, 'days' => -1]])
            ->assertSessionHasErrors('finishing.days');
        $this->assertFalse(app(\App\Support\Planning\FinishingOperationsSetting::class)->current()['enabled']);
    }

    public function testEmbroideryHasNoTailOperations(): void
    {
        $this->actingAs(User::factory()->planner()->create());

        $this->get('/sections/productivity')->assertInertia(function (AssertableInertia $page) {
            $operations = $this->operationsOf($page, 'Участок вышивки');

            $this->assertSame(['sewing'], $operations->pluck('code')->all());
            // У вышивки меряют стежки, а не рубли: стоимости пошива у неё нет.
            $this->assertSame('стежков за смену', $operations->first()['unit']);
        });
    }

    public function testSewingSectionAsksForFittingsAndPackagingInPercent(): void
    {
        $this->actingAs(User::factory()->planner()->create());

        $this->get('/sections/productivity')->assertInertia(function (AssertableInertia $page) {
            $operations = $this->operationsOf($page, 'Основной цех');

            $this->assertSame(['sewing', 'fittings', 'packaging'], $operations->pluck('code')->all());
            $this->assertSame(
                ProductivityMeasure::Percent->label(),
                $operations->firstWhere('code', 'fittings')['unit']
            );
        });
    }

    public function testMissingCountTellsWhyThePlanIsNotBuildable(): void
    {
        $this->actingAs(User::factory()->planner()->create());

        $this->get('/sections/productivity')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('missing', 28));

        $this->setValue($this->section('Основной цех'), ProductivityOperation::Sewing, 10000);

        $this->get('/sections/productivity')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('missing', 27));
    }

    public function testSavedValueBecomesTheActualOne(): void
    {
        $section = $this->section('Основной цех');

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $section->id, 'operation' => 'sewing', 'value' => 12000]
                ]
            ])
            ->assertRedirect();

        $actual = WorkshopSectionAverageProductivity::actualFor($section->id, ProductivityOperation::Sewing);

        $this->assertSame(12000, (int) $actual->productivity);
        $this->assertSame(ProductivityMeasure::Cost, $actual->measure);
        $this->assertSame(now()->format('Y-m-d'), $actual->updated_head_production_at->format('Y-m-d'));
    }

    /**
     * Новое значение не стирает прежнее: история значений — строки, и
     * действующая среди них ровно одна.
     */
    public function testPreviousValueStaysInHistoryButStopsBeingActual(): void
    {
        $section = $this->section('Основной цех');

        $this->setValue($section, ProductivityOperation::Sewing, 10000);

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $section->id, 'operation' => 'sewing', 'value' => 11000]
                ]
            ]);

        $rows = WorkshopSectionAverageProductivity::where('workshop_section_id', $section->id)
            ->where('operation', ProductivityOperation::Sewing)
            ->get();

        $this->assertCount(2, $rows);
        $this->assertSame(1, $rows->where('is_actual', true)->count());
        $this->assertSame(11000, (int) $rows->firstWhere('is_actual', true)->productivity);
    }

    /** Неизменившееся значение не плодит строку истории. */
    public function testUnchangedValueWritesNothing(): void
    {
        $section = $this->section('Основной цех');

        $this->setValue($section, ProductivityOperation::Sewing, 10000);

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $section->id, 'operation' => 'sewing', 'value' => 10000]
                ]
            ])
            ->assertSessionHas('status', 'Ничего не изменилось');

        $this->assertSame(1, WorkshopSectionAverageProductivity::count());
    }

    public function testZeroIsRejectedBecauseItIsDividedBy(): void
    {
        $section = $this->section('Основной цех');

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $section->id, 'operation' => 'sewing', 'value' => 0]
                ]
            ])
            ->assertSessionHasErrors('values');

        $this->assertSame(0, WorkshopSectionAverageProductivity::count());
    }

    /** Ноль у пошива доп. участка — «участок закрыт» (решение пользователя 2026-10-03). */
    public function testZeroIsAcceptedForTheSewingOfAnExtraSection(): void
    {
        $parade = $this->section('Участок пошива парадной формы');

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $parade->id, 'operation' => 'sewing', 'value' => 0]
                ]
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, WorkshopSectionAverageProductivity::actualFor($parade->id, ProductivityOperation::Sewing)->productivity);
    }

    public function testZeroIsRejectedForTheTailOfAnExtraSection(): void
    {
        $parade = $this->section('Участок пошива парадной формы');

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $parade->id, 'operation' => 'fittings', 'value' => 0]
                ]
            ])
            ->assertSessionHasErrors('values');

        $this->assertSame(0, WorkshopSectionAverageProductivity::count());
    }

    /**
     * Хвоста у вышивки нет: заказ там заканчивается своей операцией. Запрос с
     * такой парой — не ввод человека, а подделка, и писать её нельзя.
     */
    public function testTailOfASectionWithoutOneIsRefused(): void
    {
        $section = $this->section('Участок вышивки');

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $section->id, 'operation' => 'packaging', 'value' => 10]
                ]
            ])
            ->assertSessionHasErrors('values');

        $this->assertSame(0, WorkshopSectionAverageProductivity::count());
    }

    public function testSectionOutsideThePlanIsRefused(): void
    {
        $outside = WorkshopSection::query()
            ->whereNotIn('id', (new DepartmentMap())->workingSections()->pluck('id'))
            ->firstOrFail();

        $this->actingAs(User::factory()->planner()->create())
            ->post('/sections/productivity', [
                'values' => [
                    ['sectionId' => $outside->id, 'operation' => 'sewing', 'value' => 100]
                ]
            ])
            ->assertSessionHasErrors('values');

        $this->assertSame(0, WorkshopSectionAverageProductivity::count());
    }

    public function testManagerNeitherSeesNorSaves(): void
    {
        $section = $this->section('Основной цех');

        $this->actingAs(User::factory()->manager()->create());

        $this->get('/sections/productivity')->assertForbidden();

        $this->post('/sections/productivity', [
            'values' => [
                ['sectionId' => $section->id, 'operation' => 'sewing', 'value' => 100]
            ]
        ])->assertForbidden();

        $this->assertSame(0, WorkshopSectionAverageProductivity::count());
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function operationsOf(AssertableInertia $page, string $sectionName): Collection
    {
        $section = collect($page->toArray()['props']['workshops'])
            ->pluck('sections')
            ->flatten(1)
            ->firstWhere('name', $sectionName);

        $this->assertNotNull($section, "Участок «{$sectionName}» не попал на экран");

        return collect($section['operations']);
    }

    private function section(string $name): WorkshopSection
    {
        return (new DepartmentMap())->workingSections()->firstWhere('name', $name);
    }

    private function setValue(WorkshopSection $section, ProductivityOperation $operation, int $value): void
    {
        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->actual()
            ->operation($operation)
            ->create(['productivity' => $value]);
    }
}
