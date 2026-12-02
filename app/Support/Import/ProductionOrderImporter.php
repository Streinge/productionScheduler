<?php

namespace App\Support\Import;

use App\Enums\ManualReviewReason;
use App\Enums\NomenclatureKind;
use App\Enums\OrderType;
use App\Enums\SewingCostSource;
use App\Enums\Unit;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\Planning\QueuePositions;
use App\Support\ProductNameParser;
use Illuminate\Support\Facades\DB;

final class ProductionOrderImporter
{
    public function __construct(
        private readonly OrderFindings $findings,
        private readonly DepartmentMap $departments,
        private readonly OrderChangeDetector $detector,
        private readonly OneCManagers $managers,
        private readonly ServiceSku $serviceSku,
        private readonly ProductNameParser $names
    ) {}

    public function importNew(SourceOrder $order): ProductionOrder
    {
        if (! $order->approvedBySalesHead) {
            throw new \InvalidArgumentException('Заказ не утверждён начальником отдела продаж');
        }
        $findings = $this->findings->of($order);
        $section = $this->section($order);

        return DB::transaction(function () use ($order, $findings, $section) {
            $created = ProductionOrder::create([
                'order_number' => $order->orderNumber,
                'order_year' => $order->orderYear,
                'workshop_section_id' => $section->id,
                'order_type' => $this->orderType($order, $section),
                'counterparty' => $order->counterparty,
                'desired_ready_at' => $order->desiredReadyAt,
                'approved_by_sales_head_at' => $order->approvedBySalesHeadAt,
                'approved_by_sales_head' => $order->approvedBySalesHead,
                'approved_by_manager_at' => $order->documentAt
            ]);
            $created->work_amount = $this->embroideryStitches($order);
            $created->product_name = $this->productName($order);
            $created->onec_department = $order->department;
            $created->manual_source_signature = $order->manualScheduleSignature();
            $created->save();

            $this->setManager($created, $order);
            $this->writeFindings($created, $findings);

            if ($this->itemsCanBeWritten($findings)) {
                $this->writeItems($created, $order);
            }

            $this->syncInternalOrders($created, $order, $findings);

            return $created;
        });
    }

    /**
     * Заказ, который у нас уже есть, пришёл из 1С изменённым.
     *
     * Заказ из действующего плана при изменении, задевающем план, **не
     * обновляется**: помечается «изменён в 1С» и ждёт НПР, в плане всё
     * по-старому (решения пользователя 2026-09-30). Смешанное изменение ждёт
     * целиком. Задевает только желаемую дату — принимается молча. Заказ не из
     * плана обновляется сразу.
     *
     * `$forcedByHead` — обновление по решению НПР: «Обновить заказ из 1С» в
     * режиме планирования, «Перечитать из 1С» на экране разбора.
     *
     */
    public function importChanged(
        SourceOrder $order,
        ProductionOrder $stored,
        bool $forcedByHead = false
    ): ProductionOrder {
        $sourceChanged = $stored->manual_source_signature === null
            ? $this->detector->hasChanged($order, $stored)
            : $stored->manual_source_signature !== $order->manualScheduleSignature();
        // Галочка допуска к планированию обновляется сразу, независимо от принятия
        // изменений состава заказа НПР. Действующий документ плана не переписываем.
        DB::transaction(function () use ($order, $stored, $sourceChanged) {
            if ($sourceChanged) {
                app(\App\Support\Planning\ManualOrderSchedules::class)->invalidate($stored);
            }
            $stored->manual_source_signature = $order->manualScheduleSignature();
            $stored->approved_by_sales_head = $order->approvedBySalesHead;
            $stored->save();
            $stored->internalOrders()->update(['approved_by_sales_head' => $order->approvedBySalesHead]);
        });
        if (! $order->approvedBySalesHead) {
            return $stored->refresh();
        }
        $inPlan = $this->inCurrentPlan($stored);

        if (! $forcedByHead && $inPlan) {
            $planLines = $this->detector->planLines($order, $stored);

            if ($planLines !== []) {
                return $this->markChanged($stored, [...$planLines, ...$this->detector->silentLines($order, $stored)]);
            }
        }

        if ($order->isEmptySample() && $stored->product_name !== SourceOrder::SAMPLE_NAME) {
            $stored->one_time_sewing_cost = null;
            $stored->one_time_quantity = null;
        }
        $findings = $this->withoutClosedByOneTimeCost($stored, $this->findings->of($order));
        $section = $this->section($order);

        return DB::transaction(function () use ($order, $stored, $findings, $section, $inPlan) {
            $this->placeUpdated($stored, $order, $section, $inPlan);

            $stored->fill([
                'counterparty' => $order->counterparty,
                'desired_ready_at' => $order->desiredReadyAt,
                'approved_by_sales_head_at' => $order->approvedBySalesHeadAt,
                'approved_by_manager_at' => $order->documentAt
            ]);
            $stored->work_amount = $this->embroideryStitches($order);
            $stored->product_name = $this->productName($order);
            $stored->onec_department = $order->department;
            $stored->onec_changed_at = null;
            $stored->onec_changes = null;
            $stored->save();

            $this->setManager($stored, $order);

            $stored->items()->delete();
            $stored->additionalWorks()->delete();
            $stored->manualReviews()->delete();

            $this->writeFindings($stored, $findings);

            if ($this->itemsCanBeWritten($findings)) {
                $this->writeItems($stored, $order, $stored->one_time_sewing_cost);
            }

            $this->syncInternalOrders($stored, $order, $findings);

            return $stored->refresh();
        });
    }

