<?php

namespace App\Support\Seamstresses;

final class OneCEmployee
{
    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly ?string $position
    ) {}
}
