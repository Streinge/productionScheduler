<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionOrderItem extends Model
{
    use HasFactory;

    protected $fillable = ["production_order_id", "product_id", "quantity"];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function productionOrder()
    {
        return $this->belongsTo(ProductionOrder::class);
    }
}
