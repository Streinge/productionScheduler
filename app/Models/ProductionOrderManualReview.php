<?php

namespace App\Models;

use App\Enums\ManualReviewReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderManualReview extends Model
{
    protected $fillable = ['reason', 'details'];

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    protected function casts(): array
    {
        return [
            'reason' => ManualReviewReason::class
        ];
    }
}
