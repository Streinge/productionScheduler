<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanCoordinator extends Model
{
    use HasFactory;

    protected $fillable = ["user_id", "production_plan_id", "approved_at"];

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Кто поставил отметку: сам согласующий или НОП за него. */
    public function markedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by_id');
    }

    /** Отметку поставил не сам согласующий, а НОП за него. */
    public function isMarkedByOther(): bool
    {
        return $this->marked_by_id !== null && $this->marked_by_id !== $this->user_id;
    }

    public function productionPlan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class, 'production_plan_id');
    }

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
        ];
    }
}
