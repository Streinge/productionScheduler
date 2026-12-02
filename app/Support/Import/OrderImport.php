<?php

namespace App\Support\Import;

use App\Models\ProductionOrder;
use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Загрузка незакрытых заказов из 1С за окно по датам.
 *
 * Одна на консольную команду `orders:import` и на загрузку при входе НПР и
 * директора (решение пользователя 2026-10-03): две копии этого цикла
 * разошлись бы молча.
 */
final class OrderImport
{
    public function __construct(
        private readonly ProductionOrderSource $source,
        private readonly ProductionOrderImporter $importer,
        private readonly OrderChangeDetector $detector,
        private readonly ExecutedOrders $executedOrders,
        private readonly DepartmentMap $departments
    ) {}

    /**
     * С даты `import.orders_since` по сегодня включительно; `orders_until`
     * ограничивает конец окна (не включается). Начальная настройка не
     * задана — ничего не загружается: иначе вход утащил бы всё с 2014 года.
     *
     * @return array<string, int>|null  null — настройка не задана
     */
    public function sinceSetting(bool $includeExisting = false): ?array
    {
        $since = config('import.orders_since');

        if ($since === null || $since === '') {
            if ($includeExisting && ProductionOrder::query()->whereNull('archived_at')->whereNull('closed_at')->whereNull('parent_order_id')->exists()) {
                return $this->run(CarbonImmutable::tomorrow(), CarbonImmutable::tomorrow(), includeExisting: true);
            }
            return null;
        }

        $from = CarbonImmutable::createFromFormat('Y-m-d', $since)->startOfDay();
        $until = config('import.orders_until');
        $to = $until === null || $until === ''
            ? CarbonImmutable::tomorrow()
            : CarbonImmutable::createFromFormat('Y-m-d', $until)->startOfDay()->min(CarbonImmutable::tomorrow());

        if ($from >= $to) {
            throw new \InvalidArgumentException('Конец окна импорта должен быть позже начала');
        }

        return $this->run(
            $from,
            $to,
            includeExisting: $includeExisting
        );
    }

    /**
     * @param  CarbonImmutable  $to  не включается
     * @param  Closure(string, string): void|null  $report  уровень (`line`, `warn`) и текст по заказу
     * @return array<string, int>
     */
    public function run(CarbonImmutable $from, CarbonImmutable $to, bool $dryRun = false, ?Closure $report = null, bool $includeExisting = false): array
    {
        $report ??= fn (string $level, string $message) => null;

        $orders = $this->source->openOrders($from, $to);

        if ($includeExisting) {
            $known = $orders->mapWithKeys(fn (SourceOrder $order) => [$order->key() => true]);
            $keys = ProductionOrder::query()->whereNull('archived_at')->whereNull('closed_at')->whereNull('parent_order_id')
                ->get(['order_number', 'order_year'])
                ->reject(fn (ProductionOrder $order) => $known->has($order->order_year . '/' . $order->order_number))
                ->map(fn (ProductionOrder $order) => [$order->order_number, $order->order_year]);
            foreach ($keys->chunk(ExecutedOrders::KEYS_PER_QUERY) as $chunk) {
                $orders = $orders->concat($this->source->ordersByKeys($chunk->values()->all()));
            }
        }

        $counts = [
            'received' => $orders->count(),
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'waitingForHead' => 0,
            'forReview' => 0,
            'archived' => 0,
            'forgotten' => 0,
            'closed' => 0
        ];

        foreach ($orders as $order) {
            // Исполненные документы закрываются ниже общим механизмом,
            // а не переписывают состав уже законченного заказа.
            if ($includeExisting && $order->isExecuted) {
                continue;
            }
            if ($order->approvedBySalesHead && $this->departments->isForgotten($order->department, $order->workNames())) {
                $counts['forgotten']++;

                continue;
            }

            $stored = $this->storedOrder($order);

            if ($stored === null && ! $order->approvedBySalesHead) {
                continue;
            }

            if ($stored !== null && ($stored->archived_at !== null || $stored->closed_at !== null)) {
                $counts['archived']++;

                continue;
            }

            if ($stored === null) {
                $counts['created']++;

                if ($dryRun) {
                    $report('line', "новый: {$order->key()} — {$order->department}");

                    continue;
                }

                if ($this->importer->importNew($order)->manualReviews()->exists()) {
                    $counts['forReview']++;

                    $report('warn', "на разбор НПР: {$order->key()} — {$order->counterparty}");
                }

                continue;
            }

            if (! $includeExisting && ! $this->detector->hasChanged($order, $stored)) {
                $counts['unchanged']++;

                continue;
            }

            if ($dryRun) {
                $report('line', "изменился: {$order->key()}");
                $counts['updated']++;

                continue;
            }

            $applied = $this->importer->importChanged($order, $stored);

            if ($applied->onec_changed_at !== null) {
                $counts['waitingForHead']++;

                $report('warn', "изменился, стоит в плане — ждёт НПР: {$order->key()}");

                continue;
            }

            $counts['updated']++;

            if ($applied->manualReviews()->exists()) {
                $counts['forReview']++;

                $report('warn', "на разбор НПР: {$order->key()} — {$order->counterparty}");
            }
        }

        if (! $dryRun) {
            $counts['closed'] = $this->executedOrders->close($this->source, CarbonImmutable::now());
        }

        return $counts;
    }

    private function storedOrder(SourceOrder $order): ?ProductionOrder
    {
        return ProductionOrder::query()
            ->where('order_number', $order->orderNumber)
            ->where('order_year', $order->orderYear)
            ->with([
                'items.product.nomenclature',
                'items.product.actualSewingCost',
                'additionalWorks.product.nomenclature',
                'additionalWorks.product.actualSewingCost',
                'manualReviews',
                'internalOrders'
            ])
            ->first();
    }
}
