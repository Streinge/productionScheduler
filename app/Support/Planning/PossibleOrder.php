<?php

namespace App\Support\Planning;

use App\Models\Product;
use App\Models\WorkshopSection;

final class PossibleOrder
{
    public const KEY_PREFIX = 'possible-';

    public function __construct(
        public readonly string $key,
        public readonly Product $product,
        public readonly float $sewingCost,
        public readonly int $quantity,
        public readonly WorkshopSection $section,
        public readonly ?string $desiredReadyAt,
        public readonly ?string $counterparty,
        public readonly ?string $comment,
        public readonly ?string $addedBy,
        public readonly ?int $position = null
    ) {}

    public function contentsKey(): string
    {
        return self::KEY_PREFIX . $this->key;
    }

    public function totalSewingCost(): float
    {
        return $this->sewingCost * $this->quantity;
    }
}
