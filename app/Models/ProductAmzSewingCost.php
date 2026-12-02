<?php

namespace App\Models;

use App\Enums\SewingCostSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductAmzSewingCost extends Model
{
    protected $fillable = ['sewing_cost', 'effective_at', 'source'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    protected function casts(): array
    {
        return [
            'sewing_cost' => 'float',
            'effective_at' => 'date:Y-m-d',
            'source' => SewingCostSource::class,
            'is_actual' => 'boolean'
        ];
    }
}
