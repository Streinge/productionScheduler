<?php

namespace App\Support\ProductSearch;

use Illuminate\Support\Collection;

interface OneCProductCatalog
{
    /**
     * @return Collection<int, OneCProduct>
     */
    public function byPhrase(string $phrase, int $limit): Collection;

    /**
     * @param  string[]  $words
     * @return Collection<int, OneCProduct>
     */
    public function byAllWords(array $words, int $limit): Collection;

    public function byRef(string $ref): ?OneCProduct;

    public function byNameAndSku(string $name, string $sku): ?OneCProduct;
}
