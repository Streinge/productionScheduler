<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionPlan extends Model
{
    use HasFactory;

    protected $fillable = [
        "plan_title",
        "contents_plan",
        "base_plan_id",
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_id');
    }

    public function basePlan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class, 'base_plan_id');
    }

    public function coordinators(): HasMany
    {
        return $this->hasMany(PlanCoordinator::class);
    }

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'contents_plan' => 'json',
            'is_current' => 'boolean'
        ];
    }
}
