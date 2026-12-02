<?php

namespace App\Support\Planning;

use App\Enums\OrderType;
use App\Enums\PostSewingOperation;
use App\Enums\ProductivityMode;
use App\Enums\ProductivityOperation;
use App\Enums\SewingCostSource;
use App\Enums\WorkshopSectionSchedule;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Exceptions\MissingProductivityException;
use App\Support\Exceptions\PendingManualReviewException;
use App\Support\Exceptions\SectionOutOfShiftsException;
use App\Support\Import\SizelessCharacteristic;
use App\Support\PostSewingTime;
use App\Support\Seamstresses\SeamstressCapacity;
use App\Support\Seamstresses\ShiftsRunOutException;
use App\Support\ProductionTimeCalculator;
use App\Support\ProductNameParser;
use App\Support\WorkShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Собирает документ плана: раскладывает заказы по очередям участков и считает
 * даты пошива и готовности.
 *
 * Расчёт живёт здесь и только здесь — и для демо-данных, и для боевых заказов
 * из 1С. Форма документа описана в CLAUDE.md, раздел «Форма contents_plan».
 */
final class ProductionPlanBuilder
{
    /** @var Collection<int, WorkshopSection> */
    private Collection $sewingSections;

    private WorkshopSection $distributionSection;

    /**
     * Действующая производительность: участок → операция → значение.
     *
     * Читается одним запросом на всю сборку. Раньше значение спрашивалось у
     * базы на каждый заказ и каждую операцию хвоста.
     *
     * @var array<int, array<string, int>>
     */
    private array $productivity = [];

    /**
     * Действующие поправки директора: участок → процент к пошиву.
     *
     * @var array<int, float>
     */
    private array $adjustments = [];

    private CarbonImmutable $startAt;

    /** @var array<int, string>  id участка => начало его очереди в действующем плане */
    private array $anchors = [];

    /** @var array<int, int> id заказа => участок в действующем плане */
    private array $plannedSections = [];

    private ?SeamstressCapacity $capacity = null;

    private array $finishing = ['enabled' => false, 'days' => 1.0];

    public function __construct(
        private readonly DepartmentMap $departments,
        private readonly ProductNameParser $names,
        private readonly ProductivityAdjustments $productivityAdjustments,
        private readonly ProductivityModeSetting $mode,
        private readonly FinishingOperationsSetting $finishingSetting
    ) {}

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     * @param  PossibleOrder[]  $possible  встают в конец очереди своего участка
     * @return array<string, array<string, mixed>>  содержимое contents_plan
     *
     * @throws MissingProductivityException  у рабочего участка не задана производительность
     * @throws PendingManualReviewException  начальник производства разобрал не все заказы
     *
     * Очереди начинаются от `$startAt`, по умолчанию — от текущего момента.
     * Две раскладки, которые сравнивают между собой, собираются от одного
     * момента: иначе между ними сдвигаются все даты разом.
     *
     * `$queueStarts` — участок → момент, с которого начинается его очередь:
     * НПР закрыл первый заказ участка, следующий шьётся с момента закрытия.
     *
     * @param  array<int, string>  $queueStarts
     */
    public function build(
        Collection $orders,
        ?CarbonImmutable $startAt = null,
        array $possible = [],
        array $queueStarts = []
    ): array {
        $orders = $orders->filter(fn (ProductionOrder $order) => $order->approved_by_sales_head);
        $this->startAt = $startAt ?? now()->toImmutable();
        $this->finishing = $this->finishingSetting->current();
        $this->anchors = array_replace($this->anchors(), $queueStarts);
        $this->sewingSections = $this->departments->sewingSections()->keyBy('id');
        $this->distributionSection = $this->departments->distributionSection();
        $this->productivity = $this->actualProductivity();
        $this->adjustments = $this->productivityAdjustments->actual();
        $this->capacity = $this->mode->current() === ProductivityMode::Seamstresses
            ? SeamstressCapacity::fromDatabase($this->capacityFrom())
            : null;

        $this->guardProductivity();

        $orders->loadMissing([
            'workshopSection',
            'manager',
            'manualReviews',
            'items.product.nomenclature',
            'items.product.actualSewingCost',
            'items.product.actualAmzSewingCost',
            'parentOrder.items'
        ]);

        $this->guardManualReview($orders);

        $closed = $this->closedExtras();
        $this->moveToMain($orders, $closed);
        $possible = $this->possibleToMain($possible, $closed);

        $contents = [];

        foreach ($orders as $order) {
            $contents[(string) $order->id] = $this->line($order);
        }

        $queues = [];

        foreach ($orders->groupBy('workshop_section_id') as $sectionId => $queue) {
            $queues[$sectionId] = [
                'section' => $queue->first()->workshopSection,
                'items' => $queue
                    ->sortBy(fn (ProductionOrder $order) => QueuePositions::sortKey($order))
                    ->values()
                    ->all()
            ];
        }

        foreach ($possible as $order) {
            $queues[$order->section->id] ??= ['section' => $order->section, 'items' => []];
            $count = count($queues[$order->section->id]['items']);
            $position = $order->position === null ? $count : max(0, min($order->position, $count));

            array_splice($queues[$order->section->id]['items'], $position, 0, [$order]);
        }

        $this->layOutExtras($queues, $contents);

        foreach ($queues as $queue) {
            $this->layOut($queue['items'], $queue['section'], $contents);
        }

        return $contents;
    }

