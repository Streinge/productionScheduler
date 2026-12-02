<?php

namespace App\Support\Import;

use App\Support\DepartmentMap;

/**
 * Доп. работы пошивного заказа — вышивка и логотипы, которые уходят во
 * внутренние заказы «…выш» и «…лог» (решение пользователя 2026-09-29).
 *
 * Трудоёмкость: вышивка — стежки спецификации на изделие × количество строки,
 * логотип — цена строки × количество строки (строка — одно место логотипа,
 * её количество — число изделий). Без спецификации, стежков или цены
 * трудозатраты не посчитать — работа не годится, заказ уходит к НПР.
 */
final class SewingExtraWorks
{
    public const EMBROIDERY = 'embroidery';
    public const LOGO = 'logo';

    /** «Услуги по пошиву» разбираются отдельно — разовой стоимостью (3.1б). */
    public static function isSewingService(SourceOrderItem $item): bool
    {
        return str_contains(mb_strtolower($item->nomenclatureName), DepartmentMap::SEWING_SERVICE_WORD);
    }

    public static function kind(SourceOrderItem $work): ?string
    {
        $name = mb_strtolower($work->nomenclatureName);

        foreach (DepartmentMap::EMBROIDERY_WORDS as $word) {
            if (str_contains($name, $word)) {
                return self::EMBROIDERY;
            }
        }

        foreach (DepartmentMap::LOGO_WORDS as $word) {
            if (str_contains($name, $word)) {
                return self::LOGO;
            }
        }

        return null;
    }

    /**
     * Логотип при выключенном участке логотипов не планируется и на разбор
     * заказ не отправляет (решение пользователя 2026-10-02).
     */
    public static function isIgnored(SourceOrderItem $work, bool $fromAdditionalWorks = true): bool
    {
        return ! DepartmentMap::logoEnabled()
            && ($fromAdditionalWorks || $work->isService)
            && self::kind($work) === self::LOGO;
    }

    /** Что мешает посчитать работу; null — годится. */
    public static function problem(SourceOrderItem $work): ?string
    {
        if (self::isIgnored($work)) {
            return null;
        }

        $kind = self::kind($work);

        if ($kind === null) {
            return $work->nomenclatureName . ' — непонятная работа';
        }

        if ($work->specificationLabel() === null) {
            return $work->nomenclatureName . ' — нет спецификации';
        }

        if ($kind === self::EMBROIDERY && $work->stitches === null) {
            return $work->nomenclatureName . ' — в спецификации нет числа стежков';
        }

        if ($kind === self::LOGO && $work->sewingCost === null) {
            return $work->nomenclatureName . ' — нет цены';
        }

        return null;
    }

    /**
     * @param  SourceOrderItem[]  $works
     * @return SourceOrderItem[]
     */
    public static function ofKind(array $works, string $kind): array
    {
        return array_values(array_filter(
            $works,
            fn (SourceOrderItem $work) => ! self::isSewingService($work)
                && ! self::isIgnored($work)
                && self::kind($work) === $kind
        ));
    }

    public static function isEmbroidery(SourceOrderItem $item): bool
    {
        return ! self::isSewingService($item) && self::kind($item) === self::EMBROIDERY;
    }

    /**
     * Вышивка в «Продукции» — только услуга «вышив…» или шеврон: материал
     * «Флизелин для вышивки» вышивкой не считается (решение пользователя
     * 2026-10-02).
     */
    public static function isEmbroideryProduct(SourceOrderItem $item): bool
    {
        return self::isEmbroidery($item)
            && ($item->isService || str_contains(mb_strtolower($item->nomenclatureName), DepartmentMap::CHEVRON_WORD));
    }

    /**
     * Шеврон без стежков — носитель вышивки, а не вышивка: стежки у него в
     * доп. работе, сам он в длительность не входит (решение пользователя
     * 2026-10-02).
     */
    public static function isCarrier(SourceOrderItem $item): bool
    {
        return self::isEmbroideryProduct($item) && ! $item->isService && $item->stitches === null;
    }

    /** Строка «Продукции», стежки которой входят в длительность. */
    public static function countsStitches(SourceOrderItem $item): bool
    {
        return self::isEmbroideryProduct($item) && ! self::isCarrier($item);
    }

