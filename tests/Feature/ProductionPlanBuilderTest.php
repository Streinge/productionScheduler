<?php

namespace Tests\Feature;

use App\Enums\ProductivityMode;
use App\Enums\SewingCostSource;
use App\Enums\ProductivityOperation;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\Seamstress;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Exceptions\MissingProductivityException;
use App\Support\Exceptions\PendingManualReviewException;
use App\Support\Exceptions\SectionOutOfShiftsException;
use App\Models\User;
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\Planning\ProductivityAdjustments;
use App\Support\Planning\ProductivityModeSetting;
use App\Support\Seamstresses\TimesheetFiller;
use App\Enums\ManualReviewReason;
use App\Enums\WorkshopSectionSchedule;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionPlanBuilderTest extends TestCase
{
    use RefreshDatabase;

    /** Одна смена «съедает» ровно 10 000 рублей заказа. */
    private const PRODUCTIVITY = 10000;

    /** Понедельник: чтобы укладка не упиралась в выходные. */
    private const MONDAY = '2026-09-21 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->travelTo(CarbonImmutable::parse(self::MONDAY));
    }

    public function testQueueFollowsOrderCreationDate(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');

        $later = $this->order($section, now()->subDay());
        $earlier = $this->order($section, now()->subDays(5));

        $contents = $this->build();

        $this->assertSame(1, $contents[(string) $earlier->id]['position']);
        $this->assertSame(2, $contents[(string) $later->id]['position']);
        // Первый кончился в 20:00 — второй начинается с 08:00 следующего дня
        // (решение пользователя 2026-10-02: работаем только 08–20).
        $this->assertSame($this->shiftEnd()->toIso8601String(), $contents[(string) $earlier->id]['sewingEndAt']);
        $this->assertSame(
            $this->queueStart()->addDay()->toIso8601String(),
            $contents[(string) $later->id]['sewingStartAt']
        );
    }

    public function testOverdueFirstOrderExtendsToTodayAndFollowingOrdersStartTomorrow(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех ЧТЗ', 'Основной цех');
        $first = $this->order($section, now()->subDays(5));
        $second = $this->order($section, now()->subDays(4));
        $saved = $this->build();
        $plan = new ProductionPlan(['plan_title' => 'Старый план', 'contents_plan' => $saved]);
        $plan->user_id = User::factory()->create()->id;
        $plan->is_current = true;
        $plan->save();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 12:00:00'));

        $actual = $this->build();
        $this->assertSame($saved[$first->id]['sewingStartAt'], $actual[$first->id]['sewingStartAt']);
        $this->assertSame('2026-11-17T20:00:00+05:00', $actual[$first->id]['sewingEndAt']);
        $this->assertSame('2026-11-18T08:00:00+05:00', $actual[$second->id]['sewingStartAt']);
        $this->assertSame('2026-11-18T20:00:00+05:00', $actual[$second->id]['sewingEndAt']);
        $this->assertSame('2026-11-18T10:24:00+05:00', $actual[$first->id]['readyAt']);
    }

    public function testUnapprovedOrdersAreExcludedEvenWhenPassedDirectlyToBuilder(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');
        $approved = $this->order($section, now());
        $unapproved = $this->order($section, now()->subDay());
        $unapproved->update(['approved_by_sales_head' => false]);

        $contents = $this->build();
        $this->assertArrayHasKey((string) $approved->id, $contents);
        $this->assertArrayNotHasKey((string) $unapproved->id, $contents);
    }

    public function testFinishingDaySkipsWeekendInLeninAndDoesNotRequirePercentages(): void
    {
        $this->setProductivity();
        $this->travelTo(CarbonImmutable::parse('2026-09-25 08:00:00'));
        app(\App\Support\Planning\FinishingOperationsSetting::class)->set(true, 1, User::factory()->create());
        WorkshopSectionAverageProductivity::where('operation', '!=', 'sewing')->delete();
        $section = $this->section('Цех Ленинский', 'Основной цех');
        $first = $this->order($section, now()->subDays(2));
        $second = $this->order($section, now()->subDay());

        $contents = $this->build();

        $this->assertSame('2026-09-26T20:00:00+05:00', $contents[(string) $first->id]['sewingEndAt']);
        $this->assertSame('2026-09-28T17:00:00+05:00', $contents[(string) $first->id]['readyAt']);
        $this->assertSame(1.0, $contents[(string) $first->id]['finishingDays']);
        $this->assertSame('2026-09-27T08:00:00+05:00', $contents[(string) $second->id]['sewingStartAt']);
    }

    public function testFinishingOperationsAllowFractionsOfNineHourDay(): void
    {
        $this->setProductivity();
        app(\App\Support\Planning\FinishingOperationsSetting::class)->set(true, 0.5, User::factory()->create());
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), now()->subDay());

        $line = $this->build()[(string) $order->id];

        $this->assertSame('2026-09-23T12:30:00+05:00', $line['readyAt']);
    }

    public function testFinishingDaysDoNotAddATailToEmbroidery(): void
    {
        $this->setProductivity();
        app(\App\Support\Planning\FinishingOperationsSetting::class)->set(true, 1, User::factory()->create());
        $order = $this->order($this->section(...DepartmentMap::EMBROIDERY_TARGET), now()->subDay());
        $line = $this->build()[(string) $order->id];
        $this->assertSame($line['sewingEndAt'], $line['readyAt']);
        $this->assertArrayNotHasKey('finishingDays', $line);
    }

    public function testAmzFlowTakesAmzPrice(): void
    {
        $this->setProductivity();
        $order = $this->order($this->section('Цех АМЗ', 'Поток пошива спецодежды'), now()->subDay());
        $order->items->first()->product->recordAmzSewingCost(1500.0, SewingCostSource::File);

        $this->assertSame(1500.0, $this->build()[(string) $order->id]['item']['sewingCost']);
    }

    public function testAmzFlowWithoutAmzPriceTakesCommonPrice(): void
    {
        $this->setProductivity();
        $order = $this->order($this->section('Цех АМЗ', 'Поток пошива спецодежды'), now()->subDay());

        $this->assertSame(1000.0, $this->build()[(string) $order->id]['item']['sewingCost']);
    }

    public function testOtherSectionsIgnoreAmzPrice(): void
    {
        $this->setProductivity();
        $order = $this->order($this->section('Цех АМЗ', 'Участок пошива трикотажных изделий'), now()->subDay());
        $order->items->first()->product->recordAmzSewingCost(1500.0, SewingCostSource::File);

        $this->assertSame(1000.0, $this->build()[(string) $order->id]['item']['sewingCost']);
    }

    public function testSewingTakesOneShiftPerProductivity(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');

        $order = $this->order($section, now()->subDay(), [
            ['cost' => 1000.0, 'quantity' => 10]
        ]);

        $line = $this->build()[(string) $order->id];

        $this->assertSame($this->queueStart()->toIso8601String(), $line['sewingStartAt']);
        $this->assertSame($this->shiftEnd()->toIso8601String(), $line['sewingEndAt']);
    }

    /**
     * Решение пользователя 2026-09-27: очередь — с начала следующего рабочего
     * дня участка, сегодняшний не считается. Пятидневка через выходной
     * начинает с 00:00 понедельника, а не в то же время суток.
     */
    /**
     * Решение пользователя 2026-09-27: со следующего дня очередь начинается
     * только при первом запуске. Дальше — там же, где начинался первый заказ
     * участка в действующем плане; пустой участок — со следующего рабочего дня.
     */
    public function testQueueKeepsItsStartFromTheCurrentPlan(): void
    {
        $this->setProductivity();
        $daily = $this->section('Цех Ленинский', 'Основной цех');
        $empty = $this->section('Цех ЧТЗ', 'Основной цех');

        $first = $this->order($daily, now()->subDay());

        // Не через фабрику: она заводит свои заказы, и они встали бы в очередь.
        $plan = new ProductionPlan(['contents_plan' => $this->build()]);
        $plan->is_current = true;
        $plan->user_id = User::factory()->create()->id;
        $plan->save();
        $firstStart = $this->queueStart()->toIso8601String();

        // Через три дня план пересобирают, в пустой участок кладут первый заказ.
        $this->travel(3)->days();
        $second = $this->order($empty, now()->subDay());

        $contents = $this->build();

        $this->assertSame($firstStart, $contents[(string) $first->id]['sewingStartAt']);
        $this->assertSame($this->queueStart()->toIso8601String(), $contents[(string) $second->id]['sewingStartAt']);
    }

    public function testQueueStartsAtTheBeginningOfTheNextWorkingDay(): void
    {
        $this->setProductivity();
        $this->travelTo(CarbonImmutable::parse('2026-09-26 16:00:00'));

        $daily = $this->order($this->section('Цех Ленинский', 'Основной цех'), now()->subDay());
        $weekdays = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), now()->subDay());

        $contents = $this->build();

        $this->assertSame('2026-09-27T08:00:00+05:00', $contents[(string) $daily->id]['sewingStartAt']);
        $this->assertSame('2026-09-28T08:00:00+05:00', $contents[(string) $weekdays->id]['sewingStartAt']);
    }

    public function testTailIsPercentOfSewingTime(): void
    {
        $this->setProductivity(fittings: 10, packaging: 10);
        $section = $this->section('Цех Ленинский', 'Основной цех');

        $order = $this->order($section, now()->subDay(), [
            ['cost' => 1000.0, 'quantity' => 10]
        ]);

        $line = $this->build()[(string) $order->id];

        // Смена — 720 минут (08–20), хвост 20% от неё — 144 рабочие минуты.
        // Пошив кончился в 20:00, ночью хвост не идёт: готовность в 10:24.
        $this->assertSame($this->queueStart()->addDay()->addMinutes(144)->toIso8601String(), $line['readyAt']);
    }

    public function testEmbroideryOrderHasNoTail(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Участок вышивки');

        $order = $this->order($section, now()->subDay());

        $line = $this->build()[(string) $order->id];

        $this->assertSame($line['sewingEndAt'], $line['readyAt']);
    }

    public function testDistributionOrdersUseAverageOfSewingSections(): void
    {
        $this->setProductivity();

        // Один пошивной участок вдвое производительнее: средняя по девяти —
        // (8 × 10 000 + 20 000) / 9 = 11 111.
        $this->storeProductivity(
            $this->section('Цех Коркино', 'Участок пошива трикотажных изделий'),
            ProductivityOperation::Sewing,
            self::PRODUCTIVITY * 2
        );

        $order = $this->order($this->distributionSection(), now()->subDay(), [
            ['cost' => 11111.0, 'quantity' => 1]
        ]);

        $line = $this->build()[(string) $order->id];

        $this->assertSame(1, $line['position']);
        $this->assertSame($this->shiftEnd()->toIso8601String(), $line['sewingEndAt']);
    }

    public function testDirectorAdjustmentChangesSewingAndTail(): void
    {
        $this->setProductivity(fittings: 10, packaging: 10);
        $section = $this->section('Цех Ленинский', 'Основной цех');

        // +25 %: смена «съедает» 12 500 рублей, заказ на 10 000 — 0,8 смены.
        app(ProductivityAdjustments::class)->set($section, 25, User::factory()->create());

        $order = $this->order($section, now()->subDay(), [
            ['cost' => 1000.0, 'quantity' => 10]
        ]);

        $line = $this->build()[(string) $order->id];

        $this->assertSame($this->queueStart()->addMinutes(576)->toIso8601String(), $line['sewingEndAt']);

        // Хвост — по 10 % на фурнитуру и упаковку от ускоренного пошива.
        $this->assertSame(
            116,
            (int) CarbonImmutable::parse($line['sewingEndAt'])->diffInMinutes(CarbonImmutable::parse($line['readyAt']))
        );
    }

    public function testDistributionAverageIncludesAdjustments(): void
    {
        $this->setProductivity();

        // Один пошивной участок +50 %: средняя по девяти — (8 × 10 000 + 15 000) / 9 = 10 556.
        app(ProductivityAdjustments::class)->set(
            $this->section('Цех Коркино', 'Участок пошива трикотажных изделий'),
            50,
            User::factory()->create()
        );

        $order = $this->order($this->distributionSection(), now()->subDay(), [
            ['cost' => 10556.0, 'quantity' => 1]
        ]);

        $line = $this->build()[(string) $order->id];

        $this->assertSame($this->shiftEnd()->toIso8601String(), $line['sewingEndAt']);
    }

    public function testBuildStopsWhileOrdersWaitForManualReview(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех ЧТЗ', 'Основной цех');

        $order = $this->order($section, now()->subDay());
        $order->manualReviews()->create([
            'reason' => ManualReviewReason::MissingPrice,
            'details' => 'Не найдена стоимость пошива'
        ]);

        $this->expectException(PendingManualReviewException::class);
        $this->expectExceptionMessage("{$order->order_number}/{$order->order_year}");

        $this->build();
    }

    public function testBuildStopsWhenSewingProductivityIsMissing(): void
    {
        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), now()->subDay());

        $this->expectException(MissingProductivityException::class);
        $this->expectExceptionMessage('Цех Ленинский, Основной цех — пошив');

        $this->build();
    }

    public function testBuildStopsWhenTailProductivityIsMissing(): void
    {
        $this->setProductivity();

        $this->section('Цех АМЗ', 'Поток пошива спецодежды')
            ->averageProductivities()
            ->where('operation', ProductivityOperation::Packaging)
            ->delete();

        $this->expectException(MissingProductivityException::class);
        $this->expectExceptionMessage('Цех АМЗ, Поток пошива спецодежды — упаковка');

        $this->build();
    }

    public function testItemSummaryAveragesPricePerUnit(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');

        $order = $this->order($section, now()->subDay(), [
            ['cost' => 630.0, 'quantity' => 12, 'name' => 'Китель парадный «Кадет» р.44/164'],
            ['cost' => 660.0, 'quantity' => 5, 'name' => 'Китель парадный «Кадет» р.50/170']
        ]);

        $item = $this->build()[(string) $order->id]['item'];

        $this->assertSame('КУР319', $item['sku']);
        $this->assertSame('Китель парадный «Кадет»', $item['name']);
        $this->assertSame('темно-синий/красный', $item['characteristic']);
        $this->assertSame(17, $item['quantity']);
        // (630 × 12 + 660 × 5) / 17
        $this->assertSame(638.82, $item['sewingCost']);
    }

    /**
     * Разные цвета одного артикула — общей характеристики нет, она пустая
     * (решение 2026-10-05).
     */
    public function testDifferentColoursLeaveCharacteristicEmpty(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');

        $order = $this->order($section, now()->subDay(), [
            ['cost' => 630.0, 'quantity' => 2, 'characteristic' => 'р.44/164, синий'],
            ['cost' => 630.0, 'quantity' => 3, 'characteristic' => 'р.46/170, красный']
        ]);

        $item = $this->build()[(string) $order->id]['item'];

        $this->assertSame('', $item['characteristic']);
        $this->assertSame(5, $item['quantity']);
    }

    public function testSizesOfOneColourKeepTheColour(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');

        $order = $this->order($section, now()->subDay(), [
            ['cost' => 630.0, 'quantity' => 2, 'characteristic' => 'р.44/164, синий'],
            ['cost' => 630.0, 'quantity' => 3, 'characteristic' => 'р.46/170, синий']
        ]);

        $this->assertSame('синий', $this->build()[(string) $order->id]['item']['characteristic']);
    }

    public function testLineCarriesOrderFields(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех ЧТЗ', 'Основной цех');

        $order = $this->order($section, now()->subDay());

        $line = $this->build()[(string) $order->id];

        $this->assertSame($order->id, $line['productionOrderId']);
        $this->assertSame($order->order_number, $line['orderNumber']);
        $this->assertSame($order->order_year, $line['orderYear']);
        $this->assertSame($order->counterparty, $line['counterparty']);
        $this->assertSame($order->manager->name, $line['managerName']);
        $this->assertSame($order->desired_ready_at->format('Y-m-d'), $line['desiredReadyAt']);
        $this->assertSame($section->id, $line['workshopSectionId']);
        $this->assertSame('Основной цех', $line['workshopSectionName']);
    }

    public function testAverageModeIgnoresTimesheet(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Основной цех');
        Seamstress::factory()->for($section)->onWeekdays('21')->create();

        $order = $this->order($section, now()->subDay());

        $this->assertSame($this->shiftEnd()->toIso8601String(), $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeEatsCostByTimesheetDays(): void
    {
        $this->setProductivity(fittings: 10, packaging: 10);
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Основной цех');
        Seamstress::factory()->for($section)->onWeekdays('42000')->create();

        $order = $this->order($section, now()->subDay());

        $line = $this->build()[(string) $order->id];

        // Пять смен 08–20: вт–пт и понедельник; хвост — 20% от пяти смен,
        // то есть ещё одна смена во вторник.
        $this->assertSame('2026-09-22T08:00:00+05:00', $line['sewingStartAt']);
        $this->assertSame('2026-09-28T20:00:00+05:00', $line['sewingEndAt']);
        $this->assertSame('2026-09-29T20:00:00+05:00', $line['readyAt']);
    }

    public function testPositiveAverageDoesNotOverrideSeamstressCapacity(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        Seamstress::factory()->for($section)->onWeekdays('42000')->create();
        $order = $this->order($section, now()->subDay());
        $settings = app(\App\Support\Planning\SectionProductivity::class);
        $settings->set($section, ProductivityOperation::Sewing, 8000);
        $before = $this->build()[(string) $order->id];
        $settings->set($section, ProductivityOperation::Sewing, 3000);
        $after = $this->build()[(string) $order->id];
        $this->assertSame($before['sewingEndAt'], $after['sewingEndAt']);
        $this->assertSame($before['readyAt'], $after['readyAt']);
    }

    public function testAverageModeRecalculatesDatesAfterProductivityChange(): void
    {
        $this->setProductivity();
        $section = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $order = $this->order($section, now()->subDay());
        $settings = app(\App\Support\Planning\SectionProductivity::class);
        $settings->set($section, ProductivityOperation::Sewing, 8000);
        $before = $this->build()[(string) $order->id];
        $settings->set($section, ProductivityOperation::Sewing, 3000);
        $after = $this->build()[(string) $order->id];
        $this->assertGreaterThan($before['sewingEndAt'], $after['sewingEndAt']);
        $this->assertGreaterThan($before['readyAt'], $after['readyAt']);
    }

    public function testSeamstressModeSkipsDayWithZero(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Основной цех');
        $seamstress = Seamstress::factory()->for($section)->onWeekdays('42000')->create();
        $seamstress->timesheetDays()->forceCreate([
            'seamstress_id' => $seamstress->id,
            'work_date' => '2026-09-23',
            'amount' => 0
        ]);

        $order = $this->order($section, now()->subDay());

        $this->assertSame('2026-09-29T20:00:00+05:00', $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeAppliesDirectorAdjustment(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Основной цех');
        Seamstress::factory()->for($section)->onWeekdays('42000')->create();
        app(ProductivityAdjustments::class)->set($section, 25, User::factory()->create());

        $order = $this->order($section, now()->subDay());

        $this->assertSame('2026-09-25T20:00:00+05:00', $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeKeepsAverageForSectionWithoutSeamstresses(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        Seamstress::factory()->for($this->section('Цех Ленинский', 'Основной цех'))->onWeekdays('42000')->create();

        $order = $this->order($this->section('Цех ЧТЗ', 'Основной цех'), now()->subDay());

        $this->assertSame($this->shiftEnd()->toIso8601String(), $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeKeepsAverageForDistribution(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        Seamstress::factory()->for($this->section('Цех Ленинский', 'Основной цех'))->onWeekdays('42000')->create();

        $order = $this->order($this->distributionSection(), now()->subDay());

        $this->assertSame($this->shiftEnd()->toIso8601String(), $this->build()[(string) $order->id]['sewingEndAt']);
    }

    /**
     * Вышивальщица на 2/2 с 23.09: работает 23, 24, 27, 28 сентября. Заказ на
     * три средние смены: 23, 24, выходные 25–26, 27 — готов 27.09 в 20:00.
     * Начало — первая смена вышивальщицы, 23.09 в 08:00.
     */
    public function testSeamstressModeEmbroideryWorksOnEmbroidererShifts(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Участок вышивки');
        Seamstress::factory()->for($section)->state([
            'schedule' => WorkshopSectionSchedule::TwoByTwo,
            'schedule_anchor_date' => '2026-09-23'
        ])->create();

        $order = $this->order($section, now()->subDay(), [['cost' => 3000.0, 'quantity' => 10]]);

        $line = $this->build()[(string) $order->id];

        $this->assertSame('2026-09-23T08:00:00+05:00', $line['sewingStartAt']);
        $this->assertSame('2026-09-27T20:00:00+05:00', $line['sewingEndAt']);
    }

    public function testSeamstressModeEmbroideryIsOneAverageWhateverEmbroiderersWork(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Участок вышивки');
        Seamstress::factory()->count(2)->for($section)->state([
            'schedule' => WorkshopSectionSchedule::Weekdays
        ])->create();

        $order = $this->order($section, now()->subDay(), [['cost' => 2000.0, 'quantity' => 10]]);

        $this->assertSame('2026-09-23T20:00:00+05:00', $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeEmbroideryAppliesDirectorAdjustment(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Участок вышивки');
        Seamstress::factory()->for($section)->state([
            'schedule' => WorkshopSectionSchedule::Weekdays
        ])->create();
        app(ProductivityAdjustments::class)->set($section, 50, User::factory()->create());

        $order = $this->order($section, now()->subDay(), [['cost' => 3000.0, 'quantity' => 10]]);

        $this->assertSame('2026-09-23T20:00:00+05:00', $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeEmbroideryWithoutEmbroidererKeepsAverage(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $section = $this->section('Цех Ленинский', 'Участок вышивки');

        $order = $this->order($section, now()->subDay(), [['cost' => 3000.0, 'quantity' => 10]]);

        $this->assertSame('2026-09-24T20:00:00+05:00', $this->build()[(string) $order->id]['sewingEndAt']);
    }

    /**
     * Ноль у пошива доп. участка — участок закрыт: его заказы встают в конец
     * очереди основного участка цеха (решение пользователя 2026-10-03).
     */
    public function testZeroAverageMovesExtraOrdersToTheEndOfTheMainQueue(): void
    {
        $this->setProductivity();
        $main = $this->section('Цех Ленинский', 'Основной цех');
        $parade = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $this->storeProductivity($parade, ProductivityOperation::Sewing, 0);

        $mainOrder = $this->order($main, now()->subDay());
        $paradeOrder = $this->order($parade, now()->subDays(5));

        $contents = $this->build();

        $this->assertSame($main->id, $contents[(string) $paradeOrder->id]['workshopSectionId']);
        $this->assertSame(1, $contents[(string) $mainOrder->id]['position']);
        $this->assertSame(2, $contents[(string) $paradeOrder->id]['position'], 'В конец, хоть и создан раньше');
        $this->assertSame($parade->id, $paradeOrder->fresh()->workshop_section_id, 'Сборка сама в базу не пишет');
    }

    public function testZeroExtraIsLeftOutOfTheDistributionAverage(): void
    {
        $this->setProductivity();
        $this->storeProductivity($this->section('Цех Ленинский', 'Участок пошива парадной формы'), ProductivityOperation::Sewing, 0);

        $order = $this->order($this->distributionSection(), now()->subDay());

        $this->assertSame($this->shiftEnd()->toIso8601String(), $this->build()[(string) $order->id]['sewingEndAt']);
    }

    public function testSeamstressModeMovesOrdersOfAnExtraWithoutShifts(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $main = $this->section('Цех Ленинский', 'Основной цех');
        Seamstress::factory()->for($main)->onWeekdays('42000')->create();

        $order = $this->order($this->section('Цех Ленинский', 'Участок пошива парадной формы'), now()->subDay());

        $this->assertSame($main->id, $this->build()[(string) $order->id]['workshopSectionId']);
    }

    public function testZeroAverageClosesExtraEvenWhenItsTimesheetHasWorkers(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $main = $this->section('Цех Ленинский', 'Основной цех');
        $parade = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $workers = collect([
            Seamstress::factory()->for($main)->onWeekdays('42000')->create(),
            Seamstress::factory()->for($parade)->onWeekdays('42000')->create()
        ]);
        $filler = app(TimesheetFiller::class);
        $filler->fillUntil($filler->horizon(), $workers->map(fn ($worker) => $worker->load('workshopSection.workshop')));
        app(\App\Support\Planning\SectionProductivity::class)->set($parade, ProductivityOperation::Sewing, 0);
        $order = $this->order($parade, now()->subDay());

        $this->assertSame($main->id, $this->build()[(string) $order->id]['workshopSectionId']);
    }

    /**
     * Швея с Основного переведена на Парадку с 22.09: Парадка шьёт её
     * сменами — пять смен по 2000 ₽ на заказ в 10 000 ₽, как без перевода на
     * своём участке.
     */
    public function testSeamstressTransferredToAnExtraSewsItsOrders(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $main = $this->section('Цех Ленинский', 'Основной цех');
        $parade = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $seamstress = Seamstress::factory()->for($main)->onWeekdays('42000')->create();

        $filler = app(TimesheetFiller::class);
        $filler->fillUntil($filler->horizon(), collect([$seamstress->load('workshopSection.workshop')]));
        $seamstress->timesheetDays()->where('work_date', '>=', '2026-09-22')->update(['workshop_section_id' => $parade->id]);

        $order = $this->order($parade, now()->subDay());

        $line = $this->build()[(string) $order->id];

        $this->assertSame($parade->id, $line['workshopSectionId']);
        $this->assertSame('2026-09-28T20:00:00+05:00', $line['sewingEndAt']);
    }

    /**
     * Швея на Парадке только 22–23.09 (две смены по 2000 ₽), дальше снова на
     * Основном: первый заказ Парадки на 4000 ₽ успевает, второй — нет и
     * уходит в конец очереди Основного (решение пользователя 2026-10-03).
     */
    public function testOrderNotFittingTheExtraShiftsGoesToTheEndOfTheMainQueue(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $main = $this->section('Цех Ленинский', 'Основной цех');
        $parade = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $seamstress = Seamstress::factory()->for($main)->onWeekdays('42000')->create();

        $filler = app(TimesheetFiller::class);
        $filler->fillUntil($filler->horizon(), collect([$seamstress->load('workshopSection.workshop')]));
        $seamstress->timesheetDays()->whereIn('work_date', ['2026-09-22', '2026-09-23'])->update(['workshop_section_id' => $parade->id]);

        $mainOrder = $this->order($main, now()->subDays(9));
        $fits = $this->order($parade, now()->subDays(5), [['cost' => 400.0, 'quantity' => 10, 'sku' => 'КУР321']]);
        $late = $this->order($parade, now()->subDays(3), [['cost' => 400.0, 'quantity' => 10, 'sku' => 'КУР320']]);

        $contents = $this->build();

        $this->assertSame($parade->id, $contents[(string) $fits->id]['workshopSectionId']);
        $this->assertSame('2026-09-23T20:00:00+05:00', $contents[(string) $fits->id]['sewingEndAt']);
        $this->assertSame($main->id, $contents[(string) $late->id]['workshopSectionId']);
        $this->assertSame(2, $contents[(string) $late->id]['position']);
        $this->assertSame(1, $contents[(string) $mainOrder->id]['position']);
    }

    public function testMainSectionOutOfShiftsStopsTheBuildWithAnExplanation(): void
    {
        $this->setProductivity();
        $this->seamstressMode();
        $main = $this->section('Цех Ленинский', 'Основной цех');
        $parade = $this->section('Цех Ленинский', 'Участок пошива парадной формы');
        $seamstress = Seamstress::factory()->for($main)->onWeekdays('42000')->create();

        $filler = app(TimesheetFiller::class);
        $filler->fillUntil($filler->horizon(), collect([$seamstress->load('workshopSection.workshop')]));
        $seamstress->timesheetDays()->update(['workshop_section_id' => $parade->id]);

        $this->order($main, now()->subDay());

        $this->expectException(SectionOutOfShiftsException::class);
        $this->expectExceptionMessage('Цех Ленинский, Основной цех');

        $this->build();
    }

    private function seamstressMode(): void
    {
        app(ProductivityModeSetting::class)->set(ProductivityMode::Seamstresses, User::factory()->create());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    /** Начало очереди: 00:00 следующего дня (понедельник в тестах — рабочий). */
    /** Начало очереди: 08:00 завтрашнего дня (смена 08–20). */
    private function queueStart(): CarbonImmutable
    {
        return now()->toImmutable()->startOfDay()->addDay()->setTime(8, 0);
    }

    /** Конец первой смены очереди: одна смена работы. */
    private function shiftEnd(): CarbonImmutable
    {
        return $this->queueStart()->setTime(20, 0);
    }

    private function build(): array
    {
        return app(ProductionPlanBuilder::class)->build(ProductionOrder::all());
    }

    /**
     * Проставляет производительность всем рабочим участкам: без неё сборка
     * не начинается вовсе.
     */
    private function setProductivity(int $sewing = self::PRODUCTIVITY, int $fittings = 10, int $packaging = 10): void
    {
        $departments = new DepartmentMap();
        $sewingSections = $departments->sewingSections()->keyBy('id');

        foreach ($departments->workingSections() as $section) {
            $this->storeProductivity($section, ProductivityOperation::Sewing, $sewing);

            if (! $sewingSections->has($section->id)) {
                continue;
            }

            $this->storeProductivity($section, ProductivityOperation::Fittings, $fittings);
            $this->storeProductivity($section, ProductivityOperation::Packaging, $packaging);
        }
    }

    private function storeProductivity(WorkshopSection $section, ProductivityOperation $operation, int $value): void
    {
        $section->averageProductivities()
            ->where('operation', $operation)
            ->where('is_actual', true)
            ->update(['is_actual' => false]);

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->actual()
            ->operation($operation)
            ->create(['productivity' => $value]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function order(WorkshopSection $section, DateTimeInterface $createdAt, array $items = []): ProductionOrder
    {
        $order = ProductionOrder::factory()
            ->for($section)
            ->create(['approved_by_manager_at' => $createdAt]);

        $items = $items === [] ? [['cost' => 1000.0, 'quantity' => 10]] : $items;

        foreach ($items as $item) {
            ProductionOrderItem::factory()->create([
                'production_order_id' => $order->id,
                'product_id' => $this->product($item)->id,
                'quantity' => $item['quantity']
            ]);
        }

        return $order->refresh();
    }

    /**
     * Изделие с действующей ценой.
     *
     * Ищет прежде, чем создавать: в одном тесте изделие встречается в
     * нескольких заказах, а пара «название + артикул» уникальна, как и
     * действующая цена изделия.
     *
     * @param  array<string, mixed>  $item
     */
    private function product(array $item): Product
    {
        $name = $item['name'] ?? 'Китель парадный «Кадет» р.44/164';
        $sku = $item['sku'] ?? 'КУР319';
        $characteristic = $item['characteristic'] ?? 'р.44/164, темно-синий/красный';

        $nomenclature = Nomenclature::query()
            ->where('name', $name)
            ->where('sku', $sku)
            ->first()
            ?? Nomenclature::factory()->create(['name' => $name, 'sku' => $sku]);

        $product = Product::query()
            ->where('nomenclature_id', $nomenclature->id)
            ->where('product_characteristic_name', $characteristic)
            ->first()
            ?? Product::factory()->create([
                'nomenclature_id' => $nomenclature->id,
                'product_characteristic_name' => $characteristic
            ]);

        if ($product->actualSewingCost()->doesntExist()) {
            ProductSewingCost::factory()->actual()->create([
                'product_id' => $product->id,
                'sewing_cost' => $item['cost']
            ]);
        }

        return $product;
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }

    private function distributionSection(): WorkshopSection
    {
        return (new DepartmentMap())->distributionSection();
    }
}
