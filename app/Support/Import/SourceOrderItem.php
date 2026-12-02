<?php

namespace App\Support\Import;

use App\Enums\SewingCostSource;

final class SourceOrderItem
{
    /**
     * @param bool $isService Реквизит «Услуга» номенклатуры 1С, а не догадка по
     *                        названию. По названию отличить нельзя: «Флизелин
     *                        для вышивки» и «Шелкотрансфер» — материалы, а
     *                        «Куртка зимняя индивидуальный пошив» — изделие с
     *                        артикулом. По умолчанию false: источник, который
     *                        признака не знает, отдаёт позицию как изделие, и
     *                        та уходит на разбор НПР, а не получает молча
     *                        выдуманный артикул услуги.
     * @param int|null $stitches Стежков на одно изделие — реквизит спецификации
     *                        «СкоростьИКоличествоСтежков»; null — спецификации
     *                        нет или число из текста не достать.
     * @param float|null $resolvedCost Цена, подставленная `OrderPricing`: из
     *                        файла цен либо самая маленькая цена артикула в 1С.
     *                        `sewingCost` при этом остаётся сырой ценой 1С.
     */
    public function __construct(
        public readonly string $nomenclatureName,
        public readonly ?string $sku,
        public readonly ?string $characteristicName,
        public readonly float $quantity,
        public readonly ?float $sewingCost,
        public readonly bool $isService = false,
        public readonly ?string $specificationName = null,
        public readonly ?string $specificationGuid = null,
        public readonly ?int $stitches = null,
        public readonly ?float $resolvedCost = null,
        public readonly ?SewingCostSource $resolvedSource = null
    ) {}

    public function withResolvedCost(float $cost, SewingCostSource $source): self
    {
        return new self(
            nomenclatureName: $this->nomenclatureName,
            sku: $this->sku,
            characteristicName: $this->characteristicName,
            quantity: $this->quantity,
            sewingCost: $this->sewingCost,
            isService: $this->isService,
            specificationName: $this->specificationName,
            specificationGuid: $this->specificationGuid,
            stitches: $this->stitches,
            resolvedCost: $cost,
            resolvedSource: $source
        );
    }

    /** Цена, которая пишется изделию и идёт в план. */
    public function storedCost(): ?float
    {
        return $this->resolvedCost ?? $this->sewingCost;
    }

    /**
     * Цена для сравнения «изменился ли заказ» — сырая цена 1С, а подставленная
     * только там, где в 1С пусто. Иначе заказ с ценой из файла объявлялся бы
     * изменившимся в каждом импорте.
     */
    public function comparedCost(): ?float
    {
        return $this->sewingCost ?? $this->resolvedCost;
    }

    public function hasFractionalQuantity(): bool
    {
        return $this->quantity !== floor($this->quantity);
    }

    /**
     * Название, под которым позиция хранится у нас.
     *
     * К названию номенклатуры приклеивается подпись спецификации — иначе две
     * строки «Нанесение логотипа — 12» в одном заказе склеятся в одну (у нас
     * `unique(заказ, продукт)`), а это два разных логотипа.
     *
     * Когда подпись берётся:
     *
     * - **строка доп. работ** — всегда;
     * - **строка «Продукции»** — только если это услуга. У изделия подпись
     *   была бы мусором: спецификация там дублирует название с размером
     *   («Костюм "Дока-3" СТ р.48-50/170-176 (т.синий/желтый)»), а повтор
     *   означает то же изделие того же размера. Услуги же в 1С кладут в обе
     *   табличные части как придётся: в базе есть заказы, где подпись
     *   логотипа стоит именно в «Продукции» («логотип Автокомплект»,
     *   «РУБЛЕВКА»), а строки доп. работ идут вовсе без неё.
     *
     * @param bool $fromAdditionalWorks строка пришла из ТЧ «ДополнительныеРаботы»
     */
    public function storedName(bool $fromAdditionalWorks): string
    {
        $withSpecification = $fromAdditionalWorks || $this->isService;

        $specification = $withSpecification ? $this->specificationLabel() : null;

        if ($specification === null) {
            return $this->nomenclatureName;
        }

        return $this->nomenclatureName . ' ' . $specification;
    }

    public function specificationLabel(): ?string
    {
        if ($this->specificationName !== null) {
            return $this->specificationName;
        }

        return $this->specificationGuid;
    }
}