    /**
     * Доп. участки в режиме «по швеям» раскладываются первыми (решение
     * пользователя 2026-10-03): заказ, который не успевает сшиться, пока на
     * доп. участке есть швеи, уходит в конец очереди основного участка цеха —
     * вместе со всеми заказами после него, как при закрытом участке.
     *
     * @param  array<int, array{section: WorkshopSection, items: array<int, ProductionOrder|PossibleOrder>}>  $queues
     * @param  array<string, array<string, mixed>>  $contents
     */
    private function layOutExtras(array &$queues, array &$contents): void
    {
        if ($this->capacity === null) {
            return;
        }

        foreach ($this->departments->extraSewingMains() as $extraId => $mainId) {
            if (! isset($queues[$extraId])) {
                continue;
            }

            $overflow = $this->layOut($queues[$extraId]['items'], $queues[$extraId]['section'], $contents, spill: true);
            unset($queues[$extraId]);

            if ($overflow === []) {
                continue;
            }

            $main = $this->sewingSections->get($mainId);
            $queues[$mainId] ??= ['section' => $main, 'items' => []];

            foreach ($overflow as $item) {
                if ($item instanceof PossibleOrder) {
                    $queues[$mainId]['items'][] = $this->possibleToMain([$item], [$extraId => $mainId])[0];

                    continue;
                }

                $item->workshop_section_id = $main->id;
                $item->setRelation('workshopSection', $main);
                $contents[(string) $item->id] = $this->line($item);
                $queues[$mainId]['items'][] = $item;
            }

            $index = 0;

            foreach ($queues[$mainId]['items'] as $item) {
                if ($item instanceof ProductionOrder) {
                    $item->queue_position = ++$index * QueuePositions::STEP;
                }
            }
        }
    }

    /**
     * Закрытые доп. участки: доп. участок → основной участок его цеха
     * (решение пользователя 2026-10-03). В режиме «по швеям» закрыт участок,
     * у которого нет ни одной смены до конца табеля — швеи переведены на
     * основной. Нулевая средняя производительность закрывает участок в обоих
     * режимах. Делить на ноль не приходится: заказы уходят раньше расчёта.
     *
     * @return array<int, int>
     */
    private function closedExtras(): array
    {
        $closed = [];
        $from = $this->startAt->startOfDay();
        $until = $from->addMonths((int) config('plan.timesheet.horizon_months'));

        foreach ($this->departments->extraSewingMains() as $extraId => $mainId) {
            $isClosed = ($this->productivity[$extraId][ProductivityOperation::Sewing->value] ?? null) === 0
                || ($this->capacity !== null && $this->capacity->isEmpty($extraId, $from, $until));

            if ($isClosed) {
                $closed[$extraId] = $mainId;
            }
        }

        return $closed;
    }

