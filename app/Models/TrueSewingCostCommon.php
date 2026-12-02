<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrueSewingCostCommon extends Model
{
    protected $table = 'true_sewing_cost_common';

    protected $fillable = ['sku', 'name', 'sewing_cost', 'is_actual'];

    protected function casts(): array
    {
        return [
            'sewing_cost' => 'float',
            'is_actual' => 'boolean'
        ];
    }
}
