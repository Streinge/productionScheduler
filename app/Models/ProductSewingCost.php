<?php

namespace App\Models;

use App\Enums\SewingCostSource;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductSewingCost extends Model
{
    use HasFactory;

    protected $fillable = ['sewing_cost', 'effective_at', 'source'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by_id');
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

    public static function getActualCostByProductId(int $productId): ?float
    {
        $cost = static::where('product_id', $productId)->where('is_actual', true)->value('sewing_cost');

        return $cost === null ? null : (float) $cost;
    }
}
