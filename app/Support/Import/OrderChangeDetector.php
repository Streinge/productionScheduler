<?php

namespace App\Support\Import;

use App\Enums\SewingCostSource;
use App\Models\ProductionOrder;
use App\Support\DepartmentMap;
use App\Support\ProductNameParser;
use Illuminate\Database\Eloquent\Collection;

/**
 * Изменился ли заказ в 1С и что именно (решения пользователя 2026-09-01,
 * 2026-09-21, 2026-09-30).
 *
 * Значимые поля делятся на две группы. **Меняют план** — длительность или
 * участок: подразделение, позиции, количество, цена, доп. работы и
 * трудоёмкость вышивки и логотипов. **Не меняют** — желаемая дата готовности.
 * Контрагент, менеджер и комментарий изменением не считаются вовсе.
 */
final class OrderChangeDetector
{
    public function __construct(private readonly OrderFindings $findings) {}

    public function hasChanged(SourceOrder $source, ProductionOrder $stored): bool
    {
        if ($stored->manual_start_at !== null && $stored->manual_source_signature !== null
            && $stored->manual_source_signature !== $source->manualScheduleSignature()) {
            return true;
        }
        if ($source->approvedBySalesHead !== $stored->approved_by_sales_head) {
            return true;
        }
        if ($this->desiredReadyAt($source) !== $this->storedDesiredReadyAt($stored)) {
            return true;
        }

        if ($this->departmentLine($source, $stored) !== null) {
            return true;
        }

        if ($this->storedWithoutItems($stored)) {
            return $this->reasonsChanged($source, $stored);
        }

        return $this->planLines($source, $stored) !== [];
    }

    /**
     * Что изменилось так, что план уже неверен: строки для окна НПР.
     * Пусто — план изменение не задевает.
     *
     * @return string[]
     */
    public function planLines(SourceOrder $source, ProductionOrder $stored): array
    {
        $lines = [];

        $department = $this->departmentLine($source, $stored);

        if ($department !== null) {
            $lines[] = $department;
        }

        if ($this->storedWithoutItems($stored)) {
            return $lines;
        }

        array_push(
            $lines,
            ...$this->diff(
                $this->sourceRows(SewingExtraWorks::orderLines($source)),
                $this->storedRows($stored->items, $source->isEmptySample()),
                ''
            ),
            ...$this->diff(
                $this->sourceRows(array_map(fn (SourceOrderItem $work) => [$work, true], $source->additionalWorks)),
                $this->storedRows($stored->additionalWorks),
                'доп. работа '
            ),
            ...$this->internalLines($source, $stored),
            ...$this->stitchesLines($source, $stored)
        );

        return $lines;
    }

    /** Желаемая дата — изменение, которое план не задевает: принимается молча. */
    public function silentLines(SourceOrder $source, ProductionOrder $stored): array
    {
        $was = $this->storedDesiredReadyAt($stored);
        $now = $this->desiredReadyAt($source);

        return $was === $now ? [] : ['желаемая дата: ' . $this->date($was) . ' → ' . $this->date($now)];
    }

    /**
     * Подразделение известно, только если заказ записан после этапа 4: у
     * загруженных раньше оно пустое, и считать его изменившимся нельзя.
     */
    private function departmentLine(SourceOrder $source, ProductionOrder $stored): ?string
    {
        if ($stored->onec_department === null || $stored->onec_department === $source->department) {
            return null;
        }

        return 'подразделение: ' . $stored->onec_department . ' → ' . $source->department;
    }

    /**
     * Трудоёмкость «выш» и «лог»: стежки в спецификации или цена логотипа
     * меняются без изменения строк доп. работ (решение пользователя
     * 2026-09-30: «не добавили одну вышивку по 18000 стежков — и весь план
     * летит»). Сравнивается только у пошивных — внутренние заказы бывают
     * только у них.
     *
     * @return string[]
     */
    private function internalLines(SourceOrder $source, ProductionOrder $stored): array
    {
        if (! array_key_exists($source->department, DepartmentMap::MAP)) {
            return [];
        }

        $kinds = [
            SewingExtraWorks::EMBROIDERY => [ProductionOrder::EMBROIDERY_SUFFIX, 'вышивка', 'стежков'],
            SewingExtraWorks::LOGO => [ProductionOrder::LOGO_SUFFIX, 'логотипы', '₽']
        ];

        $lines = [];
        $ready = null;

        foreach ($kinds as $kind => [$suffix, $label, $unit]) {
            $works = $kind === SewingExtraWorks::EMBROIDERY
                ? array_column(SewingExtraWorks::embroideryLines($source), 0)
                : SewingExtraWorks::ofKind($source->additionalWorks, $kind);

            // Внутренний заказ заводится, когда состав понятен. У пустого образца
            // допустимо ожидание разовой цены/количества. Причины
            // считаются лишь при наличии работ: в них запрос истории 1С.
            if ($works !== [] && $ready === null) {
                $findings = $this->findings->of($source);
                $ready = $findings === [] || ($source->isEmptySample() && collect($findings)->every(
                    fn (ManualReviewFinding $finding) => $finding->reason->isClosedByOneTimeCost()
                ));
            }

            $now = $works === [] || ! $ready ? null : SewingExtraWorks::amount($works, $kind);
            $was = $stored->internalOrders
                ->firstWhere('order_number', $stored->order_number . $suffix)
                ?->work_amount;

            if (($was === null ? null : $this->price($was)) === ($now === null ? null : $this->price($now))) {
                continue;
            }

            $lines[] = $label . ': ' . ($this->amount($was) ?? 'нет') . ' → '
                . ($this->amount($now) ?? 'нет') . ' ' . $unit;
        }

        return $lines;
    }

