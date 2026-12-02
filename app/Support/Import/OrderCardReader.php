<?php

namespace App\Support\Import;

use Illuminate\Support\Collection;

final class OrderCardReader
{
    // Для карточки подключается сырой источник, без файлов цен и моделирования.
    public function __construct(private readonly ProductionOrderSource $source) {}

    /** @return Collection<int, SourceOrder> */
    public function read(string $number, int $year): Collection
    {
        $number = mb_strtoupper(preg_replace('/\s+/u', '', $number));
        $variants = [$number];
        if (preg_match('/^(\p{L}+)(\d{1,10})$/u', $number, $parts)) {
            $variants[] = $parts[1] . str_pad($parts[2], 10, '0', STR_PAD_LEFT);
        }
        $keys = array_map(fn (string $variant) => [$variant, $year], array_values(array_unique($variants)));
        return $this->source->ordersByKeys($keys)->values();
    }
}
