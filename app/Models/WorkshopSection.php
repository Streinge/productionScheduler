<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Enums\ProductivityUnit;
use App\Enums\WorkshopSectionSchedule;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkshopSection extends Model
{
    use SoftDeletes, HasFactory;

    protected $fillable = ["workshop_id", "name", "sort_order", "short_name", "schedule",
        "schedule_anchor_date", "productivity_unit"];

    public function workshop(): BelongsTo
    {
        return $this->belongsTo(Workshop::class);
    }

    public function averageProductivities(): HasMany
    {
        return $this->hasMany(WorkshopSectionAverageProductivity::class);
    }

    public function productivityAdjustments(): HasMany
    {
        return $this->hasMany(WorkshopSectionProductivityAdjustment::class, 'workshop_section_id');
    }

    public function seamstresses(): HasMany
    {
        return $this->hasMany(Seamstress::class, 'workshop_section_id');
    }

    protected function casts(): array
    {
        return [
            'schedule' => WorkshopSectionSchedule::class,
            'schedule_anchor_date' => 'date',
            'productivity_unit' => ProductivityUnit::class
        ];
    }

    public static function getNameById(int $id): ?string
    {
        return static::whereKey($id)->value('name');
    }

    public static function getScheduleById(int $id): ?WorkshopSectionSchedule
    {
        return static::whereKey($id)->value('schedule');
    }

}
