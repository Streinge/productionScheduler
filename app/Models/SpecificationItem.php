<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SpecificationItem extends Model
{

    use HasFactory;
    protected $fillable = ["product_id", "material_id", "quantity_per_unit"];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function material()
    {
        return $this->belongsTo(Material::class);
    }

    protected function casts(): array
    {
        return [
                'quantity_per_unit' => 'decimal:3'
            ];
    }
    
}
