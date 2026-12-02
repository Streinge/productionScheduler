<?php

namespace App\Support;

final class ParsedProductName
{
    public function __construct(
        public readonly string $nomenclature,
        public readonly string $characteristic,
    ) {}
}
