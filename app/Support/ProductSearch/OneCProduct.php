<?php

namespace App\Support\ProductSearch;

final class OneCProduct
{
    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly ?string $sku,
        public readonly ?float $sewingCost
    ) {}

    /**
     * @return array{ref: string, name: string, sku: ?string, sewingCost: ?float}
     */
    public function toArray(): array
    {
        return [
            'ref' => $this->ref,
            'name' => $this->name,
            'sku' => $this->sku,
            'sewingCost' => $this->sewingCost
        ];
    }
}