    /**
     * Вышивка заказа из обеих табличных частей (решения пользователя
     * 2026-10-02): строка «Продукции», повторяющая доп. работу — та же
     * спецификация и то же количество, — считается один раз; все остальные
     * складываются («Шеврон ×1500 + рамка ×750 + шеврон без рамки ×200» —
     * сумма трёх длительностей).
     *
     * @return array<int, array{0: SourceOrderItem, 1: bool}> строка и «пришла
     *                                                       из доп. работ»
     */
    public static function embroideryLines(SourceOrder $order): array
    {
        $works = array_values(array_filter($order->additionalWorks, fn (SourceOrderItem $work) => self::isEmbroidery($work)));
        $unmatched = $works;
        $lines = [];

        foreach ($order->items as $item) {
            if (! self::countsStitches($item)) {
                continue;
            }

            foreach ($unmatched as $index => $work) {
                if ($work->specificationLabel() !== null
                    && $work->specificationLabel() === $item->specificationLabel()
                    && $work->quantity === $item->quantity
                ) {
                    unset($unmatched[$index]);

                    continue 2;
                }
            }

            $lines[] = [$item, false];
        }

        foreach ($works as $work) {
            $lines[] = [$work, true];
        }

        return $lines;
    }

    /**
     * Строки «Продукции» пошивного заказа, которые не пошив: вышивка уходит в
     * «…выш», логотип при выключенном участке не планируется (решение
     * пользователя 2026-10-02: «706 — создаёшь выш, лого игнорируешь»).
     */
    public static function isAsideFromSewing(SourceOrderItem $item): bool
    {
        return self::isEmbroideryProduct($item) || self::isIgnored($item, false);
    }

    /**
     * Позиции заказа, как они пишутся к нам и сравниваются с 1С.
     *
     * Пошивной цех — «Продукция» без вышивки и игнорируемых логотипов.
     * Заказ вышивки — строки вышивки из обеих табличных частей (повтор один
     * раз) и остальная «Продукция» без логотипов. Остальные — «Продукция»
     * как есть.
     *
     * @return array<int, array{0: SourceOrderItem, 1: bool}> строка и «пришла
     *                                                       из доп. работ»
     */
    public static function orderLines(SourceOrder $order): array
    {
        if ($order->isEmptySample()) {
            // Только локальная позиция для плана. Ноль означает, что количество
            // ещё не введено НПР; до разбора сборка плана запрещена.
            return [[new SourceOrderItem(SourceOrder::SAMPLE_NAME, null, null, 0, null, true), false]];
        }
        if (array_key_exists($order->department, DepartmentMap::MAP)) {
            return array_values(array_map(
                fn (SourceOrderItem $item) => [$item, false],
                array_filter($order->items, fn (SourceOrderItem $item) => ! self::isAsideFromSewing($item))
            ));
        }

        if (self::isEmbroideryOrder($order)) {
            // Шеврон-носитель остаётся позицией заказа: это то, что вышивают.
            $rest = array_map(
                fn (SourceOrderItem $item) => [$item, false],
                array_filter(
                    $order->items,
                    fn (SourceOrderItem $item) => ! self::isIgnored($item, false) && ! self::countsStitches($item)
                )
            );

            return [...self::embroideryLines($order), ...array_values($rest)];
        }

        return array_map(fn (SourceOrderItem $item) => [$item, false], $order->items);
    }

    /** Заказ «Логотипы, печать, вышивка», который ложится на участок вышивки. */
    public static function isEmbroideryOrder(SourceOrder $order): bool
    {
        return $order->department === DepartmentMap::LOGO_DEPARTMENT && self::embroideryLines($order) !== [];
    }

    /**
     * Стежки вышивки: стежки спецификации на изделие × количество строки.
     *
     * @param  array<int, array{0: SourceOrderItem, 1: bool}>  $lines
     */
    public static function stitches(array $lines): float
    {
        return self::amount(array_column($lines, 0), self::EMBROIDERY);
    }

    /**
     * Трудоёмкость в единицах участка: стежки у вышивки, рубли у логотипов.
     *
     * @param  SourceOrderItem[]  $works  работы одного вида, все годные
     */
    public static function amount(array $works, string $kind): float
    {
        $amount = 0.0;

        foreach ($works as $work) {
            $perItem = $kind === self::EMBROIDERY ? (float) $work->stitches : (float) $work->sewingCost;
            $amount += $perItem * $work->quantity;
        }

        return $amount;
    }
}
