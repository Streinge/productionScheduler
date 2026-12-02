<?php

namespace App\Support\ProductSearch;

use Illuminate\Support\Collection;

final class OneCProductSearch
{
    public const LIMIT = 20;

    public function __construct(private readonly OneCProductCatalog $catalog) {}

    /**
     * @return array{items: Collection<int, OneCProduct>, byWords: bool}
     */
    public function search(ProductSearchQuery $query): array
    {
        if ($query->isEmpty()) {
            return ['items' => new Collection(), 'byWords' => false];
        }

        $items = $this->catalog->byPhrase($query->phrase, self::LIMIT);

        if ($items->isNotEmpty() || $query->words === []) {
            return ['items' => $items, 'byWords' => false];
        }

        return ['items' => $this->catalog->byAllWords($query->words, self::LIMIT), 'byWords' => true];
    }
}
