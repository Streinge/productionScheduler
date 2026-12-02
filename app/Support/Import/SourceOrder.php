<?php

namespace App\Support\Import;

use Carbon\CarbonImmutable;

final class SourceOrder
{
    public const SAMPLE_NAME = 'Образец';

    /**
     * @param  SourceOrderItem[]  $items
     * @param  SourceOrderItem[]  $additionalWorks
     * @param  bool               $isExecuted  реквизит 1С «Заказ исполнен». В обычном
     *                                         импорте всегда false — исполненные туда не
     *                                         попадают; нужен чтению по ключу, где отбора
     *                                         по этому признаку нет
     * @param  array<int, array{sku: string, table: string, line: string}>  $costProblems
     *         артикулы, цену которых `OrderPricing` не определил по файлам цен
     * @param  array<string, float>  $amzCosts  артикул → цена потока АМЗ из файла
     * @param  bool  $approvedBySalesHead  галочка НОП из 1С, независимо от даты утверждения
     * @param  bool  $isSample  галочка 1С «ЗаказОбразцов»; исходные строки продукции не подменяет
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly int $orderYear,
        public readonly CarbonImmutable $documentAt,
        public readonly string $department,
        public readonly string $counterparty,
        public readonly ?CarbonImmutable $desiredReadyAt,
        public readonly ?CarbonImmutable $approvedBySalesHeadAt,
        public readonly ?string $responsibleGuid,
        public readonly ?string $responsibleName,
        public readonly array $items,
        public readonly array $additionalWorks,
        public readonly bool $isExecuted = false,
        public readonly array $costProblems = [],
        public readonly array $amzCosts = [],
        public readonly bool $approvedBySalesHead = false,
        public readonly bool $isSample = false
    ) {}

    /**
     * @param  SourceOrderItem[]  $items
     * @param  array<int, array{sku: string, table: string, line: string}>  $costProblems
     * @param  array<string, float>  $amzCosts
     */
    public function withPricing(array $items, array $costProblems, array $amzCosts): self
    {
        return new self(
            orderNumber: $this->orderNumber,
            orderYear: $this->orderYear,
            documentAt: $this->documentAt,
            department: $this->department,
            counterparty: $this->counterparty,
            desiredReadyAt: $this->desiredReadyAt,
            approvedBySalesHeadAt: $this->approvedBySalesHeadAt,
            responsibleGuid: $this->responsibleGuid,
            responsibleName: $this->responsibleName,
            items: $items,
            additionalWorks: $this->additionalWorks,
            isExecuted: $this->isExecuted,
            costProblems: $costProblems,
            amzCosts: $amzCosts,
            approvedBySalesHead: $this->approvedBySalesHead,
            isSample: $this->isSample
        );
    }

    /**
     * @return string[]
     */
    public function costProblemSkus(): array
    {
        return array_values(array_unique(array_column($this->costProblems, 'sku')));
    }

    public function key(): string
    {
        return $this->orderYear . '/' . $this->orderNumber;
    }

    /** Отпечаток исходных полей 1С для сброса ручных дат; цены файлов исключены. */
    public function manualScheduleSignature(): string
    {
        $rows = fn (array $items) => collect($items)->map(function (SourceOrderItem $item) {
            $row = get_object_vars($item);
            unset($row['resolvedCost'], $row['resolvedSource']);
            return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        })->sort()->values()->all();
        return hash('sha256', json_encode([
            $this->orderNumber, $this->orderYear, $this->documentAt->getTimestamp(),
            $this->department, $this->counterparty, $this->desiredReadyAt?->format('Y-m-d'),
            $this->approvedBySalesHeadAt?->format('Y-m-d'), $this->approvedBySalesHead,
            $this->responsibleGuid, $this->responsibleName, $this->isExecuted, $this->isSample,
            $rows($this->items), $rows($this->additionalWorks),
        ], JSON_UNESCAPED_UNICODE));
    }

    public function withDepartment(string $department): self
    {
        return new self(
            orderNumber: $this->orderNumber,
            orderYear: $this->orderYear,
            documentAt: $this->documentAt,
            department: $department,
            counterparty: $this->counterparty,
            desiredReadyAt: $this->desiredReadyAt,
            approvedBySalesHeadAt: $this->approvedBySalesHeadAt,
            responsibleGuid: $this->responsibleGuid,
            responsibleName: $this->responsibleName,
            items: $this->items,
            additionalWorks: $this->additionalWorks,
            isExecuted: $this->isExecuted,
            costProblems: $this->costProblems,
            amzCosts: $this->amzCosts,
            approvedBySalesHead: $this->approvedBySalesHead,
            isSample: $this->isSample
        );
    }

    /**
     * @return string[]
     */
    public function workNames(): array
    {
        return array_map(
            fn (SourceOrderItem $item) => $item->nomenclatureName,
            $this->allItems()
        );
    }

    public function isEmptySample(): bool
    {
        return $this->isSample && $this->items === [];
    }

    /**
     * @return SourceOrderItem[]
     */
    public function allItems(): array
    {
        return array_values(array_merge($this->items, $this->additionalWorks));
    }

    public function hasFractionalQuantity(): bool
    {
        foreach ($this->allItems() as $item) {
            if ($item->hasFractionalQuantity()) {
                return true;
            }
        }

        return false;
    }

    public function totalSewingCost(): ?float
    {
        if ($this->items === []) {
            return null;
        }

        $total = 0.0;

        foreach ($this->items as $item) {
            if ($item->sewingCost === null) {
                return null;
            }

            $total += $item->sewingCost * $item->quantity;
        }

        return $total;
    }
}