    /**
     * Пометка «изменён в 1С». Время — первого изменения: окно показывает, с
     * какого момента план неверен; текст — последнего, каким заказ стал.
     *
     * @param  string[]  $lines
     */
    private function markChanged(ProductionOrder $stored, array $lines): ProductionOrder
    {
        $stored->onec_changed_at ??= now();
        $stored->onec_changes = implode("
", $lines);
        $stored->save();

        return $stored;
    }

    /**
     * Участок обновлённого заказа.
     *
     * Заказ из плана остаётся там, куда его поставил НПР, пока в 1С не сменили
     * подразделение и не сменился тип заказа (вышивка стала логотипом). Иначе
     * — участок по 1С и **конец его очереди** (решение пользователя
     * 2026-09-30). Заказ не из плана раскладки НПР не имеет: участок по 1С.
     */
    private function placeUpdated(ProductionOrder $stored, SourceOrder $order, WorkshopSection $section, bool $inPlan): void
    {
        $type = $this->orderType($order, $section);

        if (! $inPlan) {
            $stored->workshop_section_id = $section->id;
            $stored->order_type = $type;

            return;
        }

        $sameDepartment = $stored->onec_department === null || $stored->onec_department === $order->department;

        if ($sameDepartment && $type === $stored->order_type) {
            return;
        }

        $stored->workshop_section_id = $section->id;
        $stored->order_type = $type;
        $this->toQueueEnd($stored);
    }

    /**
     * Конец очереди участка. Номера получают все заказы участка: заказ с
     * номером встаёт раньше заказов без номера (`QueuePositions::sortKey`), и
     * один пронумерованный среди непронумерованных оказался бы первым.
     */
    private function toQueueEnd(ProductionOrder $moved): void
    {
        $queue = ProductionOrder::query()
            ->inWork()
            ->where('workshop_section_id', $moved->workshop_section_id)
            ->whereKeyNot($moved->id)
            ->get()
            ->sortBy(fn (ProductionOrder $order) => QueuePositions::sortKey($order))
            ->values();

        $queue->each(function (ProductionOrder $order, int $index) {
            $order->queue_position = ($index + 1) * QueuePositions::STEP;
            $order->save();
        });

        $moved->queue_position = ($queue->count() + 1) * QueuePositions::STEP;
    }

    /**
     * Заказ стоит в действующем плане — сам или его «выш»/«лог».
     */
    private function inCurrentPlan(ProductionOrder $stored): bool
    {
        $plan = ProductionPlan::query()->where('is_current', true)->first();

        if ($plan === null) {
            return false;
        }

        $ids = [$stored->id, ...$stored->internalOrders()->pluck('id')->all()];

        foreach ($ids as $id) {
            if (array_key_exists((string) $id, $plan->contents_plan)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Строки пишутся и заказу, который ждёт одной лишь разовой стоимости
     * пошива: после её ввода он сразу идёт в план, а без строк плану нечего
     * ставить.
     *
     * @param  ManualReviewFinding[]  $findings
     */
    private function itemsCanBeWritten(array $findings): bool
    {
        foreach ($findings as $finding) {
            if (! $finding->reason->isClosedByOneTimeCost()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Разовая стоимость уже введена — закрытые ею причины при перечитывании
     * из 1С не поднимаются снова.
     *
     * @param  ManualReviewFinding[]  $findings
     * @return ManualReviewFinding[]
     */
    private function withoutClosedByOneTimeCost(ProductionOrder $stored, array $findings): array
    {
        if ($stored->one_time_sewing_cost === null) {
            return $findings;
        }

        return array_values(array_filter(
            $findings,
            fn (ManualReviewFinding $finding) => ! $finding->reason->isClosedByOneTimeCost()
        ));
    }

    /**
     * Внутренние заказы «…выш» и «…лог» из доп. работ пошивного заказа
     * (решение пользователя 2026-09-29).
     *
     * Появляются, только когда пошивной заказ разобран — причин нет: их
     * трудоёмкость считается от количества изделий, а у заказа на разборе оно
     * может быть неверным. Пошивной снова ушёл на разбор или работ этого вида
     * не стало — внутренний заказ удаляется. Участок у существующего не
     * трогается: его мог переставить НПР.
     *
     * @param  ManualReviewFinding[]  $findings
     */
    private function syncInternalOrders(ProductionOrder $parent, SourceOrder $order, array $findings): void
    {
        $ready = ($findings === [] || ($order->isEmptySample() && $this->itemsCanBeWritten($findings)))
            && array_key_exists($order->department, DepartmentMap::MAP);

        $kinds = [
            ProductionOrder::EMBROIDERY_SUFFIX => [SewingExtraWorks::EMBROIDERY, DepartmentMap::EMBROIDERY_TARGET],
            ProductionOrder::LOGO_SUFFIX => [SewingExtraWorks::LOGO, DepartmentMap::LOGO_TARGET]
        ];

        foreach ($kinds as $suffix => [$kind, $target]) {
            $works = ! $ready ? [] : ($kind === SewingExtraWorks::EMBROIDERY
                ? SewingExtraWorks::embroideryLines($order)
                : array_map(fn (SourceOrderItem $work) => [$work, true], SewingExtraWorks::ofKind($order->additionalWorks, $kind)));
            $existing = $parent->internalOrders()
                ->where('order_number', $parent->order_number . $suffix)
                ->first();

            if ($works === []) {
                $existing?->delete();

                continue;
            }

            $internal = $existing ?? new ProductionOrder([
                'order_number' => $parent->order_number . $suffix,
                'order_year' => $parent->order_year,
                'workshop_section_id' => $this->departments->sectionOf($target)->id,
                'parent_order_id' => $parent->id,
                'order_type' => $kind === SewingExtraWorks::EMBROIDERY ? OrderType::Embroidery : OrderType::Logo
            ]);

            $internal->fill([
                'counterparty' => $parent->counterparty,
                'desired_ready_at' => $parent->desired_ready_at,
                'approved_by_sales_head_at' => $parent->approved_by_sales_head_at,
                'approved_by_sales_head' => $parent->approved_by_sales_head,
                'approved_by_manager_at' => $parent->approved_by_manager_at,
                'work_amount' => SewingExtraWorks::amount(array_column($works, 0), $kind)
            ]);
            $internal->manager_id = $parent->manager_id;
            $internal->save();

            $internal->items()->delete();

            foreach ($this->quantitiesByProduct($works) as $productId => $quantity) {
                $internal->items()->create([
                    'product_id' => $productId,
                    'quantity' => $quantity
                ]);
            }
        }
    }

    /**
     * Тип заказа (решение пользователя 2026-09-29): пошив — спецодежда
     * (трикотаж пока не используется); «Логотипы, печать, вышивка» — по
     * участку, на который его вывело правило 3.1; не вывело — не определён,
     * такой заказ ждёт разбора НПР.
     */
    private function orderType(SourceOrder $order, WorkshopSection $section): ?OrderType
    {
        if ($order->department !== DepartmentMap::LOGO_DEPARTMENT) {
            return OrderType::Workwear;
        }

        if ($section->is($this->departments->sectionOf(DepartmentMap::EMBROIDERY_TARGET))) {
            return OrderType::Embroidery;
        }

        if ($section->is($this->departments->sectionOf(DepartmentMap::LOGO_TARGET))) {
            return OrderType::Logo;
        }

        return null;
    }

    private function section(SourceOrder $order): WorkshopSection
    {
        return $this->departments->resolve($order->department, $order->workNames())
            ?? $this->departments->distributionSection();
    }

    private function setManager(ProductionOrder $stored, SourceOrder $order): void
    {
        // Ответственного, которого в ПП нет, импорт заводит сам (решение
        // пользователя 2026-09-27).
        $managerId = $this->managers->idFor($order);

        if ($managerId === null) {
            return;
        }

        $stored->manager_id = $managerId;
        $stored->save();
    }

    /**
     * @param  ManualReviewFinding[]  $findings
     */
    private function writeFindings(ProductionOrder $stored, array $findings): void
    {
        foreach ($findings as $finding) {
            $stored->manualReviews()->create([
                'reason' => $finding->reason,
                'details' => $finding->details
            ]);
        }
    }

    /**
     * @param  float|null  $oneTimeCost  разовая стоимость пошива заказа: по ней
     *                                   ищется артикул услуги без цены в 1С
     */
    private function writeItems(ProductionOrder $created, SourceOrder $order, ?float $oneTimeCost = null): void
    {
        $quantities = $this->quantitiesByProduct(
            SewingExtraWorks::orderLines($order),
            knownCost: $oneTimeCost,
            amzCosts: $order->amzCosts
        );

        foreach ($quantities as $productId => $quantity) {
            $created->items()->create([
                'product_id' => $productId,
                'quantity' => $order->isEmptySample() ? ($created->one_time_quantity ?? 0) : $quantity
            ]);
        }

        $workQuantities = $this->quantitiesByProduct(
            array_map(fn (SourceOrderItem $work) => [$work, true], $order->additionalWorks)
        );

        foreach ($workQuantities as $productId => $quantity) {
            $created->additionalWorks()->create([
                'product_id' => $productId,
                'quantity' => $quantity
            ]);
        }
    }

    /**
     * @param  array<int, array{0: SourceOrderItem, 1: bool}>  $lines  строка и «пришла из доп. работ»
     * @return array<int, int>
     */
    private function quantitiesByProduct(
        array $lines,
        ?float $knownCost = null,
        array $amzCosts = []
    ): array {
        $quantities = [];

        foreach ($lines as [$item, $fromAdditionalWorks]) {
            $productId = $this->productId($item, $fromAdditionalWorks, $knownCost);
            $amzCost = $amzCosts[trim($item->sku ?? '')] ?? null;

            if ($amzCost !== null && ! $item->isService) {
                Product::find($productId)->recordAmzSewingCost($amzCost, SewingCostSource::File);
            }

            $quantities[$productId] = ($quantities[$productId] ?? 0) + (int) $item->quantity;
        }

        return $quantities;
    }

    private function productId(SourceOrderItem $item, bool $fromAdditionalWorks, ?float $knownCost = null): int
    {
        // Вышивке артикул не нужен — она считается стежками; строке без
        // артикула (шеврон) выдаётся служебный (решение пользователя 2026-10-02).
        if ($item->sku === null && ($item->isService || SewingExtraWorks::isEmbroidery($item)
            || ($fromAdditionalWorks && SewingExtraWorks::isIgnored($item)))) {
            $product = $this->serviceSku->productFor(
                $item->storedName($fromAdditionalWorks),
                $item->characteristicName ?? ProductNameParser::DEFAULT_CHARACTERISTIC,
                $item->sewingCost ?? $knownCost
            );

            $this->storeSewingCost($product, $item);

            return $product->id;
        }

        $nomenclature = Nomenclature::firstOrCreate(
            [
                'name' => $item->storedName($fromAdditionalWorks),
                'sku' => $item->sku
            ],
            [
                'kind' => $this->kind($item),
                'unit' => Unit::Piece
            ]
        );

        $product = Product::firstOrCreate([
            'nomenclature_id' => $nomenclature->id,
            'product_characteristic_name' => $item->characteristicName
                ?? ProductNameParser::DEFAULT_CHARACTERISTIC
        ]);

        $this->storeSewingCost($product, $item);

        return $product->id;
    }

    /**
     * Стежки заказа вышивки (`work_amount`): по ним считается длительность,
     * а не по цене строк.
     */
    private function embroideryStitches(SourceOrder $order): ?float
    {
        return SewingExtraWorks::isEmbroideryOrder($order)
            ? SewingExtraWorks::stitches(SewingExtraWorks::embroideryLines($order))
            : null;
    }

    /**
     * Название изделия для экрана разбора: у заказа на разборе строк в базе
     * нет, взять его больше неоткуда. Первая строка «Продукции» без размера;
     * характеристика в 1С — отдельное поле и сюда не входит. «Продукции» нет
     * — пусто (решения пользователя 2026-10-03).
     */
    private function productName(SourceOrder $order): ?string
    {
        if ($order->isEmptySample()) {
            return SourceOrder::SAMPLE_NAME;
        }
        $first = $order->items[0] ?? null;

        return $first === null ? null : $this->names->getNameProductWithoutSize($first->nomenclatureName);
    }

    private function kind(SourceOrderItem $item): NomenclatureKind
    {
        return $item->isService
            ? NomenclatureKind::Service
            : NomenclatureKind::Product;
    }

    /**
     * Цена из файла цен пишется со своим источником, рядом в историю ложится
     * сырая цена 1С — по ней сравнивается «изменился ли заказ».
     */
    private function storeSewingCost(Product $product, SourceOrderItem $item): void
    {
        $cost = $item->storedCost();

        if ($cost === null) {
            return;
        }

        if ($item->resolvedSource === SewingCostSource::File) {
            $product->recordFileSewingCost($cost, $item->sewingCost);

            return;
        }

        $product->recordOneCSewingCost($cost);
    }
}
