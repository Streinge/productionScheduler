<?php

namespace App\Support\Export;

use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\ProductNameParser;
use Carbon\CarbonImmutable;

/**
 * Строки выгрузки плана одного участка для начальника цеха (пункт J).
 *
 * Только содержимое, без оформления: XLSX и PDF строятся из одних и тех же
 * строк, поэтому что именно попадает в таблицу, проверяется тестами отдельно
 * от шрифтов и ширин.
 *
 * Состав колонок задан пользователем 2026-09-27: номер заказа, контрагент,
 * изделие с характеристикой, количество, дата начала, дата отгрузки,
 * менеджер, отметка вышивки или логотипа.
 */
final class SectionScheduleRows
{
    /** Слова, по которым доп. работа считается нанесением логотипа. */
    public const LOGO_WORDS = ['логотип', 'нанесение', 'шелкотрансфер'];

    /**
     * Заказы участка из действующего плана, по порядку очереди.
     *
     * @return array<int, array{orderNumber: string, counterparty: string, item: string, quantity: int, startAt: string, readyAt: string, manager: string, works: string}>
     */
    public function of(ProductionPlan $plan, WorkshopSection $section): array
    {
        $lines = collect($plan->contents_plan ?? [])
            ->filter(fn (array $line) => $line['productionOrderId'] !== null
                && $line['workshopSectionId'] === $section->id
                && $line['position'] !== null)
            ->sortBy('position')
            ->values();

        // Доп. работ в документе плана нет — они читаются из заказов одним
        // запросом на всю выгрузку, а не запросом на каждую строку.
        $orders = ProductionOrder::query()
            ->with('additionalWorks.product.nomenclature')
            ->whereKey($lines->pluck('productionOrderId'))
            ->get()
            ->keyBy('id');

        return $lines
            ->map(fn (array $line) => [
                'orderNumber' => (string) $line['orderNumber'],
                'counterparty' => (string) $line['counterparty'],
                'item' => $this->item($line['item']),
                'quantity' => (int) $line['item']['quantity'],
                'startAt' => $this->date($line['sewingStartAt']),
                'readyAt' => $this->date($line['readyAt']),
                'manager' => (string) $line['managerName'],
                'works' => $this->works($orders->get($line['productionOrderId']))
            ])
            ->all();
    }

    /**
     * «Китель парадный "Кадет", тёмно-синий/красный» — название уже без
     * размера, характеристика тоже: так их кладёт в план сборщик.
     *
     * @param  array{name: string, characteristic: string}  $item
     */
    private function item(array $item): string
    {
        // «Базовая» — наше служебное «характеристики нет», начальнику цеха оно
        // ничего не говорит.
        $none = ['', ProductNameParser::DEFAULT_CHARACTERISTIC];

        return in_array($item['characteristic'], $none, true)
            ? $item['name']
            : $item['name'] . ', ' . $item['characteristic'];
    }

    /**
     * Дата без времени (решение пользователя). Момент в плане записан с зоной;
     * `format` берёт его стенные часы, поэтому дата не уезжает на сутки.
     */
    private function date(?string $iso): string
    {
        return $iso === null ? '' : CarbonImmutable::parse($iso)->format('d.m.Y');
    }

    /**
     * Отметка по названиям строк ТЧ «Дополнительные работы»: те же корни
     * вышивки, что в разборе подразделения «Логотипы, печать, вышивка».
     *
     * Каждая строка классифицируется отдельно, и вышивка проверяется первой —
     * как в том правиле: «Вышивка логотипа на груди» это вышивка, а не
     * вышивка и логотип сразу. При выключенном участке логотипов логотип не
     * отмечается (решение пользователя 2026-10-02).
     */
    private function works(?ProductionOrder $order): string
    {
        if ($order === null) {
            return '';
        }

        $embroidery = false;
        $logo = false;

        foreach ($order->additionalWorks as $work) {
            $name = mb_strtolower((string) $work->product?->nomenclature?->name);

            if ($this->mentions($name, DepartmentMap::EMBROIDERY_WORDS)) {
                $embroidery = true;
            } elseif (DepartmentMap::logoEnabled() && $this->mentions($name, self::LOGO_WORDS)) {
                $logo = true;
            }
        }

        if ($embroidery && $logo) {
            return 'Вышивка, логотип';
        }

        return $embroidery ? 'Вышивка' : ($logo ? 'Логотип' : '');
    }

    /**
     * @param  string[]  $words
     */
    private function mentions(string $name, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }
}
