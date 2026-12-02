<?php

namespace App\Support\Import;

use App\Models\ProductionOrder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Обновить заказ из 1С» в режиме планирования (решения пользователя
 * 2026-09-30).
 *
 * Заказ перечитывается из 1С, и раскладка считается уже с новыми данными, но
 * **в базу ничего не пишется**: обновление применяется внутри транзакции и
 * откатывается после расчёта. В базе заказ обновляется только вместе с
 * «Сохранить план», одной транзакцией. Вышли без сохранения — заказ старый.
 *
 * Обновляется пошивной заказ вместе со своими «выш»/«лог»: какой из трёх ни
 * выбран, перечитывается пошивной.
 *
 * Отпечаток — что именно НПР видел в пересчёте. При сохранении заказ читается
 * из 1С заново, и если отпечаток уже другой, план не сохраняется (вариант «а»).
 */
final class OrderRefreshes
{
    public function __construct(
        private readonly ProductionOrderSource $source,
        private readonly ProductionOrderImporter $importer
    ) {}

    /**
     * @return Collection<int, array{productionOrderId: int, signature: ?string}>
     */
    public function fromRequest(Request $request): Collection
    {
        $data = $request->validate([
            'refreshes' => ['sometimes', 'array'],
            'refreshes.*.productionOrderId' => ['required', 'integer'],
            'refreshes.*.signature' => ['nullable', 'string', 'max:64']
        ]);

        return collect($data['refreshes'] ?? [])->map(fn (array $row) => [
            'productionOrderId' => (int) $row['productionOrderId'],
            'signature' => $row['signature'] ?? null
        ]);
    }

    /**
     * Пошивные заказы к обновлению с их заказами из 1С.
     *
     * @param  Collection<int, array{productionOrderId: int, signature: ?string}>  $refreshes
     * @return Collection<int, array{order: ProductionOrder, source: SourceOrder, signature: ?string}>
     *
     * @throws ValidationException  1С недоступна или заказа в ней нет
     */
    public function read(Collection $refreshes): Collection
    {
        $orders = ProductionOrder::query()
            ->inWork()
            ->whereIn('id', $refreshes->pluck('productionOrderId'))
            ->get();

        $parents = $orders
            ->map(fn (ProductionOrder $order) => $order->isInternal() ? $order->parentOrder : $order)
            ->filter()
            ->unique('id')
            ->values();

        return $parents->map(function (ProductionOrder $parent) use ($orders, $refreshes) {
            $source = $this->readOne($parent);

            if (is_string($source)) {
                throw ValidationException::withMessages(['refreshes' => $source]);
            }

            // Отпечаток мог прийти и на «выш» — сверяется пошивной.
            $ids = $orders
                ->filter(fn (ProductionOrder $order) => $order->id === $parent->id || $order->parent_order_id === $parent->id)
                ->pluck('id');

            return [
                'order' => $parent,
                'source' => $source,
                'signature' => $refreshes->whereIn('productionOrderId', $ids)->pluck('signature')->filter()->first()
            ];
        });
    }

    /**
     * Заказ снова изменили в 1С после пересчёта — список таких заказов.
     *
     * @param  Collection<int, array{order: ProductionOrder, source: SourceOrder, signature: ?string}>  $read
     * @return string[]
     */
    public function changedAgain(Collection $read): array
    {
        return $read
            ->filter(fn (array $row) => $row['signature'] !== $this->signature($row['source']))
            ->map(fn (array $row) => "{$row['order']->order_number}/{$row['order']->order_year}")
            ->values()
            ->all();
    }

    /**
     * Применяет обновления и считает раскладку, после чего всё откатывает.
     *
     * @template T
     *
     * @param  Collection<int, array{order: ProductionOrder, source: SourceOrder, signature: ?string}>  $read
     * @param  Closure(): T  $compute
     * @return T
     */
    public function dryRun(Collection $read, Closure $compute): mixed
    {
        if ($read->isEmpty()) {
            return $compute();
        }

        DB::beginTransaction();

        try {
            $this->apply($read);

            return $compute();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * @param  Collection<int, array{order: ProductionOrder, source: SourceOrder, signature: ?string}>  $read
     */
    public function apply(Collection $read): void
    {
        foreach ($read as $row) {
            $this->importer->importChanged($row['source'], $row['order']->fresh(), forcedByHead: true);
        }
    }

    /**
     * Заказы, которые надо добавить к заказам плана: обновлённый пошивной мог
     * получить «выш» или «лог», которых в плане ещё нет.
     *
     * @param  Collection<int, array{order: ProductionOrder, source: SourceOrder, signature: ?string}>  $read
     * @return int[]
     */
    public function orderIds(Collection $read): array
    {
        $parents = $read->pluck('order.id')->all();

        return [
            ...$parents,
            ...ProductionOrder::query()->whereIn('parent_order_id', $parents)->pluck('id')->all()
        ];
    }

    /**
     * Для экрана: что пересчитано и с каким отпечатком.
     *
     * @param  Collection<int, array{order: ProductionOrder, source: SourceOrder, signature: ?string}>  $read
     * `orderIds` — пошивной и его «выш»/«лог»: экран по ним узнаёт, что
     * обновлён любой из трёх.
     *
     * @return array<int, array{productionOrderId: int, signature: string, orderIds: int[]}>
     */
    public function seen(Collection $read): array
    {
        return $read->map(fn (array $row) => [
            'productionOrderId' => $row['order']->id,
            'signature' => $this->signature($row['source']),
            'orderIds' => [
                $row['order']->id,
                ...ProductionOrder::query()->where('parent_order_id', $row['order']->id)->pluck('id')->all()
            ]
        ])->values()->all();
    }

    /**
     * Отпечаток заказа из 1С: всё, что приходит из источника, в порядке,
     * который от порядка строк в запросе не зависит.
     */
    public function signature(SourceOrder $order): string
    {
        $lines = fn (array $items) => collect($items)
            ->map(fn (SourceOrderItem $item) => json_encode(get_object_vars($item), JSON_UNESCAPED_UNICODE))
            ->sort()
            ->values()
            ->all();

        return sha1(json_encode([
            $order->approvedBySalesHead,
            $order->isSample,
            $order->department,
            $order->counterparty,
            $order->desiredReadyAt?->format('Y-m-d'),
            $lines($order->items),
            $lines($order->additionalWorks)
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Заказ из 1С по его номеру и году; строка — отказ для экрана.
     *
     * Источник может быть недоступен: база 1С живёт только на машине
     * заказчика и на домашней копии.
     */
    public function readOne(ProductionOrder $order): SourceOrder|string
    {
        $key = "{$order->order_number}/{$order->order_year}";

        try {
            $fetched = $this->source->ordersByKeys([[$order->order_number, $order->order_year]]);
        } catch (Throwable $exception) {
            return $this->unreachable($exception);
        }

        $found = $fetched->first(fn (SourceOrder $line) => $line->orderNumber === $order->order_number
            && $line->orderYear === $order->order_year);

        return $found ?? "Заказ {$key} в 1С не найден — проверьте пометку удаления и проведённость документа";
    }

    /**
     * Отказ базы 1С человеческой строкой.
     *
     * Драйвер дописывает к своей ошибке имя соединения и весь текст запроса —
     * в интерфейсе ему делать нечего: начальнику производства нужна причина,
     * а запрос всё равно лежит в логе.
     */
    private function unreachable(Throwable $exception): string
    {
        $reason = Str::limit(trim(explode(' (Connection:', $exception->getMessage())[0]), 200);

        return "Не удалось прочитать 1С: {$reason}. Проверьте, доступна ли база 1С с этого компьютера.";
    }
}
