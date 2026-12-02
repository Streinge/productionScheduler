<?php

namespace App\Support\Import;

use App\Enums\ManualReviewReason;
use App\Support\DepartmentMap;
use Illuminate\Support\Str;

final class ManualReviewScanner
{
    public const DETAILS_LIMIT = 250;

    /**
     * @return ManualReviewFinding[]
     */
    public function scan(SourceOrder $order): array
    {
        if ($order->allItems() === [] && ! $order->isEmptySample()) {
            return [new ManualReviewFinding(ManualReviewReason::EmptyTableParts, null)];
        }

        $findings = [];

        if ($order->isEmptySample()) {
            $findings[] = new ManualReviewFinding(ManualReviewReason::SampleWithoutProducts, null);
        }

        // Заказ из одних дополнительных работ планировать нечем: стоимость
        // пошива считается только по «Продукции», и в план такой заказ не
        // попадает — с ним разбирается начальник производства.
        $sewingDepartment = array_key_exists($order->department, DepartmentMap::MAP);
        $embroideryOrder = SewingExtraWorks::isEmbroideryOrder($order);
        $plannedLines = SewingExtraWorks::orderLines($order);
        $planned = array_column($plannedLines, 0);

        if ($sewingDepartment && $planned === [] && SewingExtraWorks::embroideryLines($order) !== []) {
            // Одна вышивка в пошивном цехе: на пошивной участок её не
            // поставить, а перенести на вышивку план не даст — подразделение
            // правят в 1С (решение пользователя 2026-10-02).
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::EmbroideryInSewingDepartment,
                $this->details($order->workNames())
            );
        } elseif ($planned === [] && ! $embroideryOrder) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::NoProducts,
                $this->details($order->workNames())
            );
        }

        // Вышивке артикул и цена не нужны — она считается стежками; логотип
        // при выключенном участке не планируется вовсе.
        $skipsSku = fn (SourceOrderItem $item, bool $fromAdditionalWorks) => SewingExtraWorks::isIgnored($item, $fromAdditionalWorks)
            || (($sewingDepartment || $embroideryOrder) && ($fromAdditionalWorks
                ? SewingExtraWorks::isEmbroidery($item)
                : SewingExtraWorks::isEmbroideryProduct($item)));

        $fractional = [];
        $withoutServiceSku = [];
        $withoutSku = [];
        $worksWithoutSku = [];

        $all = [
            ...array_map(fn (SourceOrderItem $item) => [$item, false], $order->items),
            ...array_map(fn (SourceOrderItem $work) => [$work, true], $order->additionalWorks)
        ];

        foreach ($all as [$item, $fromAdditionalWorks]) {
            if ($item->hasFractionalQuantity() && ! SewingExtraWorks::isIgnored($item, $fromAdditionalWorks)) {
                $fractional[] = $item->nomenclatureName . ' — ' . $item->quantity;
            }

            if ($skipsSku($item, $fromAdditionalWorks)) {
                continue;
            }

            if ($item->sku === null) {
                if (! $item->isService) {
                    if ($fromAdditionalWorks) {
                        $worksWithoutSku[] = $item->nomenclatureName;
                    } else {
                        $withoutSku[] = $item->nomenclatureName;
                    }
                } elseif ($item->sewingCost === null) {
                    $withoutServiceSku[] = $item->nomenclatureName;
                }
            }
        }

        if ($worksWithoutSku !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::AdditionalWorkMissingSku,
                $this->details($worksWithoutSku)
            );
        }

        $withoutPrice = [];
        $priceInFiles = $order->costProblemSkus();

        foreach ($plannedLines as [$item, $fromAdditionalWorks]) {
            if ($order->isEmptySample() && ! $fromAdditionalWorks) {
                continue;
            }
            if ($skipsSku($item, $fromAdditionalWorks)) {
                continue;
            }

            if ($item->storedCost() === null && ! in_array(trim($item->sku ?? ''), $priceInFiles, true)) {
                $withoutPrice[] = $item->nomenclatureName;
            }
        }

        if ($fractional !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::FractionalQuantity,
                $this->details($fractional)
            );
        }

        if ($withoutSku !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::MissingSku,
                $this->details($withoutSku)
            );
        }

        if ($withoutServiceSku !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::ServiceWithoutSku,
                $this->details($withoutServiceSku)
            );
        }

        if ($withoutPrice !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::MissingPrice,
                $this->details($withoutPrice)
            );
        }

        if ($order->costProblems !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::FileSewingCostUnresolved,
                implode("\n", array_column($order->costProblems, 'line'))
            );
        }

        $mixed = $this->mixedProducts($order);

        if ($mixed !== []) {
            $findings[] = new ManualReviewFinding(
                ManualReviewReason::MixedProducts,
                $this->details($mixed)
            );
        }

        if ($order->department === DepartmentMap::LOGO_DEPARTMENT) {
            $unclear = $this->unclearLogoWorks($order);

            if ($unclear !== []) {
                $findings[] = new ManualReviewFinding(
                    ManualReviewReason::LogoWorkUnclear,
                    $this->details($unclear)
                );
            }
        }

        if (array_key_exists($order->department, DepartmentMap::MAP)) {
            $services = $this->sewingServices($order);

            if ($services !== []) {
                $findings[] = new ManualReviewFinding(
                    ManualReviewReason::SewingWithExtraWorks,
                    $this->details($services)
                );
            }

            $unclear = $this->unclearExtraWorks($order);

            if ($unclear !== []) {
                $findings[] = new ManualReviewFinding(
                    ManualReviewReason::ExtraWorkUnclear,
                    $this->details($unclear)
                );
            }
        }

        return $findings;
    }

    /**
     * Заказ «Логотипы, печать, вышивка» годится в план только в понятных
     * случаях (решение пользователя 2026-09-29, со слов бухгалтера):
     * вышивка — доп. работа «вышив…»/«шеврон» со спецификацией, на шевроне
     * или на изделии; логотип — доп. работа «лого…» со спецификацией на
     * изделии либо продукция-этикетка со спецификацией. Без спецификации
     * трудозатраты не посчитать; всё непонятное — к НПР.
     *
     * При выключенном участке логотипов логотипы и этикетки пропускаются:
     * заказ планируется по одной вышивке (решение пользователя 2026-10-02).
     *
     * @return string[] что именно не так
     */
    private function unclearLogoWorks(SourceOrder $order): array
    {
        $problems = [];
        $embroidery = false;
        $logo = false;
        $chevron = false;
        $logoEnabled = DepartmentMap::logoEnabled();

        foreach ($order->additionalWorks as $work) {
            $name = mb_strtolower($work->nomenclatureName);
            $hasSpecification = $work->specificationLabel() !== null;

            if ($this->containsAny($name, DepartmentMap::EMBROIDERY_WORDS)) {
                // Вышивка считается стежками спецификации: без них — к НПР.
                $problem = SewingExtraWorks::problem($work);

                if ($problem === null) {
                    $embroidery = true;
                } else {
                    $problems[] = $problem;
                }

                continue;
            } elseif ($this->containsAny($name, DepartmentMap::LOGO_WORDS)) {
                if (! $logoEnabled) {
                    continue;
                }

                $logo = $logo || $hasSpecification;
            } else {
                $problems[] = $work->nomenclatureName . ' — непонятная работа';
                continue;
            }

            if (!$hasSpecification) {
                $problems[] = $work->nomenclatureName . ' — нет спецификации';
            }
        }

        foreach ($order->items as $item) {
            $name = mb_strtolower($item->nomenclatureName);

            if (! $logoEnabled
                && ! $this->containsAny($name, DepartmentMap::EMBROIDERY_WORDS)
                && $this->containsAny($name, [...DepartmentMap::LOGO_WORDS, DepartmentMap::LABEL_WORD])
            ) {
                continue;
            }

            if (str_contains($name, DepartmentMap::LABEL_WORD)) {
                if ($item->specificationLabel() === null) {
                    $problems[] = $item->nomenclatureName . ' — нет спецификации';
                } else {
                    $logo = true;
                }
            } elseif (SewingExtraWorks::isEmbroideryProduct($item)) {
                // Вышивка и шеврон в «Продукции» — обычный заказ вышивки,
                // если в спецификации есть стежки; шеврон без стежков —
                // носитель, его вышивка в доп. работах (решения пользователя
                // 2026-10-02).
                $chevron = $chevron || str_contains($name, DepartmentMap::CHEVRON_WORD);

                if (SewingExtraWorks::isCarrier($item)) {
                    continue;
                }

                $problem = SewingExtraWorks::problem($item);

                if ($problem === null) {
                    $embroidery = true;
                } else {
                    $problems[] = $problem;
                }
            } elseif ($this->containsAny($name, DepartmentMap::LOGO_WORDS)) {
                $problems[] = $item->nomenclatureName . ' — работа в «Продукции», а не в доп. работах';
            }
        }

        if ($chevron && $logo) {
            $problems[] = 'шеврон с логотипом — у логотипов шевронов не бывает';
        }

        if ($embroidery && $logo) {
            $problems[] = 'в одном заказе и вышивка, и логотип';
        }

        if (!$embroidery && !$logo && $problems === []) {
            $problems[] = 'нет вышивки или логотипа со спецификацией';
        }

        return $problems;
    }

    /**
     * «Услуги по пошиву» в заказе пошивного цеха — к НПР, закрываются разовой
     * стоимостью (решение пользователя 2026-09-29, для любого пошивного цеха).
     *
     * @return string[]
     */
    private function sewingServices(SourceOrder $order): array
    {
        $found = [];

        foreach ($order->allItems() as $item) {
            if (SewingExtraWorks::isSewingService($item)) {
                $found[] = $item->nomenclatureName;
            }
        }

        return $found;
    }

    /**
     * Остальные доп. работы пошивного заказа уходят во внутренние заказы
     * вышивки и логотипов; не посчитать трудозатраты — к НПР.
     *
     * @return string[]
     */
    private function unclearExtraWorks(SourceOrder $order): array
    {
        $problems = [];

        // Вышивка в «Продукции» пошивного заказа тоже уходит в «…выш».
        $embroideryItems = array_filter($order->items, fn (SourceOrderItem $item) => SewingExtraWorks::countsStitches($item));

        foreach ([...$order->additionalWorks, ...$embroideryItems] as $work) {
            if (SewingExtraWorks::isSewingService($work)) {
                continue;
            }

            $problem = SewingExtraWorks::problem($work);

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * @param  string[]  $words
     */
    private function containsAny(string $lowered, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($lowered, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Заказ обязан быть одним изделием: один артикул, отличаются только
     * размеры и цвета.
     *
     * Разные артикулы («костюм + галстук») — ошибка менеджера: заказ уходит
     * к начальнику производства, а разделяют его в 1С (решение пользователя
     * 2026-09-21). Разные цвета одного артикула допускаются (решение
     * 2026-10-05): шапки и платки заказывают по 2–3 штуки в цвете, делить
     * такой заказ на семь заявок бессмысленно. В плане у него пустая
     * характеристика.
     *
     * Услуги в проверке не участвуют — артикула у них нет вовсе, а «Нанесение
     * логотипа» в «Продукции» сопутствует пошиву, а не спорит с ним.
     *
     * @return string[] что именно разъехалось
     */
    private function mixedProducts(SourceOrder $order): array
    {
        $skus = [];

        foreach ($order->items as $item) {
            // Вышивка — не изделие, а логотип при выключенном участке не
            // планируется: однородность они не нарушают.
            if ($item->isService || SewingExtraWorks::isAsideFromSewing($item)) {
                continue;
            }

            $skus[$item->sku ?? ''] = true;
        }

        if (count($skus) < 2) {
            return [];
        }

        return ['артикулы: ' . implode(', ', array_map(
            fn (string $sku) => $sku === '' ? 'без артикула' : $sku,
            array_keys($skus)
        ))];
    }

    /**
     * @param  string[]  $names
     */
    private function details(array $names): string
    {
        return Str::limit(implode('; ', array_unique($names)), self::DETAILS_LIMIT);
    }
}
