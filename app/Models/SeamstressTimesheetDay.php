<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeamstressTimesheetDay extends Model
{
    use HasFactory;

    protected $fillable = ['amount'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function seamstress(): BelongsTo
    {
        return $this->belongsTo(Seamstress::class, 'seamstress_id');
    }
}