    /**
     * Заказы закрытого доп. участка — насовсем в конец очереди основного
     * участка цеха, в своём прежнем порядке. Номера получает вся очередь
     * основного: иначе заказы без номера встали бы по датам, а не в конец.
     * Меняются только модели в памяти: в базу это ложится при сохранении
     * плана вместе с остальной раскладкой.
     *
     * @param  Collection<int, ProductionOrder>  $orders
     * @param  array<int, int>  $closed
     */
    private function moveToMain(Collection $orders, array $closed): void
    {
        foreach ($closed as $extraId => $mainId) {
            $movers = $orders
                ->filter(fn (ProductionOrder $order) => $order->workshop_section_id === $extraId)
                ->sortBy(fn (ProductionOrder $order) => QueuePositions::sortKey($order))
                ->values();

            if ($movers->isEmpty()) {
                continue;
            }

            $main = $this->sewingSections->get($mainId);

            $queue = $orders
                ->filter(fn (ProductionOrder $order) => $order->workshop_section_id === $mainId)
                ->sortBy(fn (ProductionOrder $order) => QueuePositions::sortKey($order))
                ->values()
                ->concat($movers);

            $queue->each(function (ProductionOrder $order, int $index) use ($main) {
                $order->workshop_section_id = $main->id;
                $order->setRelation('workshopSection', $main);
                $order->queue_position = ($index + 1) * QueuePositions::STEP;
            });
        }
    }

