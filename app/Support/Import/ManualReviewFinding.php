<?php

namespace App\Support\Import;

use App\Enums\ManualReviewReason;

final class ManualReviewFinding
{
    public function __construct(
        public readonly ManualReviewReason $reason,
        public readonly ?string $details
    ) {}
}
