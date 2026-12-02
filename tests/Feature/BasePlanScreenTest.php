<?php

namespace Tests\Feature;

use App\Models\ProductionPlan;
use App\Models\User;
use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BasePlanScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Без собранных ассетов @vite в корневом шаблоне бросает исключение,
        // и ответ перестаёт быть ответом Inertia.
        $this->withoutVite();

        $this->seed(WorkshopSeeder::class);
        $this->actingAs(User::factory()->planner()->create());
    }

    public function testScreenShowsWorkingSectionsGroupedByWorkshop(): void
    {
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('BasePlan')
            ->has('workshops', 4)
            ->where('workshops.0.name', 'Цех Ленинский')
            ->has('workshops.0.sections', 5)
            ->where('workshops.0.sections.0.name', 'Пошив')
            ->where('workshops.0.sections.1.name', 'Медицина')
            ->where('workshops.0.sections.2.name', 'Вышивка')
            ->where('workshops.0.sections.3.name', 'Шапки')
            ->where('workshops.0.sections.4.name', 'Парадка')
            ->where('workshops.1.name', 'Цех ЧТЗ')
            ->has('workshops.1.sections', 1)
        );
    }

    public function testScreenKnowsTheSectionsOfEmbroideryAndLogos(): void
    {
        $departments = new DepartmentMap();

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('typedSections.embroidery', $departments->sectionOf(DepartmentMap::EMBROIDERY_TARGET)->id)
            ->where('typedSections.logo', $departments->sectionOf(DepartmentMap::LOGO_TARGET)->id)
        );
    }

    public function testDistributionIsNotARowOfTheDiagram(): void
    {
        $this->get('/basePlan')->assertInertia(function (AssertableInertia $page) {
            $names = collect($page->toArray()['props']['workshops'])->pluck('name')->all();

            $this->assertNotContains('Распределение', $names);
            $this->assertSame(
                ['Цех Ленинский', 'Цех ЧТЗ', 'Цех АМЗ', 'Цех Коркино'],
                $names
            );
        });
    }

    public function testOrdersOfTheCurrentPlanReachTheScreen(): void
    {
        $this->currentPlan(CarbonImmutable::today()->addDays(20));

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('orders', 1)
            ->where('orders.0.orderNumber', 'И0000000348')
            ->where('orders.0.item.name', 'Китель парадный «Кадет»')
        );
    }

    public function testUnallocatedOrdersGoToTheirOwnColumn(): void
    {
        $this->currentPlanWithDistribution();

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('orders', 1)
            ->where('orders.0.orderNumber', 'И0000000348')
            ->has('unallocated', 2)
            // Ближайший желаемый срок — сверху.
            ->where('unallocated.0.orderNumber', 'И0000000350')
            ->where('unallocated.1.orderNumber', 'И0000000349')
        );
    }

    public function testScreenOpensWithoutACurrentPlan(): void
    {
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('BasePlan')
            ->has('orders', 0)
        );
    }

    public function testTimelineStartsTwoWeeksBeforeToday(): void
    {
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('timeline.today', CarbonImmutable::today()->format('Y-m-d'))
            ->where('timeline.from', CarbonImmutable::today()->subDays(14)->format('Y-m-d'))
        );
    }

    public function testTimelineReachesBeyondTheLastOrderOfTheCurrentPlan(): void
    {
        $readyAt = CarbonImmutable::today()->addDays(60);

        $this->currentPlan($readyAt);

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('timeline.to', $readyAt->addDays(7)->format('Y-m-d'))
        );
    }

    public function testTimelineHasAMonthAheadWithoutAPlan(): void
    {
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('timeline.to', CarbonImmutable::today()->addDays(30)->format('Y-m-d'))
        );
    }

    public function testShortPlanDoesNotShrinkTheTimeline(): void
    {
        $this->currentPlan(CarbonImmutable::today()->addDays(3));

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('timeline.to', CarbonImmutable::today()->addDays(30)->format('Y-m-d'))
        );
    }

    public function testShiftHoursComeFromTheSetting(): void
    {
        config(['plan.shift' => ['from' => 6, 'to' => 22]]);

        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('timeline.shift.from', 6)
            ->where('timeline.shift.to', 22)
        );
    }

    /**
     * Границы смены правятся в .env, то есть руками, а на ширину окна смены
     * делится положение каждого столбика: перевёрнутые часы до фронта дойти не
     * должны.
     */
    public function testUpsideDownShiftHoursAreStraightened(): void
    {
        config(['plan.shift' => ['from' => 20, 'to' => 8]]);

        $this->get('/basePlan')->assertInertia(function (AssertableInertia $page) {
            $shift = $page->toArray()['props']['timeline']['shift'];

            $this->assertGreaterThan($shift['from'], $shift['to']);
        });
    }

    public function testTimelineCarriesTheServerClock(): void
    {
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('timeline.now', fn (string $now) => CarbonImmutable::parse($now)->isToday())
        );
    }

    public function testSectionRowCarriesBothNames(): void
    {
        $this->get('/basePlan')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('BasePlan')
            ->where('workshops.0.sections.0.fullName', 'Основной цех')
            ->has('workshops.0.sections.0.id')
        );
    }

    private function currentPlan(CarbonImmutable $readyAt): ProductionPlan
    {
        return $this->plan([
            $this->line('И0000000348', $this->workingSectionId(), $readyAt)
        ]);
    }

    private function currentPlanWithDistribution(): ProductionPlan
    {
        $today = CarbonImmutable::today();
        $distribution = $this->distributionSectionId();

        return $this->plan([
            $this->line('И0000000348', $this->workingSectionId(), $today->addDays(20)),
            $this->line('И0000000349', $distribution, $today->addDays(20), $today->addDays(30)),
            $this->line('И0000000350', $distribution, $today->addDays(20), $today->addDays(10))
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(
        string $number,
        int $sectionId,
        CarbonImmutable $readyAt,
        ?CarbonImmutable $desiredReadyAt = null
    ): array {
        return [
            'productionOrderId' => crc32($number),
            'orderNumber' => $number,
            'orderYear' => 2026,
            'workshopSectionId' => $sectionId,
            'desiredReadyAt' => $desiredReadyAt?->format('Y-m-d'),
            'readyAt' => $readyAt->toIso8601String(),
            'item' => ['name' => 'Китель парадный «Кадет»']
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function plan(array $lines): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Проверочный',
            'contents_plan' => collect($lines)
                ->keyBy(fn (array $line) => (string) $line['productionOrderId'])
                ->all()
        ]);

        $plan->user_id = User::factory()->create()->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
    }

    private function workingSectionId(): int
    {
        return (new DepartmentMap())->workingSections()->first()->id;
    }

    private function distributionSectionId(): int
    {
        return (new DepartmentMap())->distributionSection()->id;
    }
}