    /**
     * Возможный заказ на закрытом доп. участке — в конец очереди основного.
     *
     * @param  PossibleOrder[]  $possible
     * @param  array<int, int>  $closed
     * @return PossibleOrder[]
     */
    private function possibleToMain(array $possible, array $closed): array
    {
        return array_map(fn (PossibleOrder $order) => ! isset($closed[$order->section->id]) ? $order : new PossibleOrder(
            key: $order->key,
            product: $order->product,
            sewingCost: $order->sewingCost,
            quantity: $order->quantity,
            section: $this->sewingSections->get($closed[$order->section->id]),
            desiredReadyAt: $order->desiredReadyAt,
            counterparty: $order->counterparty,
            comment: $order->comment,
            addedBy: $order->addedBy,
            position: null
        ), $possible);
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function actualProductivity(): array
    {
        return WorkshopSectionAverageProductivity::query()
            ->where('is_actual', true)
            ->get()
            ->groupBy('workshop_section_id')
            ->map(fn (Collection $rows) => $rows
                ->keyBy(fn (WorkshopSectionAverageProductivity $row) => $row->operation->value)
                ->map(fn (WorkshopSectionAverageProductivity $row) => (int) $row->productivity)
                ->all())
            ->all();
    }

    /**
     * Производительность обязана быть задана всем рабочим участкам: пошив у
     * всех, фурнитура и упаковка — у пошивных.
     */
    private function guardProductivity(): void
    {
        $missing = [];

        foreach ($this->departments->workingSections() as $section) {
            foreach ($this->operationsOf($section) as $operation) {
                if ($this->finishing['enabled'] && $operation !== ProductivityOperation::Sewing) {
                    continue;
                }
                if (isset($this->productivity[$section->id][$operation->value])) {
                    continue;
                }

                $missing[$section->workshop->name . ', ' . $section->name][] = $operation->label();
            }
        }

        if ($missing !== []) {
            throw new MissingProductivityException($missing);
        }
    }

    /**
     * Заказ ждёт разбора, если у него есть причины разбора либо нет ни одной
     * позиции: считать по нему нечего, в плане ему делать нечего.
     *
     * @param  Collection<int, ProductionOrder>  $orders
     */
    private function guardManualReview(Collection $orders): void
    {
        $pending = $orders
            ->filter(fn (ProductionOrder $order) => $order->manualReviews->isNotEmpty()
                || $order->items->isEmpty())
            ->map(fn (ProductionOrder $order) => "{$order->order_number}/{$order->order_year}")
            ->values()
            ->all();

        if ($pending !== []) {
            throw new PendingManualReviewException($pending);
        }
    }

    /**
     * `$spill` — доп. участок: кончились смены — вернуть заказы, которые не
     * успели, вместо ошибки. На основном участке кончившиеся смены — ошибка
     * сборки с понятным текстом.
     *
     * @param  array<int, ProductionOrder|PossibleOrder>  $items
     * @param  array<string, array<string, mixed>>  $contents
     * @return array<int, ProductionOrder|PossibleOrder>  не успевшие (только при `$spill`)
     */
    private function layOut(array $items, WorkshopSection $section, array &$contents, bool $spill = false): array
    {
        $sewingStartAt = $this->queueStart($section);
        $currentReserved = false;

        $items = array_values($items);
        foreach ($items as $index => $item) {
            $previousEnd = $sewingStartAt;
            // Историческая очередь сохраняется, но поступивший на участок
            // заказ не должен занимать уже прошедшее рабочее время.
            if ($item instanceof PossibleOrder
                || ($this->plannedSections[$item->id] ?? null) !== $section->id) {
                $sewingStartAt = CarbonImmutable::parse($sewingStartAt)
                    ->max($this->startAt->startOfDay()->addDay())
                    ->toIso8601String();
            }

            if ($item instanceof PossibleOrder) {
                $key = $item->contentsKey();
                $line = $this->possibleLine($item);
                $cost = $item->totalSewingCost();
            } else {
                $key = (string) $item->id;
                $line = $contents[$key];
                $cost = $this->totalSewingCost($item);
            }

            try {
                $manual = $item instanceof ProductionOrder && $item->manual_start_at !== null && $item->manual_end_at !== null;
                $dates = $this->dates($section, $cost, $sewingStartAt);
                if ($manual) {
                    if ($index > 0 && $item->manual_start_at->lt(CarbonImmutable::parse($previousEnd))) {
                        $previous = $items[$index - 1];
                        $number = $previous instanceof ProductionOrder ? ' ' . $previous->order_number : '';
                        $end = CarbonImmutable::parse($previousEnd)->format('d.m.Y H:i');
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'manualSchedules' => 'Ручное начало заказа ' . $item->order_number
                                . " пересекается с предыдущим заказом{$number} (окончание {$end})."
                                . ' Сначала измените окончание предыдущего заказа.',
                        ]);
                    }
                    $line['automaticSchedule'] = $dates;
                    $dates = $this->dates($section, $cost, $sewingStartAt, manualStart: $item->manual_start_at, manualEnd: $item->manual_end_at);
                }
                // Только первый незакрытый заказ мог фактически начаться.
                // Расчётный конец не означает исполнение: до закрытия он
                // занимает участок минимум до конца текущей рабочей смены.
                if (! $manual && ! $currentReserved && ! $section->is($this->distributionSection)
                    && CarbonImmutable::parse($dates['sewingStartAt'])->lte($this->startAt)) {
                    $minimum = app(PlanRollover::class)->minimumEnd($section, $this->startAt, $this->capacity);
                    // Ручной заказ дальше в очереди — фиксированная граница,
                    // которую автоматическое растягивание не пересекает.
                    foreach (array_slice(array_values($items), $index + 1) as $next) {
                        if ($next instanceof ProductionOrder && $next->manual_start_at !== null) {
                            $minimum = $minimum->min($next->manual_start_at);
                            break;
                        }
                    }
                    $dates = $this->dates($section, $cost, $sewingStartAt, $minimum);
                }
                $currentReserved = $currentReserved || CarbonImmutable::parse($dates['sewingEndAt'])->gte($this->startAt);
            } catch (ShiftsRunOutException) {
                if ($spill) {
                    return array_slice(array_values($items), $index);
                }

                throw new SectionOutOfShiftsException(
                    $section->workshop->name . ', ' . $section->name,
                    $line['orderNumber'] ?? null
                );
            }

            $contents[$key] = array_merge($line, ['position' => $index + 1], $dates);

            $sewingStartAt = $contents[$key]['sewingEndAt'];
        }

