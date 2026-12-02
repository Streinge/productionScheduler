<?php

namespace App\Http\Controllers;

use App\Support\Import\OrderCardReader;
use App\Support\Import\OrderPricing;
use App\Support\Import\SewingExtraWorks;
use App\Enums\SewingCostSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class OrderCardController extends Controller
{
    public function show(Request $request, OrderCardReader $reader, OrderPricing $pricing): JsonResponse
    {
        $data = $request->validate([
            'number' => ['required', 'string', 'max:32'],
            'year' => ['required', 'integer', 'between:1900,2100']
        ]);
        if (trim($data['number']) === '') {
            return response()->json(['message' => 'Введите номер заказа.'], 422)->header('Cache-Control', 'no-store, private');
        }
        set_time_limit(120);
        try {
            $orders = $reader->read($data['number'], (int) $data['year']);
            $orders = $orders->map(fn (SourceOrder $order) => $pricing->price($order));
        } catch (Throwable $exception) {
            report($exception);
            return response()->json(['message' => 'Не удалось прочитать заказ из 1С. Проверьте доступность базы и повторите запрос.'], 503)
                ->header('Cache-Control', 'no-store, private');
        }

        return response()->json([
            'readAt' => now()->format('d.m.Y H:i:s'),
            'orders' => $orders->map(fn (SourceOrder $order) => [
                'number' => $order->orderNumber,
                'year' => $order->orderYear,
                'documentAt' => $order->documentAt->format('d.m.Y H:i:s'),
                'department' => $order->department,
                'counterparty' => $order->counterparty,
                'manager' => $order->responsibleName,
                'desiredReadyAt' => $order->desiredReadyAt?->format('d.m.Y'),
                'approvedBySalesHeadAt' => $order->approvedBySalesHeadAt?->format('d.m.Y'),
                'executed' => $order->isExecuted,
                'items' => array_map(fn (SourceOrderItem $item) => $this->item($item, $order), $order->items),
                'additionalWorks' => array_map(fn (SourceOrderItem $item) => $this->item($item, $order, true), $order->additionalWorks),
                'sewingUnitCost' => $this->unitCost($order),
                'pricingProblems' => array_column($order->costProblems, 'line')
            ])->all()
        ])->header('Cache-Control', 'no-store, private');
    }

    private function item(SourceOrderItem $item, SourceOrder $order, bool $additional = false): array
    {
        $amz = !$additional && isset($order->amzCosts[trim($item->sku ?? '')]);
        $cost = $amz ? $order->amzCosts[trim($item->sku)] : $item->storedCost();
        $source = $amz ? SewingCostSource::File
            : ($item->resolvedSource ?? ($item->sewingCost !== null ? SewingCostSource::OneC : null));
        $label = $amz ? 'Из файла расценок АМЗ' : ($source?->label() ?? 'Не определена');
        if (!$amz && $source === SewingCostSource::File) $label = 'Из общего файла расценок';
        if (!$amz && $source === SewingCostSource::OneC && $item->sewingCost === null) $label = 'Из 1С — минимальная цена артикула';
        return [
            'name' => $item->nomenclatureName,
            'sku' => $item->sku,
            'characteristic' => $item->characteristicName,
            'quantity' => $item->quantity,
            'sewingCost' => $item->sewingCost,
            'calculatedCost' => $cost,
            'costSource' => $source?->value,
            'costSourceLabel' => $label,
            'lineCost' => $cost === null ? null : round($cost * $item->quantity, 2),
            'service' => $item->isService,
            'specification' => $item->specificationName,
            'stitches' => $item->stitches
        ];
    }

    private function unitCost(SourceOrder $order): ?float
    {
        $lines = SewingExtraWorks::orderLines($order);
        if ($lines === [] || SewingExtraWorks::isEmbroideryOrder($order)) return null;
        $costs = [];
        foreach ($lines as [$item, $additional]) {
            $price = $this->item($item, $order, $additional);
            if ($price['calculatedCost'] === null) return null;
            $costs[] = $price['calculatedCost'];
        }
        return min($costs);
    }
}