    /**
     * Стежки заказа вышивки меняются в спецификации без изменения строк
     * заказа — а по ним считается длительность.
     *
     * @return string[]
     */
    private function stitchesLines(SourceOrder $source, ProductionOrder $stored): array
    {
        $now = SewingExtraWorks::isEmbroideryOrder($source)
            ? SewingExtraWorks::stitches(SewingExtraWorks::embroideryLines($source))
            : null;
        $was = $stored->work_amount;

        if (($was === null ? null : $this->price($was)) === ($now === null ? null : $this->price($now))) {
            return [];
        }

        return ['вышивка: ' . ($this->amount($was) ?? 'нет') . ' → ' . ($this->amount($now) ?? 'нет') . ' стежков'];
    }

    /**
     * Заказ, у которого нашлись причины разбора, хранится без позиций:
     * номенклатуре без артикула не из чего сделать `Product` (артикул
     * обязателен, решение 2026-08-07). Сравнивать пустой состав с непустым
     * бессмысленно — так каждый импорт объявлял бы такой заказ изменившимся.
     */
    private function storedWithoutItems(ProductionOrder $stored): bool
    {
        return $stored->items->isEmpty() && $stored->additionalWorks->isEmpty();
    }

    /**
     * Для такого заказа изменение — это изменение набора причин разбора.
     *
     * Проставили цену или артикул в 1С — причина уходит, заказ считается
     * изменившимся и переимпортируется уже с позициями. Ничего не трогали —
     * причины те же, и заказ не шумит в каждом прогоне.
     */
    private function reasonsChanged(SourceOrder $source, ProductionOrder $stored): bool
    {
        $fresh = collect($this->findings->of($source))
            ->map(fn (ManualReviewFinding $finding) => $finding->reason->value)
            ->sort()
            ->values()
            ->all();

        $known = $stored->manualReviews
            ->map(fn ($review) => $review->reason->value)
            ->sort()
            ->values()
            ->all();

        return $fresh !== $known;
    }

    private function desiredReadyAt(SourceOrder $source): ?string
    {
        return $source->desiredReadyAt?->format('Y-m-d');
    }

    private function storedDesiredReadyAt(ProductionOrder $stored): ?string
    {
        return $stored->desired_ready_at?->format('Y-m-d');
    }

    /**
     * Строки состава: «название|артикул|характеристика» → количество и цены.
     *
     * @param  array<int, array{0: SourceOrderItem, 1: bool}>  $lines  строка и «пришла из доп. работ»
     * @return array<string, array{quantity: int, prices: string[]}>
     */
    private function sourceRows(array $lines): array
    {
        $rows = [];

        foreach ($lines as [$item, $fromAdditionalWorks]) {
            $key = implode('|', [
                $item->storedName($fromAdditionalWorks),
                $item->sku ?? '',
                $item->characteristicName ?? ProductNameParser::DEFAULT_CHARACTERISTIC
            ]);

            $rows = $this->add($rows, $key, (int) $item->quantity, $this->price($item->comparedCost()));
        }

        return $rows;
    }