        return [];
    }

    /**
     * Даты заказа в очереди: пошив от `$sewingStartAt` и готовность с хвостом.
     *
     * @return array{sewingStartAt: string, sewingEndAt: string, readyAt: string}
     */
    private function dates(WorkshopSection $section, float $cost, string $sewingStartAt, ?CarbonImmutable $minimumEnd = null, ?CarbonImmutable $manualStart = null, ?CarbonImmutable $manualEnd = null): array
    {
        if ($manualStart !== null && $manualEnd !== null) {
            $sewingStartAt = $manualStart->toIso8601String();
            $sewingEndAt = $manualEnd->toIso8601String();
            $sewingMinutes = WorkShift::minutesBetween($manualStart, $manualEnd, $section->schedule);
        } elseif ($this->embroidersByTimesheet($section)) {
            $sewn = $this->capacity->sew(
                $section->id,
                $cost,
                $sewingStartAt,
                perShift: $this->productivity($section, ProductivityOperation::Sewing)
            );
            $sewingStartAt = $sewn['start'];
            $sewingEndAt = $sewn['end'];
            $sewingMinutes = (int) round($sewn['shifts'] * WorkShift::minutes());
        } elseif ($this->sewsByTimesheet($section)) {
            $sewn = $this->capacity->sew(
                $section->id,
                $cost / ProductivityAdjustments::factor($this->adjustments[$section->id] ?? 0.0),
                $sewingStartAt
            );
            $sewingStartAt = $sewn['start'];
            $sewingEndAt = $sewn['end'];
            $sewingMinutes = (int) round($sewn['shifts'] * WorkShift::minutes());
        } else {
            // Заказ начинается в рабочий момент: прошлый кончился в 20:00 —
            // этот с 08:00 следующего рабочего дня.
            $sewingStartAt = WorkShift::align(CarbonImmutable::parse($sewingStartAt), $section->schedule)->toIso8601String();
            $sewingProductivity = $this->productivity($section, ProductivityOperation::Sewing);
            $sewingEndAt = ProductionTimeCalculator::finishAt(
                $section->schedule,
                ProductionTimeCalculator::getSewingTimeInDaysByProductivity($cost, $sewingProductivity),
                $sewingStartAt
            );
            $sewingMinutes = ProductionTimeCalculator::getSewingTimeInMinutesByProductivity($cost, $sewingProductivity);
        }

        if ($minimumEnd !== null) {
            $sewingEndAt = CarbonImmutable::parse($sewingEndAt)->max($minimumEnd)->toIso8601String();
        }

        return [
            'sewingStartAt' => $sewingStartAt,
            'sewingEndAt' => $sewingEndAt,
            'readyAt' => $this->finishing['enabled'] && $this->hasTail($section)
                ? \App\Support\FinishingWorkday::finishAt($sewingEndAt, $this->finishing['days'])
                : ProductionTimeCalculator::readyAt(
                $section->schedule,
                $sewingEndAt,
                $this->tail($section, $sewingMinutes)
            ),
            ...($this->finishing['enabled'] && $this->hasTail($section)
                ? ['finishingDays' => $this->finishing['days']] : [])
        ];
    }

    private function sewsByTimesheet(WorkshopSection $section): bool
    {
        return $this->capacity !== null
            && $this->sewingSections->has($section->id)
            && $this->capacity->hasSeamstresses($section->id);
    }

    /**
     * Вышивка в режиме «по швеям» (решение пользователя 2026-10-02): работает
     * в дни, отмеченные в табеле вышивальщицы, со средней производительностью
     * участка. Нет готовой вышивальщицы — по средней, как без табеля.
     */
    private function embroidersByTimesheet(WorkshopSection $section): bool
    {
        return $this->capacity !== null
            && $section->name === DepartmentMap::EMBROIDERY_TARGET[1]
            && $section->workshop?->name === DepartmentMap::EMBROIDERY_TARGET[0]
            && $this->capacity->hasSeamstresses($section->id);
    }

    private function capacityFrom(): CarbonImmutable
    {
        $from = $this->startAt->startOfDay();

        foreach ($this->anchors as $anchor) {
            $from = $from->min(CarbonImmutable::parse($anchor)->startOfDay());
        }

        return $from;
    }

    /**
     * Хвост заказа: фурнитура и упаковка процентом от длительности пошива.
     *
     * У вышивки и нанесения логотипов хвоста нет — там заказ заканчивается
     * своей операцией.
     */
    private function tail(WorkshopSection $section, int $sewingMinutes): PostSewingTime
    {
        $tail = PostSewingTime::empty();

        if (! $this->hasTail($section)) {
            return $tail;
        }

        foreach (ProductivityOperation::tail() as $operation) {
            $percent = $this->productivity($section, $operation);

            $tail = $tail->with(
                $this->postSewingOperation($operation),
                (int) round($sewingMinutes * $percent / 100)
            );
        }

        return $tail;
    }

    /**
     * Производительность участка по операции.
     *
     * У «Распределения» своей строки нет: его заказы считаются по средней
     * пяти пошивных участков — и пошив, и проценты хвоста. Пошив в среднюю
     * входит уже с поправками директора (решение пользователя 2026-09-26).
     *
     * Результат округляется до целого: производительность пошива — это рубли
     * или стежки за смену, и доли рубля на длительность не влияют.
     */
    private function productivity(WorkshopSection $section, ProductivityOperation $operation): int
    {
        if ($section->is($this->distributionSection)) {
            // Закрытый нулём доп. участок в среднюю не входит: иначе он
            // занижал бы её (решение пользователя 2026-10-03).
            return (int) round($this->sewingSections
                ->filter(fn (WorkshopSection $sewing) => ($this->productivity[$sewing->id][ProductivityOperation::Sewing->value] ?? 0) > 0)
                ->map(fn (WorkshopSection $sewing) => $this->ownProductivity($sewing, $operation))
                ->avg());
        }

        return (int) round($this->ownProductivity($section, $operation));
    }

    /**
     * Значение самого участка. Поправка директора применяется только к пошиву:
     * проценты хвоста берутся от длительности пошива и следуют за ней сами.
     */
    private function ownProductivity(WorkshopSection $section, ProductivityOperation $operation): float
    {
        $value = $this->productivity[$section->id][$operation->value] ?? 0;

        if ($operation !== ProductivityOperation::Sewing) {
            return $value;
        }

        return $value * ProductivityAdjustments::factor($this->adjustments[$section->id] ?? 0.0);
    }

    /**
     * @return ProductivityOperation[]
     */
    private function operationsOf(WorkshopSection $section): array
    {
        return $this->hasTail($section)
            ? ProductivityOperation::cases()
            : [ProductivityOperation::Sewing];
    }

    private function hasTail(WorkshopSection $section): bool
    {
        return $this->sewingSections->has($section->id)
            || $section->is($this->distributionSection);
    }

    private function postSewingOperation(ProductivityOperation $operation): PostSewingOperation
    {
        return match ($operation) {
            ProductivityOperation::Fittings => PostSewingOperation::Fittings,
            ProductivityOperation::Packaging => PostSewingOperation::Packaging,
            ProductivityOperation::Sewing => throw new \InvalidArgumentException('Пошив не операция хвоста')
        };
    }

    /**
     * Начало очереди участка (решения пользователя 2026-09-27).
     *
     * Есть действующий план и в нём у участка есть заказы — очередь начинается
     * там же, где начинался первый из них: заказы просто добавляются в конец,
     * пересохранение плана очередь не сдвигает.
     *
     * Иначе — первый запуск или участок до сих пор был пуст — с начала смены
     * (08:00) следующего рабочего дня участка; сегодняшний день не считается.
     */
    private function queueStart(WorkshopSection $section): string
    {
        if (isset($this->anchors[$section->id])) {
            return $this->anchors[$section->id];
        }

        return WorkShift::align($this->startAt->startOfDay()->addDay(), $section->schedule)->toIso8601String();
    }

    /**
     * Начала очередей участков в действующем плане — у кого есть заказы.
     *
     * @return array<int, string>
     */
    private function anchors(): array
    {
        $plan = ProductionPlan::query()->where('is_current', true)->first();

        $this->plannedSections = collect($plan?->contents_plan ?? [])
            ->filter(fn (array $line) => isset($line['productionOrderId'], $line['workshopSectionId']))
            ->pluck('workshopSectionId', 'productionOrderId')
            ->all();

        $lines = collect($plan?->contents_plan ?? [])
            ->filter(fn (array $line) => ($line['position'] ?? null) !== null
                && ($line['sewingStartAt'] ?? null) !== null
                && ! ($line['isPossible'] ?? false))
            ->map(function (array $line) {
                // Ручной интервал не заменяет исходную точку расчётной очереди:
                // при его сбросе возвращаемся к расчёту, а не к ручному началу.
                $line['sewingStartAt'] = $line['automaticSchedule']['sewingStartAt'] ?? $line['sewingStartAt'];
                return $line;
            });

        // Заказы плана, закрытые после его сохранения (отметкой 1С при
        // импорте): закрыт первый в очереди — очередь идёт с момента закрытия.
        $closed = ProductionOrder::query()
            ->whereIn('id', $lines->pluck('productionOrderId'))
            ->whereNotNull('closed_at')
            ->pluck('closed_at', 'id');

        return $lines
            ->groupBy('workshopSectionId')
            ->map(function (Collection $section) use ($closed) {
                $anchor = $section->min('sewingStartAt');

                foreach ($section->sortBy('position') as $line) {
                    $closedAt = $closed->get($line['productionOrderId']);

                    if ($closedAt === null) {
                        break;
                    }

                    $anchor = $closedAt->toIso8601String();
                }

                return $anchor;
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function line(ProductionOrder $order): array
    {
        return [
            'productionOrderId' => $order->id,
            'isPossible' => false,
            'isInternal' => $order->isInternal(),
            'orderType' => $order->order_type?->value,
            'orderNumber' => $order->order_number,
            'orderYear' => $order->order_year,
            'counterparty' => $order->counterparty,
            'managerName' => $order->manager?->name,
            'approvedByManagerAt' => $order->approved_by_manager_at?->toIso8601String(),
            'approvedBySalesHeadAt' => $order->approved_by_sales_head_at?->format('Y-m-d'),
            'desiredReadyAt' => $order->desired_ready_at?->format('Y-m-d'),
            'workshopSectionId' => $order->workshop_section_id,
            'workshopSectionName' => $order->workshopSection->name,
            'position' => null,
            'manualScheduleVersion' => (int) $order->manual_schedule_version,
            'manualReadyAt' => $order->manual_ready_at?->toIso8601String(),
            'manualSchedule' => $order->manual_start_at !== null && $order->manual_end_at !== null ? [
                'startAt' => $order->manual_start_at->toIso8601String(),
                'endAt' => $order->manual_end_at->toIso8601String(),
            ] : null,
            'sewingStartAt' => null,
            'sewingEndAt' => null,
            'readyAt' => null,
            'item' => $this->item($order)
        ];
    }

    /**
     * Строка возможного заказа: той же формы, что у настоящего, но без номера и
     * id заказа — в 1С и в нашей базе его нет.
     *
     * @return array<string, mixed>
     */
    private function possibleLine(PossibleOrder $order): array
    {
        return [
            'productionOrderId' => null,
            'isPossible' => true,
            'isInternal' => false,
            'orderType' => OrderType::Workwear->value,
            'possibleKey' => $order->key,
            'orderNumber' => null,
            'orderYear' => null,
            'counterparty' => $order->counterparty,
            'comment' => $order->comment,
            'managerName' => $order->addedBy,
            'approvedByManagerAt' => null,
            'approvedBySalesHeadAt' => null,
            'desiredReadyAt' => $order->desiredReadyAt,
            'workshopSectionId' => $order->section->id,
            'workshopSectionName' => $order->section->name,
            'position' => null,
            'sewingStartAt' => null,
            'sewingEndAt' => null,
            'readyAt' => null,
            'item' => [
                'sku' => $order->product->nomenclature->sku,
                'name' => $this->names->getNameProductWithoutSize($order->product->nomenclature->name),
                'characteristic' => '',
                'quantity' => $order->quantity,
                'sewingCost' => round($order->sewingCost, 2)
            ]
        ];
    }

    /**
     * Сводная позиция заказа.
     *
     * Заказ однороден — один артикул в разных размерах и цветах, иначе он
     * не прошёл бы разбор НПР, — поэтому артикул и название берутся у первой
     * позиции, а количество суммируется по всем. Заказов без
     * позиций здесь быть не может: они отсеяны проверкой разбора.
     *
     * @return array<string, mixed>
     */
    private function item(ProductionOrder $order): array
    {
        $first = $order->items->first();
        $quantity = $this->quantity($order);

        return [
            // Вышивке артикул не нужен — у строк без него он служебный
            // (решение пользователя 2026-10-02).
            'sku' => $order->order_type === OrderType::Embroidery ? null : $first->product->nomenclature->sku,
            'name' => $this->names->getNameProductWithoutSize($first->product->nomenclature->name),
            'characteristic' => $this->characteristic($order),
            'quantity' => $quantity,
            'sewingCost' => round($this->totalSewingCost($order) / $quantity, 2)
        ];
    }

    /**
     * Цвет заказа без размера. Разные цвета одного артикула в одном заказе
     * допускаются (решение 2026-10-05) — тогда общей характеристики нет, и
     * она пустая: на диаграмме и в выгрузке остаётся одно название.
     */
    private function characteristic(ProductionOrder $order): string
    {
        $colors = $order->items
            ->map(fn (ProductionOrderItem $item) => SizelessCharacteristic::of($item->product->product_characteristic_name))
            ->unique();

        return $colors->count() === 1 ? $colors->first() : '';
    }

    /**
     * Стоимость заказа — только табличная часть «Продукция»: стоимость пошива
     * это стоимость пошива, дополнительные работы в неё не входят.
     *
     * НПР ввёл разовую стоимость за единицу, а цены из 1С нет ни у одной
     * позиции — считается по ней и по введённому количеству. Появится цена в
     * 1С — приоритет у неё.
     *
     * Внутренний заказ вышивки или логотипов и заказ вышивки — его
     * трудоёмкость (`work_amount`: стежки или рубли), посчитанная импортом.
     */
    private function totalSewingCost(ProductionOrder $order): float
    {
        if ($order->work_amount !== null) {
            return (float) $order->work_amount;
        }

        if ($this->usesOneTimeCost($order)) {
            return $order->one_time_sewing_cost * $this->quantity($order);
        }

        return $this->itemsSewingCost($order);
    }

    /**
     * Сколько изделий. У внутреннего заказа вышивки или логотипов — столько
     * же, сколько у его пошивного: строки внутреннего — места вышивки или
     * логотипа, и их сумма больше числа изделий.
     */
    private function quantity(ProductionOrder $order): int
    {
        if ($order->isInternal()) {
            $parentQuantity = (int) $order->parentOrder?->items->sum('quantity');

            if ($parentQuantity > 0) {
                return $parentQuantity;
            }
        }

        // Заказ вышивки: строки — разные вышивки на одних изделиях, изделий
        // столько, сколько в самой большой строке (решение 2026-10-01).
        if (! $order->isInternal() && $order->work_amount !== null) {
            return (int) $order->items->max('quantity');
        }

        if ($this->usesOneTimeCost($order) && $order->one_time_quantity !== null) {
            return $order->one_time_quantity;
        }

        return (int) $order->items->sum('quantity');
    }

    private function usesOneTimeCost(ProductionOrder $order): bool
    {
        return $order->one_time_sewing_cost !== null && ! $order->items->contains(
            fn (ProductionOrderItem $item) => $item->product->actualSewingCost?->source === SewingCostSource::OneC
        );
    }

    /**
     * На потоке спецодежды АМЗ — цена АМЗ, её нет — общая; на остальных
     * участках всегда общая (решение пользователя 2026-10-02). Участок берётся
     * текущий, поэтому перенос заказа с потока пересчитывает его по общей.
     */
    private function itemsSewingCost(ProductionOrder $order): float
    {
        $amzFlow = (int) $order->workshop_section_id === $this->departments->sectionOf(DepartmentMap::AMZ_FLOW_TARGET)->id;

        return (float) $order->items->sum(
            fn (ProductionOrderItem $item) => (float) (
                ($amzFlow ? $item->product->actualAmzSewingCost?->sewing_cost : null)
                    ?? $item->product->actualSewingCost?->sewing_cost
                    ?? 0
            ) * $item->quantity
        );
    }
}
