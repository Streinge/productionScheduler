<?php

namespace App\Support\Planning;

use App\Enums\NomenclatureKind;
use App\Models\Product;
use App\Support\DepartmentMap;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PossibleOrders
{
    public function __construct(private readonly DepartmentMap $departments) {}

    /**
     * @return PossibleOrder[]
     */
    public function fromRequest(Request $request): array
    {
        $rows = $request->validate([
            'possibleOrders' => ['sometimes', 'array'],
            'possibleOrders.*.key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,40}$/', 'distinct'],
            'possibleOrders.*.productId' => ['required', 'integer'],
            'possibleOrders.*.quantity' => ['required', 'integer', 'min:1'],
            'possibleOrders.*.workshopSectionId' => [
                'required',
                'integer',
                Rule::in($this->departments->sewingSections()->pluck('id')->all())
            ],
            'possibleOrders.*.position' => ['nullable', 'integer', 'min:0'],
            'possibleOrders.*.desiredReadyAt' => ['nullable', 'date_format:Y-m-d'],
            'possibleOrders.*.counterparty' => ['nullable', 'string', 'max:255'],
            'possibleOrders.*.comment' => ['nullable', 'string', 'max:1000']
        ], [
            'possibleOrders.*.workshopSectionId.in' => 'Возможный заказ ставится только на пошивной участок.'
        ])['possibleOrders'] ?? [];

        if ($rows === []) {
            return [];
        }

        $products = Product::query()
            ->whereIn('id', array_column($rows, 'productId'))
            ->with(['nomenclature', 'actualSewingCost'])
            ->get()
            ->keyBy('id');

        $sections = $this->departments->sewingSections()->keyBy('id');

        $orders = [];

        foreach ($rows as $index => $row) {
            $product = $products->get($row['productId']);

            if ($product === null || $product->nomenclature->kind !== NomenclatureKind::Product) {
                throw ValidationException::withMessages([
                    "possibleOrders.{$index}.productId" => 'Изделие для возможного заказа не найдено.'
                ]);
            }

            if ($product->actualSewingCost === null) {
                throw ValidationException::withMessages([
                    "possibleOrders.{$index}.productId" => "У изделия «{$product->nomenclature->name}» нет цены пошива."
                ]);
            }

            $orders[] = new PossibleOrder(
                key: $row['key'],
                product: $product,
                sewingCost: (float) $product->actualSewingCost->sewing_cost,
                quantity: (int) $row['quantity'],
                section: $sections->get((int) $row['workshopSectionId']),
                desiredReadyAt: $row['desiredReadyAt'] ?? null,
                counterparty: $row['counterparty'] ?? null,
                comment: $row['comment'] ?? null,
                addedBy: $request->user()?->name,
                position: isset($row['position']) ? (int) $row['position'] : null
            );
        }

        return $orders;
    }
}