    /**
     * @param  Collection<int, \Illuminate\Database\Eloquent\Model>  $stored
     * @return array<string, array{quantity: int, prices: string[]}>
     */
    private function storedRows(Collection $stored, bool $emptySample = false): array
    {
        $rows = [];

        foreach ($stored as $row) {
            // Артикул услуги выдан нами, а цену ей мог назначить НПР — в 1С
            // у неё нет ни того, ни другого, и сравнивать надо как в 1С.
            $ours = str_starts_with($row->product->nomenclature->sku ?? '', ServiceSku::PREFIX);
            $cost = $row->product->actualSewingCost;

            // Цена НПР или файла цен могла выиграть у цены 1С (остаётся
            // большая, решения 2026-09-30 и 2026-10-02) — тогда сравнивать надо
            // с последней ценой из 1С, иначе заказ «менялся» бы в каждом импорте.
            if (! $ours && in_array($cost?->source, [SewingCostSource::HeadProduction, SewingCostSource::File], true)) {
                $cost = $row->product->latestOneCSewingCost ?? $cost;
            }

            $key = implode('|', [
                $row->product->nomenclature->name,
                $ours ? '' : ($row->product->nomenclature->sku ?? ''),
                $row->product->product_characteristic_name
            ]);

            $rows = $this->add(
                $rows,
                $key,
                // Количество образца введено только у нас: в 1С продукции нет.
                $emptySample && $ours && $row->product->nomenclature->name === SourceOrder::SAMPLE_NAME ? 0 : (int) $row->quantity,
                $this->price($ours && $cost?->source !== SewingCostSource::OneC ? null : $cost?->sewing_cost)
            );
        }

        return $rows;
    }

    /**
     * @param  array<string, array{quantity: int, prices: string[]}>  $rows
     * @return array<string, array{quantity: int, prices: string[]}>
     */
    private function add(array $rows, string $key, int $quantity, string $price): array
    {
        $rows[$key] ??= ['quantity' => 0, 'prices' => []];
        $rows[$key]['quantity'] += $quantity;

        if (! in_array($price, $rows[$key]['prices'], true)) {
            $rows[$key]['prices'][] = $price;
            sort($rows[$key]['prices']);
        }

        return $rows;
    }

    /**
     * Строки для окна: добавлена, убрана, изменилось количество или цена.
     *
     * @param  array<string, array{quantity: int, prices: string[]}>  $now
     * @param  array<string, array{quantity: int, prices: string[]}>  $was
     * @return string[]
     */
    private function diff(array $now, array $was, string $prefix): array
    {
        $lines = [];

        foreach ($now as $key => $row) {
            $name = $prefix . $this->name($key);

            if (! isset($was[$key])) {
                $lines[] = '+ ' . $name . ', ' . $row['quantity'] . ' шт.';

                continue;
            }

            if ($was[$key]['quantity'] !== $row['quantity']) {
                $lines[] = $name . ': количество ' . $was[$key]['quantity'] . ' → ' . $row['quantity'];
            }

            if ($was[$key]['prices'] !== $row['prices']) {
                $lines[] = $name . ': цена ' . $this->prices($was[$key]['prices'])
                    . ' → ' . $this->prices($row['prices']);
            }
        }

        foreach (array_diff_key($was, $now) as $key => $row) {
            $lines[] = '− ' . $prefix . $this->name($key) . ', ' . $row['quantity'] . ' шт.';
        }

        return $lines;
    }

    /** «Название|артикул|характеристика» → «Название (артикул), характеристика». */
    private function name(string $key): string
    {
        [$name, $sku, $characteristic] = explode('|', $key);

        return $name
            . ($sku === '' ? '' : ' (' . $sku . ')')
            . ($characteristic === ProductNameParser::DEFAULT_CHARACTERISTIC ? '' : ', ' . $characteristic);
    }

    /** @param  string[]  $prices */
    private function prices(array $prices): string
    {
        return implode(' / ', array_map(fn (string $price) => $price === '' ? 'нет' : (string) (float) $price, $prices));
    }

    /**
     * Цена в подписи строки — точечная правка расценки в 1С считается
     * изменением заказа (решение пользователя 2026-09-21). Сравнивается
     * строкой с двумя знаками: в 1С это numeric(15,2), у нас decimal, и
     * сравнение вещественных чисел здесь дало бы ложные срабатывания.
     * Пустая цена и ноль — одно и то же: импортёр нулевую цену не хранит.
     */
    private function price(int|float|string|null $cost): string
    {
        if ($cost === null) {
            return '';
        }

        return number_format((float) $cost, 2, '.', '');
    }

    /** Трудоёмкость для окна: 4 153 842, у логотипов с копейками — 12,5. */
    private function amount(int|float|string|null $amount): ?string
    {
        if ($amount === null) {
            return null;
        }

        $amount = round((float) $amount, 2);
        $decimals = $amount == floor($amount) ? 0 : 2;

        return number_format($amount, $decimals, ',', ' ');
    }

    private function date(?string $date): string
    {
        return $date === null ? 'нет' : implode('.', array_reverse(explode('-', $date)));
    }
}
