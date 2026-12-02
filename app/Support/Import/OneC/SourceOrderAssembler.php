<?php

namespace App\Support\Import\OneC;

use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Illuminate\Support\Collection;
use RuntimeException;

final class SourceOrderAssembler
{
    /**
     * @param  iterable<object>  $headerRows
     * @param  iterable<object>  $itemRows
     * @param  iterable<object>  $workRows
     * @return Collection<int, SourceOrder>
     */
    public function assemble(iterable $headerRows, iterable $itemRows, iterable $workRows): Collection
    {
        $items = $this->groupItems($itemRows);
        $additionalWorks = $this->groupItems($workRows);

        $orders = new Collection();

        foreach ($headerRows as $row) {
            $documentRef = OneCValue::guid($row->document_ref);
            $documentAt = OneCValue::date($row->document_at);
            $orderNumber = OneCValue::text($row->order_number);

            if ($documentAt === null) {
                throw new RuntimeException("Заказ «{$orderNumber}» пришёл из 1С без даты документа");
            }

            $orders->push(new SourceOrder(
                orderNumber: $orderNumber,
                orderYear: $documentAt->year,
                documentAt: $documentAt,
                department: OneCValue::text($row->department),
                counterparty: OneCValue::text($row->counterparty),
                desiredReadyAt: OneCValue::date($row->desired_ready_at),
                approvedBySalesHeadAt: OneCValue::date($row->approved_by_sales_head_at),
                responsibleGuid: OneCValue::guid($row->responsible_ref),
                responsibleName: OneCValue::text($row->responsible_name) ?: null,
                items: $items[$documentRef] ?? [],
                additionalWorks: $additionalWorks[$documentRef] ?? [],
                isExecuted: OneCValue::flag($row->is_executed),
                approvedBySalesHead: OneCValue::flag($row->approved_by_sales_head),
                isSample: OneCValue::flag($row->is_sample)
            ));
        }

        return $orders;
    }

    /**
     * @param  iterable<object>  $itemRows
     * @return array<string, SourceOrderItem[]>
     */
    private function groupItems(iterable $itemRows): array
    {
        $items = [];

        foreach ($itemRows as $row) {
            $documentRef = OneCValue::guid($row->document_ref);

            $items[$documentRef][] = new SourceOrderItem(
                nomenclatureName: OneCValue::text($row->nomenclature_name),
                sku: OneCValue::text($row->sku) ?: null,
                characteristicName: OneCValue::text($row->characteristic_name) ?: null,
                quantity: OneCValue::amount($row->quantity) ?? 0.0,
                sewingCost: $this->sewingCost($row->sewing_cost),
                isService: OneCValue::flag($row->is_service),
                specificationName: OneCValue::text($row->specification_name) ?: null,
                specificationGuid: OneCValue::guid($row->specification_ref),
                stitches: $this->stitches($row->specification_stitches ?? null)
            );
        }

        return $items;
    }

    /**
     * Стежки из текста реквизита: пишут по-разному — «стежков 3589», «2633»,
     * бывает с пробелом внутри числа. Число должно быть ровно одно: два числа
     * (скорость и стежки?) — угадывать не берёмся, заказ уйдёт к НПР.
     */
    private function stitches(?string $raw): ?int
    {
        $text = preg_replace('/(?<=\d) (?=\d)/', '', OneCValue::text($raw));

        if (preg_match_all('/\d+/', $text, $numbers) !== 1) {
            return null;
        }

        $stitches = (int) $numbers[0][0];

        return $stitches > 0 ? $stitches : null;
    }

    private function sewingCost(?string $raw): ?float
    {
        $cost = OneCValue::amount($raw);

        return $cost === 0.0 ? null : $cost;
    }
}
